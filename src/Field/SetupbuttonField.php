<?php
/**
 * Custom form field — renders the Paymenthood setup card in the plugin's
 * admin settings panel: the license the shop is connected to, its two apps,
 * and the buttons that connect and disconnect it.
 *
 * The field only shows. It handles no callback and makes, changes or removes no connection;
 * the buttons ask the plugin for that (Paymenthood::onAjaxPaymenthoodPhocacart).
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Layout\FileLayout;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Extension\Paymenthood;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\ConnectionStore;

use function dirname;
use function is_array;
use function array_key_exists;
use function file_exists;
use function filemtime;
use function json_decode;
use function json_encode;
use function rtrim;
use function strlen;
use function substr;
use function urlencode;

class SetupbuttonField extends FormField
{
    protected $type = 'Setupbutton';

    private const STYLESHEET_PATH = 'plugins/pcp/paymenthood/media/css/setupbutton.css';

    private const PROVIDERS_STYLESHEET_PATH = 'plugins/pcp/paymenthood/media/css/providers.css';

    private const SCRIPT_PATH = 'plugins/pcp/paymenthood/media/js/setupbutton.js';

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

        $input = $app->getInput();

        // Honour a manual cache-refresh request (e.g. from the "Refresh status" link)
        if ($input->getInt('ph_clear', 0)) {
            $this->clearAppStatusCache();
        }

        // This field shows the connection and nothing more. Starting, completing and removing one
        // are the plugin's actions (Paymenthood::onAjaxPaymenthoodPhocacart), each asked for by a
        // button below: showing the settings starts no connect and makes no state.
        // (Loading it carries over a connection that an earlier version left in params. That comes
        // before the row is read below, so that the tidying of params works on what is there now.)
        $connection  = ConnectionStore::load();
        $isConnected = $connection !== [];

        // The plugin's own row, found by its name and not by an id from the request.
        $row         = ConnectionStore::getPluginRow();
        $extensionId = $row ? (int) $row->extension_id : 0;

        if ($row) {
            $this->sanitizeStoredParams($extensionId, json_decode((string) ($row->params ?? ''), true) ?: []);
        }

        // com_ajax reaches a plugin only while it is enabled, so the buttons work only then.
        $isEnabled = $row && (int) $row->enabled === 1;

        $sandboxAppId = (string) ($connection['sandbox_app_id'] ?? '');
        $sandboxToken = (string) ($connection['sandbox_token'] ?? '');
        $liveAppId    = (string) ($connection['live_app_id'] ?? '');
        $liveToken    = (string) ($connection['live_token'] ?? '');

        // A stored connection is always a whole one: both apps of one license, or nothing.
        $sandboxConnected = $isConnected;
        $liveConnected    = $isConnected;

        $this->log(sprintf('SetupbuttonField::getInput() called. extensionId=%d connected=%s',
            $extensionId,
            $isConnected ? 'true' : 'false'
        ));

        $refreshUrl = Uri::base()
            . 'index.php?option=com_plugins&view=plugin&layout=edit&extension_id=' . $extensionId . '&ph_clear=1';

        $baseUrl   = Uri::root(true) . '/plugins/pcp/paymenthood/images/logos/';
        $logoLight = $baseUrl . 'paymenthood-logo-light.png';
        $logoDark  = $baseUrl . 'paymenthood-logo-dark.png';

        $this->loadAssets();

        // Detect localhost / private-network to warn about webhook unreachability
        $siteUrl     = Uri::root();
        $serverHost  = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '');
        $isLocalhost = $this->isLocalhostUrl($siteUrl)
            || ($serverHost !== '' && $this->isLocalhostUrl('http://' . $serverHost . '/'));

        // Fetch app statuses once (uses static in-memory + Joomla disk cache)
        $noStatus      = ['isSetupCompleted' => false, 'isActive' => true, 'unreachable' => false];
        $sandboxStatus = $sandboxConnected ? $this->getAppStatus($sandboxAppId, $sandboxToken) : $noStatus;
        $liveStatus    = $liveConnected    ? $this->getAppStatus($liveAppId,    $liveToken)    : $noStatus;

        // License expiration: only check the live app (skip when API unreachable)
        $isLicenseExpired = $liveConnected
            && empty($liveStatus['unreachable'])
            && empty($liveStatus['isActive']);
        $renewUrl = $liveConnected ? rtrim(Paymenthood::PANEL_URL, '/') . '/' . urlencode($liveAppId) : '';

        return $this->renderLayout(
            [
                'refreshUrl'       => $refreshUrl,
                'isConnected'      => $isConnected,
                'isEnabled'        => $isEnabled,
                'isLocalhost'      => $isLocalhost,
                'isLicenseExpired' => $isLicenseExpired,
                'renewUrl'         => $renewUrl,
                // The buttons post to these with Joomla's form token: the name of a token, which
                // every admin form carries, and never a key, a state or a verifier.
                'connectUrl'       => Uri::base() . Paymenthood::CONNECT_AJAX_URL . '&action=connect',
                'disconnectUrl'    => Uri::base() . Paymenthood::CONNECT_AJAX_URL . '&action=disconnect',
                'formToken'        => Session::getFormToken(),
                'license'          => [
                    'name'         => (string) ($connection['license_name'] ?? ''),
                    'id'           => (string) ($connection['license_id'] ?? ''),
                    'liveAppId'    => $liveAppId,
                    'sandboxAppId' => $sandboxAppId,
                ],
                'logoLight'        => $logoLight,
                'logoDark'         => $logoDark,
                'apps'             => [
                    [
                        'mode'             => 'sandbox',
                        'isConnected'      => $sandboxConnected,
                        'isSetupCompleted' => $sandboxConnected && !empty($sandboxStatus['isSetupCompleted']),
                        'isUnreachable'    => $sandboxConnected && !empty($sandboxStatus['unreachable']),
                        'url'              => $sandboxAppId !== '' ? rtrim(Paymenthood::PANEL_URL, '/') . '/' . urlencode($sandboxAppId): '',
                    ],
                    [
                        'mode'             => 'live',
                        'isConnected'      => $liveConnected,
                        'isSetupCompleted' => $liveConnected && !empty($liveStatus['isSetupCompleted']),
                        'isUnreachable'    => $liveConnected && !empty($liveStatus['unreachable']),
                        'url'              => $liveAppId !== '' ? rtrim(Paymenthood::PANEL_URL, '/') . '/' . urlencode($liveAppId): '',
                    ],
                ],
                'text'            => [
                    'connect'           => Text::_('PLG_PCP_PAYMENTHOOD_CONNECT'),
                    'connectAnother'    => Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_ANOTHER'),
                    'disconnect'        => Text::_('PLG_PCP_PAYMENTHOOD_DISCONNECT'),
                    'disconnectConfirm' => Text::_('PLG_PCP_PAYMENTHOOD_DISCONNECT_CONFIRM'),
                    'enableFirst'       => Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_ENABLE_FIRST'),
                    'manage'            => Text::_('PLG_PCP_PAYMENTHOOD_GATEWAYS_MANAGE'),
                    'setup'             => Text::_('PLG_PCP_PAYMENTHOOD_GATEWAYS_SETUP'),
                    'connectedTo'       => Text::_('PLG_PCP_PAYMENTHOOD_CONNECTED_TO_LICENSE'),
                    'licenseId'         => Text::_('PLG_PCP_PAYMENTHOOD_LICENSE_ID'),
                    'liveAppId'         => Text::_('PLG_PCP_PAYMENTHOOD_LIVE_APP_ID'),
                    'sandboxAppId'      => Text::_('PLG_PCP_PAYMENTHOOD_SANDBOX_APP_ID'),
                    'notConnected'      => Text::_('PLG_PCP_PAYMENTHOOD_GATEWAYS_NOT_CONNECTED'),
                    'setupRequired'     => Text::_('PLG_PCP_PAYMENTHOOD_SETUP_REQUIRED_TITLE'),
                    'sandbox'           => Text::_('PLG_PCP_PAYMENTHOOD_MODE_SANDBOX'),
                    'live'              => Text::_('PLG_PCP_PAYMENTHOOD_MODE_LIVE'),
                ],
            ]
        );
    }

    private function isAppSetupCompleted(string $appId, string $token): bool
    {
        return $this->getAppStatus($appId, $token)['isSetupCompleted'];
    }

    /**
     * Returns the app's active status from GET /api/apps/{appId}.
     */
    private function isAppActive(string $appId, string $token): bool
    {
        return $this->getAppStatus($appId, $token)['isActive'];
    }

    /**
     * Fetches and caches the app status from GET /api/apps/{appId}.
     * Returns ['isSetupCompleted' => bool, 'isActive' => bool].
     */
    private function clearAppStatusCache(): void
    {
        try {
            $jCache = Factory::getCache('plg_pcp_paymenthood_appstatus', '');
            $jCache->clean();
        } catch (\Exception $e) {
            // Ignore cache errors
        }
    }

    private function getAppStatus(string $appId, string $token): array
    {
        static $cache = [];

        if (array_key_exists($appId, $cache)) {
            return $cache[$appId];
        }

        $default = ['isSetupCompleted' => false, 'isActive' => true];

        // Only cache the "complete" state (5 min TTL = fast repeated loads once set up).
        // If the cached value says incomplete, we re-fetch immediately so the user
        // sees status changes without waiting for the cache to expire.
        try {
            $jCache = Factory::getCache('plg_pcp_paymenthood_appstatus', 'callback');
            $jCache->setCaching(true);
            $jCache->setLifeTime(5);   // minutes

            $cacheKey = 'appstatus_' . md5($appId);

            $result = $jCache->get(
                function (string $aId, string $tk) {
                    return $this->doFetchAppStatus($aId, $tk);
                },
                [$appId, $token],
                $cacheKey,
                false
            );

            if (!is_array($result)) {
                $result = $default;
            }

            // API was unreachable — don't retry (save time), clear any stale cache entry,
            // and return immediately so the layout can show an error notice.
            if (!empty($result['unreachable'])) {
                $this->clearAppStatusCache();
                return $cache[$appId] = $result;
            }

            // Cached "complete" — trust it.
            if (!empty($result['isSetupCompleted'])) {
                return $cache[$appId] = $result;
            }

            // Cached "incomplete" (or just fetched as incomplete):
            // ignore the cached value, re-fetch directly so we return current data.
            $fresh = $this->doFetchAppStatus($appId, $token);
            if (is_array($fresh)) {
                $result = $fresh;
            }

            // If the re-fetch also failed, bail without caching.
            if (!empty($result['unreachable'])) {
                $this->clearAppStatusCache();
                return $cache[$appId] = $result;
            }

            if (!empty($result['isSetupCompleted'])) {
                // Just transitioned to complete — store in cache for future fast loads.
                $jCache->store($result, $cacheKey, false);
            } else {
                // Still incomplete — wipe cached entry so next load re-fetches too.
                $this->clearAppStatusCache();
            }

            return $cache[$appId] = $result;
        } catch (\Exception $e) {
            // Cache unavailable — fall through to direct HTTP call
        }

        return $cache[$appId] = $this->doFetchAppStatus($appId, $token);
    }

    private function doFetchAppStatus(string $appId, string $token): array
    {
        $default     = ['isSetupCompleted' => false, 'isActive' => true, 'unreachable' => false];
        $unreachable = ['isSetupCompleted' => false, 'isActive' => true, 'unreachable' => true];

        $apiUrl = rtrim(Paymenthood::PAYMENT_APP_API_URL, '/') . '/api/apps/' . urlencode($appId);

        try {
            $http = HttpFactory::getHttp();
            $response = $http->get(
                $apiUrl,
                [
                    'Accept'        => 'application/json',
                    'Authorization' => 'Bearer ' . $token,
                ],
                3
            );
        } catch (\RuntimeException $e) {
            $this->log('SetupbuttonField: app API unreachable — ' . $e->getMessage(), Log::WARNING);
            return $unreachable;
        }

        if ($response->code !== 200) {
            return $default;
        }

        $data = json_decode((string) $response->body, true);

        if (!is_array($data)) {
            return $default;
        }

        $this->log(sprintf('doFetchAppStatus: appId=%s isConnectFirstGateway=%s isActive=%s',
            $appId,
            isset($data['isConnectFirstGateway']) ? ($data['isConnectFirstGateway'] ? 'true' : 'false') : '(not set)',
            isset($data['isActive']) ? ($data['isActive'] ? 'true' : 'false') : '(not set)'
        ));

        return [
            'isSetupCompleted' => !empty($data['isConnectFirstGateway']),
            'isActive'         => !isset($data['isActive']) || !empty($data['isActive']),
            'unreachable'      => false,
        ];
    }

    private function loadAssets(): void
    {
        static $loaded = false;

        if ($loaded) {
            return;
        }

        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->registerAndUseStyle('plg.pcp.paymenthood.setupbutton', $this->getAssetUrl(self::STYLESHEET_PATH));
        $wa->registerAndUseStyle('plg.pcp.paymenthood.providers', $this->getAssetUrl(self::PROVIDERS_STYLESHEET_PATH));
        $wa->registerAndUseScript('plg.pcp.paymenthood.js', $this->getAssetUrl(self::SCRIPT_PATH));
        $loaded = true;
    }

    private function renderLayout(array $displayData): string
    {
        $layout = new FileLayout('field.setupbutton', $this->getPluginRootPath() . '/layouts');

        return $layout->render($displayData);
    }

    private function getAssetUrl(string $relativePath): string
    {
        $absolutePath = $this->getPluginRootPath() . '/' . str_replace('/', DIRECTORY_SEPARATOR, substr($relativePath, strlen('plugins/pcp/paymenthood/')));
        $version = file_exists($absolutePath) ? (string) filemtime($absolutePath) : '1';

        return Uri::root(true) . '/' . $relativePath . '?v=' . $version;
    }

    /**
     * Returns true when the given URL resolves to loopback or a private-network address.
     */
    private function isLocalhostUrl(string $url): bool
    {
        $host = strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.'));

        if ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($host);
            return ($long & 0xFF000000) === 0x0A000000   // 10.0.0.0/8
                || ($long & 0xFFF00000) === 0xAC100000   // 172.16.0.0/12
                || ($long & 0xFFFF0000) === 0xC0A80000   // 192.168.0.0/16
                || ($long & 0xFF000000) === 0x7F000000;  // 127.0.0.0/8
        }

        return false;
    }

    private function getPluginRootPath(): string
    {
        return dirname(__DIR__, 2);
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

    private function sanitizeStoredParams(int $extensionId, array $params): array
    {
        $legacyKeys = [
            'merchant_id',
            'secret_key',
            'gateway_url',
            'sandbox_gateway_url',
            'payment_info',
        ];

        $changed = false;

        foreach ($legacyKeys as $key) {
            if (!array_key_exists($key, $params)) {
                continue;
            }

            unset($params[$key]);
            $changed = true;
        }

        if (!$changed || $extensionId <= 0) {
            return $params;
        }

        $db = Factory::getDbo();
        $db->setQuery(
            $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($params)))
                ->where($db->quoteName('extension_id') . ' = ' . $extensionId)
        );
        $db->execute();

        $this->log('Removed legacy params from plugin configuration. extension_id=' . $extensionId);

        return $params;
    }
}