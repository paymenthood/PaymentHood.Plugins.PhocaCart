<?php
/**
 * PaymentHood Payment Plugin for Phoca Cart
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
 *
 * com_ajax events handled
 * -----------------------
 * onAjaxPaymenthood             – the checkout's public actions (checkoutmethods, pay)
 * onAjaxPaymenthoodphocacart    – connecting the shop to a PaymentHood project (administrators only)
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\User;
use Joomla\CMS\Log\Log;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;

use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\ApiClient;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\AssetVersion;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\ConnectionStore;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\CurrencyDecimals;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\OrderProof;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\ProviderIconHelper;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\WebhookSignature;

use function array_filter;
use function base64_encode;
use function bin2hex;
use function file_get_contents;
use function hash;
use function hash_equals;
use function http_response_code;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function preg_replace;
use function random_bytes;
use function rawurlencode;
use function round;
use function rtrim;
use function str_starts_with;
use function strcasecmp;
use function strtolower;
use function strtoupper;
use function strtr;
use function substr;
use function time;
use function trim;
use function urlencode;

class Paymenthood extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    // PaymentHood service URLs (single source of truth — also used by field classes)
    public const PANEL_URL           = 'https://console.paymenthood.com';
    public const PAYMENT_APP_API_URL = 'https://console-api.paymenthood.com';
    public const PAYMENT_API_URL     = 'https://merchant-api.paymenthood.com';

    // The administrator address of the connect actions, relative to Uri::base() (also used by the setup field).
    // com_ajax names the event after its `plugin` variable: plugin=paymenthoodphocacart → onAjaxPaymenthoodphocacart.
    public const CONNECT_AJAX_URL = 'index.php?option=com_ajax&group=pcp&plugin=paymenthoodphocacart&format=raw';

    // A started connect waits in the administrator's session for the return from the console, 15 minutes at most.
    private const PENDING_CONNECT_KEY      = 'plg_pcp_paymenthood_pending_connect';
    private const PENDING_CONNECT_LIFETIME = 900;

    // The address parameter of the order's proof (OrderProof), which every address of a buyer's page carries.
    private const ORDER_PROOF_PARAM = 'ph_proof';

    // The merchant API this version calls: a connect asks the console for the keys of its version 2.
    private const API_VERSION = 2;

    // The wait of a payment's read (seconds in all): an event, a buyer's page or the pay action waits for it.
    private const READ_TIMEOUT = 10;

    // The wait of each call that lets a connection go (a shop's end of events, a key's retirement), seconds in all: a
    // disconnect makes up to four, and the administrator's request must end before a host stops it halfway.
    private const RELEASE_TIMEOUT = 10;

    // The currency the last gateway list was read for and named no gateway of (gatewaysFor): the payment page says so,
    // where no wait mends it, and not "temporarily unavailable". '' where the list was not read, or named one.
    private string $noGatewayCurrency = '';

    // The highest order id a payment's reference names (^[1-9][0-9]{0,8}$): an order of a longer id is not paid here.
    private const MAX_ORDER_ID = 999999999;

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
            'onPCPafterRecievePayment'     => 'onPCPafterRecievePayment',
            'onPCPonDisplayPaymentPos'     => 'onPCPonDisplayPaymentPos',
            'onBeforeRender'               => 'onBeforeRender',
            'onAjaxPaymenthood'            => 'onAjaxPaymenthood',
            'onAjaxPaymenthoodphocacart'   => 'onAjaxPaymenthoodPhocacart',
        ];
    }

    // -----------------------------------------------------------------------
    // Internal helpers
    // -----------------------------------------------------------------------

    /** The merchant API v2's address of the app's $path ('/payments', ...), its parts rawurlencoded by the caller. */
    private function v2Url(string $appId, string $path = ''): string
    {
        return rtrim($this->paymenthood_payment_api_url, '/') . '/v2/apps/' . rawurlencode($appId) . $path;
    }

    /** The console API's address of $path ('/projects/...'). */
    private function consoleApiUrl(string $path): string
    {
        return rtrim($this->paymenthood_payment_app_api_url, '/') . '/api' . $path;
    }

    /**
     * Return the active app_id and token based on sandbox/live mode.
     * The mode is a setting (params); the apps and their keys are the stored connection, which a connection of an earlier
     * version, with its v1 tokens, is not: such a shop has none, and makes no call.
     */
    private function getActiveCredentials(): array
    {
        $isSandbox  = (int) $this->params->get('sandbox', 1) === 1;
        $connection = ConnectionStore::load();

        return [
            'app_id' => (string) ($connection[$isSandbox ? 'sandbox_app_id' : 'live_app_id'] ?? ''),
            'token'  => (string) ($connection[$isSandbox ? 'sandbox_token'  : 'live_token']  ?? ''),
        ];
    }

    /**
     * True when the current mode's app takes no payment from this shop: its credentials are missing, or its shop's events
     * address was not registered at the connect, so no payment of it would ever reach its order (until a reconnect).
     */
    private function needsSetup(): bool
    {
        $creds = $this->getActiveCredentials();
        $mode  = $this->isSandboxMode() ? 'sandbox' : 'live';

        return $creds['app_id'] === '' || $creds['token'] === '' || (ConnectionStore::load()[$mode . '_events_subscribed'] ?? '') !== '1';
    }

    /** Return the plugin name identifier. */
    private function getPluginName(): string
    {
        return 'paymenthood';
    }

    /** Whether the store takes payments in sandbox mode (the Sandbox Mode setting). */
    private function isSandboxMode(): bool
    {
        return (int) $this->params->get('sandbox', 1) === 1;
    }

    /** The mode of the connection's app named $appId: 'live' or 'sandbox', or null where it is neither. */
    private static function appMode(array $connection, string $appId): ?string
    {
        foreach (['live', 'sandbox'] as $mode) {
            if ($appId !== '' && ($connection[$mode . '_app_id'] ?? null) === $appId) {
                return $mode;
            }
        }

        return null;
    }

    /** Whether a value is a payment id of the merchant API v2, in the one form every path takes: 1 to 64 of A-Za-z0-9_-. */
    private static function isPaymentId($value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $value) === 1;
    }

    /**
     * An amount of the order (a float, as Phoca Cart keeps it) as v2 takes it in $currency, rounded once to its decimals
     * (CurrencyDecimals::format(): "1234" of JPY, "12.50" of USD), or null where it is not finite, is not above zero in
     * them (0.4 yen is none), or reaches PHP_INT_MAX in the currency's minor units, past what a float tells exactly: no
     * payment is made or settled for it.
     */
    private static function amountOf(float $amount, string $currency): ?string
    {
        if (!is_finite($amount) || $amount <= 0 || $amount * 10 ** CurrencyDecimals::of($currency) >= (float) PHP_INT_MAX) {
            return null;
        }

        $value = CurrencyDecimals::format($amount, $currency);

        return CurrencyDecimals::compare($value, '0') > 0 ? $value : null;
    }

    /**
     * A Money of v2 ({value, currency}) as [its value in its currency's decimals (CurrencyDecimals::read(): "1234" of JPY,
     * "12.50" of USD), its currency], or null where it is no decimal string of its currency.
     */
    private static function moneyOf($money): ?array
    {
        if (!is_array($money) || !is_string($money['currency'] ?? null) || preg_match('/^[A-Z]{3}$/D', $money['currency']) !== 1) {
            return null;
        }

        $value = CurrencyDecimals::read($money['value'] ?? null, $money['currency']);

        return $value !== null ? [$value, $money['currency']] : null;
    }

    /**
     * The order's total in its own currency, as its payment page shows it and its payment is made for: the cart's gross
     * total, its brutto row, where it has one, even of zero (which is never made up from the other rows); else its products
     * and its other totals. Each is rounded to the currency's decimals, half up, as Phoca Cart shows it (none for JPY).
     */
    private static function orderTotal(object $orderCommon, $products, $totals): float
    {
        $rate = isset($orderCommon->currency_exchange_rate) && (float) $orderCommon->currency_exchange_rate > 0
            ? (float) $orderCommon->currency_exchange_rate
            : 1.0;

        $decimals      = CurrencyDecimals::of(self::orderCurrency($orderCommon));
        $cartBrutto    = null;
        $paymentBrutto = 0.0;

        foreach (is_array($products) ? $products : [] as $product) {
            $paymentBrutto += round((float) ($product->netto ?? 0) * $rate, $decimals, PHP_ROUND_HALF_UP) * (int) ($product->quantity ?? 0);
        }

        foreach (is_array($totals) ? $totals : [] as $total) {
            $amount         = (float) ($total->amount ?? 0);
            $amountCurrency = (float) ($total->amount_currency ?? 0);
            $value          = $amountCurrency != 0
                ? round($amountCurrency, $decimals, PHP_ROUND_HALF_UP)
                : round($amount * $rate, $decimals, PHP_ROUND_HALF_UP);

            if (($total->type ?? null) === 'brutto') {
                $cartBrutto = $value;
            } else {
                $paymentBrutto += $value;
            }
        }

        return $cartBrutto ?? round($paymentBrutto, $decimals, PHP_ROUND_HALF_UP);
    }

    /**
     * The shop's default currency, Phoca Cart's of exchange rate 1, as its ISO 4217 code in capitals; '' where it can't be
     * read. Phoca Cart's classes are loaded as its own extensions load them, where the request has not.
     */
    public static function shopCurrency(): string
    {
        try {
            $bootstrap = defined('JPATH_ADMINISTRATOR') ? JPATH_ADMINISTRATOR . '/components/com_phocacart/libraries/bootstrap.php' : '';
            if (!class_exists('PhocacartCurrency') && $bootstrap !== '' && is_file($bootstrap)) {
                require_once $bootstrap;
            }

            $code = class_exists('PhocacartCurrency') ? \PhocacartCurrency::getDefaultCurrencyCode() : '';
        } catch (\Throwable $e) {
            return '';
        }

        $code = strtoupper(trim((string) $code));

        return preg_match('/^[A-Z]{3}$/D', $code) === 1 ? $code : '';
    }

    /** The order's currency as a payment's is written, its ISO 4217 code in capitals, or '' where the order has none. */
    private static function orderCurrency(object $orderCommon): string
    {
        $code = strtoupper(trim((string) ($orderCommon->currency_code ?? '')));

        return preg_match('/^[A-Z]{3}$/D', $code) === 1 ? $code : '';
    }

    /**
     * What the order is charged: [its total as v2 takes it, in its currency's decimals (amountOf()), its currency], or null
     * where the total is missing, zero or cannot be used, or the order has no currency: such an order is neither paid for
     * nor settled.
     */
    private static function orderCharge(object $orderCommon, $products, $totals): ?array
    {
        $currency = self::orderCurrency($orderCommon);
        $amount   = $currency !== '' ? self::amountOf(self::orderTotal($orderCommon, $products, $totals), $currency) : null;

        return $amount !== null ? [$amount, $currency] : null;
    }

    /** orderCharge() of an order row, its products and totals read from Phoca Cart (in the caller's transaction). */
    private static function chargeOfOrder(object $order): ?array
    {
        $view = new \PhocacartOrderView();

        return self::orderCharge($order, $view->getItemProducts((int) $order->id), $view->getItemTotal((int) $order->id));
    }

    /** Whether the order is paid with this plugin's method: Phoca Cart's payment method of it is the one of paymenthood. */
    private function isPaymenthoodOrder(object $orderCommon): bool
    {
        $db = Factory::getDbo();
        $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('method'))
                ->from($db->quoteName('#__phocacart_payment_methods'))
                ->where($db->quoteName('id') . ' = ' . (int) ($orderCommon->payment_id ?? 0))
        );

        return (string) $db->loadResult() === $this->getPluginName();
    }

    /**
     * The statuses of an order that awaits its payment: the plugin's pending one, and the one Phoca Cart gives a new order
     * (its default_order_status). An order of any other status is settled, or the shop's own: no payment moves it back.
     *
     * @return int[]
     */
    private function awaitingStatuses(): array
    {
        return [
            (int) $this->params->get('order_status_pending', 1),
            (int) ComponentHelper::getParams('com_phocacart')->get('default_order_status', 1),
        ];
    }

    /**
     * The payment noted on the order (params_payment): [its id, its app, the revision of it last applied, what the order's
     * history last told of a payment that holds it or of a reversal (applyPayment()), '1' where this plugin confirmed the
     * order for it], '' where none.
     */
    private static function recordedPayment(object $orderCommon): array
    {
        $params = json_decode((string) ($orderCommon->params_payment ?? ''), true);
        $params = is_array($params) ? $params : [];

        return [
            is_string($params['ph_payment_id'] ?? null) ? $params['ph_payment_id'] : '',
            is_string($params['ph_app_id'] ?? null) ? $params['ph_app_id'] : '',
            is_string($params['ph_revision'] ?? null) ? $params['ph_revision'] : '',
            is_string($params['ph_noted'] ?? null) ? $params['ph_noted'] : '',
            is_string($params['ph_paid'] ?? null) ? $params['ph_paid'] : '',
        ];
    }

    /** Whether revision $revision is newer than $than: decimal strings both, as v2 writes them (its change time, in ticks). */
    private static function isNewerRevision(string $revision, string $than): bool
    {
        $revision = ltrim($revision, '0');
        $than     = ltrim($than, '0');

        return strlen($revision) !== strlen($than) ? strlen($revision) > strlen($than) : strcmp($revision, $than) > 0;
    }

    /** The order's row, locked until the caller's transaction ends (SELECT ... FOR UPDATE), or null where there is none. */
    private function lockOrder(int $orderId): ?object
    {
        $db = Factory::getDbo();
        $db->setQuery('SELECT * FROM ' . $db->quoteName('#__phocacart_orders') . ' WHERE ' . $db->quoteName('id') . ' = ' . $orderId . ' FOR UPDATE');

        return $db->loadObject() ?: null;
    }

    /**
     * Notes the order's payment on it, in the caller's transaction with its row locked: the payment's id and its app, its
     * page at the console, which opens a payment by that id, the revision of it last processed, where one was, what the
     * order's history last told of a payment that holds it or of a reversal, where that changed now, and that this plugin
     * confirmed the order for it, where it did now. Merged onto params_payment as it is right now, read again in the
     * transaction, as Phoca Cart's own steps may have written it since the lock. Throws where the row cannot be read or
     * written.
     */
    private function writePaymentRecord(int $orderId, string $appId, string $paymentId, ?string $revision = null, ?string $noted = null,
        bool $confirmed = false): void
    {
        $db = Factory::getDbo();
        $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('params_payment'))
                ->from($db->quoteName('#__phocacart_orders'))
                ->where($db->quoteName('id') . ' = ' . $orderId)
        );

        $params = json_decode((string) $db->loadResult(), true);
        $params = array_merge(is_array($params) ? $params : [], [
            'method'        => $this->getPluginName(),
            'ph_payment_id' => $paymentId,
            'ph_app_id'     => $appId,
            'ph_detail_url' => rtrim($this->paymenthood_panel_url, '/') . '/apps/' . rawurlencode($appId) . '/payments/' . rawurlencode($paymentId),
        ], $revision === null ? [] : ['ph_revision' => $revision], $noted === null ? [] : ['ph_noted' => $noted],
            $confirmed ? ['ph_paid' => '1'] : []);

        $db->setQuery(
            $db->getQuery(true)
                ->update($db->quoteName('#__phocacart_orders'))
                ->set($db->quoteName('params_payment') . ' = ' . $db->quote((string) json_encode($params)))
                ->where($db->quoteName('id') . ' = ' . $orderId)
        );
        $db->execute();
    }

    /**
     * Notes the payment the pay action made on its order, with the order's row locked, after the order is checked again
     * there: 'noted' (or noted already); 'other' where the order is gone, not of this plugin's payment method (any more) or
     * has another payment noted (one payment per order); 'settled' where it awaits its payment no more; 'changed' where its
     * total or currency is no longer the one the payment was made for ($charge). Only 'noted' writes. Throws where the
     * database fails.
     *
     * @param array{0: string, 1: string} $charge The order's total and its currency, as the payment was made for (orderCharge())
     */
    private function recordPayment(int $orderId, string $appId, string $paymentId, array $charge): string
    {
        $db = Factory::getDbo();
        $db->transactionStart();

        try {
            $order = $this->lockOrder($orderId);
            [$recordedId, $recordedApp] = $order ? self::recordedPayment($order) : ['', ''];

            $outcome = match (true) {
                $order === null || !$this->isPaymenthoodOrder($order)                         => 'other',
                $recordedId !== '' && ($recordedId !== $paymentId || $recordedApp !== $appId) => 'other',
                !in_array((int) $order->status_id, $this->awaitingStatuses(), true)           => 'settled',
                self::chargeOfOrder($order) !== $charge                                       => 'changed',
                default                                                                       => 'noted',
            };

            if ($outcome === 'noted' && $recordedId === '') {
                $this->writePaymentRecord($orderId, $appId, $paymentId);
            }

            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();

            throw $e;
        }

        return $outcome;
    }

    /**
     * Rebuild the minimal PhocaCart info-session payload for a finished order.
     *
     * PhocaCart's info view reads order context only from the phocaCart session.
     * When the buyer returns from an external payment page after the original
     * checkout session has expired, we need to restore that payload from order_id.
     */
    private function restoreInfoSessionForOrder(int $orderId, array $message = []): bool
    {
        if ($orderId < 1) {
            return false;
        }

        $orderView   = new \PhocacartOrderView();
        $orderCommon = $orderView->getItemCommon($orderId);

        if (!$orderCommon || !isset($orderCommon->id)) {
            $this->log('restoreInfoSessionForOrder: order not found. orderId=' . $orderId, Log::WARNING);
            return false;
        }

        $shippingMethod = json_decode((string) ($orderCommon->params_shipping ?? ''), true) ?: [];
        $paymentMethod  = json_decode((string) ($orderCommon->params_payment ?? ''), true) ?: [];

        $session = Factory::getSession();
        $session->set('infoaction', (int) $session->get('infoaction', 3, 'phocaCart') ?: 3, 'phocaCart');
        $session->set('infodata', [
            'order_id'        => (int) $orderCommon->id,
            'order_token'     => (string) ($orderCommon->order_token ?? ''),
            'user_id'         => (int) ($orderCommon->user_id ?? 0),
            'shipping_id'     => (int) ($orderCommon->shipping_id ?? 0),
            'payment_id'      => (int) ($orderCommon->payment_id ?? 0),
            'shipping_method' => (string) ($shippingMethod['method'] ?? ''),
            'payment_method'  => (string) ($paymentMethod['method'] ?? $this->getPluginName()),
        ], 'phocaCart');

        if (!empty($message)) {
            $session->set('infomessage', $message, 'phocaCart');
        }

        return true;
    }

    /** Joomla's own secret ($secret in configuration.php): the key of the orders' proofs. */
    private function getSiteSecret(): string
    {
        return (string) Factory::getApplication()->get('secret', '');
    }

    /**
     * Every secret the plugin holds, which a log line is cleared of (ApiClient::redact()): both apps' keys, webhook tokens
     * and signing secrets, and the site's secret, with $extra beside them (an order's proof, a buyer's own data).
     *
     * @return string[]
     */
    private function allSecrets(array $extra = []): array
    {
        $connection = ConnectionStore::load();
        $secrets    = [$this->getSiteSecret()];

        foreach (['live', 'sandbox'] as $mode) {
            foreach (['_token', '_webhook_secret', '_webhook_signing_secret'] as $field) {
                $secret    = (string) ($connection[$mode . $field] ?? '');
                $secrets[] = $secret;
                $secrets[] = str_starts_with($secret, 'whsec_') ? substr($secret, 6) : '';
            }
        }

        return array_values(array_filter(array_merge($secrets, $extra), static fn ($secret): bool => is_string($secret) && $secret !== ''));
    }

    /** The proof an address carries for the order (OrderProof), or '' when the site or the order has nothing to make it with. */
    private function makeOrderProof(object $orderCommon): string
    {
        return OrderProof::make((int) ($orderCommon->id ?? 0), (string) ($orderCommon->order_token ?? ''), $this->getSiteSecret());
    }

    /**
     * The order named in the address of a buyer's page, when the address carries that order's proof; null when it
     * does not, logged with the order id and the reason, never with the proof.
     *
     * The session plays no part: the order is in the address so that a payment that takes long still ends on its
     * result page after the session has ended, and the proof is what makes that address the buyer's.
     */
    private function getBuyersOrder(int $orderId, string $page): ?object
    {
        $orderCommon = (new \PhocacartOrderView())->getItemCommon($orderId);
        $reason      = $orderCommon && isset($orderCommon->id)
            ? OrderProof::check(
                $orderId,
                (string) ($orderCommon->order_token ?? ''),
                $this->getSiteSecret(),
                Factory::getApplication()->getInput()->get(self::ORDER_PROOF_PARAM, '', 'string')
            )
            : 'not_found';

        if ($reason === 'valid') {
            return $orderCommon;
        }

        $why = [
            'no_site_secret' => 'the site has no secret ($secret in configuration.php) to check the proof of the order\'s buyer with',
            'missing'        => 'the address carries no proof of the order\'s buyer',
            'not_found'      => 'the order does not exist',
            'no_order_token' => 'the order has no token to check the proof of its buyer with',
            'wrong'          => 'the proof of the order\'s buyer in the address is wrong',
        ];

        $this->log(
            $page . ' refused — ' . ($why[$reason] ?? $reason) . '. Nothing of the order was shown or changed. orderId=' . $orderId,
            $reason === 'no_site_secret' ? Log::ERROR : Log::WARNING
        );

        return null;
    }

    /**
     * The result page of an order's payment, where PaymentHood sends the buyer back: Phoca Cart's response task with
     * the order and its proof in the address, and the error to show, if there is one.
     */
    private function buildResultUrl(string $baseUrl, int $orderId, string $proof, string $error = ''): string
    {
        return $baseUrl . 'index.php?option=com_phocacart&view=response&task=response.paymentrecieve&type=paymenthood&mid=1'
            . ($error !== '' ? '&ph_error=' . urlencode($error) : '')
            . '&order_id=' . $orderId . '&' . self::ORDER_PROOF_PARAM . '=' . $proof;
    }

    /**
     * The pay action of an order (handleAjaxPay), with the order and its proof in the address: the session plays no part,
     * so a page reloaded after a long delay still pays for its own order, and for no other.
     */
    private function buildPayUrl(string $baseUrl, int $orderId, string $proof): string
    {
        return $baseUrl . 'index.php?option=com_ajax&plugin=paymenthood&group=pcp&format=raw&action=pay&shop=phocacart&order_id=' . $orderId
            . '&' . self::ORDER_PROOF_PARAM . '=' . $proof;
    }

    /**
     * The site's own address, which the events address and every address that carries an order's proof start with:
     * Joomla's $live_site where it is set and https, else the one the connect stored, from the administrator's own request
     * that started it. Never a later request's host, which whoever sends the request chooses. '' where there is neither:
     * no payment starts.
     */
    private function siteUrl(): string
    {
        $liveSite = trim((string) Factory::getApplication()->get('live_site', ''));

        return preg_match('#^https://[^\s/]+#i', $liveSite) === 1
            ? rtrim($liveSite, '/') . '/'
            : (string) (ConnectionStore::load()['site_url'] ?? '');
    }

    /**
     * The Phoca Cart address of the shop's events, site-wide: Phoca Cart's webhook task, which hands each one to this
     * plugin (onPCPonPaymentWebhook).
     */
    private function eventsUrl(): string
    {
        return $this->siteUrl() . 'index.php?option=com_phocacart&view=response&task=response.paymentwebhook&type=paymenthood';
    }

    /**
     * A v2 payment's state in the words applyPayment() takes:
     *  - 'captured'      paid, and ready to fulfil (readyForFulfillment): no review hold, refund, dispute or unknown outcome;
     *  - 'refunded'      captured, and refunded in whole (a refundedAmount of at least the captured amount, in its currency);
     *  - 'dispute_lost'  captured, with a lost chargeback: the money is gone;
     *  - 'dispute_open'  captured, with an open chargeback (a part refunded beside it too);
     *  - 'part_refunded' captured, and a part refunded (a refundedAmount above zero, below the captured amount, in its
     *                    currency);
     *  - 'held'          captured, but held for review, or a refund or a check is on its way, or a refund that can't be
     *                    weighed against the capture: no status changes until it ends;
     *  - 'failed'        failed or expired, which version 1 told alike as failed;
     *  - 'canceled'      stopped before it was paid, at the provider or by the shop;
     *  - 'authorized'    the money is held for it: received, and awaiting its confirmation;
     *  - 'pending'       created or pending: not paid yet;
     *  - 'unknown'       a status this version does not know, or none: nothing is done with it.
     */
    private static function paymentStateOf(array $payment): string
    {
        $status = $payment['status'] ?? null;

        if ($status === 'captured') {
            if (($payment['readyForFulfillment'] ?? false) === true) {
                return 'captured';
            }

            // A refund counts for an amount above zero, and only in the currency of the amount captured, against which
            // it is whole or a part.
            $refunded = self::moneyOf($payment['refundedAmount'] ?? null);
            $captured = self::moneyOf($payment['capturedAmount'] ?? null);
            $refund   = $refunded !== null && $captured !== null && CurrencyDecimals::compare($refunded[0], '0') > 0
                && $refunded[1] === $captured[1] ? $refunded[0] : null;
            $dispute  = $payment['dispute']['status'] ?? null;

            return match (true) {
                $refund !== null && CurrencyDecimals::compare($refund, $captured[0]) >= 0 => 'refunded',
                $dispute === 'lost'                                                      => 'dispute_lost',
                $dispute === 'open'                                                      => 'dispute_open',
                $refund !== null                                                         => 'part_refunded',
                default                                                                  => 'held',
            };
        }

        return match ($status) {
            'failed', 'expired'  => 'failed',
            'canceled'           => 'canceled',
            'authorized'         => 'authorized',
            'created', 'pending' => 'pending',
            default              => 'unknown',
        };
    }

    /** The order status a payment state sets, as the plugin's settings name them. */
    private function orderStatusFor(string $paymentState): int
    {
        return match ($paymentState) {
            'captured'                         => (int) $this->params->get('order_status_success', 2),
            'failed'                           => (int) $this->params->get('order_status_failed', 3),
            'canceled', 'refunded', 'dispute_lost' => (int) $this->params->get('order_status_cancelled', 3),
            default                            => (int) $this->params->get('order_status_pending', 1),
        };
    }

    /**
     * Whether a payment holds its order at its status, whatever the status, for the merchant to settle, its history saying
     * what it tells, once: a capture held back (for review, a refund or a check on its way), a part refunded, an open
     * dispute, and an authorized payment held for review. Only a refund in whole or a lost dispute takes its money back.
     */
    private static function holdsOrder(string $state, array $payment): bool
    {
        return in_array($state, ['held', 'part_refunded', 'dispute_open'], true)
            || ($state === 'authorized' && ($payment['review']['status'] ?? null) === 'held');
    }

    /**
     * What a payment tells of its money and of what holds it back, a line each, as the order's history writes it: what it
     * captured and refunded, its dispute with the dispute's reason, a review hold, an operation on its way, an outcome not
     * known yet. PaymentHood's words alone: letters, digits, spaces and . , _ : - (a reason of 100 at most).
     */
    private static function factsOf(array $payment): string
    {
        $lines    = [];
        $captured = self::moneyOf($payment['capturedAmount'] ?? null);
        $refunded = self::moneyOf($payment['refundedAmount'] ?? null);

        if ($captured !== null) {
            $lines[] = 'Captured: ' . CurrencyDecimals::display($captured[0]) . ' ' . $captured[1];
        }

        if ($refunded !== null && CurrencyDecimals::compare($refunded[0], '0') > 0) {
            $lines[] = 'Refunded: ' . CurrencyDecimals::display($refunded[0]) . ' ' . $refunded[1];
        }

        if (is_string($payment['dispute']['status'] ?? null)) {
            $reason  = is_string($payment['dispute']['reason'] ?? null) ? $payment['dispute']['reason'] : '';
            $reason  = trim(substr((string) preg_replace('/[^A-Za-z0-9 .,_:-]/', '', $reason), 0, 100));
            $lines[] = 'Dispute: ' . $payment['dispute']['status'] . ($reason !== '' ? ', reason: ' . $reason : '');
        }

        if (($payment['review']['status'] ?? null) === 'held') {
            $lines[] = 'Held for review';
        }

        if (is_string($payment['pendingOperation'] ?? null)) {
            $lines[] = 'On its way: ' . $payment['pendingOperation'];
        }

        if (($payment['lastOperationResult'] ?? null) === 'unknown') {
            $lines[] = 'Outcome of its last operation: not known yet';
        }

        return (string) preg_replace('/[^A-Za-z0-9 .,_:\n-]/', '', implode("\n", $lines));
    }

    /**
     * Answers a buyer's page whose address does not carry its order's proof: a plain page and HTTP 403, the same
     * whatever the reason, so it tells nothing of the order, not even whether there is one. Nothing was paid, shown,
     * changed or written into the session.
     */
    private function showPaymentLinkRefusal(): never
    {
        Factory::getLanguage()->load('plg_pcp_paymenthood', JPATH_PLUGINS . '/pcp/paymenthood');

        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');

        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">'
           . '<title>PaymentHood</title></head><body>'
           . '<p style="font-family:sans-serif;padding:8px 12px;background:#f8d7da;border-radius:4px">'
           . htmlspecialchars(Text::_('PLG_PCP_PAYMENTHOOD_PAYMENT_LINK_INVALID'), ENT_QUOTES, 'UTF-8') . '</p>'
           . '</body></html>';

        Factory::getApplication()->close();

        exit; // close() ends the request; this is for an application whose close() would return
    }

    /**
     * Applies a payment of PaymentHood, as read from its app (outside any lock, with a short wait), to its order: the one
     * change of the order's status it makes, with Phoca Cart's own steps of it (its notifications, stock and invoice), the
     * order's history, and the note of the payment and of its revision, all in one transaction with the order's row
     * locked. Two deliveries of one event, or an event and the buyer's return, so change an order once, and a failure takes
     * back all of it, to be done whole when the event comes again. No call to PaymentHood is made with the row locked.
     *
     * With the row locked, the read's revision is compared with the one the order notes, that of the last read processed
     * for it: only a newer one is processed, and every read processed notes its revision, whether it changes the order or
     * not, so an older read never wins. Nothing is processed for an order paid with another payment method, one that has
     * another payment noted (one payment per order), the sandbox app's payment while the store is live, or a status this
     * version does not know. An order with no payment noted (one whose payment the pay action did not make) is taken only
     * by a capture made for it, its amount and currency the order's total (whyNotBound()): no other payment, a failed or a
     * canceled one above all, ever touches it. A payment moves only an order that awaits its payment (awaitingStatuses()),
     * a refund or a dispute a paid one too, whatever status the shop gave it since; a settled order is never moved back. A
     * capture settles an order only for its whole total, in its currency; an order whose total or currency cannot be read
     * is never settled. A payment that holds the order (holdsOrder(): a capture held back, a part refunded, an open dispute,
     * an authorized payment held for review), whatever the order's status, changes no status, and the order's history says
     * what it tells, once for what it tells (ph_noted, cleared once nothing holds the order); the very revision processed
     * last is taken again for that alone, where the history has not said it yet.
     *
     * @param  array  $payment       The payment as read: its id, reference, status and revision checked by the caller
     * @param  string $mode          The payment's app: 'live' or 'sandbox'
     * @param  string $trigger       Label used in log messages, e.g. "Webhook process"
     * @param  bool   $terminalOnly  The return page's fallback: only a captured, failed, canceled, refunded or disputed
     *                               payment changes the order (a payment that holds it is noted all the same)
     * @return array{result: string, status: int, state: string, ours: bool} The decision made with the row locked: its
     *                               result ('changed', 'noted' where the read was processed and its history noted it, its
     *                               status as it is, 'unchanged' where the read was processed and changes nothing,
     *                               'skipped', 'not_found' or 'failed'), the order's status as it left it (0 where it is not
     *                               known), the payment's state, and whether the payment was taken as the order's
     */
    private function applyPayment(int $orderId, array $payment, string $appId, string $mode, string $trigger, bool $terminalOnly = false): array
    {
        $paymentId = (string) $payment['paymentId'];
        $revision  = (string) $payment['revision'];
        $state     = self::paymentStateOf($payment);
        $context   = ' orderId=' . $orderId . ' paymentId=' . $paymentId . ' revision=' . $revision . ' paymentState=' . $state;
        $db        = Factory::getDbo();
        $decision  = static fn (string $result, int $status, bool $ours = false): array
            => ['result' => $result, 'status' => $status, 'state' => $state, 'ours' => $ours];

        // A status this version does not know tells nothing: nothing is done, and nothing noted.
        if ($state === 'unknown') {
            $this->log($trigger . ' skipped — a payment status this version does not know, or none: nothing changes.' . $context);

            return $decision('skipped', 0);
        }

        try {
            $db->transactionStart();
            $order = $this->lockOrder($orderId);

            if ($order === null) {
                $db->transactionRollback();
                $this->log($trigger . ' skipped — order not found: nothing changes.' . $context, Log::WARNING);

                return $decision('not_found', 0);
            }

            $current = (int) $order->status_id;
            [$recordedId, $recordedApp, $recordedRevision, $recordedNoted, $recordedPaid] = self::recordedPayment($order);

            // A payment that holds the order changes no status, and nor does a reversal (a refund in whole, a lost dispute)
            // of an order cancelled already, or settled otherwise: the order's history says what it tells, once for what it
            // tells (ph_noted); only a changed fact is told again.
            $facts    = self::factsOf($payment);
            $noteKey  = $state . "\n" . $facts;
            $holds    = self::holdsOrder($state, $payment);
            $reversal = in_array($state, ['refunded', 'dispute_lost'], true);
            $told     = ($holds || $reversal) && $noteKey === $recordedNoted;

            // A revision already processed is expected, logged as information: a payment's events come close together, and
            // the first one's read already took the newest. Every other skip is worth a look. The very revision processed
            // last still says what holds the order, or a reversal, where its history has not said it yet (one an earlier
            // version processed with no note): that alone, never a change of status.
            $stale = $recordedRevision !== '' && !self::isNewerRevision($revision, $recordedRevision);
            $same  = $stale && !self::isNewerRevision($recordedRevision, $revision);

            [$skip, $level] = match (true) {
                !$this->isPaymenthoodOrder($order)                                            => ['the order is paid with another payment method', Log::WARNING],
                $recordedId !== '' && ($recordedId !== $paymentId || $recordedApp !== $appId) => ['the order has another payment, ' . $recordedId, Log::WARNING],
                $mode === 'sandbox' && !$this->isSandboxMode()                                => ['a payment of the sandbox app, while the store is live', Log::WARNING],
                $recordedId === ''                                                            => [$this->whyNotBound($order, $payment, $state), Log::WARNING],
                $stale && !($same && ($holds || $reversal) && !$told)
                    => ['its revision is not newer than the one processed last, ' . $recordedRevision, Log::INFO],
                default                                                                       => ['', Log::INFO],
            };

            if ($skip !== '') {
                $db->transactionRollback();
                $this->log($trigger . ' skipped — ' . $skip . ': nothing changes.' . $context, $level);

                return $decision('skipped', $current);
            }

            $why       = $this->whyNoChange($order, $payment, $state, $terminalOnly, $told, $recordedPaid === '1');
            $why       = $why === '' && $stale ? 'the very revision processed last is taken again for its note alone' : $why;
            $newStatus = $why === '' ? $this->orderStatusFor($state) : $current;
            $noted     = $why !== '' && ($holds || $reversal) && !$told;
            $lines     = "\nPayment State: " . $state . ($facts !== '' ? "\n" . $facts : '') . "\nTransaction ID: " . $paymentId;

            if ($why === '') {
                \PhocacartOrderStatus::changeStatusInOrderTable($orderId, $newStatus);
                $notify = \PhocacartOrderStatus::changeStatus($orderId, $newStatus, (string) ($order->order_token ?? ''));
                \PhocacartOrderStatus::setHistory($orderId, $newStatus, (int) $notify, 'Order status changed by PaymentHood ' . $trigger . '.' . $lines);
            } elseif ($noted) {
                \PhocacartOrderStatus::setHistory($orderId, $current, 0, 'Order status kept by PaymentHood ' . $trigger . ': '
                    . ($reversal ? 'its money went back.' : 'the payment is not ready to fulfil.') . $lines);
            }

            // The note of the payment and of this read's revision, after the history entry: all of it one commit. A read that
            // changes nothing notes its revision too. What the history told of a hold or a reversal (a reversal's change of
            // status tells it too) goes once neither is read, so a later hold that tells the same is told again; and the
            // order this plugin confirms for the payment is marked so, never to be confirmed again.
            $this->writePaymentRecord($orderId, $appId, $paymentId, $revision, match (true) {
                $noted || ($why === '' && $reversal)         => $noteKey,
                !$holds && !$reversal && $recordedNoted !== '' => '',
                default                                      => null,
            }, $why === '' && $state === 'captured');

            $db->transactionCommit();
        } catch (\Throwable $e) {
            try {
                $db->transactionRollback();
            } catch (\Throwable $rollbackFailure) {
                // the transaction ends with the request all the same
            }

            $this->log($trigger . ' failed, and nothing of it was kept: ' . ApiClient::redact(get_class($e) . ': ' . $e->getMessage(), $this->allSecrets()) . '.' . $context, Log::ERROR);

            return $decision('failed', 0);
        }

        if ($why !== '') {
            $this->log($trigger . ' processed: ' . $why . ($noted ? ', its history noted' : '') . ', and its revision noted.' . $context);

            return $decision($noted ? 'noted' : 'unchanged', $current, true);
        }

        $this->log($trigger . ' completed.' . $context . ' newStatus=' . $newStatus);

        return $decision('changed', $newStatus, true);
    }

    /**
     * Why a payment does not take an order with no payment noted, or '' where it does: only a capture made for the order,
     * its amount and currency the order's total, takes it (and is then noted on it). Any other payment, a failed, canceled,
     * refunded or disputed one, a capture of another amount or currency, or any payment of an order whose total or currency
     * cannot be read, never touches it.
     */
    private function whyNotBound(object $order, array $payment, string $state): string
    {
        if ($state !== 'captured') {
            return 'the order has no payment noted, and a payment that is ' . $state . ' never takes it';
        }

        $charge = self::chargeOfOrder($order);

        if ($charge === null) {
            return 'the order\'s total or currency is missing, zero or cannot be used, so nothing settles it';
        }

        return self::moneyOf($payment['amount'] ?? null) !== $charge
            ? 'the order has no payment noted, and this capture was not made for its total in its currency'
            : '';
    }

    /**
     * Why the payment changes nothing of the order's status, or '' where it changes it: a payment that holds the order
     * (holdsOrder(), whatever its status; $told where the order's history told already what it tells), a state the return
     * page does not act on, an order at the status already or a settled one, a capture of an order this plugin confirmed
     * for the payment already ($paid: never again, though a person put it back to pending), or a capture that does not
     * settle it.
     *
     * For a refund in whole or a lost dispute, an order is paid at any status that neither awaits its payment nor is failed
     * or cancelled: the success status, and any the shop moved a paid order to since (shipped, say).
     */
    private function whyNoChange(object $order, array $payment, string $state, bool $terminalOnly, bool $told, bool $paid): string
    {
        $current  = (int) $order->status_id;
        $target   = $this->orderStatusFor($state);
        $awaits   = in_array($current, $this->awaitingStatuses(), true);
        $isPaid   = !$awaits && !in_array($current, [(int) $this->params->get('order_status_failed', 3), (int) $this->params->get('order_status_cancelled', 3)], true);
        $wentBack = ['refunded', 'dispute_lost'];

        if (self::holdsOrder($state, $payment)) {
            return match ($state) {
                'held'          => 'the payment is captured but held (for review, or with a refund or a check on its way)',
                'part_refunded' => 'the payment is captured with a part refunded',
                'dispute_open'  => 'the payment is captured with an open dispute',
                default         => 'the payment is authorized and held for review',
            } . ': the order stays at its status for the merchant, whatever it is' . ($told ? ', and its history told this already' : '');
        }

        // A reversal the plugin applied already (the line of its cancellation told it) never cancels again, though the
        // merchant reopened the order since.
        if ($told && in_array($state, $wentBack, true)) {
            return 'the payment\'s refund in whole or lost dispute was applied to the order already, and is never applied again';
        }

        if ($terminalOnly && !in_array($state, ['captured', 'failed', 'canceled', ...$wentBack], true)) {
            return 'the payment has not ended, and the return acts only on one that has';
        }

        if ($current === $target) {
            return 'the order is at that status already (' . $current . ')';
        }

        if ($state === 'captured' && $paid) {
            return 'the order was confirmed for this payment already, and is never confirmed again';
        }

        if (!$awaits && !($isPaid && in_array($state, $wentBack, true))) {
            return 'the order is settled (status ' . $current . ') and is never moved back';
        }

        return $state === 'captured' ? $this->captureProblem($order, $payment) : '';
    }

    /**
     * Why a capture does not settle the order, or '' where it does: its captured amount must be the order's whole total, at
     * least, in the order's currency, and an order whose total or currency is missing, zero or cannot be used is never
     * settled (no zero is ever covered).
     */
    private function captureProblem(object $order, array $payment): string
    {
        $charge   = self::chargeOfOrder($order);
        $captured = self::moneyOf($payment['capturedAmount'] ?? null);

        if ($charge === null) {
            return 'the order\'s total or currency is missing, zero or cannot be used, so nothing settles it';
        }

        return $captured === null || $captured[1] !== $charge[1] || CurrencyDecimals::compare($captured[0], $charge[0]) < 0
            ? 'the captured amount is not the order\'s whole total in its currency: left as it is'
            : '';
    }

    private function jsDelayedRedirect(string $url, string $message, string $type = 'error', int $seconds = 1): never
    {
        $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $jsUrl   = json_encode($url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $colour  = $type === 'error' ? '#f8d7da' : '#d1e7dd';
        $msgHtml = '<p style="font-family:sans-serif;padding:8px 12px;background:' . $colour . ';border-radius:4px">'
                 . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';

        echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
           . '<meta http-equiv="refresh" content="' . $seconds . ';url=' . $safeUrl . '">'
           . '</head><body>' . $msgHtml
           . '<script>setTimeout(function(){window.location.replace(' . $jsUrl . ');},' . ($seconds * 1000) . ');</script>'
           . '</body></html>';

        exit;
    }

    /** Write a log entry (stored in Joomla logs folder). */
    private function log(string $message, int $priority = Log::INFO): void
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
    // onBeforeRender  (inject provider icons on PhocaCart checkout page)
    // -----------------------------------------------------------------------

    /**
     * Injects a small JS snippet on any PhocaCart frontend page.
     * The JS detects the PaymentHood radio input in the checkout payment list,
     * then fetches available provider icons via com_ajax and renders them inline.
     *
     * This works because BeforeShowPossiblePaymentMethod (which fires during
     * the checkout view) calls PluginHelper::importPlugin('pcp'), which loads
     * our plugin and registers all its subscribed events — including this one —
     * before onBeforeRender fires.
     */
    public function onBeforeRender(Event $event): void
    {
        $app = Factory::getApplication();

        if (!$app->isClient('site')) {
            return;
        }

        $input = $app->getInput();

        if ($input->getString('option') !== 'com_phocacart') {
            return;
        }

        if ($this->needsSetup()) {
            return;
        }

        // Look up the PaymentHood payment method ID from the DB.
        $db    = Factory::getDbo();
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__phocacart_payment_methods'))
            ->where($db->quoteName('alias')     . ' = ' . $db->quote('paymenthood'))
            ->where($db->quoteName('published') . ' = 1');
        $db->setQuery($query);
        $paymentMethodId = (int) $db->loadResult();

        if ($paymentMethodId === 0) {
            return;
        }

        $ajaxUrl     = Uri::base() . 'index.php?option=com_ajax&plugin=paymenthood&group=pcp&action=checkoutmethods&format=raw&shop=phocacart';
        $jsAjaxUrl   = json_encode($ajaxUrl,         JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $jsPaymentId = json_encode($paymentMethodId, JSON_UNESCAPED_SLASHES);

        $script = <<<JS
(function () {
    var ajaxUrl   = {$jsAjaxUrl};
    var paymentId = {$jsPaymentId};

    function init() {
        var radio = document.querySelector('input[name="phpaymentopt"][value="' + paymentId + '"]');
        if (!radio) return;

        // Find the label wrapping this radio
        var label = radio.closest('label');
        if (!label) return;

        // The parent is .controls div
        var controls = label.parentElement;
        if (!controls) return;

        // Inject minimal CSS for the icon strip
        if (!document.getElementById('phh-ico-css')) {
            var s = document.createElement('style');
            s.id  = 'phh-ico-css';
            s.textContent =
                '.phh-icons{display:inline-flex;flex-wrap:wrap;align-items:center;gap:6px;margin-left:10px;vertical-align:middle}'
                + '.phh-icons img{height:20px;width:auto;max-width:48px;object-fit:contain;vertical-align:middle}'
                + '.phh-icons .phh-cc{display:inline-flex;align-items:center}'
                + '.phh-icons .phh-cc svg{height:18px;width:auto;color:#374151;vertical-align:middle}';
            document.head.appendChild(s);
        }

        // Create the icons container - insert it right after the label (inside controls)
        var strip = document.createElement('span');
        strip.className = 'phh-icons';
        strip.id = 'phh-icons-strip';
        // Insert after label
        if (label.nextSibling) {
            controls.insertBefore(strip, label.nextSibling);
        } else {
            controls.appendChild(strip);
        }

        // Fetch checkout methods and render icons
        fetch(ajaxUrl, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (methods) {
                if (!Array.isArray(methods) || !methods.length) return;
                var html = '';
                for (var i = 0; i < methods.length; i++) {
                    var group  = methods[i];
                    var method = group.checkoutMethod || '';
                    var items  = group.paymentCheckoutMethodItems || [];

                    if (method === 'CreditCard') {
                        html += '<span class="phh-cc"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="18" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/><line x1="5" y1="15" x2="9" y2="15"/></svg></span>';
                    } else if (method === 'ProviderHostedPage') {
                        for (var j = 0; j < items.length; j++) {
                            var profile = items[j] && items[j].paymentProfile;
                            if (!profile) continue;
                            var prov = profile.paymentProvider;
                            if (!prov) continue;
                            var iconUrl = prov.iconUri1 || prov.iconUri2 || '';
                            var name = (prov.provider || '').replace(/</g,'&lt;').replace(/"/g,'&quot;');
                            if (iconUrl && (iconUrl.indexOf('https://') === 0 || iconUrl.indexOf('data:image/') === 0)) {
                                html += '<img src="' + iconUrl + '" alt="' + name + '" title="' + name + '">';
                            }
                        }
                    }
                }
                strip.innerHTML = html;
            })
            .catch(function () {});
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
JS;

        Factory::getDocument()->addScriptDeclaration($script);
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
        $eventData = $event->getArgument('eventData');

        if (!isset($eventData['pluginname']) || $eventData['pluginname'] !== $this->getPluginName()) {
            return;
        }

        // Nothing to mutate for PaymentHood at this stage.
        // The order will be saved with the pending status set in the manifest params.
    }

    // -----------------------------------------------------------------------
    // onPCPbeforeSetPaymentForm
    // -----------------------------------------------------------------------

    /**
     * Builds the payment redirect form shown in the payment view.
     * The HTML written to $form is rendered by PhocaCart's payment view template.
     */
    public function onPCPbeforeSetPaymentForm(Event $event): void
    {
        $eventData = $event->getArgument('eventData');

        $this->log(sprintf('[DEBUG] onPCPbeforeSetPaymentForm fired. pluginname=%s', $eventData['pluginname'] ?? '(not set)'));

        if (!isset($eventData['pluginname']) || $eventData['pluginname'] !== $this->getPluginName()) {
            $this->log(sprintf('[DEBUG] onPCPbeforeSetPaymentForm skipped — pluginname mismatch (got=%s expected=%s)', $eventData['pluginname'] ?? '(not set)', $this->getPluginName()));
            return;
        }

        if ($this->needsSetup()) {
            $this->log('Payment form requested but plugin is not connected to PaymentHood.', Log::ERROR);

            return;
        }

        // Explicitly load plugin language from its own folder (autoloadLanguage
        // defaults to JPATH_ADMINISTRATOR which is wrong for frontend rendering).
        Factory::getLanguage()->load(
            'plg_pcp_paymenthood',
            JPATH_PLUGINS . '/pcp/paymenthood'
        );

        $orderData  = $event->getArgument('orderData');

        // Guard: if PhocaCart passes empty/null orderData the form cannot be built
        if (empty($orderData) || !isset($orderData['common']) || !isset($orderData['common']->id) || (int) $orderData['common']->id < 1) {
            $this->log('Payment form: orderData is empty or has no valid order — form cannot render. Keys=' . (is_array($orderData) ? implode(',', array_keys($orderData)) : 'null'), Log::WARNING);

            return;
        }

        $creds = $this->getActiveCredentials();

        // ------------------------------------------------------------------
        // The order's total, and its addresses: the site's own (siteUrl()), never a request's host, as the buyer's
        // addresses carry the order's proof.
        // ------------------------------------------------------------------
        $finalAmount = self::orderTotal($orderData['common'], $orderData['products'] ?? [], $orderData['total'] ?? []);
        $orderId     = (int) $orderData['common']->id;
        $currency    = self::orderCurrency($orderData['common']);
        $charge      = self::orderCharge($orderData['common'], $orderData['products'] ?? [], $orderData['total'] ?? []);
        $siteUrl     = $this->siteUrl();

        $this->log(sprintf('[Order #%d] Payment page rendered. amount=%s %s (the payment is made at the button click)', $orderId, CurrencyDecimals::format($finalAmount, $currency), $currency));

        // The gateways that take the order's currency, as v2 lists them, each with its icon from the console's list (display
        // only). None, or none known (v2 could not tell, the app is inactive, the order's total cannot be paid): the page's
        // notice that the payment service is unavailable, in place of a pay button that could only fail.
        $profiles = $charge !== null ? $this->gatewaysFor($creds['app_id'], $creds['token'], $currency) : null;
        $tiles    = $profiles ? $this->gatewayTiles($profiles, $this->fetchCheckoutMethods($creds['app_id'])) : [];

        if ($charge === null) {
            $this->log(sprintf('[Order #%d] Payment page without a pay link: the order\'s total or currency is missing, zero or cannot be used.', $orderId), Log::ERROR);
        }

        // Build the pay URL — the payment is made when the buyer clicks "Continue to Pay",
        // with the order and its proof in the address (buildPayUrl), without which the
        // pay action does nothing for the order.
        $proof        = $this->makeOrderProof($orderData['common']);
        $payActionUrl = null;

        if ($siteUrl === '') {
            $this->log(sprintf('[Order #%d] Payment page without a pay link: the site\'s own address is not known (no $live_site in configuration.php, and none stored by the connect). Connect again (Connect to another project, and choose the same project).', $orderId), Log::ERROR);
        } elseif ($proof !== '') {
            $payActionUrl = $this->buildPayUrl($siteUrl, $orderId, $proof);
        } else {
            $this->log(sprintf('[Order #%d] Payment page without a pay link: the site has no secret ($secret in configuration.php) or the order has no token, so no link can carry the proof of its buyer.', $orderId), Log::ERROR);
        }

        $html = $this->buildPaymentMethodSelectionForm($tiles, $payActionUrl, $finalAmount, $currency, $orderId);

        $form  = $event->getArgument('form');
        $form .= $html;
        $event->setArgument('form', $form);
    }

    // -----------------------------------------------------------------------
    // onPCPbeforeProceedToPayment
    // -----------------------------------------------------------------------

    /**
     * Sets proceed=1 to signal PhocaCart to redirect the buyer to the payment view.
     * The actual payment form is built in onPCPbeforeSetPaymentForm.
     */
    public function onPCPbeforeProceedToPayment(Event $event): void
    {
        $eventData = $event->getArgument('eventData');

        $receivedPlugin = $eventData['pluginname'] ?? '(not set)';
        $this->log(sprintf('[DEBUG] onPCPbeforeProceedToPayment fired. pluginname=%s', $receivedPlugin));

        if (!isset($eventData['pluginname']) || $eventData['pluginname'] !== $this->getPluginName()) {
            return;
        }

        if ($this->needsSetup()) {
            $this->log('Plugin not connected to PaymentHood. Please complete setup in plugin settings.', Log::ERROR);

            return;
        }

        // Signal PhocaCart to redirect the buyer to the payment view
        $event->setArgument('proceed', 1);
        $this->log('[DEBUG] proceed=1 set — redirecting to payment view');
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
        $eventData = $event->getArgument('eventData');

        if (!isset($eventData['pluginname']) || $eventData['pluginname'] !== $this->getPluginName()) {
            return;
        }

        // Log the customer's return from the PaymentHood checkout page. The address is the requester's: nothing of it is
        // logged, not even a value in a payment id's form (the result page reads the order's payment from PaymentHood).
        $this->log('Payment return: customer returned from PaymentHood.');
    }

    // -----------------------------------------------------------------------
    // onPCPafterRecievePayment  (display confirmation card)
    // -----------------------------------------------------------------------

    /**
     * Renders a styled payment confirmation card on the info/thank-you page.
     */
    public function onPCPafterRecievePayment(Event $event): void
    {
        $eventData = $event->getArgument('eventData');

        if (!isset($eventData['pluginname']) || $eventData['pluginname'] !== $this->getPluginName()) {
            return;
        }

        $input = Factory::getApplication()->getInput();

        // Prefer order_id from the return URL (embedded by handleAjaxPay) so the result
        // page works even when the PHP session has expired during a long payment flow.
        // An order named there is acted on only with its proof, checked before anything
        // of it is shown, synced or written into the session.
        $orderId = $input->getInt('order_id', 0);

        if ($orderId > 0 && $this->getBuyersOrder($orderId, 'Result page') === null) {
            $this->showPaymentLinkRefusal();
        }

        // An inactive app, or no gateway in the order's currency: the card says which
        $phError = $input->getString('ph_error', '');
        if ($phError === 'inactive' || $phError === 'currency') {
            $message = $event->getArgument('message');
            $message['payment_nodownload'] = $this->buildServiceUnavailableCard($phError === 'currency');
            $event->setArgument('message', $message);
            return;
        }

        // No order in the address: the order of the visitor's own checkout, which Phoca Cart keeps in their session.
        if ($orderId < 1) {
            $infoData = Factory::getSession()->get('infodata', [], 'phocaCart');
            $orderId  = (int) ($infoData['order_id'] ?? 0);
        }

        if ($orderId < 1) {
            $this->log('Result page: could not determine orderId from URL or session.', Log::WARNING);
            return;
        }

        $orderView   = new \PhocacartOrderView();
        $orderCommon = $orderView->getItemCommon($orderId);

        if (!$orderCommon || !isset($orderCommon->id)) {
            return;
        }

        $date = $orderCommon->date ? date('M j, Y', strtotime($orderCommon->date)) : '';

        // The order's payment as PaymentHood holds it, with no call to its provider: the one noted on the order, read by its
        // id from its app; else the one of the order's reference (its id) in the app of the current mode.
        $read = $this->readOrderPayment($orderCommon);

        if ($read['inactive']) {
            $message = $event->getArgument('message');
            $message['payment_nodownload'] = $this->buildServiceUnavailableCard();
            $event->setArgument('message', $message);

            return;
        }

        // A lookup that is not certain (none found, a status this version does not know, a failure) acts on nothing, and the
        // card shows the order as it is.
        $payment  = $read['payment'];
        $decision = ['status' => (int) $orderCommon->status_id, 'state' => '', 'ours' => false];

        if ($payment !== null && self::paymentStateOf($payment) !== 'unknown') {
            // The fallback of the event, should it not have come: the payment applied as an event would apply it, though only
            // where it has ended ($terminalOnly), so the return never moves an order back to pending.
            $applied  = $this->applyPayment($orderId, $payment, $read['appId'], $read['mode'], 'CatchProviderReturn', true);
            $decision = [
                'status' => $applied['status'] > 0 ? $applied['status'] : $decision['status'],
                'state'  => $applied['ours'] ? $applied['state'] : '',
                'ours'   => $applied['ours'],
            ];
        }

        // The card renders what the decision made with the order's row locked left: the order's status, and the payment's
        // state where the payment was taken as the order's. Its Continue link too: a payment still open to pay, of an order
        // that awaits it, in the app the store takes payments in now, is paid on (the pay action gives it a new session).
        $cardState   = $this->cardState($decision['status'], $decision['state']);
        $isOpen      = $decision['ours'] && $decision['state'] === 'pending' && in_array($payment['status'] ?? null, ['created', 'pending'], true)
            && in_array($decision['status'], $this->awaitingStatuses(), true) && $read['mode'] === ($this->isSandboxMode() ? 'sandbox' : 'live');
        $proof       = $isOpen ? $this->makeOrderProof($orderCommon) : '';
        $siteUrl     = $proof !== '' ? $this->siteUrl() : '';
        $continueUrl = $siteUrl !== '' ? $this->buildPayUrl($siteUrl, $orderId, $proof) : '';

        // The amount charged, in the currency charged: the payment's, where it was taken as the order's; else the order's total
        // in its own currency, as the pay action charges it. Never the amount in the shop's base currency.
        $charged = ($decision['ours'] ? self::moneyOf($payment['amount'] ?? null) : null)
            ?? self::orderCharge($orderCommon, $orderView->getItemProducts($orderId), $orderView->getItemTotal($orderId));

        $message = $event->getArgument('message');
        $message['payment_nodownload'] = $this->buildConfirmationCard(
            $orderId,
            $charged !== null ? CurrencyDecimals::display($charged[0]) : '',
            $charged[1] ?? self::orderCurrency($orderCommon),
            $date,
            $cardState,
            $continueUrl,
            $read['mode'] === 'sandbox'
        );
        $event->setArgument('message', $message);

        // Rehydrate the info session for the redirect to com_phocacart info view.
        $this->restoreInfoSessionForOrder($orderId, $message);
    }

    /**
     * The state the result page's card shows, from the order's status ($status) and the payment's state ($paymentState, ''
     * where the payment was not taken as the order's): a failed or cancelled order as its payment ended it (failed,
     * cancelled, refunded for a refund in whole, disputed for a lost dispute); one its payment did not end (captured, a part
     * refunded, an open dispute, held) was ended by hand, so cancelled, failed only where the failed status is its own;
     * with no payment read, as its status is. One that awaits its payment, received for an authorized payment, else
     * pending; one at any other status, the success one or any the shop gave a paid order since (shipped, say), paid, as
     * refunds and disputes take it.
     */
    private function cardState(int $status, string $paymentState): string
    {
        $failed    = (int) $this->params->get('order_status_failed', 3);
        $cancelled = (int) $this->params->get('order_status_cancelled', 3);

        if ($status === $failed || $status === $cancelled) {
            return match ($paymentState) {
                'failed', 'canceled', 'refunded' => $paymentState,
                'dispute_lost'                   => 'disputed',
                ''                               => $status === $failed ? 'failed' : 'canceled',
                default                          => $status === $failed && $failed !== $cancelled ? 'failed' : 'canceled',
            };
        }

        if (in_array($status, $this->awaitingStatuses(), true)) {
            return $paymentState === 'authorized' ? 'authorized' : 'pending';
        }

        return 'captured';
    }

    /**
     * The order's payment for the result page: ['payment' => the payment, or null where none was read for certain, 'appId'
     * and 'mode' => the app it was asked of ('' where none), 'inactive' => whether that app is inactive]. The payment noted
     * on the order is read by its id from its app; an order with none noted, by its reference in the app of the current
     * mode. A payment is the order's only where its id and reference are the order's, with a status and a revision.
     */
    private function readOrderPayment(object $orderCommon): array
    {
        $read       = ['payment' => null, 'appId' => '', 'mode' => '', 'inactive' => false];
        $connection = ConnectionStore::load();

        if ($connection === [] || !$this->isPaymenthoodOrder($orderCommon)) {
            return $read;
        }

        $orderId                    = (int) $orderCommon->id;
        [$recordedId, $recordedApp] = self::recordedPayment($orderCommon);
        $mode                       = $recordedId !== '' ? self::appMode($connection, $recordedApp) : ($this->isSandboxMode() ? 'sandbox' : 'live');

        if ($mode === null || ($recordedId !== '' && !self::isPaymentId($recordedId))) {
            $this->log('Result page: the payment noted on the order is of no app of the connection. orderId=' . $orderId, Log::WARNING);

            return $read;
        }

        $read['appId'] = $connection[$mode . '_app_id'];
        $read['mode']  = $mode;
        $token         = $connection[$mode . '_token'];

        [$code, $payment] = $recordedId !== ''
            ? $this->readPayment($read['appId'], $token, $recordedId)
            : $this->findPaymentByReference($read['appId'], $token, $orderId);

        if (ApiClient::isAppInactive($code, $payment)) {
            $this->log('Result page: the app is inactive (project expired). orderId=' . $orderId, Log::WARNING);
            $read['inactive'] = true;

            return $read;
        }

        if ($recordedId !== '' && $code !== 200 && $code !== 0) {
            $this->log('Result page: the order\'s payment could not be read. ' . ApiClient::describe($code, $payment, $this->allSecrets()) . ' orderId=' . $orderId, Log::WARNING);
        }

        $isOrders = $code === 200 && is_array($payment) && self::isPaymentId($payment['paymentId'] ?? null)
            && ($recordedId === '' || $payment['paymentId'] === $recordedId)
            && ($payment['referenceId'] ?? null) === (string) $orderId
            && self::readProblem($payment, $payment['paymentId']) === '';

        $read['payment'] = $isOrders ? $payment : null;

        return $read;
    }

    /**
     * Builds the HTML for the payment confirmation card: the amount charged and its currency ($amount, '' where none is
     * known), the state cardState() gave, the Continue link where there is one, and the Sandbox badge where the payment was
     * read from the sandbox app ($isSandbox).
     */
    private function buildConfirmationCard(int $orderId, string $amount, string $currency, string $date, string $paymentState, string $continueUrl, bool $isSandbox): string
    {
        // A symbol only where the currency has a well-known one: the code is written below the amount all the same.
        $currencySymbol = match ($currency) {
            'USD'   => '$',
            'EUR'   => '&euro;',
            'GBP'   => '&pound;',
            'JPY'   => '&yen;',
            default => '',
        };
        $amount   = htmlspecialchars($amount, ENT_QUOTES, 'UTF-8');
        $currency = htmlspecialchars($currency, ENT_QUOTES, 'UTF-8');
        $date     = htmlspecialchars($date, ENT_QUOTES, 'UTF-8');

        // The card's variant, by the state cardState() gives: captured (success), refunded, failed / canceled / disputed
        // (failed), authorized (received), anything else = Pending
        $isConfirmed = ($paymentState === 'captured');
        $isFailed    = in_array($paymentState, ['failed', 'canceled', 'disputed'], true);

        if ($paymentState === 'refunded') {
            $headerTitle = 'Payment Refunded';
            $headerSub   = 'The payment was refunded';
            $headerIcon  = '<polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/>';
            $badgeBg     = 'background:#475569';
            $badgeText   = 'Refunded';
            $dotColor    = '#cbd5e1';
        } elseif ($paymentState === 'authorized') {
            $headerTitle = 'Payment Received';
            $headerSub   = 'Your payment was received and awaits confirmation';
            $headerIcon  = '<polyline points="20 6 9 17 4 12"/>';
            $badgeBg     = 'background:#0284c7';
            $badgeText   = 'Received';
            $dotColor    = '#bae6fd';
        } elseif ($isConfirmed) {
            $headerTitle = 'Payment Successful';
            $headerSub   = 'Your transaction has been completed';
            $headerIcon  = '<polyline points="20 6 9 17 4 12"/>';
            $badgeBg     = 'background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 100%)';
            $badgeText   = 'Confirmed';
            $dotColor    = '#34d399';
        } elseif ($isFailed) {
            $headerTitle = $paymentState === 'canceled' ? 'Payment Cancelled' : 'Payment Failed';
            $headerSub   = $paymentState === 'canceled' ? 'The payment was cancelled' : 'Your transaction could not be completed';
            $headerIcon  = '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>';
            $badgeBg     = 'background:#dc2626';
            $badgeText   = $paymentState === 'canceled' ? 'Cancelled' : 'Failed';
            $dotColor    = '#fca5a5';
        } else {
            $headerTitle = 'Payment Pending';
            $headerSub   = 'Your payment is awaiting confirmation';
            $headerIcon  = '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>';
            $badgeBg     = 'background:#f59e0b';
            $badgeText   = 'Pending';
            $dotColor    = '#fde68a';
        }

        // "Continue Payment" button while the payment is still open to pay
        $continueBtn = '';
        if (!$isConfirmed && $continueUrl !== '') {
            $safeHref    = htmlspecialchars($continueUrl, ENT_QUOTES, 'UTF-8');
            $continueBtn = '<a href="' . $safeHref . '" class="phrc-continue">Continue Payment &rarr;</a>';
        }

        $sandboxHtml = $isSandbox
            ? '<div class="phrc-sandbox"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4"/><path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636-2.87L13.637 3.59a1.914 1.914 0 0 0-3.274 0z"/><path d="M12 17h.01"/></svg>Sandbox</div>'
            : '';

        return <<<HTML
<style>
.alert:has(.phrc){background:none!important;border:none!important;box-shadow:none!important;padding:0!important;margin:0!important;color:inherit!important}
.phrc{max-width:560px;margin:0 auto;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#fff;border-radius:24px;border:1.5px solid #e2e8f0;overflow:hidden;text-align:center}
.phrc-top{padding:40px 32px 28px;background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 100%)}
.phrc-check{width:64px;height:64px;background:rgba(255,255,255,.15);border:2px solid rgba(255,255,255,.3);border-radius:50%;display:inline-flex;align-items:center;justify-content:center;margin-bottom:16px;backdrop-filter:blur(4px)}
.phrc-check svg{width:32px;height:32px;stroke:#fff;fill:none}
.phrc-h{font-size:22px;font-weight:700;color:#fff;margin:0;letter-spacing:-.3px}
.phrc-sub{font-size:15px;color:rgba(255,255,255,.7);margin:8px 0 0;font-weight:400}
.phrc-body{padding:32px 32px 28px}
.phrc-amt{font-size:38px;font-weight:800;color:#111827;margin:0 0 4px;letter-spacing:-.5px}
.phrc-cur{font-size:13px;color:#6b7280;text-transform:uppercase;letter-spacing:1px;font-weight:600;margin-bottom:24px}
.phrc-rows{border-top:1px solid #f1f5f9;padding-top:20px}
.phrc-row{display:flex;justify-content:space-between;align-items:center;padding:12px 0;border-bottom:1px solid #f8fafc}
.phrc-row:last-child{border-bottom:none}
.phrc-lbl{font-size:14px;color:#94a3b8;font-weight:500}
.phrc-val{font-size:15px;color:#1e293b;font-weight:600}
.phrc-badge{display:inline-flex;align-items:center;gap:6px;margin-top:20px;{$badgeBg};color:#fff;font-size:14px;font-weight:600;padding:10px 20px;border-radius:20px}
.phrc-dot{width:8px;height:8px;background:{$dotColor};border-radius:50%;animation:phrc-p 2s infinite}
@keyframes phrc-p{0%,100%{opacity:1}50%{opacity:.3}}
.phrc-continue{display:inline-flex;align-items:center;justify-content:center;margin-top:20px;padding:14px 28px;border-radius:14px;background:linear-gradient(135deg,#1d4ed8 0%,#0f172a 100%);color:#fff;font-size:15px;font-weight:700;text-decoration:none;letter-spacing:-.01em;transition:opacity .15s,transform .1s}
.phrc-continue:hover{opacity:.92;transform:translateY(-1px)}
.phrc-sandbox{display:inline-flex;align-items:center;gap:4px;margin-top:12px;padding:4px 10px;border-radius:6px;background:rgba(251,191,36,.15);border:1px solid rgba(251,191,36,.4);color:#b45309;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase}
.phrc-sandbox svg{width:12px;height:12px;flex-shrink:0}
</style>
<div class="phrc">
  <div class="phrc-top">
    <div class="phrc-check"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">{$headerIcon}</svg></div>
    <h3 class="phrc-h">{$headerTitle}</h3>
    <p class="phrc-sub">{$headerSub}</p>
  </div>
  <div class="phrc-body">
    <p class="phrc-amt">{$currencySymbol}{$amount}</p>
    <p class="phrc-cur">{$currency}</p>
    <div class="phrc-rows">
      <div class="phrc-row"><span class="phrc-lbl">Order ID</span><span class="phrc-val">{$sandboxHtml} #{$orderId}</span></div>
      <div class="phrc-row"><span class="phrc-lbl">Date</span><span class="phrc-val">{$date}</span></div>
      <div class="phrc-row"><span class="phrc-lbl">Payment Method</span><span class="phrc-val">PaymentHood</span></div>
    </div>
    <div class="phrc-badge"><span class="phrc-dot"></span>{$badgeText}</div>
    {$continueBtn}
  </div>
</div>
HTML;
    }

    /**
     * Builds the HTML card shown when the payment service is unavailable: the app inactive, or ($noGateway) no gateway of
     * it takes the order's currency, which no wait mends, so the card says so and not "temporarily".
     */
    private function buildServiceUnavailableCard(bool $noGateway = false): string
    {
        if ($noGateway) {
            return str_replace(
                ['<h3>Service Unavailable</h3>', 'Payment service is temporarily offline',
                    'Payment service is temporarily unavailable.<br>Please contact the store administrator.',
                    'We apologize for the inconvenience. Please try again later.'],
                ['<h3>Payment could not be started</h3>', 'No charge has been made to your account',
                    'This store can\'t take payments in this currency right now.<br>Please contact the store.',
                    'Your order is kept, and the store can help you pay it.'],
                $this->buildServiceUnavailableCard()
            );
        }

        return <<<'HTML'
<style>
.alert:has(.phrc-unavail){background:none!important;border:none!important;box-shadow:none!important;padding:0!important;margin:0!important;color:inherit!important}
.phrc-unavail{max-width:560px;margin:0 auto;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#fff;border-radius:24px;border:1.5px solid #e2e8f0;overflow:hidden;text-align:center}
.phrc-unavail-top{padding:40px 32px 28px;background:linear-gradient(135deg,#7f1d1d 0%,#991b1b 100%)}
.phrc-unavail-icon{width:64px;height:64px;background:rgba(255,255,255,.15);border:2px solid rgba(255,255,255,.3);border-radius:50%;display:inline-flex;align-items:center;justify-content:center;margin-bottom:16px;backdrop-filter:blur(4px)}
.phrc-unavail-icon svg{width:32px;height:32px;stroke:#fff;fill:none}
.phrc-unavail h3{font-size:22px;font-weight:700;color:#fff;margin:0;letter-spacing:-.3px}
.phrc-unavail .phrc-unavail-sub{font-size:15px;color:rgba(255,255,255,.7);margin:8px 0 0;font-weight:400}
.phrc-unavail-body{padding:32px 32px 28px}
.phrc-unavail-msg{font-size:16px;color:#1e293b;font-weight:500;line-height:1.6;margin:0 0 16px}
.phrc-unavail-hint{font-size:14px;color:#64748b;margin:0}
</style>
<div class="phrc-unavail">
  <div class="phrc-unavail-top">
    <div class="phrc-unavail-icon"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg></div>
    <h3>Service Unavailable</h3>
    <p class="phrc-unavail-sub">Payment service is temporarily offline</p>
  </div>
  <div class="phrc-unavail-body">
    <p class="phrc-unavail-msg">Payment service is temporarily unavailable.<br>Please contact the store administrator.</p>
    <p class="phrc-unavail-hint">We apologize for the inconvenience. Please try again later.</p>
  </div>
</div>
HTML;
    }

    // -----------------------------------------------------------------------
    // onPCPonPaymentWebhook  (server-to-server IPN)
    // -----------------------------------------------------------------------

    /**
     * Handles an event of the merchant API v2, which PaymentHood posts to the shop's events address (eventsUrl()): a
     * CloudEvent of a payment's change, which names the payment alone. It fires independently of the buyer's session.
     *
     * An event is taken only with the webhook token of one of the shop's two apps (its Authorization header), then the
     * Standard Webhooks signature of its raw body made with the signing secret of that app's shop, and it must name that
     * app as its source. The payment is then read back from that app, its id and its reference checked, and applied to the
     * order its reference names (applyPayment()). The answer is 2xx for an event taken whole, or one the shop will never
     * take (logged as skipped); 400 or 401 for one malformed or not authenticated; and 5xx for one that may be taken later:
     * PaymentHood sends an event again until it gets a 2xx (a live shop's for 10 days, after which it shows as failed in
     * PaymentHood's console, whose Send all now sends the shop's failed events again).
     */
    public function onPCPonPaymentWebhook(Event $event): void
    {
        $eventData = $event->getArgument('eventData');

        if (!isset($eventData['pluginname']) || $eventData['pluginname'] !== $this->getPluginName()) {
            return;
        }

        $this->log('Webhook received.');

        try {
            $connection = ConnectionStore::load(true);
        } catch (\RuntimeException $e) {
            // The shop cannot tell now whether the event is its own: the event comes again.
            http_response_code(500);
            $this->log('Webhook not taken — the stored connection could not be read: ' . ApiClient::redact($e->getMessage(), []), Log::ERROR);

            return;
        }

        $mode = $this->getWebhookMode($connection);

        if ($mode === null) {
            http_response_code(401);
            $this->log('Webhook rejected — invalid token.', Log::WARNING);

            return;
        }

        // The raw body: the signature is of these very bytes, and nothing of the event is read before it is checked.
        $rawBody = (string) file_get_contents('php://input');

        if (!$this->isWebhookSigned($rawBody, $connection[$mode . '_webhook_signing_secret'], $mode)) {
            http_response_code(401);

            return;
        }

        $appId      = $connection[$mode . '_app_id'];
        $token      = $connection[$mode . '_token'];
        $cloudEvent = json_decode($rawBody, true);
        $type       = is_array($cloudEvent) ? ($cloudEvent['type'] ?? null) : null;

        if (!is_array($cloudEvent) || ($cloudEvent['source'] ?? null) !== '/v2/apps/' . $appId) {
            http_response_code(400);
            $this->log('Webhook rejected — not an event of the ' . $mode . ' app ' . $appId . ', whose token and signature it carries. Nothing of any order was read or changed.', Log::WARNING);

            return;
        }

        if (!is_string($type) || trim($type) === '') {
            http_response_code(400);
            $this->log('Webhook rejected — the event has no type.', Log::WARNING);

            return;
        }

        // A test event (the console's, or one asked for) shows that the address works; another type is one this version
        // does not handle, which the developer page says to skip, as more kinds may come.
        if ($type !== 'payment.updated') {
            http_response_code(200);
            $this->log('Webhook: ' . ($type === 'test' ? 'a test event' : 'an event of a type this version does not handle') . ' of the ' . $mode . ' app. Nothing was changed.');
            echo json_encode(['received' => true]);

            return;
        }

        $paymentId = $cloudEvent['data']['paymentId'] ?? null;

        if (!self::isPaymentId($paymentId)) {
            http_response_code(400);
            $this->log('Webhook rejected — the event names no payment.', Log::WARNING);

            return;
        }

        // The payment as PaymentHood holds it now, read with a short wait and before the order is locked: an event tells
        // that it changed, and the payment what it is. The event's own id is not logged before the read gives it back.
        [$code, $payment] = $this->readPayment($appId, $token, $paymentId);

        // An event the shop will never take is answered 200 all the same, and logged: PaymentHood sends a refused one again
        // (a live shop's for 10 days). A payment that is not the shop's is one.
        if ($code === 404) {
            http_response_code(200);
            $this->log('Webhook skipped — the payment the event names is not the shop\'s: nothing changes.', Log::WARNING);
            echo json_encode(['received' => true, 'skipped' => true]);

            return;
        }

        if ($code !== 200 || !is_array($payment)) {
            // An inactive app, or another failure, may pass: the event comes again.
            http_response_code(ApiClient::isAppInactive($code, $payment) ? 503 : 502);
            $this->log('Webhook: the payment the event names could not be read. ' . ApiClient::describe($code, $payment, $this->allSecrets()), Log::ERROR);

            return;
        }

        // The answer must be the payment the event named, with a status and a revision: else it is no answer to act on.
        $problem = self::readProblem($payment, $paymentId);

        if ($problem !== '') {
            http_response_code(502);
            $this->log('Webhook: the read answered ' . $problem . ': nothing changes.', Log::ERROR);

            return;
        }

        // The order is the payment's reference: the order's id, as the pay action made the payment.
        $referenceId = $payment['referenceId'] ?? null;

        if (!is_string($referenceId) || preg_match('/^[1-9][0-9]{0,8}$/D', $referenceId) !== 1) {
            http_response_code(200);
            $this->log('Webhook skipped — the payment\'s reference names no order of the shop: nothing changes. paymentId=' . $payment['paymentId'], Log::WARNING);
            echo json_encode(['received' => true, 'skipped' => true]);

            return;
        }

        $orderId  = (int) $referenceId;
        $decision = $this->applyPayment($orderId, $payment, $appId, $mode, 'Webhook process');

        // A failure was taken back whole, and is made whole when the event comes again. Every other end is the event's
        // last: one never to be taken (no such order, another payment method, another payment) is answered 200 too, logged.
        if ($decision['result'] === 'failed') {
            http_response_code(500);

            return;
        }

        http_response_code(200);
        echo json_encode(match ($decision['result']) {
            'changed' => ['received' => true, 'order_id' => $orderId, 'new_status' => $decision['status']],
            'noted'   => ['received' => true, 'order_id' => $orderId, 'noted' => true],
            default   => ['received' => true, 'order_id' => $orderId, 'skipped' => true],
        });
    }

    /**
     * What is wrong with a payment as read, to be taken as the one named $paymentId: '' where nothing is; else it is
     * another payment, or has no status, or no revision (v2 writes one in digits, its change time in ticks).
     */
    private static function readProblem(array $payment, string $paymentId): string
    {
        return match (true) {
            ($payment['paymentId'] ?? null) !== $paymentId => 'another payment',
            !is_string($payment['status'] ?? null)         => 'a payment without a status',
            !is_string($payment['revision'] ?? null) || preg_match('/^[0-9]{1,30}$/D', $payment['revision']) !== 1
                => 'a payment without a revision in digits',
            default                                        => '',
        };
    }

    /**
     * The app ('live' or 'sandbox') whose webhook token the request carries as "Authorization: Bearer ...", or null. Each
     * app's token is compared, in constant time.
     */
    private function getWebhookMode(array $connection): ?string
    {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';

        // Also try getallheaders() for servers that don't populate $_SERVER
        if ($authHeader === '' && function_exists('getallheaders')) {
            $headers    = getallheaders();
            $authHeader = (string) ($headers['Authorization'] ?? $headers['authorization'] ?? '');
        }

        $receivedToken = stripos($authHeader, 'Bearer ') === 0 ? substr($authHeader, 7) : '';
        $mode          = null;

        foreach (['live', 'sandbox'] as $candidate) {
            $token = $connection[$candidate . '_webhook_secret'] ?? '';

            if ($token !== '' && $receivedToken !== '' && hash_equals($token, $receivedToken)) {
                $mode = $candidate;
            }
        }

        return $mode;
    }

    /**
     * Whether the event carries the Standard Webhooks signature of its raw body, made with the signing secret of the app's
     * shop (WebhookSignature). A refusal is one line in the log with the reason, and for an event signed outside the window
     * the clocks' difference: never the secret, a header's value or the body.
     */
    private function isWebhookSigned(string $rawBody, string $signingSecret, string $mode): bool
    {
        $headers         = function_exists('getallheaders') ? getallheaders() : [];
        $headers         = is_array($headers) ? $headers : [];
        $clockDifference = null;

        $result = WebhookSignature::verify(
            WebhookSignature::header('webhook-id', $_SERVER, $headers),
            WebhookSignature::header('webhook-timestamp', $_SERVER, $headers),
            WebhookSignature::header('webhook-signature', $_SERVER, $headers),
            $rawBody,
            $signingSecret,
            time(),
            $clockDifference
        );

        if ($result === 'valid') {
            return true;
        }

        $message = 'Webhook rejected — invalid signature (' . $result . '). Nothing of any order was read or changed.';

        if ($result === 'outside_window') {
            $message .= ' The shop\'s clock minus the time it was signed at is ' . $clockDifference . ' seconds, and may be '
                . WebhookSignature::TOLERANCE_SECONDS . ' either way: check the shop\'s clock.';
        }

        if ($result === 'mismatch') {
            $message .= ' If the signing secret of the ' . $mode . ' app\'s shop was rotated at the PaymentHood console, every event is refused'
                . ' until the shop is connected again (Connect to another project, and choose the same project), which fetches the new one.';
        }

        $this->log($message, Log::WARNING);

        return false;
    }

    // -----------------------------------------------------------------------
    // onPCPafterCancelPayment
    // -----------------------------------------------------------------------

    /**
     * Called when the buyer cancels payment at the gateway and returns via cancel_url.
     */
    public function onPCPafterCancelPayment(Event $event): void
    {
        $eventData = $event->getArgument('eventData');

        if (!isset($eventData['pluginname']) || $eventData['pluginname'] !== $this->getPluginName()) {
            return;
        }

        $messageId = $event->getArgument('messageId');

        $this->log('Payment cancelled by buyer. messageId=' . $messageId);

        $message = [];
        $event->setArgument('message', $message);
    }

    // -----------------------------------------------------------------------
    // onPCPonDisplayPaymentPos
    // -----------------------------------------------------------------------

    /**
     * Renders POS (Point-of-Sale) payment UI when used from the back-end POS view.
     */
    public function onPCPonDisplayPaymentPos(Event $event): void
    {
        $eventData = $event->getArgument('eventData');

        if (!isset($eventData['pluginname']) || $eventData['pluginname'] !== $this->getPluginName()) {
            return;
        }

        $output  = $event->getArgument('output');
        $output .= '<p class="alert alert-info">' . Text::_('PLG_PCP_PAYMENTHOOD_POS_NOTICE') . '</p>';
        $event->setArgument('output', $output);
    }

    // -----------------------------------------------------------------------
    // onAjaxPaymenthood  (com_ajax: the checkout's public actions)
    // -----------------------------------------------------------------------

    /**
     * Called by Joomla's com_ajax for the two actions the checkout needs. Both are
     * public: a buyer's browser calls them, signed in or not.
     *
     * URL: index.php?option=com_ajax&plugin=paymenthood&group=pcp&format=raw&shop=phocacart&action=...
     *
     * action=checkoutmethods — the available checkout methods as JSON
     * action=pay             — makes the order's payment and sends the buyer to its checkout
     *
     * Nothing here starts, completes or changes the shop's connection to a project.
     * That is onAjaxPaymenthoodPhocacart(), an event of its own behind an administrator gate.
     */
    public function onAjaxPaymenthood(Event $event): void
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        $group = $input->getCmd('group', '');
        if ($group !== '' && $group !== 'pcp') {
            return;
        }

        // Shop isolation: both this plugin (group=pcp) and the J2Commerce PaymentHood plugin
        // (group=j2commerce) register onAjaxPaymenthood. Joomla's system/j2commerce plugin
        // imports all j2commerce plugins on every request, so J2Commerce's handler fires here
        // too. When the 'shop' discriminator is present and names a different shop, return
        // immediately so only the correct plugin processes the request.
        $shop = $input->getString('shop', '');
        if ($shop !== '' && $shop !== 'phocacart') {
            return;
        }

        $action = $input->getCmd('action', '');
        if (in_array($action, ['checkoutmethods', 'pay'], true) && $shop !== 'phocacart') {
            $this->log('Ignoring AJAX action without phocacart shop discriminator. action=' . $action, Log::WARNING);
            return;
        }

        // Public endpoint: return checkout methods as JSON (no CSRF needed — read-only API call)
        if ($action === 'checkoutmethods') {
            $this->handleAjaxCheckoutMethods();
        }

        // Pay action: make the payment on demand and redirect to PaymentHood's checkout
        if ($action === 'pay') {
            $this->handleAjaxPay();
        }
    }

    // -----------------------------------------------------------------------
    // onAjaxPaymenthoodPhocacart  (com_ajax: connect the shop to a project — administrators only)
    // -----------------------------------------------------------------------

    /**
     * Connects the shop to a PaymentHood project, or disconnects it.
     *
     * URL: administrator/index.php?option=com_ajax&group=pcp&plugin=paymenthoodphocacart&format=raw&action=...
     *
     * action=connect       — POST with Joomla's form token: starts a connect and sends the admin to the console
     * action=connectreturn — GET: the one callback, where the console sends the admin back
     * action=disconnect    — POST with Joomla's form token: retires the shop's keys at PaymentHood and removes the stored connection
     *
     * The event is this plugin's alone. onAjaxPaymenthood is public (the checkout calls it) and
     * the J2Commerce PaymentHood plugin answers it too, so no connect goes through it.
     *
     * com_ajax serves guests, on the site and in the administrator alike, so nothing here counts
     * on Joomla to keep a visitor out: getConnectAdmin() is the gate, and it comes before all else.
     */
    public function onAjaxPaymenthoodPhocacart(Event $event): void
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        if ($input->getCmd('group', '') !== 'pcp') {
            return;
        }

        $action = $input->getCmd('action', '');

        if (!in_array($action, ['connect', 'connectreturn', 'disconnect'], true)) {
            return;
        }

        $this->loadLanguage();

        $user = $this->getConnectAdmin();

        if ($user === null) {
            $this->log('Connect: request refused, not an administrator who may edit plugins. action=' . $action, Log::WARNING);
            $this->showConnectRefusal(Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_NOT_ALLOWED'));

            return;
        }

        if ($action === 'connectreturn') {
            // The console sends the browser here by a link, so there is no form token to ask for:
            // the state of the pending connect is what ties the return to this administrator.
            if ($input->getMethod() !== 'GET') {
                $this->log('Connect: return refused, not a GET request. userId=' . (int) $user->id, Log::WARNING);
                $this->finishConnect(Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RETURN'), 'error');

                return;
            }

            $this->handleAjaxConnectReturn($user);

            return;
        }

        // Starting a connect and disconnecting change the shop: a POST that carries Joomla's form token.
        if ($input->getMethod() !== 'POST' || !Session::checkToken('post')) {
            $this->log('Connect: request refused, the form token is missing or wrong. action=' . $action . ' userId=' . (int) $user->id, Log::WARNING);
            $this->finishConnect(Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        if ($action === 'connect') {
            $this->handleAjaxConnectStart($user);

            return;
        }

        $this->handleAjaxDisconnect($user);
    }

    /**
     * The gate of the connect actions: the user, when the request is an administrator's who may
     * edit this plugin, and null for everybody else.
     *
     * It asks what Joomla asks before it lets somebody save this plugin's settings: the
     * administrator application, a signed-in user who may sign in there (core.login.admin),
     * who may enter com_plugins (core.manage) and may edit a plugin (core.edit).
     */
    private function getConnectAdmin(): ?User
    {
        $app = Factory::getApplication();

        if (!$app->isClient('administrator')) {
            return null;
        }

        $user = $app->getIdentity();

        if (!$user instanceof User || $user->guest || (int) $user->id < 1) {
            return null;
        }

        if (
            !$user->authorise('core.login.admin')
            || !$user->authorise('core.manage', 'com_plugins')
            || !$user->authorise('core.edit', 'com_plugins')
        ) {
            return null;
        }

        return $user;
    }

    /**
     * Starts a connect: makes the state and the code verifier, keeps them in the administrator's
     * session as the pending connect, and sends the browser to the console with the challenge.
     */
    private function handleAjaxConnectStart(User $user): void
    {
        $app = Factory::getApplication();

        // Uri::base() is $live_site of configuration.php when that is set. Joomla has no other
        // configured site address: without it, this is the address the administrator is using now.
        $returnUrl = Uri::base() . self::CONNECT_AJAX_URL . '&action=connectreturn';

        if (!$this->isConnectReturnUrlAllowed($returnUrl)) {
            $this->log('Connect: not started, the administrator address is not https. userId=' . (int) $user->id, Log::WARNING);
            $this->finishConnect(Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_HTTPS_REQUIRED'), 'error');

            return;
        }

        $state         = bin2hex(random_bytes(32));
        $codeVerifier  = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        // One pending connect at a time: a new start replaces an older one. The verifier stays
        // here on the server, and leaves it only in the call that completes the connect. The site's
        // own address is this administrator's request's (Uri::root(), https as checked above), kept
        // for the connect to store: the callback's own request names none of it.
        $app->getSession()->set(self::PENDING_CONNECT_KEY, [
            'state'         => $state,
            'code_verifier' => $codeVerifier,
            'user_id'       => (int) $user->id,
            'created'       => time(),
            'site_url'      => Uri::root(),
        ]);

        $this->log('Connect: started. userId=' . (int) $user->id);

        // The shop's currency: where no gateway of the project's sandbox app takes it, the connect adds the Test provider in
        // it, so a test order works at once in any currency, as in USD.
        $currency = self::shopCurrency();
        $app->redirect(
            rtrim($this->paymenthood_panel_url, '/')
            . '/connect?returnUrl=' . urlencode($returnUrl . '&paymenthood_state=' . $state)
            . '&codeChallenge=' . $codeChallenge
            . '&apiVersion=' . self::API_VERSION
            . ($currency !== '' ? '&currency=' . $currency : '')
        );
    }

    /**
     * The return from the console, and the only place where a connection is stored.
     *
     * The checks come in the order of the protocol, and each one that fails ends the request with
     * nothing stored: the administrator gate (done by the caller), a pending connect of this
     * administrator that is not older than 15 minutes, its state, then the project id and the code.
     */
    private function handleAjaxConnectReturn(User $user): void
    {
        $app     = Factory::getApplication();
        $query   = $app->getInput()->get;
        $userId  = (int) $user->id;
        $pending = $app->getSession()->get(self::PENDING_CONNECT_KEY);

        if (
            !is_array($pending)
            || !is_string($pending['state'] ?? null) || $pending['state'] === ''
            || !is_string($pending['code_verifier'] ?? null) || $pending['code_verifier'] === ''
            || (int) ($pending['user_id'] ?? 0) !== $userId
        ) {
            $this->log('Connect: return refused, this administrator has no pending connect. userId=' . $userId, Log::WARNING);
            $this->finishConnect(Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_NOT_PENDING'), 'error');

            return;
        }

        $age = time() - (int) ($pending['created'] ?? 0);

        if ($age < 0 || $age > self::PENDING_CONNECT_LIFETIME) {
            $this->forgetPendingConnect();
            $this->log('Connect: return refused, the pending connect has expired. userId=' . $userId, Log::WARNING);
            $this->finishConnect(Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_EXPIRED'), 'error');

            return;
        }

        $state = $query->get('paymenthood_state', '', 'RAW');

        if (!is_string($state) || !hash_equals($pending['state'], $state)) {
            // The pending connect stays: an address that somebody else made must not be able to
            // end a connect that is on its way.
            $this->log('Connect: return refused, the state is not the pending connect\'s. userId=' . $userId, Log::WARNING);
            $this->finishConnect(Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_STATE_MISMATCH'), 'error');

            return;
        }

        // This return is the pending connect's own, and uses it up whatever comes next: the
        // verifier is read and the pending connect is gone before anything is sent to the server.
        $codeVerifier = $pending['code_verifier'];
        $siteUrl      = is_string($pending['site_url'] ?? null) ? $pending['site_url'] : '';
        $this->forgetPendingConnect();

        // The console's Cancel sends the browser back with error=access_denied and no code.
        if ($query->getCmd('error', '') !== '') {
            $this->log('Connect: not completed, cancelled at the console. userId=' . $userId);
            $this->finishConnect(Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_CANCELLED'), 'warning');

            return;
        }

        $projectId         = $query->get('projectId', '', 'RAW');
        $authorizationCode = $query->get('authorizationCode', '', 'RAW');

        // The code becomes a request header: nothing but visible ASCII goes into it.
        if (
            !is_string($projectId)
            || preg_match('/^[0-9a-fA-F]{8}-([0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}$/D', $projectId) !== 1
            || !is_string($authorizationCode)
            || preg_match('/^[\x21-\x7E]{1,8192}$/D', $authorizationCode) !== 1
        ) {
            $this->log('Connect: return refused, no valid project id and authorization code. userId=' . $userId, Log::WARNING);
            $this->finishConnect(Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RETURN'), 'error');

            return;
        }

        [$connection, $errorMessage] = $this->requestProjectConnection($projectId, $authorizationCode, $codeVerifier);

        if ($connection === []) {
            $this->finishConnect($errorMessage, 'error');

            return;
        }

        // The connection this one replaces, as stored right now, whole or not: no call is made between this reading and the
        // store below, so what is let go after the store is exactly what it replaced.
        $snapshot    = ConnectionStore::snapshot();
        $previous    = ConnectionStore::load();
        $sameProject = $previous !== [] && strcasecmp($previous['project_id'], $connection['project_id']) === 0;

        // The shop's own webhook tokens: PaymentHood sends one back as "Authorization: Bearer ..."
        // with every event. A token belongs to the app's shop it was made for. The same shop of the
        // same app keeps its token, so its events go on working while it is registered again;
        // any other gets a new one, and never a token of the project that was connected before.
        foreach (['live', 'sandbox'] as $mode) {
            $keepToken = $sameProject
                && $previous[$mode . '_app_id'] === $connection[$mode . '_app_id']
                && $previous[$mode . '_shop_id'] === $connection[$mode . '_shop_id']
                && $previous[$mode . '_webhook_secret'] !== '';

            $connection[$mode . '_webhook_secret'] = $keepToken
                ? $previous[$mode . '_webhook_secret']
                : bin2hex(random_bytes(32));
        }

        // The site's own address, as the administrator's request that started the connect gave it: the start of the events
        // address and of every address that carries an order's proof, so that no later request's host makes them. No app's
        // events are registered yet: checkout is offered for an app once they are.
        $connection['site_url']                  = $siteUrl;
        $connection['live_events_subscribed']    = '';
        $connection['sandbox_events_subscribed'] = '';

        // All of it at once, in place of all that was stored before. The sandbox setting is not
        // part of it and is not touched: a connect never switches a shop between sandbox and live.
        // A store that fails lets nothing go: the connection before stays, working.
        if (!ConnectionStore::save($connection)) {
            $this->log('Connect: the connection could not be stored. projectId=' . $connection['project_id'] . ' userId=' . $userId, Log::ERROR);
            $this->finishConnect(Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_SAVE_ERROR'), 'error');

            return;
        }

        $this->log(
            'Connect: completed. projectId=' . $connection['project_id']
            . ' liveAppId=' . $connection['live_app_id'] . ' liveShopId=' . $connection['live_shop_id']
            . ' sandboxAppId=' . $connection['sandbox_app_id'] . ' sandboxShopId=' . $connection['sandbox_shop_id']
            . ($previous !== [] && !$sameProject ? ' replacedProjectId=' . $previous['project_id'] : '')
            . ' userId=' . $userId
        );

        // The connection this one replaced, now that the new one is stored and before the new shops are told: its shops'
        // events end, where the new subscriptions will not replace them, and its keys retire, so that no key the shop no
        // longer holds stays valid. Whatever PaymentHood answers, the connect goes on; what it did not confirm is told.
        $releaseWarnings = $this->releaseConnection($snapshot, $connection);

        // Each app's shop is told where its events go, the shop's events address, and the webhook token they
        // carry there as "Authorization: Bearer {token}". After the connection is stored, so its first events
        // find their token; each app whose shop was told is noted as such, and only those are offered at checkout.
        $eventsUrl     = $this->eventsUrl();
        $notRegistered = [];

        foreach (['live', 'sandbox'] as $mode) {
            $registered = $this->siteUrl() !== '' && $this->setEventSubscription(
                $connection[$mode . '_app_id'],
                $connection[$mode . '_shop_id'],
                $connection[$mode . '_token'],
                [
                    'url'                          => $eventsUrl,
                    'authorizationHeaderScheme'    => 'Bearer',
                    'authorizationHeaderParameter' => $connection[$mode . '_webhook_secret'],
                ]
            );

            $connection[$mode . '_events_subscribed'] = $registered ? '1' : '';

            if (!$registered) {
                $notRegistered[] = Text::_($mode === 'live' ? 'PLG_PCP_PAYMENTHOOD_MODE_LIVE' : 'PLG_PCP_PAYMENTHOOD_MODE_SANDBOX');
            }
        }

        if (!ConnectionStore::save($connection)) {
            $this->log('Connect: which apps\' events are registered could not be stored. projectId=' . $connection['project_id'] . ' userId=' . $userId, Log::ERROR);
            $this->finishConnect(Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_SAVE_ERROR'), 'error', $releaseWarnings);

            return;
        }

        // An app whose events could not be registered is not offered at checkout until a reconnect: the connect says so as
        // an error, with no word of success.
        if ($notRegistered !== []) {
            $this->finishConnect(Text::sprintf('PLG_PCP_PAYMENTHOOD_CONNECT_WEBHOOK_WARNING', implode(', ', $notRegistered)), 'error', $releaseWarnings);

            return;
        }

        $message = Text::sprintf('PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS', $this->describeProject($connection));

        if ($previous !== [] && !$sameProject) {
            $message .= ' ' . Text::sprintf('PLG_PCP_PAYMENTHOOD_CONNECT_REPLACED', $this->describeProject($previous));
        }

        $this->finishConnect($message, 'message', $releaseWarnings);
    }

    /**
     * Removes the stored connection: the project id and name, both app ids, both shop ids, both API
     * keys, both webhook signing secrets and both webhook tokens, or the connection an earlier
     * version left. The plugin then takes no payments until the shop is connected again.
     *
     * First each app's shop stops its events and its key is retired at PaymentHood, so that the key is
     * valid nowhere once the shop forgets it; what PaymentHood did not confirm is named to the
     * administrator, with the shop's page at the console where it can be done by hand.
     *
     * All of it works from one reading of the connection, made at the start: the calls use its keys,
     * and the stored connection is removed only where it is still that one, so a connect that
     * another administrator completed meanwhile is kept.
     */
    private function handleAjaxDisconnect(User $user): void
    {
        $snapshot = ConnectionStore::snapshot();

        // A connect that is on its way ends with it.
        $this->forgetPendingConnect();

        // Best effort, as the shop is disconnected all the same, PaymentHood reached or not.
        $warnings = $this->releaseConnection($snapshot, []);

        switch (ConnectionStore::clearIfStill($snapshot)) {
            case ConnectionStore::KEPT_NEWER:
                $this->log('Disconnect: a connection stored meanwhile was kept. userId=' . (int) $user->id, Log::WARNING);
                $this->finishConnect(Text::_('PLG_PCP_PAYMENTHOOD_DISCONNECT_KEPT_NEWER'), 'warning', $warnings);

                return;

            case ConnectionStore::CLEAR_FAILED:
                $this->log('Disconnect: the stored connection could not be removed. userId=' . (int) $user->id, Log::ERROR);
                $this->finishConnect(Text::_('PLG_PCP_PAYMENTHOOD_DISCONNECT_ERROR'), 'error', $warnings);

                return;
        }

        $this->log('Disconnect: the stored connection was removed. projectId=' . self::logValue($snapshot['project_id'] ?? '') . ' userId=' . (int) $user->id);
        $this->finishConnect(Text::_('PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS'), 'message', $warnings);
    }

    /**
     * Lets go of the connection $old (what ConnectionStore::snapshot() read, whole or not) at PaymentHood while its keys are
     * still known: as the shop disconnects ($new is []), or once a connect has stored $new in its place.
     *
     * Every v2 key it holds is let go, whatever slot it sits in, by its own mode (ph_live_, ph_sandbox_); anything else is
     * sent nowhere. Each one's shop is asked to post its events no more, but for a shop that is $new's too, whose new
     * subscription replaces them (ending them would drop the events in between); then the key retires itself, but for a key
     * $new holds. Every check of a key comes before the first call. Best effort: what PaymentHood answers changes nothing else.
     *
     * @return string[] For the administrator, a warning of each end of events and each key PaymentHood did not confirm (HTML)
     */
    private function releaseConnection(array $old, array $new): array
    {
        $who      = $new === [] ? 'Disconnect: the ' : 'Connect: the replaced connection\'s ';
        $newKeys  = [$new['live_token'] ?? '', $new['sandbox_token'] ?? ''];
        $releases = [];

        foreach (['live', 'sandbox'] as $slot) {
            $key     = $old[$slot . '_token'] ?? '';
            $keyMode = str_starts_with($key, 'ph_live_') ? 'live' : (str_starts_with($key, 'ph_sandbox_') ? 'sandbox' : '');

            // The key becomes a request header: nothing but visible ASCII is sent.
            if ($keyMode === '' || preg_match('/^[\x21-\x7E]{1,8192}$/D', $key) !== 1) {
                continue;
            }

            $appId  = (string) ($old[$slot . '_app_id'] ?? '');
            $shopId = (string) ($old[$slot . '_shop_id'] ?? '');
            $appId  = preg_match('/^[^\x00-\x1F\x7F]{1,255}$/D', $appId) === 1 ? $appId : '';
            $shopId = preg_match('/^[0-9a-fA-F]{8}-([0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}$/D', $shopId) === 1 ? $shopId : '';

            $releases[] = [
                'key'      => $key,
                'appId'    => $appId,
                'shopId'   => $shopId,
                'label'    => Text::_($keyMode === 'live' ? 'PLG_PCP_PAYMENTHOOD_MODE_LIVE' : 'PLG_PCP_PAYMENTHOOD_MODE_SANDBOX'),
                'page'     => htmlspecialchars(
                    rtrim($this->paymenthood_panel_url, '/') . '/apps'
                    . ($appId !== '' && $shopId !== '' ? '/' . rawurlencode($appId) . '/shops/' . rawurlencode($shopId) : ''),
                    ENT_QUOTES,
                    'UTF-8'
                ),
                'keepShop' => $appId !== '' && $appId === ($new[$slot . '_app_id'] ?? '') && $shopId === ($new[$slot . '_shop_id'] ?? ''),
                'keepKey'  => in_array($key, $newKeys, true),
            ];
        }

        $canCall  = $releases === [] || ApiClient::hasNoRedirectTransport();
        $warnings = [];

        foreach ($releases as $release) {
            if (!$release['keepShop'] && !$this->endEvents($release['appId'], $release['shopId'], $release['key'], $who, $canCall)) {
                $warnings[] = Text::sprintf('PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED', $release['label'], $release['page']);
            }

            if (!$release['keepKey'] && !$this->retireShopKey($release['appId'], $release['key'], $who, $canCall)) {
                $warnings[] = Text::sprintf('PLG_PCP_PAYMENTHOOD_DISCONNECT_KEY_NOT_RETIRED', $release['label'], $release['page']);
            }
        }

        return $warnings;
    }

    /**
     * PUT /api/apps/{appId}/shops/{shopId}/event-subscription with no url, the shop's key as the Bearer: the shop's events are
     * posted no more. Only 200 confirms it. Not sent without the app's and the shop's ids, nor where the site has no
     * transport that keeps to "no redirect" ($canCall): the request carries the key. The log has the status and a reason of
     * the plugin's own, never the key nor a word of the answer or of a transport's error.
     */
    private function endEvents(string $appId, string $shopId, string $key, string $who, bool $canCall): bool
    {
        $line = $who . 'events of the shop ' . ($shopId !== '' ? $shopId : '(none)') . ' in app ' . ($appId !== '' ? $appId : '(none)');

        if ($appId === '' || $shopId === '' || !$canCall) {
            $reason = $appId === '' ? 'no_app_id' : ($shopId === '' ? 'no_shop_id' : 'no_safe_transport');
            $this->log($line . ' were not confirmed stopped. reason=' . $reason . ' HTTP=none', Log::WARNING);

            return false;
        }

        try {
            [$code] = ApiClient::send('PUT', $this->eventSubscriptionUrl($appId, $shopId), $key, ['url' => null], self::RELEASE_TIMEOUT);
        } catch (\Throwable $e) {
            $this->log($line . ' were not confirmed stopped. reason=unreachable HTTP=none', Log::WARNING);

            return false;
        }

        if ($code === 200) {
            $this->log($line . ' were stopped. reason=stopped HTTP=200');

            return true;
        }

        $this->log($line . ' were not confirmed stopped. reason=' . self::failureReason($code) . ' HTTP=' . $code, Log::WARNING);

        return false;
    }

    /**
     * DELETE /api/shop-keys/current — the shop's key, sent as the Bearer, retires itself at PaymentHood. Whether it is
     * retired: only 204 says so (now, or before); a refusal, no answer or any other status is taken as not retired. Not sent
     * where the site has no transport that keeps to "no redirect" ($canCall): the request carries the key. The log has the
     * status and a reason of the plugin's own, never the key nor a word of the answer or of a transport's error.
     */
    private function retireShopKey(string $appId, string $key, string $who, bool $canCall): bool
    {
        $line = $who . 'key of app ' . ($appId !== '' ? $appId : '(none)');

        if (!$canCall) {
            $this->log($line . ' was not retired at PaymentHood. reason=no_safe_transport HTTP=none', Log::WARNING);

            return false;
        }

        try {
            [$code] = ApiClient::send('DELETE', $this->consoleApiUrl('/shop-keys/current'), $key, null, self::RELEASE_TIMEOUT);
        } catch (\Throwable $e) {
            $this->log($line . ' was not retired at PaymentHood. reason=unreachable HTTP=none', Log::WARNING);

            return false;
        }

        if ($code === 204) {
            $this->log($line . ' was retired at PaymentHood. reason=retired HTTP=204');

            return true;
        }

        $this->log($line . ' was not retired at PaymentHood. reason=' . self::failureReason($code) . ' HTTP=' . $code, Log::WARNING);

        return false;
    }

    /** The log's reason for an answer that is not the one asked for. */
    private static function failureReason(int $code): string
    {
        if ($code >= 300 && $code < 400) {
            return 'redirect';
        }

        return $code === 401 || $code === 403 ? 'refused' : 'unexpected_status';
    }

    /** A stored value as a log line may hold it: on one line, '(none)' where it is empty. */
    private static function logValue(string $value): string
    {
        return $value === '' ? '(none)' : (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
    }

    /**
     * POST /api/projects/{projectId}/connections — trades the console's code and the verifier of
     * this connect for the project and, in each of its two apps, the shop's key of the merchant API v2.
     *
     * @return array{0: array, 1: string}  [connection, error message]; the connection is [] when there is a message
     */
    private function requestProjectConnection(string $projectId, string $authorizationCode, string $codeVerifier): array
    {
        $apiUrl = $this->consoleApiUrl('/projects/' . rawurlencode($projectId) . '/connections');

        try {
            [$httpCode, $answer] = ApiClient::send('POST', $apiUrl, $authorizationCode, [
                'codeVerifier' => $codeVerifier,
                'apiVersion'   => self::API_VERSION,
            ]);
        } catch (\Throwable $e) {
            // A transport's message names the host at most. The code and the verifier are cut out all the same, and the
            // project id the return named is not logged: it is the request's, until the console's answer confirms it.
            $this->log(
                'Connect: the project API could not be reached. error='
                . ApiClient::redact(get_class($e) . ': ' . $e->getMessage(), $this->allSecrets([$authorizationCode, $codeVerifier, $projectId])),
                Log::ERROR
            );

            return [[], Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_API_UNREACHABLE')];
        }

        // The answer's body is never logged: on success it holds the API keys.
        if ($httpCode !== 200) {
            $this->log('Connect: the project API refused. HTTP=' . $httpCode, Log::ERROR);

            if ($httpCode === 401) {
                return [[], Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_CODE_EXPIRED')];
            }

            if ($httpCode === 403) {
                return [[], Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_REFUSED')];
            }

            if ($httpCode === 400 && is_array($answer)) {
                $typeName = $answer['typeName'] ?? $answer['TypeName'] ?? '';

                if (is_string($typeName) && str_ends_with($typeName, 'ProjectClosedException')) {
                    return [[], Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_PROJECT_CLOSED')];
                }
            }

            return [[], Text::sprintf('PLG_PCP_PAYMENTHOOD_CONNECT_API_ERROR', $httpCode)];
        }

        $connection = $this->readProjectConnection($answer, $projectId);

        if ($connection === []) {
            $this->log('Connect: the project API\'s answer is not the expected one.', Log::ERROR);

            return [[], Text::_('PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE')];
        }

        return [$connection, ''];
    }

    /**
     * The connection in the project API's answer, or [] when the answer is not a whole one: the project that was asked
     * for, with exactly one live app and one sandbox app, each with its id, the id of the shop the store joined in it, the
     * shop's key of the merchant API v2 (ph_live_... for the live app, ph_sandbox_... for the sandbox app) and the shop's
     * webhook signing secret. A part of an answer is never taken.
     *
     * @param mixed $data The answer, decoded
     */
    private function readProjectConnection($data, string $projectId): array
    {
        if (
            !is_array($data)
            || !is_string($data['projectId'] ?? null)
            || strcasecmp($data['projectId'], $projectId) !== 0
            || !is_array($data['apps'] ?? null)
            || count($data['apps']) !== 2
        ) {
            return [];
        }

        $connection = [
            'project_id'   => $data['projectId'],
            'project_name' => is_string($data['projectName'] ?? null) ? $data['projectName'] : '',
        ];

        foreach ($data['apps'] as $app) {
            if (!is_array($app) || !is_bool($app['isSandbox'] ?? null)) {
                return [];
            }

            $mode          = $app['isSandbox'] ? 'sandbox' : 'live';
            $appId         = $app['appId'] ?? null;
            $shopId        = $app['shopId'] ?? null;
            $key           = $app['apiKey'] ?? null;
            $signingSecret = $app['webhookSigningSecret'] ?? null;

            // Refused: two apps of one kind, or a part that is missing. The key is one of version 2 and of its app's
            // mode (a v1 token is none); it becomes a request header and the shop id a part of an address, so nothing
            // but visible ASCII is taken for the key and the secret, and nothing but a GUID for the shop.
            if (
                isset($connection[$mode . '_app_id'])
                || !is_string($appId) || preg_match('/^[^\x00-\x1F\x7F]{1,255}$/D', $appId) !== 1
                || !is_string($shopId) || preg_match('/^[0-9a-fA-F]{8}-([0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}$/D', $shopId) !== 1
                || !is_string($key) || !str_starts_with($key, 'ph_' . $mode . '_') || preg_match('/^[\x21-\x7E]{1,8192}$/D', $key) !== 1
                || !is_string($signingSecret) || preg_match('/^[\x21-\x7E]{1,1024}$/D', $signingSecret) !== 1
            ) {
                return [];
            }

            $connection[$mode . '_app_id']                 = $appId;
            $connection[$mode . '_shop_id']                = $shopId;
            $connection[$mode . '_token']                  = $key;
            $connection[$mode . '_webhook_signing_secret'] = $signingSecret;
        }

        return $connection;
    }

    /** The console API's address of an app's shop's event subscription. */
    private function eventSubscriptionUrl(string $appId, string $shopId): string
    {
        return $this->consoleApiUrl('/apps/' . rawurlencode($appId) . '/shops/' . rawurlencode($shopId) . '/event-subscription');
    }

    /**
     * PUT /api/apps/{appId}/shops/{shopId}/event-subscription — with the shop's key, tells PaymentHood where to post the
     * shop's events and the header they carry there ($subscription: url, authorizationHeaderScheme "Bearer",
     * authorizationHeaderParameter the webhook token). The request carries the key, so it follows no redirect, and goes
     * through no transport that would. (endEvents() posts them no more.)
     */
    private function setEventSubscription(string $appId, string $shopId, string $key, array $subscription): bool
    {
        $secrets = [$key, (string) ($subscription['authorizationHeaderParameter'] ?? '')];

        try {
            [$code, $answer] = ApiClient::send('PUT', $this->eventSubscriptionUrl($appId, $shopId), $key, $subscription);
        } catch (\RuntimeException $e) {
            // The key and the token are cut out of the message, should a transport ever put them there.
            $this->log('Events: the subscription could not be set. appId=' . $appId . ' error=' . ApiClient::redact($e->getMessage(), $secrets), Log::WARNING);

            return false;
        }

        $done = $code >= 200 && $code < 300;
        $this->log(
            'Events: subscription of the shop ' . $shopId . ' in app ' . $appId . ($done ? ' set. HTTP=' . $code : ' not set. ' . ApiClient::describe($code, $answer, $secrets)),
            $done ? Log::INFO : Log::WARNING
        );

        return $done;
    }

    /** A project as a message names it: its name, or its id when it has no name. Escaped for HTML. */
    private function describeProject(array $connection): string
    {
        $name = (string) ($connection['project_name'] ?? '');

        return htmlspecialchars($name !== '' ? $name : (string) ($connection['project_id'] ?? ''), ENT_QUOTES, 'UTF-8');
    }

    /** Takes the pending connect, and the verifier in it, out of the session. */
    private function forgetPendingConnect(): void
    {
        $session = Factory::getApplication()->getSession();

        // Overwritten before it is removed: the verifier is gone whichever of the two the session honours.
        $session->set(self::PENDING_CONNECT_KEY, null);
        $session->remove(self::PENDING_CONNECT_KEY);
    }

    /** The console takes an https address back, and http on the computer itself only. */
    private function isConnectReturnUrlAllowed(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host   = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($scheme === 'https') {
            return $host !== '';
        }

        return $scheme === 'http' && ($host === 'localhost' || $host === '127.0.0.1');
    }

    /**
     * Ends a connect action of an administrator: the message, then each of $warnings, go into Joomla's
     * message queue, which the redirect keeps, and the browser to the plugin's settings, by an address
     * that holds nothing of the connect (no project id, no code, no state).
     *
     * @param string[] $warnings HTML, escaped by the caller
     */
    private function finishConnect(string $message, string $type = 'message', array $warnings = []): void
    {
        $app = Factory::getApplication();

        if ($message !== '') {
            $app->enqueueMessage($message, $type);
        }

        foreach ($warnings as $warning) {
            $app->enqueueMessage($warning, 'warning');
        }

        // plugin.edit, not the edit view itself: Joomla shows that view only to a user whose session
        // holds the plugin's edit id, and plugin.edit gives it again when it is gone.
        $row = ConnectionStore::getPluginRow();

        $app->redirect(
            $row
                ? Uri::base() . 'index.php?option=com_plugins&task=plugin.edit&extension_id=' . (int) $row->extension_id
                : Uri::base() . 'index.php?option=com_plugins&view=plugins&filter[folder]=pcp'
        );
    }

    /**
     * Answers a connect request that did not pass the gate: a plain page and HTTP 403. It tells
     * nothing of the plugin (not even its id), and nothing was read, stored or changed.
     */
    private function showConnectRefusal(string $message): void
    {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');

        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">'
           . '<title>PaymentHood</title></head><body>'
           . '<p style="font-family:sans-serif;padding:8px 12px;background:#f8d7da;border-radius:4px">'
           . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
           . '</body></html>';

        Factory::getApplication()->close();
    }

    /**
     * Calls GET /api/apps/{appId}/payment-profiles/payment-checkout-methods, the console's anonymous list of the app's
     * gateways grouped with their icons, which the merchant API's own list lacks, and returns it, or [] on any error.
     * Display only, so the shop's key is not sent.
     */
    private function fetchCheckoutMethods(string $appId): array
    {
        if ($appId === '') {
            return [];
        }

        $apiUrl = $this->consoleApiUrl('/apps/' . rawurlencode($appId) . '/payment-profiles/payment-checkout-methods');

        try {
            [$code, $data] = ApiClient::send('GET', $apiUrl, '', null, 15);
        } catch (\RuntimeException $e) {
            $this->log('fetchCheckoutMethods: exception — ' . ApiClient::redact($e->getMessage(), []), Log::WARNING);

            return [];
        }

        if ($code !== 200 || !is_array($data)) {
            $this->log('fetchCheckoutMethods: ' . ApiClient::describe($code, $data), Log::WARNING);

            return [];
        }

        return $this->inlineCheckoutMethodIcons($data);
    }

    /**
     * The app's gateways that take a payment in the currency (GET /v2/apps/{appId}/payment-profiles?currency=): [] where
     * none does (none listed, or the currency refused: 400 invalidPaymentProfile) or the app is inactive (appInactive), null
     * where PaymentHood could not tell. Either way, PaymentHood is not offered where it gives no gateway.
     */
    private function gatewaysFor(string $appId, string $token, string $currency): ?array
    {
        $this->noGatewayCurrency = '';

        if ($currency === '') {
            $this->log('Payment profiles: no currency to ask for. PaymentHood is not offered.', Log::WARNING);

            return [];
        }

        try {
            [$code, $profiles] = ApiClient::send('GET', $this->v2Url($appId, '/payment-profiles?currency=' . rawurlencode($currency)), $token, null, self::READ_TIMEOUT);
        } catch (\RuntimeException $e) {
            $this->log('Payment profiles: PaymentHood could not be reached — ' . ApiClient::redact($e->getMessage(), $this->allSecrets()) . '. PaymentHood is not offered.', Log::WARNING);

            return null;
        }

        if (ApiClient::isAppInactive($code, $profiles)) {
            $this->log('Payment profiles: the app is inactive (project expired). PaymentHood is not offered.', Log::WARNING);

            return [];
        }

        if ($code === 400 && ApiClient::problemCode($profiles) === 'invalidPaymentProfile') {
            $profiles = [];
        } elseif ($code !== 200 || !is_array($profiles)) {
            $this->log('Payment profiles: not read. ' . ApiClient::describe($code, $profiles, $this->allSecrets()) . ' PaymentHood is not offered.', Log::WARNING);

            return null;
        }

        $found = array_values(array_filter($profiles, static fn ($profile): bool => is_array($profile)
            && is_string($profile['providerType'] ?? null) && $profile['providerType'] !== ''));

        if ($found === []) {
            $this->log('Payment profiles: no gateway of the app takes ' . $currency . '. The payment page offers no pay button.', Log::WARNING);
            $this->noGatewayCurrency = $currency;
        }

        return $found;
    }

    /**
     * A tile for each provider among the gateways, once each: its icon from the console's list of the app's checkout
     * methods where that has one, else its name. Display only.
     *
     * @return string[]
     */
    private function gatewayTiles(array $profiles, array $methods): array
    {
        $icons = [];

        foreach ($methods as $group) {
            $items = is_array($group) && is_array($group['paymentCheckoutMethodItems'] ?? null) ? $group['paymentCheckoutMethodItems'] : [];

            foreach ($items as $item) {
                $provider = is_array($item) ? ($item['paymentProfile']['paymentProvider'] ?? null) : null;

                if (is_array($provider) && is_string($provider['provider'] ?? null)
                    && ((string) ($provider['iconUri1'] ?? '') !== '' || (string) ($provider['iconUri2'] ?? '') !== '')) {
                    $icons[strtolower($provider['provider'])] ??= [(string) ($provider['iconUri1'] ?? ''), (string) ($provider['iconUri2'] ?? '')];
                }
            }
        }

        $tiles = [];

        foreach ($profiles as $profile) {
            $type           = strtolower($profile['providerType']);
            $tiles[$type] ??= $this->providerTile($profile['providerType'], ...($icons[$type] ?? ['', '']));
        }

        return array_values($tiles);
    }

    /**
     * The console's list of the app's checkout methods, its items kept only for the providers the gateways ($profiles, v2's
     * list) name, and a group kept only with an item left: the checkout's icons never show a provider v2 does not offer.
     */
    private static function methodsOfGateways(array $methods, array $profiles): array
    {
        $providers = [];

        foreach ($profiles as $profile) {
            $providers[strtolower($profile['providerType'])] = true;
        }

        $kept = [];

        foreach ($methods as $group) {
            $items = is_array($group) && is_array($group['paymentCheckoutMethodItems'] ?? null) ? $group['paymentCheckoutMethodItems'] : [];
            $items = array_values(array_filter($items, static function ($item) use ($providers): bool {
                $provider = is_array($item) ? ($item['paymentProfile']['paymentProvider']['provider'] ?? null) : null;

                return is_string($provider) && isset($providers[strtolower($provider)]);
            }));

            if ($items !== []) {
                $group['paymentCheckoutMethodItems'] = $items;
                $kept[]                              = $group;
            }
        }

        return $kept;
    }

    /**
     * A provider's tile: its coloured icon (iconUri1, for light backgrounds), else its light one (iconUri2) on a dark
     * pill, else its name. ProviderIconHelper::inline() gave the icons: a data: URI or an https:// address.
     */
    private function providerTile(string $name, string $iconUri1, string $iconUri2): string
    {
        $safeName = htmlspecialchars($name !== '' ? $name : 'Payment Provider', ENT_QUOTES, 'UTF-8');

        if ($iconUri1 === '' && $iconUri2 === '') {
            return '<div class="ph-method-tile"><span class="ph-icon ph-icon-name">' . $safeName . '</span></div>';
        }

        $iconHtml = $iconUri1 !== ''
            ? '<img src="' . htmlspecialchars($iconUri1, ENT_QUOTES, 'UTF-8') . '" alt="' . $safeName . '" class="ph-provider-logo ph-lazy-image">'
            : '<span class="ph-dark-pill"><img src="' . htmlspecialchars($iconUri2, ENT_QUOTES, 'UTF-8') . '" alt="' . $safeName . '" class="ph-provider-logo ph-lazy-image"></span>';

        return '<div class="ph-method-tile ph-skeleton-box"><span class="ph-icon">' . $iconHtml . '</span></div>';
    }

    /**
     * Opens the order's checkout: the order's payment, made once by its reference, the order's id (POST
     * /v2/apps/{appId}/payments: the same input again answers the same payment), noted on the order, then a checkout
     * session of it, whose url is the payer's link. Returns the link, or what the pay action does instead:
     *  - 'PAID'        the payment is captured, or authorized (received, awaiting its confirmation), whatever its amount:
     *                  the result page, which shows the order as it is, never an invitation to pay again;
     *  - 'SETTLED'     the order awaits its payment no more (paid or cancelled meanwhile): the result page;
     *  - 'UNAVAILABLE' the app takes no payment now (appInactive);
     *  - 'CURRENCY'    no gateway of the app takes the order's currency (invalidPaymentProfile);
     *  - 'ENDED'       the payment has ended (failed, canceled or expired; it is noted), or is not the order's to pay
     *                  (another amount or currency, another payment noted, another payment method, the order's total or
     *                  currency changed since; it is not);
     *  - 'RETRY'       no certain answer came (a timeout, an empty or unreadable answer, a status or an amount this
     *                  version cannot read, a failed lookup or session request), or the note could not be written: the
     *                  buyer tries again.
     *
     * The payment is noted with the order's row locked, and the order checked again there (recordPayment()): one paid,
     * cancelled or edited meanwhile gets no session.
     *
     * @param array{0: string, 1: string} $charge The order's total, in its currency's decimals, and its currency (orderCharge())
     */
    private function startPayment(string $appId, string $token, array $orderData, array $charge, string $returnUrl, string $proof): string
    {
        [$amount, $currency] = $charge;

        $orderId = (int) ($orderData['common']->id ?? 0);
        $userId  = (int) ($orderData['common']->user_id ?? 0);
        $b       = $orderData['bas']['b'] ?? [];

        // The customer is the shop's own id of them: a guest's is its order's, so the same order sent again (a second
        // click) is the same input, and is answered its payment.
        $customer = array_filter([
            'customerId' => $userId > 0 ? (string) $userId : 'guest-' . $orderId,
            'givenName'  => trim((string) ($b['name_first'] ?? '')),
            'familyName' => trim((string) ($b['name_last'] ?? '')),
            'email'      => trim((string) ($b['email'] ?? $b['email_contact'] ?? '')),
            'telephone'  => self::e164((string) ($b['phone_1'] ?? '')) ?? self::e164((string) ($b['phone_mobile'] ?? '')) ?? '',
        ], static fn (string $value): bool => $value !== '');

        $payload = [
            'referenceId' => (string) $orderId,
            'amount'      => ['value' => $amount, 'currency' => $currency],
            'captureMode' => 'automatic',
            'customer'    => $customer,
            'order'       => ['id' => (string) $orderId, 'description' => 'Order #' . $orderId],
            'returnUrl'   => $returnUrl,
        ];

        $apiUrl = $this->v2Url($appId, '/payments');

        // What a refusal's detail may quote of the request, cut out of the log: every secret the plugin holds, the order's
        // proof (in the return address) and the buyer's own data.
        $secrets = $this->allSecrets(array_merge([$proof], array_values(array_diff_key($customer, ['customerId' => true]))));

        $this->log(sprintf('[Order #%d] Calling POST %s amount=%s %s', $orderId, $apiUrl, $payload['amount']['value'], $currency));

        try {
            [$code, $payment] = ApiClient::send('POST', $apiUrl, $token, $payload);
        } catch (\RuntimeException $e) {
            $this->log(sprintf('[Order #%d] The payment could not be made: PaymentHood could not be reached — %s', $orderId, ApiClient::redact($e->getMessage(), $secrets)), Log::ERROR);

            return 'RETRY';
        }

        if (ApiClient::isAppInactive($code, $payment)) {
            $this->log(sprintf('[Order #%d] App is inactive (project expired).', $orderId), Log::WARNING);

            return 'UNAVAILABLE';
        }

        if ($code === 400 && ApiClient::problemCode($payment) === 'invalidPaymentProfile') {
            $this->log(sprintf('[Order #%d] No gateway of the app takes this payment (%s). %s', $orderId, $currency, ApiClient::describe($code, $payment, $secrets)), Log::WARNING);

            return 'CURRENCY';
        }

        if ($code === 409 && ApiClient::problemCode($payment) === 'referenceConflict') {
            // The order's payment was made with other input: read by its reference, it is taken as an answer would be.
            [$listCode, $payment] = $this->findPaymentByReference($appId, $token, $orderId, $secrets);

            if (ApiClient::isAppInactive($listCode, $payment)) {
                $this->log(sprintf('[Order #%d] App is inactive (project expired), found at the order\'s payment made with other input.', $orderId), Log::WARNING);

                return 'UNAVAILABLE';
            }

            if ($listCode !== 200 || $payment === null) {
                $this->log(sprintf('[Order #%d] The order has a payment made with other input, which could not be read.', $orderId), Log::ERROR);

                return 'RETRY';
            }

            $this->log(sprintf('[Order #%d] The order has a payment made with other input: read by its reference.', $orderId));
        } elseif ($code !== 200 && $code !== 201) {
            $this->log(sprintf('[Order #%d] The payment could not be made. %s', $orderId, ApiClient::describe($code, $payment, $secrets)), Log::ERROR);

            return 'RETRY';
        }

        // The answer must be the order's payment: its reference, with an id. An empty or unreadable answer is none, and
        // tells nothing of the payment: never a refusal.
        if (!is_array($payment) || !self::isPaymentId($payment['paymentId'] ?? null) || ($payment['referenceId'] ?? null) !== (string) $orderId) {
            $this->log(sprintf('[Order #%d] The answer is not a payment of the order: nothing is noted.', $orderId), Log::ERROR);

            return 'RETRY';
        }

        $paymentId = $payment['paymentId'];
        $status    = $payment['status'] ?? null;
        $money     = self::moneyOf($payment['amount'] ?? null);

        // A status this version does not know, or none, or an amount it cannot read, tells nothing of the payment: nothing
        // is noted, and the buyer tries again.
        if (!in_array($status, ['created', 'pending', 'authorized', 'captured', 'failed', 'canceled', 'expired'], true) || $money === null) {
            $this->log(sprintf('[Order #%d] The order\'s payment is of a status or an amount this version cannot read: nothing is noted. paymentId=%s', $orderId, $paymentId), Log::ERROR);

            return 'RETRY';
        }

        // The status comes before the amount: a payment received or paid may be the order's, so the buyer is never asked to
        // order again while it can still capture. The result page shows the order as it is. It is noted only where it was
        // made for the order's total in its currency.
        if ($status === 'captured' || $status === 'authorized') {
            if ($money !== $charge) {
                $this->log(sprintf('[Order #%d] The order\'s payment is %s, of another amount or currency: it is not noted, and the buyer sees the order as it is. paymentId=%s', $orderId, $status, $paymentId), Log::WARNING);

                return 'PAID';
            }

            try {
                $noted = $this->recordPayment($orderId, $appId, $paymentId, $charge);
            } catch (\Throwable $e) {
                $this->log(sprintf('[Order #%d] The payment could not be noted on the order: %s paymentId=%s', $orderId, ApiClient::redact($e->getMessage(), $secrets), $paymentId), Log::ERROR);

                return 'RETRY';
            }

            $this->log(sprintf('[Order #%d] Payment already %s (%s). Blocking duplicate. paymentId=%s', $orderId, $status, $noted, $paymentId));

            return 'PAID';
        }

        // An open or ended payment is the order's only for its total in its currency: one of another amount or currency is
        // not paid for it (a new order is), nor noted on it.
        if ($money !== $charge) {
            $this->log(sprintf('[Order #%d] The order\'s payment is of another amount or currency, which is not paid for it: nothing is noted, a new order is. paymentId=%s', $orderId, $paymentId), Log::WARNING);

            return 'ENDED';
        }

        try {
            $noted = $this->recordPayment($orderId, $appId, $paymentId, $charge);
        } catch (\Throwable $e) {
            $this->log(sprintf('[Order #%d] The payment could not be noted on the order: %s paymentId=%s', $orderId, ApiClient::redact($e->getMessage(), $secrets), $paymentId), Log::ERROR);

            return 'RETRY';
        }

        if ($noted !== 'noted') {
            $this->log(sprintf('[Order #%d] %s: this payment is not paid for it, and gets no session. paymentId=%s', $orderId, match ($noted) {
                'settled' => 'The order awaits its payment no more (settled meanwhile)',
                'changed' => 'The order\'s total or currency changed since the payment was made',
                default   => 'The order has another payment noted, or is no longer of this payment method',
            }, $paymentId), Log::WARNING);

            return $noted === 'settled' ? 'SETTLED' : 'ENDED';
        }

        // A payment takes a session while it is open to pay; one that has ended is not paid again: a new order is.
        if ($status !== 'created' && $status !== 'pending') {
            $this->log(sprintf('[Order #%d] The order\'s payment is %s, and takes no checkout session. paymentId=%s', $orderId, $status, $paymentId), Log::WARNING);

            return 'ENDED';
        }

        try {
            [$code, $session] = ApiClient::send('POST', $this->v2Url($appId, '/payments/' . rawurlencode($paymentId) . '/checkout-sessions'), $token, (object) []);
        } catch (\RuntimeException $e) {
            $this->log(sprintf('[Order #%d] No checkout session: PaymentHood could not be reached — %s', $orderId, ApiClient::redact($e->getMessage(), $secrets)), Log::ERROR);

            return 'RETRY';
        }

        if (ApiClient::isAppInactive($code, $session)) {
            $this->log(sprintf('[Order #%d] App is inactive (project expired).', $orderId), Log::WARNING);

            return 'UNAVAILABLE';
        }

        // The link is the payer's secret: it goes to their browser alone, and never into the log.
        $url = is_array($session) && is_string($session['url'] ?? null) ? $session['url'] : '';

        if ($code !== 201 || preg_match('#^https://[^\s]+$#Di', $url) !== 1) {
            $this->log(sprintf('[Order #%d] No checkout session. %s paymentId=%s', $orderId, ApiClient::describe($code, $session, $secrets), $paymentId), Log::ERROR);

            return 'RETRY';
        }

        $this->log(sprintf('[Order #%d] Checkout session made. paymentId=%s status=%s expireTime=%s', $orderId, $paymentId, $status, (string) ($session['expireTime'] ?? '?')));

        return $url;
    }

    /**
     * The order's payment, by its reference, the order's id (GET /v2/apps/{appId}/payments?referenceId=&pageSize=1):
     * [200, the payment, or null where the order has none]; [its status, its refusal] where PaymentHood refused; [0, null]
     * where it could not be reached or answered no list (each logged).
     *
     * @return array{0: int, 1: mixed}
     */
    private function findPaymentByReference(string $appId, string $token, int $orderId, array $secrets = []): array
    {
        $secrets = $this->allSecrets($secrets);

        try {
            [$code, $list] = ApiClient::send('GET', $this->v2Url($appId, '/payments?referenceId=' . $orderId . '&pageSize=1'), $token, null, self::READ_TIMEOUT);
        } catch (\RuntimeException $e) {
            $this->log(sprintf('[Order #%d] The order\'s payment could not be read: PaymentHood could not be reached — %s', $orderId, ApiClient::redact($e->getMessage(), $secrets)), Log::WARNING);

            return [0, null];
        }

        if ($code !== 200) {
            $this->log(sprintf('[Order #%d] The order\'s payment could not be read. %s', $orderId, ApiClient::describe($code, $list, $secrets)), Log::WARNING);

            return [$code, $list];
        }

        if (!is_array($list) || !is_array($list['payments'] ?? null)) {
            $this->log(sprintf('[Order #%d] The order\'s payment could not be read: the answer is no list.', $orderId), Log::WARNING);

            return [0, null];
        }

        $payment = $list['payments'][0] ?? null;

        // The list is the shop's, by the reference as it was sent: the order's payment, with an id, or none.
        return [200, is_array($payment) && ($payment['referenceId'] ?? null) === (string) $orderId && self::isPaymentId($payment['paymentId'] ?? null) ? $payment : null];
    }

    /**
     * A payment as PaymentHood holds it, with no call to its provider (GET /v2/apps/{appId}/payments/{paymentId}), with a
     * short wait (READ_TIMEOUT): [HTTP status, the answer], the status 0 where PaymentHood could not be reached. The id is
     * not logged: it may be the one a request named.
     *
     * @return array{0: int, 1: mixed}
     */
    private function readPayment(string $appId, string $token, string $paymentId, array $secrets = []): array
    {
        try {
            return ApiClient::send('GET', $this->v2Url($appId, '/payments/' . rawurlencode($paymentId)), $token, null, self::READ_TIMEOUT);
        } catch (\RuntimeException $e) {
            $this->log('A payment could not be read: PaymentHood could not be reached — ' . ApiClient::redact($e->getMessage(), $this->allSecrets($secrets)), Log::WARNING);

            return [0, null];
        }
    }

    /**
     * A phone number in E.164 (a + and up to 15 digits), with its spaces, dots, dashes and brackets taken out, or null
     * where it is not one: PaymentHood takes a customer's telephone in E.164 alone.
     */
    private static function e164(string $phone): ?string
    {
        $phone = (string) preg_replace('/[\s().-]+/', '', $phone);

        return preg_match('/^\+[1-9][0-9]{1,14}$/D', $phone) === 1 ? $phone : null;
    }

    /** Returns true when the given URL resolves to loopback or a private-network address. */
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

    /**
     * Builds a provider-selection form (with inline CSS + JS).
     * Each tile represents one gateway's provider (gatewayTiles()); none: the notice that the
     * payment service is unavailable, and no pay button.
     *
     * @param string[] $tiles
     */
    private function buildPaymentMethodSelectionForm(array $tiles, ?string $payUrl, float $amount = 0, string $currency = '', int $orderId = 0): string
    {
        // Localhost / private-network warning banner.
        // Check Uri::base() first; fall back to the actual HTTP_HOST so the
        // detection works even when Joomla's configured siteUrl differs from
        // the browser's request host (common on local dev setups).
        $uriBase    = Uri::base();
        $serverHost = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '');
        $isLocalhost = $this->isLocalhostUrl($uriBase)
            || ($serverHost !== '' && $this->isLocalhostUrl('http://' . $serverHost . '/'));

        // Whether there is a pay URL, and not the URL: it carries the order's proof, which never goes into the log. Nor does
        // the host the request names, which is the requester's.
        $this->log(sprintf(
            'buildPaymentMethodSelectionForm: isLocalhost=%s tiles=%d hasPayUrl=%s',
            $isLocalhost ? 'true' : 'false',
            count($tiles),
            $payUrl !== null && $payUrl !== '' ? 'true' : 'false'
        ));

        $cards = implode('', $tiles);

        $continueText = Text::_('PLG_PCP_PAYMENTHOOD_CONTINUE_TO_PAY');
        $redirectText = Text::_('PLG_PCP_PAYMENTHOOD_REDIRECT_TO_PAYMENTHOOD');
        $logoPng  = JPATH_PLUGINS . '/pcp/paymenthood/images/logos/paymenthood-logo-dark.png';
        $logoUrl  = is_file($logoPng)
            ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPng))
            : htmlspecialchars(AssetVersion::url('plugins/pcp/paymenthood/images/logos/paymenthood-logo-dark.png'), ENT_QUOTES, 'UTF-8');

        $css = '<style>'
            // Outer wrapper — centred, max width
            . '#ph-wrap{max-width:460px;margin:32px auto;padding:0 16px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}'
            // The card
            . '#ph-card{background:#fff;border-radius:24px;border:1.5px solid rgba(99,91,255,.18);box-shadow:0 0 0 4px rgba(99,91,255,.06),0 8px 40px rgba(15,23,42,.13),0 2px 8px rgba(99,91,255,.08);overflow:hidden}'
            // Card header — dark gradient strip with PaymentHood branding
            . '#ph-card-header{display:flex;align-items:center;justify-content:space-between;padding:20px 24px;background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 100%)}'
            . '#ph-card-header .ph-brand{display:flex;align-items:center;justify-content:center;min-height:80px}'
            . '#ph-card-header .ph-brand-logo{display:block!important;flex:0 0 auto;height:auto!important;max-height:72px!important;width:auto!important;max-width:100%!important;object-fit:contain}'
            . '.ph-order-ref{display:flex;align-items:center;justify-content:center;gap:8px;text-align:center;margin-bottom:14px;font-size:12px;font-weight:600;color:#64748b;letter-spacing:.03em}'
            . '.ph-order-ref span{display:inline-flex;align-items:center;gap:5px;padding:4px 12px;border-radius:8px;background:#f1f5f9;border:1px solid #e2e8f0;color:#475569;font-weight:700;font-size:12px}'
            . '.ph-order-ref svg{width:12px;height:12px;flex-shrink:0;color:#94a3b8}'

            // Card body
            . '#ph-card-body{padding:24px}'
            . '#ph-card-body .ph-label{display:block;margin-bottom:14px;font-size:12px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#94a3b8}'
            // Method tiles — read-only, no interaction
            . '.ph-methods{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:24px}'
            . '.ph-method-tile{display:inline-flex;align-items:center;justify-content:center;width:100%;height:68px;padding:8px;border:1.5px solid #e2e8f0;border-radius:14px;background:#f8fafc}'
            . '.ph-method-tile .ph-icon{display:flex;align-items:center;justify-content:center;width:100%;height:100%}'
            . '.ph-icon-card svg{width:40px;height:40px;color:#334155}'
            . '.ph-icon-name{font-size:13px;font-weight:700;color:#334155;text-align:center;word-break:break-word}'
            . '.ph-provider-logo{display:block;max-height:40px;max-width:64px;width:auto;object-fit:contain;opacity:0;transition:opacity .2s ease;position:relative;z-index:1}'
            . '.ph-method-tile.ph-loaded .ph-provider-logo{opacity:1}'
            . '.ph-dark-pill{display:inline-flex;align-items:center;justify-content:center;width:56px;height:40px;border-radius:8px;background:#1e293b;padding:5px}'
            . '.ph-dark-pill .ph-provider-logo{max-height:30px;max-width:46px}'
            // Divider
            . '.ph-divider{height:1px;background:#f1f5f9;margin:0 0 20px}'
            // Redirect message
            . '.ph-redirect-msg{display:flex;align-items:flex-start;gap:10px;margin-bottom:20px;padding:12px 14px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0}'
            . '.ph-redirect-msg svg{flex-shrink:0;width:15px;height:15px;margin-top:2px;color:#64748b}'
            . '.ph-redirect-msg span{font-size:13px;line-height:1.55;color:#64748b}'
            // Submit button / redirect link
            . '#ph_pay_btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;padding:14px;border:0;border-radius:14px;background:linear-gradient(135deg,#1d4ed8 0%,#0f172a 100%);color:#fff;font-size:15px;font-weight:700;cursor:pointer;letter-spacing:-.01em;transition:opacity .15s,transform .1s;text-decoration:none;box-sizing:border-box}'
            . '#ph_pay_btn:hover{opacity:.92;transform:translateY(-1px)}'
            . '#ph_pay_btn:active{transform:translateY(0)}'
            . '#ph_pay_btn svg{width:16px;height:16px}'
            . '#ph_pay_btn.ph-loading{opacity:.82;pointer-events:none;cursor:wait}'
            . '.ph-sandbox-badge{display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:6px;background:rgba(251,191,36,.15);border:1px solid rgba(251,191,36,.4);color:#b45309;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase}'
            . '.ph-sandbox-badge svg{width:12px;height:12px;flex-shrink:0}'
            . '@keyframes phshimmer{100%{transform:translateX(100%)}}'
            . '@media(max-width:380px){.ph-methods{grid-template-columns:repeat(2,1fr)}.ph-provider-logo{max-height:34px;max-width:54px}}'
            . '</style>';

        $safeRedirect = htmlspecialchars($redirectText, ENT_QUOTES, 'UTF-8');
        $amountLabel  = $amount > 0 && is_finite($amount)
            ? ' — ' . htmlspecialchars(CurrencyDecimals::display(CurrencyDecimals::format($amount, $currency)) . ' ' . $currency, ENT_QUOTES, 'UTF-8')
            : '';
        $safeContinue = htmlspecialchars($continueText, ENT_QUOTES, 'UTF-8') . $amountLabel;

        $arrowSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>';

        $isSandbox = (int) $this->params->get('sandbox', 1) === 1;
        $sandboxBadge = $isSandbox
            ? '<span class="ph-sandbox-badge"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4"/><path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636-2.87L13.637 3.59a1.914 1.914 0 0 0-3.274 0z"/><path d="M12 17h.01"/></svg>Sandbox</span>'
            : '';

        // If no checkout methods available — show "service unavailable" message
        if ($cards === '') {
            return $css
                . '<div id="ph-wrap">'
                . '<div id="ph-card">'
                . '<div id="ph-card-header">'
                .   '<div class="ph-brand">'
                .     '<img src="' . $logoUrl . '" alt="PaymentHood" class="ph-brand-logo" style="display:block;height:auto;max-height:72px;width:auto;max-width:100%;object-fit:contain;">'
                .   '</div>'
                . '</div>'
                . '<div id="ph-card-body">'
                .   '<div class="ph-redirect-msg" style="margin-bottom:0">'
                .     '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>'
                .     '<span>' . ($this->noGatewayCurrency !== '' && $this->noGatewayCurrency === $currency
                    ? htmlspecialchars('This store can\'t take payments in ' . $currency . ' right now. Please contact the store.', ENT_QUOTES, 'UTF-8')
                    : 'Payment service is temporarily unavailable. Please try again later.') . '</span>'
                .   '</div>'
                . '</div>'
                . '</div>'
                . '</div>';
        }

        if ($payUrl !== null && $payUrl !== '') {
            $safeHref = htmlspecialchars($payUrl, ENT_QUOTES, 'UTF-8');
            $payBtn   = '<a href="' . $safeHref . '" id="ph_pay_btn">'
                      . $arrowSvg
                      . $safeContinue
                      . '</a>';
        } else {
            $payBtn = '<button type="button" id="ph_pay_btn" onclick="alert(\'Payment session could not be created. Please place a new order or try again later.\')">'
                    . $arrowSvg
                    . $safeContinue
                    . '</button>';
        }

        return $css
            . '<div id="ph-wrap">'
            . '<div id="ph-card">'

            // Header
            . '<div id="ph-card-header">'
            .   '<div class="ph-brand ph-skeleton-box">'
            .     '<img src="' . $logoUrl . '" alt="PaymentHood" class="ph-brand-logo ph-lazy-image" style="display:block;height:80px;min-height:80px;max-height:80px;width:auto;max-width:none;flex:0 0 auto;">'
            .   '</div>'
            . '</div>'

            // Body
            . '<div id="ph-card-body">'
            .   '<div class="ph-methods">' . $cards . '</div>'
            .   '<div class="ph-divider"></div>'
            .   '<div class="ph-redirect-msg">'
            .     '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>'
            .     '<span>' . $safeRedirect . '</span>'
            .   '</div>'
            . ($orderId > 0
                ? '<div class="ph-order-ref">' . $sandboxBadge . '<span>'
                .   '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/></svg>'
                .   'Order #' . $orderId
                . '</span></div>'
                : '')
            .   $payBtn
            . '</div>'

            . '</div>'
        . '</div>'
            . '<script>(function(){var btn=document.getElementById("ph_pay_btn");if(btn){btn.addEventListener("click",function(){if(this.classList.contains("ph-loading")){return;}this.classList.add("ph-loading");this.setAttribute("aria-busy","true");});}var imgs=document.querySelectorAll("#ph-wrap .ph-lazy-image");if(!imgs.length){return;}imgs.forEach(function(img){var host=img.closest(".ph-method-tile,.ph-brand");if(!host){return;}var done=function(){host.classList.add("ph-loaded");};if(img.complete&&img.naturalWidth>0){done();return;}img.addEventListener("load",done,{once:true});img.addEventListener("error",done,{once:true});});})();</script>';
    }

    private function inlineCheckoutMethodIcons(array $methods): array
    {
        foreach ($methods as &$group) {
            if (!is_array($group) || empty($group['paymentCheckoutMethodItems']) || !is_array($group['paymentCheckoutMethodItems'])) {
                continue;
            }

            foreach ($group['paymentCheckoutMethodItems'] as &$item) {
                if (!is_array($item) || empty($item['paymentProfile']) || !is_array($item['paymentProfile'])) {
                    continue;
                }

                if (empty($item['paymentProfile']['paymentProvider']) || !is_array($item['paymentProfile']['paymentProvider'])) {
                    continue;
                }

                foreach (['iconUri1', 'iconUri2'] as $iconKey) {
                    $item['paymentProfile']['paymentProvider'][$iconKey] = ProviderIconHelper::inline(
                        (string) ($item['paymentProfile']['paymentProvider'][$iconKey] ?? ''),
                        'plg_pcp_paymenthood'
                    );
                }
            }

            unset($item);
        }

        unset($group);

        return $methods;
    }


    /**
     * Returns available checkout methods as a JSON array for the frontend checkout page: the console's list of the app's
     * checkout methods (for their icons), kept to the providers v2's list of the app's gateways offers in the currency the
     * visitor's cart is in (Phoca Cart's current currency). [] where the app takes no payment from this shop, or v2's list
     * cannot be read, or names none: PaymentHood is then not offered.
     * Called via: GET index.php?option=com_ajax&plugin=paymenthood&group=pcp&action=checkoutmethods&format=raw
     * No CSRF is required because this is a read-only operation returning non-sensitive UI data.
     */
    private function handleAjaxCheckoutMethods(): never
    {
        $methods = [];

        if (!$this->needsSetup()) {
            $creds    = $this->getActiveCredentials();
            $current  = class_exists('PhocacartCurrency') ? \PhocacartCurrency::getCurrency() : null;
            $currency = is_object($current) ? self::orderCurrency((object) ['currency_code' => $current->code ?? '']) : '';
            $profiles = $this->gatewaysFor($creds['app_id'], $creds['token'], $currency);
            $methods  = $profiles ? self::methodsOfGateways($this->fetchCheckoutMethods($creds['app_id']), $profiles) : [];
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($methods, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * Opens the order's checkout on demand (called when user clicks "Continue to Pay"): its payment and a checkout session
     * of it (startPayment()), and sends the buyer there; or to the result page, the checkout, or a page that asks them to
     * try again, as the order and its payment are.
     *
     * URL: index.php?option=com_ajax&plugin=paymenthood&group=pcp&format=raw&action=pay&shop=phocacart&order_id=N&ph_proof=...
     */
    private function handleAjaxPay(): never
    {
        $input   = Factory::getApplication()->getInput();

        // orderId must come from the URL — it is embedded by onPCPbeforeSetPaymentForm.
        // Session is NOT used; it would cause cross-tab data contamination.
        $orderId = $input->getInt('order_id', 0);

        if ($orderId < 1) {
            $this->log('[Pay] No orderId in URL.', Log::WARNING);
            http_response_code(400);
            echo 'Missing order reference. Please return to checkout.';
            exit;
        }

        // ------------------------------------------------------------------
        // Load ALL order data fresh from DB — never use session-cached values.
        // The order is paid for only by its buyer: the pay URL carries its proof,
        // checked before anything is done for the order.
        // ------------------------------------------------------------------
        $orderCommon = $this->getBuyersOrder($orderId, '[Pay]');

        if ($orderCommon === null) {
            $this->showPaymentLinkRefusal();
        }

        // The site's own address (siteUrl()), never this request's host. Without it, the notice below is addressed relative
        // to this page, which the buyer's browser is on.
        $proof   = $this->makeOrderProof($orderCommon);
        $siteUrl = $this->siteUrl();

        // A shop that is not connected, or was by an earlier version whose keys PaymentHood no longer takes, takes no
        // payment: the buyer sees the notice that the payment service is unavailable.
        if ($this->needsSetup()) {
            $this->log('[Pay] Order #' . $orderId . ' — the shop is not connected to PaymentHood, showing unavailable message.', Log::WARNING);
            $this->sendTo($this->buildResultUrl($siteUrl, $orderId, $proof, 'inactive'));
        }

        // Nor does a shop whose own address is not known, as the buyer's return address could not be made.
        if ($siteUrl === '') {
            $this->log('[Pay] Order #' . $orderId . ' — no payment starts: the site\'s own address is not known (no $live_site in configuration.php, and none stored by the connect). Connect again (Connect to another project, and choose the same project).', Log::ERROR);
            $this->sendTo($this->buildResultUrl('', $orderId, $proof, 'inactive'));
        }

        if (!$this->isPaymenthoodOrder($orderCommon)) {
            $this->log('[Pay] refused — the order is paid with another payment method. orderId=' . $orderId, Log::WARNING);
            $this->showPaymentLinkRefusal();
        }

        // A payment's reference names an order of 9 digits at most (an event of a longer one is never taken): no payment is
        // made for an order of a longer id.
        if ($orderId > self::MAX_ORDER_ID) {
            $this->log('[Pay] Order #' . $orderId . ' — no payment starts: its id is longer than the 9 digits a payment\'s reference names.', Log::ERROR);
            http_response_code(400);
            echo 'This order cannot be paid with PaymentHood. Please return to checkout.';
            exit;
        }

        // The order's own state comes first: a paid or settled order opens no checkout.
        $status = (int) $orderCommon->status_id;

        if (!in_array($status, $this->awaitingStatuses(), true)) {
            $ended = in_array($status, [(int) $this->params->get('order_status_failed', 3), (int) $this->params->get('order_status_cancelled', 3)], true);
            $this->log('[Pay] Order #' . $orderId . ' awaits no payment (status ' . $status . '): ' . ($ended ? 'back to the checkout.' : 'to its result page.'));
            $ended ? $this->sendToCheckout($siteUrl) : $this->sendTo($this->buildResultUrl($siteUrl, $orderId, $proof));
        }

        $creds = $this->getActiveCredentials();
        [$recordedId, $recordedApp] = self::recordedPayment($orderCommon);

        // One payment per order: an order whose payment is of the other app (made before the mode was switched) is not paid
        // in this one, and is never sent to order again while that payment may still be paid.
        if ($recordedId !== '' && $recordedApp !== $creds['app_id']) {
            $this->payOtherAppsOrder($orderCommon, $recordedId, $recordedApp, $siteUrl, $proof);
        }

        $orderView = new \PhocacartOrderView();
        $orderData = [
            'common'   => $orderCommon,
            'bas'      => $orderView->getItemBaS($orderId, 1),
            'products' => $orderView->getItemProducts($orderId),
            'total'    => $orderView->getItemTotal($orderId),
        ];
        $charge    = self::orderCharge($orderCommon, $orderData['products'], $orderData['total']);

        if ($charge === null) {
            $this->log('[Pay] Order #' . $orderId . ' — no payment starts: its total or currency is missing, zero or cannot be used.', Log::ERROR);
            http_response_code(400);
            echo 'This order cannot be paid with PaymentHood. Please return to checkout.';
            exit;
        }

        // The payment's events go to the shop's events address, set at the connect: a payment carries none of its own.
        $this->log(sprintf('[Pay] Making the payment. Order #%d amount=%s %s', $orderId, $charge[0], $charge[1]));

        $outcome = $this->startPayment($creds['app_id'], $creds['token'], $orderData, $charge, $this->buildResultUrl($siteUrl, $orderId, $proof), $proof);

        if ($outcome === 'PAID' || $outcome === 'SETTLED') {
            $this->log('[Pay] Order #' . $orderId . ($outcome === 'PAID' ? ' already paid, or received.' : ' awaits its payment no more.') . ' Redirecting to its result page.');
            $this->sendTo($this->buildResultUrl($siteUrl, $orderId, $proof));
        }

        if ($outcome === 'UNAVAILABLE') {
            $this->log('[Pay] Order #' . $orderId . ' — no payment can be taken now, showing unavailable message.', Log::WARNING);
            $this->sendTo($this->buildResultUrl($siteUrl, $orderId, $proof, 'inactive'));
        }

        if ($outcome === 'CURRENCY') {
            $this->log('[Pay] Order #' . $orderId . ' — no gateway takes its currency, showing so.', Log::WARNING);
            $this->sendTo($this->buildResultUrl($siteUrl, $orderId, $proof, 'currency'));
        }

        if ($outcome === 'ENDED') {
            $this->log('[Pay] Order #' . $orderId . ' is not paid again. Payment session expired — customer must place a new order.', Log::WARNING);
            $this->sendToCheckout($siteUrl);
        }

        if ($outcome === 'RETRY') {
            $this->log('[Pay] Order #' . $orderId . ' — the payment page could not be opened: the buyer is asked to try again.', Log::WARNING);
            $this->showPayRetry($this->buildPayUrl($siteUrl, $orderId, $proof));
        }

        // Redirect user to PaymentHood checkout page
        $this->sendTo($outcome);
    }

    /**
     * The pay action of an order whose payment is of the other app (made before Sandbox Mode was switched), which is not
     * paid in this one. The buyer is sent to order again only where that payment, read from its app, has ended (failed,
     * canceled or expired); where it may still be paid, or nothing tells, to the order's result page, which shows the order
     * as it is; where the read gets no answer, to the page that asks them to try again.
     */
    private function payOtherAppsOrder(object $orderCommon, string $recordedId, string $recordedApp, string $siteUrl, string $proof): never
    {
        $orderId    = (int) $orderCommon->id;
        $connection = ConnectionStore::load();
        $mode       = self::appMode($connection, $recordedApp);
        $resultUrl  = $this->buildResultUrl($siteUrl, $orderId, $proof);

        if ($mode === null || !self::isPaymentId($recordedId)) {
            $this->log('[Pay] Order #' . $orderId . ' has a payment of an app the shop is not connected to: it is not paid here; to its result page.', Log::WARNING);
            $this->sendTo($resultUrl);
        }

        [$code, $payment] = $this->readPayment($connection[$mode . '_app_id'], $connection[$mode . '_token'], $recordedId);

        if ($code === 0 || $code >= 500) {
            $this->log('[Pay] Order #' . $orderId . ' has a payment of the ' . $mode . ' app, which could not be read: the buyer is asked to try again.', Log::WARNING);
            $this->showPayRetry($this->buildPayUrl($siteUrl, $orderId, $proof));
        }

        $ended = $code === 200 && is_array($payment) && ($payment['paymentId'] ?? null) === $recordedId
            && in_array($payment['status'] ?? null, ['failed', 'canceled', 'expired'], true);

        $this->log('[Pay] Order #' . $orderId . ' has a payment of the ' . $mode . ' app, which is not paid in this one: '
            . ($ended ? 'it has ended; back to the checkout.' : 'it may still be paid; to its result page.'), Log::WARNING);
        $ended ? $this->sendToCheckout($siteUrl) : $this->sendTo($resultUrl);
    }

    /** Sends the browser to $url, and ends the request. */
    private function sendTo(string $url): never
    {
        header('Location: ' . $url);
        exit;
    }

    /**
     * Back to Phoca Cart's checkout, with the message that the order's payment session has ended: confirming the order
     * again makes a new one, with a payment of its own.
     */
    private function sendToCheckout(string $siteUrl): never
    {
        Factory::getApplication()->enqueueMessage(Text::_('PLG_PCP_PAYMENTHOOD_PAYMENT_SESSION_EXPIRED'), 'warning');
        $this->sendTo($siteUrl . 'index.php?option=com_phocacart&view=checkout');
    }

    /**
     * The page of a payment page that could not be opened, its outcome not known: never "expired", as nothing ended; the
     * buyer tries again for the same order, by the same pay address. A plain page, 503, never kept by a cache.
     */
    private function showPayRetry(string $payUrl): never
    {
        Factory::getLanguage()->load('plg_pcp_paymenthood', JPATH_PLUGINS . '/pcp/paymenthood');

        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');

        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">'
           . '<title>PaymentHood</title></head><body>'
           . '<p style="font-family:sans-serif;padding:8px 12px;background:#fff3cd;border-radius:4px">'
           . htmlspecialchars(Text::_('PLG_PCP_PAYMENTHOOD_PAYMENT_PAGE_UNAVAILABLE'), ENT_QUOTES, 'UTF-8') . '</p>'
           . '<p style="font-family:sans-serif;padding:0 12px"><a href="' . htmlspecialchars($payUrl, ENT_QUOTES, 'UTF-8') . '" id="ph_retry">'
           . htmlspecialchars(Text::_('PLG_PCP_PAYMENTHOOD_TRY_AGAIN'), ENT_QUOTES, 'UTF-8') . '</a></p>'
           . '</body></html>';

        exit;
    }
}
