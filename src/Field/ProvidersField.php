<?php
/**
 * Custom form field — renders the supported gateway providers section.
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Layout\FileLayout;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Extension\Paymenthood;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\AdminTheme;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\ApiClient;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\AssetVersion;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\ProviderIconHelper;

use function dirname;
use function is_array;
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

        return $this->renderLayout(
                [
                    'providers' => $providers,
                    'emptyText' => Text::_('PLG_PCP_PAYMENTHOOD_SUPPORTED_GATEWAYS_EMPTY'),
                ]
            );
    }

    private function loadAssets(): void
    {
        static $loaded = false;

        if ($loaded) {
            return;
        }

        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->registerAndUseStyle('plg.pcp.paymenthood.setupbutton', AssetVersion::url(self::SHARED_STYLESHEET_PATH));
        $wa->registerAndUseStyle('plg.pcp.paymenthood.providers', AssetVersion::url(self::STYLESHEET_PATH));
        $wa->registerAndUseScript('plg.pcp.paymenthood.js', AssetVersion::url(self::SHARED_SCRIPT_PATH));
        AdminTheme::register();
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
        // The list, its icons inlined as data URIs, is kept 24 hours, so the icons are fetched again only once it expires.
        // Only a list that shows a logo is kept: one fetched while PaymentHood sent no icons, or while it could not be
        // reached, showed an empty wall for a day. It is kept as JSON, which any cache handler keeps as it is given, and a
        // cache that fails in any way leaves the page as it would be without one.
        $cache = null;

        try {
            $cache = Factory::getCache('plg_pcp_paymenthood', 'output');
            $cache->setCaching(true);
            $cache->setLifeTime(24 * 60);

            $cached = $cache->get('providers_v3');
            $cached = is_string($cached) ? json_decode($cached, true) : null;
            if (is_array($cached) && self::hasIcon($cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {
            $cache = null;
        }

        $result = $this->doFetchAllProviders();

        if ($cache !== null && self::hasIcon($result)) {
            try {
                $cache->store((string) json_encode($result, JSON_UNESCAPED_SLASHES), 'providers_v3');
            } catch (\Throwable $e) {
                // A cache that can't be written costs a fetch on the next page, nothing more.
            }
        }

        return $result;
    }

    /**
     * Whether a list has a provider with a logo the wall can show, an https address or base64 image data (the icons are
     * inlined): the wall shows a provider by its logo alone.
     */
    private static function hasIcon(array $providers): bool
    {
        foreach ($providers as $provider) {
            foreach (['iconUri1', 'iconUri2'] as $key) {
                $icon = is_array($provider) && is_string($provider[$key] ?? null) ? trim($provider[$key]) : '';

                if (self::isLogo($icon)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A logo the wall can show: an https address with a host, or base64 image data that decodes strictly to something an
     * image can be (a few bytes at least; the wall's img shows nothing of less).
     */
    private static function isLogo(string $icon): bool
    {
        if (str_starts_with($icon, 'https://')) {
            return preg_match('#\s#', $icon) !== 1 && (string) parse_url($icon, PHP_URL_HOST) !== '';
        }

        if (preg_match('#^data:image/[a-z0-9.+-]+;base64,(.+)$#Ds', $icon, $match) !== 1) {
            return false;
        }

        $bytes = base64_decode($match[1], true);

        return is_string($bytes) && strlen($bytes) >= 16;
    }

    private function doFetchAllProviders(): array
    {
        // The console's anonymous list of the providers PaymentHood offers: display only.
        $apiUrl = rtrim(Paymenthood::PAYMENT_APP_API_URL, '/') . '/api/apps/providers';

        try {
            [$code, $data] = ApiClient::send('GET', $apiUrl, '', null, 15);
        } catch (\RuntimeException $e) {
            $this->log('ProvidersField: providers API unreachable — ' . ApiClient::redact($e->getMessage(), []), Log::WARNING);
            return [];
        }

        if ($code !== 200) {
            $this->log('ProvidersField: unexpected HTTP ' . $code . ' from ' . $apiUrl, Log::WARNING);
            return [];
        }

        if (!is_array($data)) {
            $this->log('ProvidersField: invalid JSON from providers API', Log::WARNING);
            return [];
        }

        $providers  = [];
        $shownLogos = [];

        foreach ($data as $provider) {
            if (!is_array($provider)) {
                continue;
            }

            $key = (string) ($provider['provider'] ?? '');

            // One logo per brand: a type whose logo another type showed is left out (Tap's two types share one).
            $logo = (string) ($provider['iconUri1'] ?? '') !== '' ? (string) $provider['iconUri1'] : (string) ($provider['iconUri2'] ?? '');
            if ($key === '' || ($logo !== '' && isset($shownLogos[$logo]))) {
                continue;
            }

            if ($logo !== '') {
                $shownLogos[$logo] = true;
            }
            $providers[$key] = $provider;
        }

        return $this->inlineProviderIcons(array_values($providers));
    }

    private function inlineProviderIcons(array $providers): array
    {
        foreach ($providers as &$provider) {
            if (!is_array($provider)) {
                continue;
            }

            foreach (['iconUri1', 'iconUri2'] as $iconKey) {
                $provider[$iconKey] = ProviderIconHelper::inline(
                    (string) ($provider[$iconKey] ?? ''),
                    'plg_pcp_paymenthood'
                );
            }
        }

        unset($provider);

        return $providers;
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