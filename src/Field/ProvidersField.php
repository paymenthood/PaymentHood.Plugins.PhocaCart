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

use function base64_encode;
use function dirname;
use function is_array;
use function json_decode;
use function parse_url;
use function rtrim;
use function str_ends_with;
use function strtolower;

class ProvidersField extends FormField
{
    protected $type = 'Providers';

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

        $params = [
            'license_id'     => (string) $this->form->getValue('license_id', 'params', ''),
            'sandbox'        => (string) $this->form->getValue('sandbox', 'params', '1'),
            'sandbox_token'  => (string) $this->form->getValue('sandbox_token', 'params', ''),
            'live_token'     => (string) $this->form->getValue('live_token', 'params', ''),
        ];

        $providers = $params['license_id'] !== ''
            ? $this->fetchProviders($params, (int) $params['sandbox'] === 1)
            : [];

        $this->loadAssets();

        return '<div class="ph-connected-only">'
            . $this->renderLayout(
                [
                    'providers' => $providers,
                    'emptyText' => Text::_('PLG_PCP_PAYMENTHOOD_SUPPORTED_GATEWAYS_LABEL'),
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

        Factory::getApplication()->getDocument()->addStyleSheet(Uri::root() . self::STYLESHEET_PATH);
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

    private function fetchProviders(array $params, bool $isSandbox): array
    {
        $token = $isSandbox
            ? (string) ($params['sandbox_token'] ?? '')
            : (string) ($params['live_token'] ?? '');

        if ($token === '') {
            return [];
        }

        $apiUrl = rtrim(Paymenthood::PAYMENT_APP_API_URL, '/') . '/api/apps/providers';

        try {
            $http = HttpFactory::getHttp();
            $response = $http->get(
                $apiUrl,
                [
                    'Accept' => 'text/plain',
                    'Authorization' => 'Bearer ' . $token,
                ],
                15
            );
        } catch (\RuntimeException $e) {
            $this->log('ProvidersField: API unreachable - ' . $e->getMessage(), Log::WARNING);
            return [];
        }

        if ($response->code !== 200) {
            $this->log('ProvidersField: HTTP ' . $response->code, Log::WARNING);
            return [];
        }

        $data = json_decode((string) $response->body, true);

        if (!is_array($data)) {
            return [];
        }

        foreach ($data as &$provider) {
            if (!is_array($provider)) {
                continue;
            }

            $provider['iconUri1'] = $this->normalizeIconUrl((string) ($provider['iconUri1'] ?? ''));
            $provider['iconUri2'] = $this->normalizeIconUrl((string) ($provider['iconUri2'] ?? ''));
        }
        unset($provider);

        return $data;
    }

    private function normalizeIconUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }

        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        if (!str_ends_with($path, '.svg')) {
            return $url;
        }

        try {
            $http = HttpFactory::getHttp();
            $response = $http->get($url, ['Accept' => 'image/svg+xml,text/plain,*/*'], 15);
        } catch (\RuntimeException $e) {
            $this->log('ProvidersField: icon fetch failed - ' . $url . ' - ' . $e->getMessage(), Log::WARNING);
            return $url;
        }

        if ($response->code !== 200 || $response->body === '') {
            $this->log('ProvidersField: icon fetch HTTP ' . $response->code . ' - ' . $url, Log::WARNING);
            return $url;
        }

        return 'data:image/svg+xml;base64,' . base64_encode((string) $response->body);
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