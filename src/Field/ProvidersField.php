<?php
/**
 * Custom form field — renders the supported gateway providers section.
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Layout\FileLayout;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Uri\Uri;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Extension\Paymenthood;

use function dirname;
use function is_array;
use function json_decode;
use function substr;
use function trim;

class ProvidersField extends FormField
{
    protected $type = 'Providers';

    private const SHARED_STYLESHEET_PATH = 'plugins/pcp/paymenthood/media/css/setupbutton.css';

    private const SHARED_SCRIPT_PATH = 'plugins/pcp/paymenthood/media/js/setupbutton.js';

    private const STYLESHEET_PATH = 'plugins/pcp/paymenthood/media/css/providers.css';

    public function getInput(): string
    {
        $app = Factory::getApplication();
        $app->getLanguage()->load(
            'plg_pcp_paymenthood',
            $this->getPluginRootPath(),
            null,
            false,
            true
        );

        $providers = $this->fetchAllProviders();

        $this->loadAssets();

        return '<div class="ph-connected-only">'
            . $this->renderLayout(
                [
                    'providers' => $providers,
                    'emptyText' => Text::_('PLG_PCP_PAYMENTHOOD_SUPPORTED_GATEWAYS_EMPTY'),
                ]
            )
            . '</div>';
    }

    private function loadAssets(): void
    {
        static $loaded = false;

        if ($loaded) {
            return;
        }

        $document = Factory::getApplication()->getDocument();
        $document->addStyleSheet(Uri::root() . self::SHARED_STYLESHEET_PATH);
        $document->addStyleSheet(Uri::root() . self::STYLESHEET_PATH);
        $document->addScript(Uri::root() . self::SHARED_SCRIPT_PATH);
        $loaded = true;
    }

    private function renderLayout(array $displayData): string
    {
        $layout = new FileLayout('field.providers', $this->getPluginRootPath() . '/layouts');

        return $layout->render($displayData);
    }

    private function getPluginRootPath(): string
    {
        return dirname(__DIR__, 2);
    }

    private function fetchAllProviders(): array
    {
        // Cache the result (including inlined icon data URIs) for 24 hours so
        // icon HTTP requests only happen on the first load after a cache miss.
        try {
            $cache = Factory::getCache('plg_pcp_paymenthood', 'callback');
            $cache->setCaching(true);
            $cache->setLifeTime(24 * 60);

            $result = $cache->get(function () {
                return $this->doFetchAllProviders();
            }, [], 'providers_v1', false);

            return is_array($result) ? $result : [];
        } catch (\Exception $e) {
            return $this->doFetchAllProviders();
        }
    }

    private function doFetchAllProviders(): array
    {
        $apiUrl = rtrim(Paymenthood::PAYMENT_APP_API_URL, '/') . '/api/apps/providers';

        try {
            $http = HttpFactory::getHttp();
            $response = $http->get(
                $apiUrl,
                ['Accept' => 'application/json'],
                15
            );
        } catch (\RuntimeException $e) {
            $this->log('ProvidersField: providers API unreachable — ' . $e->getMessage(), Log::WARNING);
            return [];
        }

        if ($response->code !== 200) {
            $this->log('ProvidersField: unexpected HTTP ' . $response->code . ' from ' . $apiUrl, Log::WARNING);
            return [];
        }

        $data = json_decode((string) $response->body, true);

        if (!is_array($data)) {
            $this->log('ProvidersField: invalid JSON from providers API', Log::WARNING);
            return [];
        }

        $providers = [];

        foreach ($data as $provider) {
            if (!is_array($provider)) {
                continue;
            }

            $key = (string) ($provider['provider'] ?? '');

            if ($key !== '') {
                $providers[$key] = $provider;
            }
        }

        return $this->inlineSvgProviderIcons(array_values($providers));
    }

    private function inlineSvgProviderIcons(array $providers): array
    {
        foreach ($providers as &$provider) {
            if (!is_array($provider)) {
                continue;
            }

            foreach (['iconUri1', 'iconUri2'] as $iconKey) {
                $provider[$iconKey] = $this->inlineSvgIcon((string) ($provider[$iconKey] ?? ''));
            }
        }

        unset($provider);

        return $providers;
    }

    private function inlineSvgIcon(string $iconUri): string
    {
        static $cache = [];

        if ($iconUri === '' || stripos($iconUri, '.svg') === false) {
            return $iconUri;
        }

        if (isset($cache[$iconUri])) {
            return $cache[$iconUri];
        }

        try {
            $response = HttpFactory::getHttp()->get($iconUri, ['Accept' => 'image/svg+xml,*/*'], 5);
        } catch (\RuntimeException $e) {
            $this->log('ProvidersField: icon unreachable — ' . $e->getMessage(), Log::WARNING);
            return $cache[$iconUri] = $iconUri;
        }

        $svg = trim((string) $response->body);

        if ($response->code !== 200 || stripos($svg, '<svg') !== 0) {
            $this->log('ProvidersField: invalid SVG icon response HTTP ' . $response->code, Log::WARNING);
            return $cache[$iconUri] = $iconUri;
        }

        return $cache[$iconUri] = 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    private function log(string $message, int $priority = Log::INFO): void
    {
        static $registered = false;

        if (!$registered) {
            Log::addLogger(
                ['text_file' => 'plg_pcp_paymenthood.php'],
                Log::ALL,
                ['plg_pcp_paymenthood']
            );
            $registered = true;
        }

        Log::add($message, $priority, 'plg_pcp_paymenthood');
    }
}