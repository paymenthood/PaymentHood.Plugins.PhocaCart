<?php
/**
 * Paymenthood Payment Plugin for Phoca Cart
 *
 * Joomla 4 / 5 — namespace: Joomla\Plugin\PhocacartPayment\Paymenthood
 *
 * Plugin group : pcp  (Phoca Cart Payment)
 *
 * PCP events handled
 * ------------------
 * onPCPbeforeSaveOrder          – called just before the order is saved
 * onPCPbeforeSetPaymentForm     – renders the "pay now" button on checkout confirm page
 * onPCPbeforeProceedToPayment   – redirects the buyer to the payment gateway
 * onPCPbeforeCheckPayment       – processes the return URL from the gateway
 * onPCPonPaymentWebhook         – handles server-to-server webhook / IPN
 * onPCPafterCancelPayment       – buyer clicked "cancel" on the gateway
 * onPCPonDisplayPaymentPos      – POS (point-of-sale) display helper
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Log\Log;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;

use function array_diff_key;
use function array_values;
use function file_get_contents;
use function file_put_contents;
use function hash_equals;
use function hash_hmac;
use function http_response_code;
use function implode;
use function is_array;
use function is_file;
use function json_decode;
use function json_encode;
use function ksort;
use function number_format;
use function round;
use function rtrim;
use function strlen;
use function strtolower;
use function strtoupper;
use function substr;
use function urlencode;

class Paymenthood extends CMSPlugin implements SubscriberInterface
{
    // Paymenthood service URLs (single source of truth — also used by field classes)
    public const PANEL_URL           = 'https://black-cliff-07cabf01e.7.azurestaticapps.net';
    public const PAYMENT_APP_API_URL = 'https://payment-app-service-stage-eje7arhbe0crhpcu.westeurope-01.azurewebsites.net';
    public const PAYMENT_API_URL     = 'https://payment-service-stage-baauhwa0ghbjdzc7.westeurope-01.azurewebsites.net';

    protected string $paymenthood_panel_url           = self::PANEL_URL;
    protected string $paymenthood_payment_app_api_url = self::PAYMENT_APP_API_URL;
    protected string $paymenthood_payment_api_url     = self::PAYMENT_API_URL;

    // -----------------------------------------------------------------------
    // SubscriberInterface — map Joomla events to methods
    // -----------------------------------------------------------------------

    public static function getSubscribedEvents(): array
    {
        return [
            'onPCPbeforeSaveOrder'         => 'onPCPbeforeSaveOrder',
            'onPCPbeforeSetPaymentForm'    => 'onPCPbeforeSetPaymentForm',
            'onPCPbeforeProceedToPayment'  => 'onPCPbeforeProceedToPayment',
            'onPCPbeforeCheckPayment'      => 'onPCPbeforeCheckPayment',
            'onPCPonPaymentWebhook'        => 'onPCPonPaymentWebhook',
            'onPCPafterCancelPayment'      => 'onPCPafterCancelPayment',
            'onPCPonDisplayPaymentPos'     => 'onPCPonDisplayPaymentPos',
        ];
    }

    // -----------------------------------------------------------------------
    // Internal helpers
    // -----------------------------------------------------------------------

    /** Return the active gateway URL. */
    private function getGatewayUrl(): string
    {
        return rtrim($this->paymenthood_payment_api_url, '/');
    }

    /** Return the active app_id and token based on sandbox/live mode. */
    private function getActiveCredentials(): array
    {
        $isSandbox = (int) $this->params->get('sandbox', 1) === 1;

        return [
            'app_id' => (string) $this->params->get($isSandbox ? 'sandbox_app_id' : 'live_app_id', ''),
            'token'  => (string) $this->params->get($isSandbox ? 'sandbox_token'  : 'live_token',  ''),
        ];
    }

    /** True when the required credentials for the current mode are missing. */
    private function needsSetup(): bool
    {
        $creds = $this->getActiveCredentials();

        return $creds['app_id'] === '' || $creds['token'] === '';
    }

    /** Build HMAC-SHA256 signature for a payload array (sorted by key). */
    private function buildSignature(array $data, string $secretKey): string
    {
        ksort($data);
        $plain = implode('|', array_values($data));

        return hash_hmac('sha256', $plain, $secretKey);
    }

    /** Verify the signature received from the gateway. */
    private function verifySignature(array $data, string $receivedSig, string $secretKey): bool
    {
        $expected = $this->buildSignature($data, $secretKey);

        return hash_equals($expected, $receivedSig);
    }

    /** Return the plugin name identifier. */
    private function getPluginName(): string
    {
        return 'paymenthood';
    }

    /**
     * Output a self-redirecting HTML page and exit.
     * Used instead of $app->redirect() inside com_ajax (format=raw) callbacks
     * where response headers may already be managed by Joomla's output buffer.
     */
    private function jsRedirect(string $url, string $message = '', string $type = 'message'): never
    {
        $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $jsUrl   = json_encode($url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $msgHtml = '';
        if ($message !== '') {
            $colour  = $type === 'error' ? '#f8d7da' : '#d1e7dd';
            $msgHtml = '<p style="font-family:sans-serif;padding:8px 12px;background:' . $colour . ';border-radius:4px">'
                     . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
        }

        echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
           . '<meta http-equiv="refresh" content="0;url=' . $safeUrl . '">'
           . '</head><body>' . $msgHtml
           . '<script>window.location.replace(' . $jsUrl . ');</script>'
           . '</body></html>';

        exit;
    }

    /** Write a log entry (stored in Joomla logs folder). */
    private function log(string $message, string $priority = Log::INFO): void
    {
        static $loggerRegistered = false;

        if (!$loggerRegistered) {
            Log::addLogger(
                ['text_file' => 'plg_pcp_paymenthood.php'],
                Log::ALL,
                ['plg_pcp_paymenthood']
            );
            $loggerRegistered = true;
        }

        Log::add($message, $priority, 'plg_pcp_paymenthood');
    }

    // -----------------------------------------------------------------------
    // onPCPbeforeSaveOrder
    // -----------------------------------------------------------------------

    /**
     * Called before the order is persisted.
     * Use this to validate / mutate order data specific to this gateway.
     */
    public function onPCPbeforeSaveOrder(Event $event): void
    {
        [$pluginName, $order] = array_values($event->getArguments());

        if ($pluginName !== $this->getPluginName()) {
            return;
        }

        // Nothing to mutate for Paymenthood at this stage.
        // The order will be saved with the pending status set in the manifest params.
    }

    // -----------------------------------------------------------------------
    // onPCPbeforeSetPaymentForm
    // -----------------------------------------------------------------------

    /**
     * Renders the payment button on the checkout "confirm" page.
     * Phoca Cart collects the HTML output via ob_get_clean() so we just echo.
     */
    public function onPCPbeforeSetPaymentForm(Event $event): void
    {
        [$pluginName, $order, $params] = array_values($event->getArguments());

        if ($pluginName !== $this->getPluginName()) {
            return;
        }

        echo '<div class="pcp-paymenthood-info">';
        echo '<p><strong>' . Text::_('PLG_PCP_PAYMENTHOOD_REDIRECT_NOTICE') . '</strong></p>';
        echo '</div>';
    }

    // -----------------------------------------------------------------------
    // onPCPbeforeProceedToPayment
    // -----------------------------------------------------------------------

    /**
     * Redirects the buyer to the Paymenthood gateway.
     *
     * This event fires when the buyer clicks "Confirm Order".
     * We must build a signed payload and POST / redirect to the gateway URL.
     */
    public function onPCPbeforeProceedToPayment(Event $event): void
    {
        [$pluginName, $order, $params] = array_values($event->getArguments());

        if ($pluginName !== $this->getPluginName()) {
            return;
        }

        if ($this->needsSetup()) {
            $this->log('Plugin not connected to Paymenthood. Please complete setup in plugin settings.', Log::ERROR);

            return;
        }

        $creds      = $this->getActiveCredentials();
        $merchantId = $creds['app_id'];
        $secretKey  = $creds['token'];

        // ------------------------------------------------------------------
        // Calculate amounts — follow the Phoca Cart payment plugin guide:
        // compare cart brutto with payment brutto to detect rounding gaps.
        // ------------------------------------------------------------------
        $cartBrutto     = 0.0;
        $paymentBrutto  = 0.0;
        $rounding       = PHP_ROUND_HALF_UP;

        // Currency rate for foreign-currency orders
        $r = isset($order['currency_rate']) && (float) $order['currency_rate'] > 0
            ? (float) $order['currency_rate']
            : 1.0;

        // Sum product prices
        if (!empty($order['products'])) {
            foreach ($order['products'] as $product) {
                $paymentBrutto += round((float) $product->netto * $r, 2, $rounding) * (int) $product->quantity;
            }
        }

        // Sum totals (tax, shipping, payment cost, discounts, rounding)
        if (!empty($order['total'])) {
            foreach ($order['total'] as $total) {
                if ($total->amount == 0 && $total->amount_currency == 0) {
                    continue;
                }

                switch ($total->type) {
                    case 'brutto':
                        // Store cart total for comparison
                        $cartBrutto = $total->amount_currency != 0
                            ? round((float) $total->amount_currency, 2, $rounding)
                            : round((float) $total->amount * $r, 2, $rounding);
                        break;

                    default:
                        // All other types (tax, shipping, discounts, etc.) adjust payment total
                        $paymentBrutto += $total->amount_currency != 0
                            ? round((float) $total->amount_currency, 2, $rounding)
                            : round((float) $total->amount * $r, 2, $rounding);
                        break;
                }
            }
        }

        // Reconcile any rounding gap between cart and gateway calculation
        $finalAmount = $cartBrutto > 0 ? $cartBrutto : round($paymentBrutto, 2, $rounding);

        // ------------------------------------------------------------------
        // Build return / cancel / webhook URLs
        // ------------------------------------------------------------------
        $baseUrl     = Uri::base();
        $returnUrl   = $baseUrl . 'index.php?option=com_phocacart&view=response&task=response.paymentreturn&pid=' . $this->getPluginName();
        $cancelUrl   = $baseUrl . 'index.php?option=com_phocacart&view=response&task=response.paymentcancel&pid=' . $this->getPluginName();
        $webhookUrl  = $baseUrl . 'index.php?option=com_phocacart&view=response&task=response.paymentwebhook&pid=' . $this->getPluginName();

        // ------------------------------------------------------------------
        // Payload sent to Paymenthood
        // ------------------------------------------------------------------
        $orderId     = (int) ($order['id'] ?? 0);
        $currency    = strtoupper((string) ($order['currency_code'] ?? 'USD'));

        $payload = [
            'merchant_id'  => $merchantId,
            'order_id'     => (string) $orderId,
            'amount'       => number_format($finalAmount, 2, '.', ''),
            'currency'     => $currency,
            'return_url'   => $returnUrl,
            'cancel_url'   => $cancelUrl,
            'webhook_url'  => $webhookUrl,
            'description'  => 'Order #' . $orderId,
        ];

        $payload['signature'] = $this->buildSignature(
            array_diff_key($payload, ['signature' => '']),
            $secretKey
        );

        $this->log('Redirecting order #' . $orderId . ' amount=' . $finalAmount . ' ' . $currency);

        // ------------------------------------------------------------------
        // Redirect via auto-submit HTML form (supports POST gateways)
        // ------------------------------------------------------------------
        $gatewayUrl = $this->getGatewayUrl();

        $html  = '<!DOCTYPE html><html><head><title>Redirecting…</title></head><body>';
        $html .= '<form id="phPaymenthoodForm" action="' . htmlspecialchars($gatewayUrl, ENT_QUOTES, 'UTF-8') . '" method="POST">';

        foreach ($payload as $key => $value) {
            $html .= '<input type="hidden" name="' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . '"'
                   . ' value="' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '">';
        }

        $html .= '</form>';
        $html .= '<script>document.getElementById("phPaymenthoodForm").submit();</script>';
        $html .= '</body></html>';

        $app = Factory::getApplication();
        $app->getDocument()->setBuffer($html, 'component');
        echo $html;
        $app->close();
    }

    // -----------------------------------------------------------------------
    // onPCPbeforeCheckPayment  (return URL callback)
    // -----------------------------------------------------------------------

    /**
     * Processes the buyer's return after completing (or failing) payment.
     * Phoca Cart calls this when the return URL is hit.
     */
    public function onPCPbeforeCheckPayment(Event $event): void
    {
        [$pluginName, $order, $params] = array_values($event->getArguments());

        if ($pluginName !== $this->getPluginName()) {
            return;
        }

        $app       = Factory::getApplication();
        $input     = $app->getInput();
        $creds     = $this->getActiveCredentials();
        $secretKey = $creds['token'];

        $status    = $input->getString('status', '');
        $orderId   = $input->getInt('order_id', 0);
        $received  = $input->getString('signature', '');

        // Verify signature
        $dataToVerify = [
            'order_id' => (string) $orderId,
            'status'   => $status,
        ];

        if (!$this->verifySignature($dataToVerify, $received, $secretKey)) {
            $this->log('Invalid signature on return for order #' . $orderId, Log::WARNING);

            return;
        }

        $newStatus = match (strtolower($status)) {
            'completed', 'success', 'paid' => (int) $this->params->get('order_status_success', 2),
            'pending'                       => (int) $this->params->get('order_status_pending', 1),
            default                         => (int) $this->params->get('order_status_failed', 3),
        };

        $this->log('Return callback order #' . $orderId . ' gateway_status=' . $status . ' new_order_status=' . $newStatus);

        // Tell Phoca Cart the new order status via event result
        $event->setArgument('result', ['status' => $newStatus, 'order_id' => $orderId]);
    }

    // -----------------------------------------------------------------------
    // onPCPonPaymentWebhook  (server-to-server IPN)
    // -----------------------------------------------------------------------

    /**
     * Handles the server-to-server webhook notification from Paymenthood.
     * This fires independently of the buyer's browser session.
     */
    public function onPCPonPaymentWebhook(Event $event): void
    {
        [$pluginName] = array_values($event->getArguments());

        if ($pluginName !== $this->getPluginName()) {
            return;
        }

        $creds     = $this->getActiveCredentials();
        $secretKey = $creds['token'];

        // Read raw POST body (Paymenthood sends JSON)
        $rawBody = file_get_contents('php://input');

        if ($rawBody === false || $rawBody === '') {
            http_response_code(400);
            $this->log('Empty webhook body.', Log::WARNING);

            return;
        }

        $data = json_decode($rawBody, true);

        if (!is_array($data)) {
            http_response_code(400);
            $this->log('Webhook body is not valid JSON.', Log::WARNING);

            return;
        }

        $receivedSig = $data['signature'] ?? '';
        $orderId     = (int) ($data['order_id'] ?? 0);
        $status      = (string) ($data['status'] ?? '');

        // Verify webhook signature
        $dataToVerify = [
            'order_id' => (string) $orderId,
            'status'   => $status,
        ];

        if (!$this->verifySignature($dataToVerify, $receivedSig, $secretKey)) {
            http_response_code(401);
            $this->log('Invalid webhook signature for order #' . $orderId, Log::WARNING);

            return;
        }

        $newStatus = match (strtolower($status)) {
            'completed', 'success', 'paid' => (int) $this->params->get('order_status_success', 2),
            'pending'                       => (int) $this->params->get('order_status_pending', 1),
            default                         => (int) $this->params->get('order_status_failed', 3),
        };

        $this->log('Webhook received for order #' . $orderId . ' gateway_status=' . $status . ' new_order_status=' . $newStatus);

        $event->setArgument('result', ['status' => $newStatus, 'order_id' => $orderId]);

        http_response_code(200);
        echo json_encode(['received' => true]);
    }

    // -----------------------------------------------------------------------
    // onPCPafterCancelPayment
    // -----------------------------------------------------------------------

    /**
     * Called when the buyer cancels payment at the gateway and returns via cancel_url.
     */
    public function onPCPafterCancelPayment(Event $event): void
    {
        [$pluginName, $order, $params] = array_values($event->getArguments());

        if ($pluginName !== $this->getPluginName()) {
            return;
        }

        $orderId   = (int) ($order['id'] ?? 0);
        $newStatus = (int) $this->params->get('order_status_cancelled', 4);

        $this->log('Payment cancelled by buyer for order #' . $orderId);

        $event->setArgument('result', ['status' => $newStatus, 'order_id' => $orderId]);
    }

    // -----------------------------------------------------------------------
    // onPCPonDisplayPaymentPos
    // -----------------------------------------------------------------------

    /**
     * Renders POS (Point-of-Sale) payment UI when used from the back-end POS view.
     */
    public function onPCPonDisplayPaymentPos(Event $event): void
    {
        [$pluginName, $order, $params] = array_values($event->getArguments());

        if ($pluginName !== $this->getPluginName()) {
            return;
        }

        echo '<p class="alert alert-info">'
           . Text::_('PLG_PCP_PAYMENTHOOD_POS_NOTICE')
           . '</p>';
    }

    // -----------------------------------------------------------------------
    // onAjaxPaymenthood  (com_ajax OAuth callback)
    // -----------------------------------------------------------------------

    /**
     * Called by Joomla's com_ajax when Paymenthood redirects the admin back
     * after the merchant has authorised the integration.
     *
     * URL: administrator/index.php?option=com_ajax&plugin=paymenthood&group=pcp&format=raw&{csrf}=1
     *      &licenseId={uuid}&authorizationCode={jwt}
     *
     * licenseId        — UUID used as the path param in /api/licenses/{licenseId}
     * authorizationCode — short-lived JWT used as the Bearer token
     */
    public function onAjaxPaymenthood(Event $event): void
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        $this->log('Activation callback received. URI: ' . Uri::getInstance()->toString(), Log::INFO);

        // CSRF check
        if (!Session::checkToken('get')) {
            $this->log('Activation: CSRF token mismatch — possible replay or session expired.', Log::WARNING);
            $this->jsRedirect(
                Uri::base() . 'index.php?option=com_plugins&view=plugins&filter[folder]=pcp',
                Text::_('PLG_PCP_PAYMENTHOOD_ACTIVATION_CSRF_ERROR'),
                'error'
            );
        }

        $licenseId         = $input->getString('licenseId', '');
        $authorizationCode = $input->getString('authorizationCode', '');

        $this->log('Activation params — licenseId=' . $licenseId . ' authorizationCode=' . (empty($authorizationCode) ? '(empty)' : '(present, length=' . strlen($authorizationCode) . ')'), Log::INFO);

        if ($licenseId === '') {
            $this->log('Activation: missing licenseId in callback URL.', Log::ERROR);
            $this->jsRedirect(
                Uri::base() . 'index.php?option=com_plugins&view=plugins&filter[folder]=pcp',
                Text::_('PLG_PCP_PAYMENTHOOD_ACTIVATION_MISSING_CODE'),
                'error'
            );
        }

        if ($authorizationCode === '') {
            $this->log('Activation: missing authorizationCode in callback URL.', Log::ERROR);
            $this->jsRedirect(
                Uri::base() . 'index.php?option=com_plugins&view=plugins&filter[folder]=pcp',
                Text::_('PLG_PCP_PAYMENTHOOD_ACTIVATION_MISSING_CODE'),
                'error'
            );
        }

        $this->handleActivationReturn($licenseId, $authorizationCode);
    }

    /**
     * Calls GET /api/licenses/{licenseId} (Bearer: authorizationCode),
     * parses sandbox / live licence objects, saves the four credentials.
     */
    private function handleActivationReturn(string $licenseId, string $authorizationCode): void
    {
        $app    = Factory::getApplication();
        $apiUrl = rtrim($this->paymenthood_payment_app_api_url, '/')
                . '/api/licenses/' . urlencode($licenseId);

        $this->log('Activation: calling API — ' . $apiUrl, Log::INFO);

        try {
            $http     = HttpFactory::getHttp();
            $response = $http->get(
                $apiUrl,
                [
                    'Accept'        => 'application/json',
                    'Authorization' => 'Bearer ' . $authorizationCode,
                ],
                30
            );
            $httpCode = $response->code;
            $body     = (string) $response->body;
        } catch (\RuntimeException $e) {
            $this->log('Activation: HTTP request failed — ' . $e->getMessage(), Log::ERROR);
            $this->jsRedirect(
                Uri::base() . 'index.php?option=com_plugins&view=plugins&filter[folder]=pcp',
                Text::_('PLG_PCP_PAYMENTHOOD_ACTIVATION_API_ERROR'),
                'error'
            );
        }

        $this->log('Activation: API response — HTTP ' . $httpCode, Log::INFO);
        $this->log('Activation: API body — ' . substr($body, 0, 500), Log::INFO);

        if ($httpCode !== 200) {
            $this->log('Activation: API call failed. HTTP=' . $httpCode, Log::ERROR);
            $this->jsRedirect(
                Uri::base() . 'index.php?option=com_plugins&view=plugins&filter[folder]=pcp',
                Text::_('PLG_PCP_PAYMENTHOOD_ACTIVATION_API_ERROR'),
                'error'
            );
        }

        $licenses = json_decode($body, true);

        if (!is_array($licenses)) {
            $this->log('Activation: API returned invalid JSON — ' . substr((string) $response, 0, 200), Log::ERROR);
            $this->jsRedirect(
                Uri::base() . 'index.php?option=com_plugins&view=plugins&filter[folder]=pcp',
                Text::_('PLG_PCP_PAYMENTHOOD_ACTIVATION_INVALID_RESPONSE'),
                'error'
            );
        }

        $this->log('Activation: received ' . count($licenses) . ' license(s) from API.', Log::INFO);

        $sandboxAppId = '';
        $sandboxToken = '';
        $liveAppId    = '';
        $liveToken    = '';

        foreach ($licenses as $license) {
            if (!is_array($license)) {
                continue;
            }

            $isSandboxEntry = !empty($license['isSandbox']);
            $entryAppId     = (string) ($license['appId']             ?? '');
            $entryToken     = (string) ($license['authorizationCode'] ?? '');

            $this->log(
                'Activation: license — isSandbox=' . ($isSandboxEntry ? 'true' : 'false')
                . ' appId=' . $entryAppId
                . ' token=' . ($entryToken ? '(present)' : '(empty)'),
                Log::INFO
            );

            if ($isSandboxEntry) {
                $sandboxAppId = $entryAppId;
                $sandboxToken = $entryToken;
            } else {
                $liveAppId = $entryAppId;
                $liveToken = $entryToken;
            }
        }

        // Persist the four credentials in #__extensions params
        $db    = Factory::getDbo();
        $query = $db->getQuery(true)
            ->select([$db->quoteName('extension_id'), $db->quoteName('params')])
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('paymenthood'))
            ->where($db->quoteName('type')    . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder')  . ' = ' . $db->quote('pcp'));
        $db->setQuery($query);
        $row = $db->loadObject();

        if (!$row) {
            $this->log('Activation: plugin row not found in #__extensions. Is the plugin installed?', Log::ERROR);
            $this->jsRedirect(
                Uri::base() . 'index.php?option=com_plugins&view=plugins&filter[folder]=pcp',
                Text::_('PLG_PCP_PAYMENTHOOD_ACTIVATION_SAVE_ERROR'),
                'error'
            );
        }

        $params                  = json_decode($row->params ?? '{}', true) ?: [];
        $params['sandbox_app_id'] = $sandboxAppId;
        $params['sandbox_token']  = $sandboxToken;
        $params['live_app_id']    = $liveAppId;
        $params['live_token']     = $liveToken;

        $updateQuery = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($params)))
            ->where($db->quoteName('extension_id') . ' = ' . (int) $row->extension_id);
        $db->setQuery($updateQuery);
        $db->execute();

        $this->log(
            'Activation complete — saved to extension_id=' . (int) $row->extension_id
            . ' liveAppId=' . $liveAppId
            . ' sandboxAppId=' . $sandboxAppId,
            Log::INFO
        );

        $this->jsRedirect(
            Uri::base() . 'index.php?option=com_plugins&task=plugin.edit&extension_id=' . (int) $row->extension_id,
            Text::_('PLG_PCP_PAYMENTHOOD_ACTIVATION_SUCCESS'),
            'message'
        );
    }
}
