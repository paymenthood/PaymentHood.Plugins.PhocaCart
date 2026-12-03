<?php
/**
 * Custom form field — renders the PaymentHood setup card in the plugin's
 * admin settings panel: the project the shop is connected to, its two apps,
 * and the buttons that connect and disconnect it.
 *
 * The field only shows. It handles no callback and makes, changes or removes no connection;
 * the buttons ask the plugin for that (Paymenthood::onAjaxPaymenthoodPhocacart).
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Layout\FileLayout;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Extension\Paymenthood;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\AdminTheme;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\ApiClient;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\AssetVersion;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\ConnectionStore;

use function dirname;
use function is_array;
use function array_key_exists;
use function rawurlencode;
use function rtrim;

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
        // button below: showing the settings starts no connect and makes no state. A connection of
        // an earlier version is none (its v1 tokens are not called with): the card asks for a new one.
        $connection     = ConnectionStore::load();
        $isConnected    = $connection !== [];
        $needsReconnect = !$isConnected && ConnectionStore::needsReconnect();

        // The plugin's own row, found by its name and not by an id from the request.
        $row         = ConnectionStore::getPluginRow();
        $extensionId = $row ? (int) $row->extension_id : 0;

        // com_ajax reaches a plugin only while it is enabled, so the buttons work only then.
        $isEnabled = $row && (int) $row->enabled === 1;

        $sandboxAppId = (string) ($connection['sandbox_app_id'] ?? '');
        $sandboxToken = (string) ($connection['sandbox_token'] ?? '');
        $liveAppId    = (string) ($connection['live_app_id'] ?? '');
        $liveToken    = (string) ($connection['live_token'] ?? '');

        // A stored connection is always a whole one: both apps of one project, or nothing.
        $sandboxConnected = $isConnected;
        $liveConnected    = $isConnected;

        $this->log(sprintf('SetupbuttonField::getInput() called. extensionId=%d connected=%s',
            $extensionId,
            $isConnected ? 'true' : 'false'
        ));

        $refreshUrl = Uri::base()
            . 'index.php?option=com_plugins&view=plugin&layout=edit&extension_id=' . $extensionId . '&ph_clear=1';

        $logoLight = AssetVersion::url('plugins/pcp/paymenthood/images/logos/paymenthood-logo-light.png');
        $logoDark  = AssetVersion::url('plugins/pcp/paymenthood/images/logos/paymenthood-logo-dark.png');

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

        // Project expiration: only check the live app (skip when API unreachable)
        $isProjectExpired = $liveConnected
            && empty($liveStatus['unreachable'])
            && empty($liveStatus['isActive']);
        $renewUrl = $liveConnected ? $this->consoleUrl($liveAppId, 'billing') : '';

        return $this->renderLayout(
            [
                'refreshUrl'       => $refreshUrl,
                'isConnected'      => $isConnected,
                'needsReconnect'   => $needsReconnect,
                'isEnabled'        => $isEnabled,
                'isLocalhost'      => $isLocalhost,
                'isProjectExpired' => $isProjectExpired,
                'renewUrl'         => $renewUrl,
                // The buttons post to these with Joomla's form token: the name of a token, which
                // every admin form carries, and never a key, a state or a verifier.
                'connectUrl'       => Uri::base() . Paymenthood::CONNECT_AJAX_URL . '&action=connect',
                'disconnectUrl'    => Uri::base() . Paymenthood::CONNECT_AJAX_URL . '&action=disconnect',
                'formToken'        => Session::getFormToken(),
                'project'          => [
                    'name'         => (string) ($connection['project_name'] ?? ''),
                    'id'           => (string) ($connection['project_id'] ?? ''),
                    'liveAppId'    => $liveAppId,
                    'sandboxAppId' => $sandboxAppId,
                ],
                'logoLight'        => $logoLight,
                'logoDark'         => $logoDark,
                'apps'             => [
                    // An app whose shop's events address the connect could not register takes no payment until a
                    // reconnect: its card says so.
                    [
                        'mode'             => 'sandbox',
                        'isConnected'      => $sandboxConnected,
                        'isSetupCompleted' => $sandboxConnected && !empty($sandboxStatus['isSetupCompleted']),
                        'isUnreachable'    => $sandboxConnected && !empty($sandboxStatus['unreachable']),
                        'isInactive'       => $sandboxConnected && empty($sandboxStatus['unreachable']) && ($sandboxStatus['isActive'] ?? true) === false,
                        'currency'         => (string) ($sandboxStatus['currency'] ?? ''),
                        'eventsRegistered' => ($connection['sandbox_events_subscribed'] ?? '') === '1',
                        'url'              => $sandboxAppId !== '' ? $this->consoleUrl($sandboxAppId, 'gateways') : '',
                    ],
                    [
                        'mode'             => 'live',
                        'isConnected'      => $liveConnected,
                        'isSetupCompleted' => $liveConnected && !empty($liveStatus['isSetupCompleted']),
                        'isUnreachable'    => $liveConnected && !empty($liveStatus['unreachable']),
                        'isInactive'       => $liveConnected && empty($liveStatus['unreachable']) && ($liveStatus['isActive'] ?? true) === false,
                        'currency'         => (string) ($liveStatus['currency'] ?? ''),
                        'eventsRegistered' => ($connection['live_events_subscribed'] ?? '') === '1',
                        'url'              => $liveAppId !== '' ? $this->consoleUrl($liveAppId, 'gateways') : '',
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
                    'connectedTo'       => Text::_('PLG_PCP_PAYMENTHOOD_CONNECTED_TO_PROJECT'),
                    'projectId'         => Text::_('PLG_PCP_PAYMENTHOOD_PROJECT_ID'),
                    'liveAppId'         => Text::_('PLG_PCP_PAYMENTHOOD_LIVE_APP_ID'),
                    'sandboxAppId'      => Text::_('PLG_PCP_PAYMENTHOOD_SANDBOX_APP_ID'),
                    'notConnected'      => Text::_('PLG_PCP_PAYMENTHOOD_GATEWAYS_NOT_CONNECTED'),
                    'setupComplete'     => Text::_('PLG_PCP_PAYMENTHOOD_GATEWAYS_SETUP_COMPLETED'),
                    'setupIncomplete'   => Text::_('PLG_PCP_PAYMENTHOOD_GATEWAYS_SETUP_INCOMPLETE'),
                    'noGatewayFor'      => Text::_('PLG_PCP_PAYMENTHOOD_GATEWAYS_NO_GATEWAY_FOR'),
                    'inactive'          => Text::_('PLG_PCP_PAYMENTHOOD_GATEWAYS_INACTIVE'),
                    'unreachable'       => Text::_('PLG_PCP_PAYMENTHOOD_GATEWAYS_UNREACHABLE'),
                    'setupRequired'     => Text::_('PLG_PCP_PAYMENTHOOD_SETUP_REQUIRED_TITLE'),
                    'reconnect'         => Text::_('PLG_PCP_PAYMENTHOOD_RECONNECT'),
                    'reconnectNotice'   => Text::_('PLG_PCP_PAYMENTHOOD_RECONNECT_NOTICE'),
                    'eventsMissing'     => Text::_('PLG_PCP_PAYMENTHOOD_EVENTS_NOT_REGISTERED'),
                    'eventsMissingHelp' => Text::_('PLG_PCP_PAYMENTHOOD_EVENTS_NOT_REGISTERED_HELP'),
                    'sandbox'           => Text::_('PLG_PCP_PAYMENTHOOD_MODE_SANDBOX'),
                    'live'              => Text::_('PLG_PCP_PAYMENTHOOD_MODE_LIVE'),
                ],
            ]
        );
    }

    /** A page of the app at the console: its gateways, or its billing, where its project is renewed. */
    private function consoleUrl(string $appId, string $page): string
    {
        return rtrim(Paymenthood::PANEL_URL, '/') . '/apps/' . rawurlencode($appId) . '/' . $page;
    }

    private function clearAppStatusCache(): void
    {
        try {
            $jCache = Factory::getCache('plg_pcp_paymenthood_appstatus', '');
            $jCache->clean();
        } catch (\Exception $e) {
            // Ignore cache errors
        }
    }

    /**
     * The app's status (doFetchAppStatus), read once per request. A complete one is kept five minutes, under the app, the
     * shop's currency and the key it was read with (hashed): a key revoked meanwhile is read anew with the next one. One
     * incomplete, inactive or unread is never kept, so the next page reads it again, once.
     */
    private function getAppStatus(string $appId, string $token): array
    {
        static $cache = [];

        // the shop's currency, in which a gateway completes the app's setup (doFetchAppStatus)
        $currency = Paymenthood::shopCurrency();
        $key      = 'appstatus_' . hash('sha256', $appId . '|' . $currency . '|' . $token);

        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $jCache = null;

        try {
            $jCache = Factory::getCache('plg_pcp_paymenthood_appstatus', 'output');
            $jCache->setCaching(true);
            $jCache->setLifeTime(5);   // minutes

            $kept = $jCache->get($key);
            $kept = is_string($kept) ? json_decode($kept, true) : null;

            if (is_array($kept) && ($kept['isSetupCompleted'] ?? false) === true && ($kept['isActive'] ?? false) === true
                && empty($kept['unreachable'])) {
                return $cache[$key] = $kept;
            }
        } catch (\Throwable $e) {
            // a cache that fails in any way: the status is read as without one
            $jCache = null;
        }

        $status = $this->doFetchAppStatus($appId, $token, $currency);

        if ($jCache !== null && $status['isSetupCompleted'] && $status['isActive'] && !$status['unreachable']) {
            try {
                $jCache->store((string) json_encode($status), $key);
            } catch (\Throwable $e) {
                // a cache that can't be written costs a read on the next page, nothing more
            }
        }

        return $cache[$key] = $status;
    }

    /**
     * The app's status: whether it takes payments now (GET /v2/apps/{appId} with the shop's key, its isActive), and whether
     * a gateway is set up in it. The shop's currency known, that is a gateway that takes it, as the checkout asks (the
     * merchant API's list, with the app's key), and the card names the currency where none does; else a checkout method in
     * the console's anonymous list of the app's. (v2's own isSetupCompleted is the console's onboarding, a first payment
     * taken too: not what this card asks.) A list that is no list of gateways is "could not be read", never "none". Short
     * waits, as the settings page waits for them.
     *
     * @return array{isSetupCompleted: bool, isActive: bool, unreachable: bool, currency?: string}
     */
    private function doFetchAppStatus(string $appId, string $token, string $currency = ''): array
    {
        $unreachable = ['isSetupCompleted' => false, 'isActive' => true, 'unreachable' => true];
        $appUrl      = rtrim(Paymenthood::PAYMENT_API_URL, '/') . '/v2/apps/' . rawurlencode($appId);
        $methodsUrl  = rtrim(Paymenthood::PAYMENT_APP_API_URL, '/') . '/api/apps/' . rawurlencode($appId) . '/payment-profiles/payment-checkout-methods';

        try {
            [$code, $app] = ApiClient::send('GET', $appUrl, $token, null, 3);
        } catch (\RuntimeException $e) {
            $this->log('SetupbuttonField: app API unreachable — ' . ApiClient::redact($e->getMessage(), [$token]), Log::WARNING);
            return $unreachable;
        }

        $isInactive = ApiClient::isAppInactive($code, $app) || ($code === 200 && is_array($app) && ($app['isActive'] ?? null) === false);

        // An inactive app takes no payment, whatever its gateways: its card says so, and they are not asked (the merchant
        // API refuses an inactive app).
        if ($isInactive) {
            $this->log(sprintf('doFetchAppStatus: appId=%s isActive=false', $appId));

            return ['isSetupCompleted' => false, 'isActive' => false, 'unreachable' => false];
        }

        // An app whose status could not be read is never shown as active: the card says it could not be read.
        if ($code !== 200 || !is_array($app) || ($app['isActive'] ?? null) !== true) {
            $this->log('SetupbuttonField: app status not read. appId=' . $appId . ' ' . ApiClient::describe($code, $app, [$token]), Log::WARNING);

            return $unreachable;
        }

        if ($currency !== '') {
            try {
                [$listCode, $list] = ApiClient::send('GET', $appUrl . '/payment-profiles?currency=' . rawurlencode($currency), $token, null, 3);
            } catch (\RuntimeException $e) {
                $this->log('SetupbuttonField: the app\'s gateways unreachable — ' . ApiClient::redact($e->getMessage(), [$token]), Log::WARNING);
                return $unreachable;
            }

            // a gateway that does not read as one makes the list unreadable, never shorter
            $gateways = $listCode === 200 && self::isList($list)
                ? array_filter($list, static fn ($gateway): bool => is_array($gateway) && is_string($gateway['providerType'] ?? null)
                    && trim($gateway['providerType']) !== '')
                : null;

            if ($gateways === null || count($gateways) !== count($list)) {
                $this->log('SetupbuttonField: the app\'s gateways not read. appId=' . $appId . ' ' . ApiClient::describe($listCode, $list, [$token]), Log::WARNING);
                return $unreachable;
            }

            $this->log(sprintf('doFetchAppStatus: appId=%s currency=%s gateways=%d', $appId, $currency, count($gateways)));

            return ['isSetupCompleted' => $gateways !== [], 'isActive' => true, 'unreachable' => false, 'currency' => $currency];
        }

        try {
            [$methodsCode, $methods] = ApiClient::send('GET', $methodsUrl, '', null, 3);
        } catch (\RuntimeException $e) {
            $this->log('SetupbuttonField: the app\'s checkout methods unreachable — ' . ApiClient::redact($e->getMessage(), [$token]), Log::WARNING);
            return $unreachable;
        }

        // a checkout method that does not read as one makes the list unreadable, never a gateway
        $isMethod = static fn ($method): bool => is_array($method) && is_string($method['checkoutMethod'] ?? null)
            && trim($method['checkoutMethod']) !== '';

        if ($methodsCode !== 200 || !self::isList($methods) || count(array_filter($methods, $isMethod)) !== count($methods)) {
            $this->log('SetupbuttonField: the app\'s checkout methods not read. appId=' . $appId . ' ' . ApiClient::describe($methodsCode, $methods, []), Log::WARNING);
            return $unreachable;
        }

        $this->log(sprintf('doFetchAppStatus: appId=%s hasGateway=%s', $appId, $methods !== [] ? 'true' : 'false'));

        return ['isSetupCompleted' => $methods !== [], 'isActive' => true, 'unreachable' => false];
    }

    /** Whether a decoded answer is a JSON list (array_is_list, which PHP 8.0 lacks). */
    private static function isList($value): bool
    {
        return is_array($value) && ($value === [] || array_keys($value) === range(0, count($value) - 1));
    }

    private function loadAssets(): void
    {
        static $loaded = false;

        if ($loaded) {
            return;
        }

        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->registerAndUseStyle('plg.pcp.paymenthood.setupbutton', AssetVersion::url(self::STYLESHEET_PATH));
        $wa->registerAndUseStyle('plg.pcp.paymenthood.providers', AssetVersion::url(self::PROVIDERS_STYLESHEET_PATH));
        $wa->registerAndUseScript('plg.pcp.paymenthood.js', AssetVersion::url(self::SCRIPT_PATH));
        AdminTheme::register();
        $loaded = true;
    }

    private function renderLayout(array $displayData): string
    {
        $layout = new FileLayout('field.setupbutton', $this->getPluginRootPath() . '/layouts');

        return $layout->render($displayData);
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
}