<?php
/**
 * Custom form field � renders the Paymenthood setup card in the plugin's
 * admin settings panel, and handles the OAuth callback directly.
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
use function array_key_exists;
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

        $input       = $app->getInput();
        $extensionId = $input->getInt('extension_id', 0);

        // Handle activation callback
        $licenseId         = $input->getString('licenseId', '');
        $authorizationCode = $input->get('authorizationCode', '', 'RAW');
        $activationError   = '';

        if ($licenseId !== '' && $authorizationCode !== '' && $extensionId > 0) {
            if (!$this->isAlreadyActivated($extensionId, $licenseId)) {
                [$isError, $message] = $this->processActivation($extensionId, $licenseId, $authorizationCode);
                if ($isError) {
                    $activationError = $message;
                }
            } else {
                $this->log('processActivation skipped — licenseId=' . $licenseId . ' already activated for extensionId=' . $extensionId);
            }
        }

        // Load current saved params (re-read after possible activation save)
        $db    = Factory::getDbo();
        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('extension_id') . ' = ' . (int) $extensionId);
        $db->setQuery($query);

        $params    = json_decode($db->loadResult() ?? '{}', true) ?: [];
        $params    = $this->sanitizeStoredParams($extensionId, $params);

        $sandboxAppId = (string) ($params['sandbox_app_id'] ?? '');
        $sandboxToken = (string) ($params['sandbox_token'] ?? '');
        $liveAppId    = (string) ($params['live_app_id'] ?? '');
        $liveToken    = (string) ($params['live_token'] ?? '');

        $sandboxConnected = $sandboxAppId !== '' && $sandboxToken !== '';
        $liveConnected    = $liveAppId !== '' && $liveToken !== '';
        $isConnected      = $sandboxConnected || $liveConnected;

        $sandboxSetupCompleted = $sandboxConnected ? $this->isAppSetupCompleted($sandboxAppId, $sandboxToken) : false;
        $liveSetupCompleted    = $liveConnected ? $this->isAppSetupCompleted($liveAppId, $liveToken) : false;

        $returnUrl = Uri::base()
            . 'index.php?option=com_plugins&view=plugin&layout=edit&extension_id=' . $extensionId;

        $setupUrl = Paymenthood::PANEL_URL
            . '/auth/signin?returnUrl=' . urlencode($returnUrl)
            . '&grantAuthorization=true';

        $baseUrl   = Uri::root() . 'plugins/pcp/paymenthood/images/logos/';
        $logoLight = $baseUrl . 'paymenthood-logo-light.png';
        $logoDark  = $baseUrl . 'paymenthood-logo-dark.png';

        $this->loadAssets();

        return $this->renderLayout(
            [
                'activationError' => $activationError,
                'isConnected'     => $isConnected,
                'setupUrl'        => $setupUrl,
                'logoLight'       => $logoLight,
                'logoDark'        => $logoDark,
                'apps'            => [
                    [
                        'mode'             => 'sandbox',
                        'isConnected'      => $sandboxConnected,
                        'isSetupCompleted' => $sandboxSetupCompleted,
                        'url'              => $sandboxAppId !== '' ? rtrim(Paymenthood::PANEL_URL, '/') . '/' . urlencode($sandboxAppId) . ($sandboxSetupCompleted ? '/gateways' : '') : '',
                    ],
                    [
                        'mode'             => 'live',
                        'isConnected'      => $liveConnected,
                        'isSetupCompleted' => $liveSetupCompleted,
                        'url'              => $liveAppId !== '' ? rtrim(Paymenthood::PANEL_URL, '/') . '/' . urlencode($liveAppId) . ($liveSetupCompleted ? '/gateways' : '') : '',
                    ],
                ],
                'text'            => [
                    'connect'       => Text::_('PLG_PCP_PAYMENTHOOD_CONNECT'),
                    'manage'        => Text::_('PLG_PCP_PAYMENTHOOD_GATEWAYS_MANAGE'),
                    'setup'         => Text::_('PLG_PCP_PAYMENTHOOD_GATEWAYS_SETUP'),
                    'connected'     => Text::_('PLG_PCP_PAYMENTHOOD_STATUS_CONNECTED'),
                    'notConnected'  => Text::_('PLG_PCP_PAYMENTHOOD_GATEWAYS_NOT_CONNECTED'),
                    'setupRequired' => Text::_('PLG_PCP_PAYMENTHOOD_SETUP_REQUIRED_TITLE'),
                    'sandbox'       => Text::_('PLG_PCP_PAYMENTHOOD_MODE_SANDBOX'),
                    'live'          => Text::_('PLG_PCP_PAYMENTHOOD_MODE_LIVE'),
                ],
            ]
        );
    }

    private function isAppSetupCompleted(string $appId, string $token): bool
    {
        $apiUrl = rtrim(Paymenthood::PAYMENT_APP_API_URL, '/') . '/api/apps/' . urlencode($appId);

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
            $this->log('SetupbuttonField: app API unreachable - appId=' . $appId . ' - ' . $e->getMessage(), Log::WARNING);
            return false;
        }

        if ($response->code !== 200) {
            return false;
        }

        $data = json_decode((string) $response->body, true);

        return is_array($data) && !empty($data['isConnectFirstGateway']);
    }

    private function loadAssets(): void
    {
        static $loaded = false;

        if ($loaded) {
            return;
        }

        $document = Factory::getApplication()->getDocument();
        $document->addStyleSheet(Uri::root() . self::STYLESHEET_PATH);
        $document->addScript(Uri::root() . self::SCRIPT_PATH);
        $loaded = true;
    }

    private function renderLayout(array $displayData): string
    {
        $layout = new FileLayout('field.setupbutton', $this->getPluginRootPath() . '/layouts');

        return $layout->render($displayData);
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

    /**
     * Returns true if this licenseId already has app credentials saved in the
     * database, meaning the OAuth activation API does not need to be called again.
     */
    private function isAlreadyActivated(int $extensionId, string $licenseId): bool
    {
        $db    = Factory::getDbo();
        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('extension_id') . ' = ' . (int) $extensionId);
        $db->setQuery($query);

        $stored = json_decode($db->loadResult() ?? '{}', true);

        if (!is_array($stored)) {
            return false;
        }

        if ((string) ($stored['license_id'] ?? '') !== $licenseId) {
            return false;
        }

        return !empty($stored['sandbox_app_id']) || !empty($stored['live_app_id']);
    }

    /**
     * Call GET /api/licenses/{licenseId}, parse the response, and persist
     * credentials to #__extensions params.
     *
     * @return array{0: bool, 1: string}  [isError, message]
     */
    private function processActivation(int $extensionId, string $licenseId, string $authorizationCode): array
    {
        $apiUrl = rtrim(Paymenthood::PAYMENT_APP_API_URL, '/')
                . '/api/licenses/' . urlencode($licenseId);

        $tokenPreview = strlen($authorizationCode) > 20
            ? substr($authorizationCode, 0, 10) . '...' . substr($authorizationCode, -10)
            : $authorizationCode;
        $this->log('processActivation called. extensionId=' . $extensionId
            . ' licenseId=' . $licenseId
            . ' authorizationCode=' . (empty($authorizationCode)
                ? '(empty)'
                : '(length=' . strlen($authorizationCode) . ' token=' . $tokenPreview . ')'));
        $this->log('Calling API: ' . $apiUrl);

        try {
            $http     = HttpFactory::getHttp();
            $response = $http->get(
                $apiUrl,
                [
                    'Accept'        => 'text/plain',
                    'Authorization' => 'Bearer ' . $authorizationCode,
                ],
                30
            );
        } catch (\RuntimeException $e) {
            $this->log('API unreachable: ' . $e->getMessage(), Log::ERROR);
            return [true, 'Paymenthood API unreachable: ' . $e->getMessage()];
        }

        $this->log('API response HTTP ' . $response->code . ': ' . substr((string) $response->body, 0, 500));

        if ($response->code !== 200) {
            $this->log('API call failed. HTTP=' . $response->code, Log::ERROR);
            return [true, 'Paymenthood API returned HTTP ' . $response->code . ': ' . $response->body];
        }

        $licenses = json_decode((string) $response->body, true);

        if (!is_array($licenses) || empty($licenses)) {
            $this->log('API returned unexpected response: ' . substr((string) $response->body, 0, 200), Log::ERROR);
            return [true, 'Paymenthood API returned unexpected response: ' . $response->body];
        }

        $this->log('API returned ' . count($licenses) . ' license(s).');

        $sandboxAppId      = '';
        $sandboxToken      = '';
        $liveAppId         = '';
        $liveToken         = '';
        $selectedIsSandbox = null;

        foreach ($licenses as $license) {
            if (!is_array($license)) {
                continue;
            }

            $currentLicenseId = (string) ($license['licenseId'] ?? $license['id'] ?? '');

            if ($currentLicenseId !== '' && $currentLicenseId === $licenseId) {
                $selectedIsSandbox = !empty($license['isSandbox']);
            }

            if (!empty($license['isSandbox'])) {
                $sandboxAppId = (string) ($license['appId']             ?? '');
                $sandboxToken = (string) ($license['authorizationCode'] ?? '');
            } else {
                $liveAppId = (string) ($license['appId']             ?? '');
                $liveToken = (string) ($license['authorizationCode'] ?? '');
            }
        }

        $db    = Factory::getDbo();
        $query = $db->getQuery(true)
            ->select([$db->quoteName('extension_id'), $db->quoteName('params')])
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('extension_id') . ' = ' . $extensionId);
        $db->setQuery($query);
        $row = $db->loadObject();

        if (!$row) {
            $this->log('Could not find plugin record. extension_id=' . $extensionId, Log::ERROR);
            return [true, 'Could not find plugin record in database (extension_id=' . $extensionId . ').'];
        }

        $params                   = $this->sanitizeStoredParams($extensionId, json_decode($row->params ?? '{}', true) ?: []);
        $params['license_id']     = $licenseId;
        $params['sandbox_app_id'] = $sandboxAppId;
        $params['sandbox_token']  = $sandboxToken;
        $params['live_app_id']    = $liveAppId;
        $params['live_token']     = $liveToken;

        if ($selectedIsSandbox === null) {
            if ($sandboxAppId !== '' && $liveAppId === '') {
                $selectedIsSandbox = true;
            } elseif ($liveAppId !== '' && $sandboxAppId === '') {
                $selectedIsSandbox = false;
            } else {
                $selectedIsSandbox = (int) ($params['sandbox'] ?? 1) === 1;
            }
        }

        $params['sandbox'] = $selectedIsSandbox ? '1' : '0';

        $db->setQuery(
            $db->getQuery(true)
               ->update($db->quoteName('#__extensions'))
               ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($params)))
               ->where($db->quoteName('extension_id') . ' = ' . $extensionId)
        );
        $db->execute();

        $this->log('Credentials saved. licenseId=' . $licenseId
            . ' selectedMode=' . ($selectedIsSandbox ? 'sandbox' : 'live')
            . ' Live appId=' . ($liveAppId ?: '(none)')
            . ' Sandbox appId=' . ($sandboxAppId ?: '(none)'));

        return [false, ''];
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