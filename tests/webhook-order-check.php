<?php
// Plain-PHP checks for what makes a request to the plugin genuine, and what the plugin asks of Paymenthood's merchant API
// v2 for an order and does with its answer: an event is acted on only with the webhook token of one of the shop's apps and
// its Standard Webhooks signature, made with the secret of that app's shop, and the payment it names, read back, sets its
// order's status, once, in one transaction, and never moves a settled order back; an order named in the address of a
// buyer's page (the pay action, the result page) is acted on only with the proof of its buyer. No Joomla and no Phoca Cart
// needed:
//   php tests/webhook-order-check.php
// Exits 1 when an expectation fails.
//
// Joomla and Phoca Cart are replaced by the stand-ins in tests/support/. So these check the plugin's own decisions, and
// not what Joomla and Phoca Cart do around them (com_ajax, Phoca Cart's response task and info page, the session, a real
// database's row lock: the stand-in shows the transaction and the lock asked for, and takes back what a rollback must).

use Joomla\Event\Event;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Extension\Paymenthood;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\OrderProof;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\WebhookSignature;
use PaymenthoodChecks\InputStream;
use PaymenthoodChecks\RequestEnded;
use PaymenthoodChecks\Shop;
use PaymenthoodChecks\World;

// A check for the command line, and nothing a web server should answer with. (The manifest does not install tests/.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

define('_JEXEC', 1);
define('JPATH_PLUGINS', __DIR__ . '/no-plugins-here');
define('JPATH_ROOT', __DIR__ . '/no-site-here');

require __DIR__ . '/support/fake-joomla.php';
require __DIR__ . '/support/fake-phocacart.php';
require __DIR__ . '/../src/Helper/ApiClient.php';
require __DIR__ . '/../src/Helper/AssetVersion.php';
require __DIR__ . '/../src/Helper/ConnectionStore.php';
require __DIR__ . '/../src/Helper/CurrencyDecimals.php';
require __DIR__ . '/../src/Helper/OrderProof.php';
require __DIR__ . '/../src/Helper/ProviderIconHelper.php';
require __DIR__ . '/../src/Helper/WebhookSignature.php';
require __DIR__ . '/../src/Extension/Paymenthood.php';

const SITE_SECRET           = 'Xq7pL2mN9rT4vW1z';
const ORDER_ID              = 1001;
const ORDER_TOKEN           = 'b5c1f3e0a9d84e2c7a61';
const OTHER_ID              = 1002;
const OTHER_TOKEN           = '7d2e9a4c1f6b80535e94';
const BIG_ORDER_ID          = 1000000000;
const LIVE_KEY              = 'ph_live_0123456789ABCDEFGHIJabcdefghij0123456789Ab3xQ9';
const SANDBOX_KEY           = 'ph_sandbox_0123456789ABCDEFGHIJabcdefghij0123456789Zz7pL2';
const LIVE_WEBHOOK_TOKEN    = '4b9e1c7a2f6d8053e1a7c9b2d4f60817a3c5e7b9d1f2a4c6e8b0d2f4a6c8e0b2';
const SANDBOX_WEBHOOK_TOKEN = '9f8e7d6c5b4a39281706f5e4d3c2b1a0f9e8d7c6b5a4938271605f4e3d2c1b0a';
const PAYMENT_ID            = '06ABQ3Z1M8K2XRWD';
const BUYER_EMAIL           = 'ann@buyer.example';
const PAY_QUERY             = ['option' => 'com_ajax', 'plugin' => 'paymenthood', 'group' => 'pcp', 'format' => 'raw', 'action' => 'pay', 'shop' => 'phocacart'];
const RESULT_QUERY          = ['option' => 'com_phocacart', 'view' => 'response', 'task' => 'response.paymentrecieve', 'type' => 'paymenthood', 'mid' => '1'];
const RESULT_PATH           = 'index.php?option=com_phocacart&view=response&task=response.paymentrecieve&type=paymenthood&mid=1';
const RESULT_URL            = 'https://shop.example/' . RESULT_PATH;
const CHECKOUT_PAGE         = 'https://shop.example/index.php?option=com_phocacart&view=checkout';
const CHECKOUT_URL          = 'https://checkout-api.paymenthood.example/api/sessions/06ABQ41C2NVJ7H5T-the-payers-own';
const MERCHANT_API          = 'https://merchant-api.paymenthood.com/v2/apps/';
const STRIPE_ICON           = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

// What the console gives a shop: "whsec_" and the base64 of 32 random bytes.
define('LIVE_SIGNING_SECRET', 'whsec_' . base64_encode(hash('sha256', 'the live shop of the checks', true)));
define('SANDBOX_SIGNING_SECRET', 'whsec_' . base64_encode(hash('sha256', 'the sandbox shop of the checks', true)));

/** A connection as version 1.1.0 stored it: v1 tokens, and no shop. */
function v1Connection(): array
{
    return [
        'project_id'                     => '5f0c9a1e-2b3c-4d5e-8f90-a1b2c3d4e5f6',
        'project_name'                   => 'Shop A',
        'live_app_id'                    => 'liveapp',
        'live_token'                     => 'live.v1token',
        'live_webhook_secret'            => LIVE_WEBHOOK_TOKEN,
        'live_webhook_signing_secret'    => LIVE_SIGNING_SECRET,
        'sandbox_app_id'                 => 'sandboxapp',
        'sandbox_token'                  => 'sandbox.v1token',
        'sandbox_webhook_secret'         => SANDBOX_WEBHOOK_TOKEN,
        'sandbox_webhook_signing_secret' => SANDBOX_SIGNING_SECRET,
    ];
}

/** A payment of the order as the merchant API v2 shows it: captured and ready, unless $fields say otherwise. */
function payment(array $fields = []): array
{
    return $fields + [
        'paymentId'           => PAYMENT_ID,
        'referenceId'         => (string) ORDER_ID,
        'status'              => 'captured',
        'amount'              => ['value' => '25.00', 'currency' => 'EUR'],
        'capturedAmount'      => ['value' => '25.00', 'currency' => 'EUR'],
        'captureMode'         => 'automatic',
        'customer'            => ['customerId' => '7'],
        'order'               => ['id' => (string) ORDER_ID, 'description' => 'Order #' . ORDER_ID],
        'review'              => ['status' => 'notRequired', 'reasons' => []],
        'readyForFulfillment' => true,
        'revision'            => '639010134724410000',
        'profileId'           => '9b1d2c3e-4f50-4a6b-8c7d-0e1f2a3b4c5d',
        'gateway'             => ['type' => 'Stripe', 'transactionId' => 'pi_3Q'],
        'fees'                => [
            'appFee'              => ['value' => '0.25', 'currency' => 'EUR'],
            'providerFee'         => ['value' => '0.63', 'currency' => 'EUR'],
            'net'                 => ['value' => '24.12', 'currency' => 'EUR'],
            'isProviderFeeActual' => false,
        ],
        'createTime'          => '2026-12-02T10:00:00Z',
        'updateTime'          => '2026-12-02T10:01:00Z',
    ];
}

/** The order's payment still open to pay. */
function openPayment(array $fields = []): array
{
    return payment($fields + ['status' => 'created', 'readyForFulfillment' => false, 'capturedAmount' => null, 'fees' => null]);
}

/** A refusal of the merchant API v2, as PaymentHood writes one (RFC 9457). */
function problem(int $status, string $code, string $detail): string
{
    return json_encode([
        'type'     => 'https://paymenthood.com/developer/v2/#errors',
        'title'    => 'The request was refused',
        'status'   => $status,
        'detail'   => $detail,
        'instance' => '/v2/apps/liveapp/payments',
        'code'     => $code,
        'traceId'  => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
    ]);
}

// The pay action ends with exit once it acted, so it runs in a process of its own (see "The pay action").
if (($argv[1] ?? '') === 'child-pay') {
    $scenario    = $argv[2] ?? '';
    $unreachable = new RuntimeException('Operation timed out after 30001 milliseconds: merchant-api.paymenthood.com');

    shop();
    paymenthood([], [
        'created'              => [],
        'guest'                => [],
        'phone'                => [],
        'local-phone'          => [],
        'paid-order'           => [],
        'failed-order'         => [],
        'other-app'            => [],
        'other-method'         => [],
        'v1-connection'        => [],
        'conflict'             => ['create' => [409, problem(409, 'referenceConflict', 'The reference names another payment of this shop.')],
            'list' => [200, json_encode(['payments' => [openPayment()]])]],
        'conflict-other-amount' => ['create' => [409, problem(409, 'referenceConflict', 'The reference names another payment of this shop.')],
            'list' => [200, json_encode(['payments' => [openPayment(['amount' => ['value' => '20.00', 'currency' => 'EUR']])]])]],
        'already-paid'         => ['create' => [200, json_encode(payment())]],
        'authorized'           => ['create' => [200, json_encode(openPayment(['status' => 'authorized']))]],
        'ended'                => ['create' => [200, json_encode(payment(['status' => 'expired', 'readyForFulfillment' => false]))]],
        'inactive'             => ['create' => [400, problem(400, 'appInactive', 'App is not active.')]],
        'inactive-session'     => ['session' => [400, problem(400, 'appInactive', 'App is not active.')]],
        'no-gateway'           => ['create' => [400, problem(400, 'invalidPaymentProfile', 'Can not find any profile for the app for specific currency.')]],
        'failure'              => ['create' => [500, problem(500, 'internalError', 'Its trace id names it in PaymentHood\'s log.')]],
        'unreachable'          => ['create' => $unreachable],
        'invalid-request'      => ['create' => [400, problem(400, 'invalidRequest', 'returnUrl must be an absolute https URL. Got: \''
            . RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID) . '\'; \'' . BUYER_EMAIL . '\' is no email.')]],
        'lookup-fails'         => ['create' => [409, problem(409, 'referenceConflict', 'The reference names another payment of this shop.')],
            'list' => [500, problem(500, 'internalError', 'Its trace id names it in PaymentHood\'s log.')]],
        'session-fails'        => ['session' => [500, problem(500, 'internalError', 'Its trace id names it in PaymentHood\'s log.')]],
        'session-unreachable'  => ['session' => $unreachable],
        'wrong-reference'      => ['create' => [201, json_encode(openPayment(['referenceId' => '1002']))]],
        'no-id'                => ['create' => [201, json_encode(array_diff_key(openPayment(), ['paymentId' => 1]))]],
        'empty-body'           => ['create' => [201, '']],
        'null-body'            => ['create' => [200, 'null']],
        'invalid-body'         => ['create' => [201, '{"paymentId": "06ABQ3Z1M8K2XRWD", ']],
        'unknown-status'       => ['create' => [201, json_encode(openPayment(['status' => 'refunding']))]],
        'no-status'            => ['create' => [201, json_encode(array_diff_key(openPayment(), ['status' => 1]))]],
        'created-other-amount' => ['create' => [201, json_encode(openPayment(['amount' => ['value' => '20.00', 'currency' => 'EUR']]))]],
        'created-other-currency' => ['create' => [201, json_encode(openPayment(['amount' => ['value' => '25.00', 'currency' => 'USD']]))]],
        'paid-other-amount'    => ['create' => [200, json_encode(payment(['amount' => ['value' => '20.00', 'currency' => 'EUR']]))]],
        'authorized-other-amount' => ['create' => [200, json_encode(openPayment(['status' => 'authorized', 'amount' => ['value' => '20.00', 'currency' => 'EUR']]))]],
        'conflict-captured-other-amount' => ['create' => [409, problem(409, 'referenceConflict', 'The reference names another payment of this shop.')],
            'list' => [200, json_encode(['payments' => [payment(['amount' => ['value' => '20.00', 'currency' => 'EUR']])]])]],
        'conflict-inactive'    => ['create' => [409, problem(409, 'referenceConflict', 'The reference names another payment of this shop.')],
            'list' => [400, problem(400, 'appInactive', 'App is not active.')]],
        'lookup-refused-quoting' => ['create' => [409, problem(409, 'referenceConflict', 'The reference names another payment of this shop.')],
            'list' => [400, problem(400, 'invalidRequest', 'Not a list of \'' . RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID)
                . '\' for \'' . BUYER_EMAIL . '\' with ' . LIVE_WEBHOOK_TOKEN . '.')]],
        'no-amount'            => ['create' => [201, json_encode(array_diff_key(openPayment(), ['amount' => 1]))]],
        'malformed-amount'     => ['create' => [201, json_encode(openPayment(['amount' => ['value' => '25,00', 'currency' => 'EUR']]))]],
        'amount-no-currency'   => ['create' => [201, json_encode(openPayment(['amount' => ['value' => '25.00']]))]],
        'jpy'                  => ['create' => [201, json_encode(openPayment(['amount' => ['value' => '1234', 'currency' => 'JPY']]))]],
        'usd'                  => ['create' => [201, json_encode(openPayment(['amount' => ['value' => '12.50', 'currency' => 'USD']]))]],
        'jpy-fraction'         => ['create' => [201, json_encode(openPayment(['amount' => ['value' => '1235', 'currency' => 'JPY']]))]],
        'note-fails'           => [],
        'method-changed'       => [],
        'settled-meanwhile'    => [],
        'edited-meanwhile'     => [],
        'currency-edited-meanwhile' => [],
        'other-payment-noted'  => [],
        'other-app-ended'      => ['read' => [200, json_encode(payment(['status' => 'failed', 'readyForFulfillment' => false]))]],
        'other-app-open'       => ['read' => [200, json_encode(openPayment())]],
        'other-app-unreadable' => ['read' => $unreachable],
        'other-app-inactive'   => ['read' => [400, problem(400, 'appInactive', 'App is not active.')]],
        'other-app-gone'       => [],
        'big-order'            => [],
        'zero-total'           => [],
        'no-currency'          => [],
        'no-site-url'          => [],
        'live-site'            => [],
        'live-site-http'       => [],
        'request-host'         => [],
        'events-missing'       => [],
        'events-missing-other' => [],
        'socket-first'         => [],
        'no-safe-transport'    => [],
        'redirected'           => ['create' => [307, '']],
    ][$scenario] ?? ['create' => [404, '']]);

    if ($scenario === 'note-fails') {
        World::$dbFailsWrites = true;
    }

    // A site without curl, whose Joomla takes its socket transport before stream; one with neither curl nor stream.
    if ($scenario === 'socket-first' || $scenario === 'no-safe-transport') {
        World::$transports = $scenario === 'socket-first' ? ['socket', 'stream'] : ['socket'];
    }

    // What another request does between the pay action's own checks and the lock of the order's row.
    Shop::$onLock = [
        'method-changed'            => static function (int $id): void { Shop::$paymentMethods = [3 => 'cod', 4 => 'cod']; },
        'settled-meanwhile'         => static function (int $id): void { Shop::$orders[$id]->status_id = 2; },
        'edited-meanwhile'          => static function (int $id): void { Shop::$totals[$id] = [(object) ['type' => 'brutto', 'amount' => '30.00', 'amount_currency' => '0']]; },
        'currency-edited-meanwhile' => static function (int $id): void { Shop::$orders[$id]->currency_code = 'USD'; },
    ][$scenario] ?? null;

    if (str_starts_with($scenario, 'other-app-')) {
        Shop::$orders[ORDER_ID]->params_payment = json_encode(['method' => 'paymenthood', 'ph_payment_id' => PAYMENT_ID,
            'ph_app_id' => $scenario === 'other-app-gone' ? 'oldapp' : 'sandboxapp']);
    }

    if ($scenario === 'zero-total') {
        Shop::$totals[ORDER_ID] = [(object) ['type' => 'brutto', 'amount' => '0', 'amount_currency' => '0']];
    }

    if ($scenario === 'no-currency') {
        Shop::$orders[ORDER_ID]->currency_code = '';
    }

    // An order in a currency of no decimals (JPY), one in a currency of two (USD), and one in JPY whose total has a
    // fraction of a yen (of a tax, say), which JPY can't hold.
    if (in_array($scenario, ['jpy', 'usd', 'jpy-fraction'], true)) {
        Shop::$orders[ORDER_ID]->currency_code = $scenario === 'usd' ? 'USD' : 'JPY';
        Shop::$totals[ORDER_ID] = [(object) ['type' => 'brutto', 'amount' => ['jpy' => '1234.00', 'usd' => '12.5', 'jpy-fraction' => '1234.56'][$scenario],
            'amount_currency' => '0']];
    }

    $payOrder = ORDER_ID;
    $payProof = proofOf(ORDER_ID);

    if ($scenario === 'big-order') {
        $payOrder = BIG_ORDER_ID;
        $payProof = OrderProof::make(BIG_ORDER_ID, 'c0ffee00c0ffee00c0ff', SITE_SECRET);
        Shop::addOrder(BIG_ORDER_ID, 'c0ffee00c0ffee00c0ff', 7);
    }

    if ($scenario === 'other-payment-noted') {
        Shop::$orders[ORDER_ID]->params_payment = json_encode(['method' => 'paymenthood', 'ph_payment_id' => 'OTHERPAYMENT0001', 'ph_app_id' => 'liveapp']);
    }

    if ($scenario === 'no-site-url') {
        storedConnection(['site_url' => null]);
    }

    if ($scenario === 'live-site' || $scenario === 'live-site-http') {
        World::$config['live_site'] = $scenario === 'live-site' ? 'https://www.shop.example' : 'http://www.shop.example';
    }

    if ($scenario === 'request-host') {
        World::$base = 'https://another-host.example/';
    }

    if ($scenario === 'events-missing' || $scenario === 'events-missing-other') {
        storedConnection([$scenario === 'events-missing' ? 'live_events_subscribed' : 'sandbox_events_subscribed' => '']);
    }

    if ($scenario === 'guest') {
        Shop::$orders[ORDER_ID]->user_id = 0;
    }

    if ($scenario === 'phone' || $scenario === 'local-phone') {
        Shop::$billing['phone_1'] = $scenario === 'phone' ? '+1 (415) 555-0123' : '0415 555 0123';
    }

    if ($scenario === 'paid-order' || $scenario === 'failed-order') {
        Shop::$orders[ORDER_ID]->status_id = $scenario === 'paid-order' ? 2 : 4;
    }

    if ($scenario === 'other-app') {
        Shop::$orders[ORDER_ID]->params_payment = json_encode(['method' => 'paymenthood', 'ph_payment_id' => PAYMENT_ID, 'ph_app_id' => 'sandboxapp']);
    }

    if ($scenario === 'other-method') {
        Shop::$orders[ORDER_ID]->payment_id = 4;
    }

    if ($scenario === 'v1-connection') {
        World::$row->custom_data = json_encode(['paymenthood_connection' => v1Connection()]);
    }

    World::request('GET', PAY_QUERY + ['order_id' => (string) $payOrder, 'ph_proof' => $payProof]);

    ob_start();
    register_shutdown_function(static function (): void {
        $output = (string) ob_get_clean();

        echo json_encode([
            'output'        => $output,
            'code'          => http_response_code(),
            'location'      => Shop::location(),
            'calls'         => World::$httpCalls,
            'logs'          => World::$logs,
            'messages'      => World::$messages,
            'statusChanges' => Shop::$statusChanges,
            'writes'        => Shop::$writes,
            'params'        => Shop::paymentParams(ORDER_ID),
        ]);
    });

    try {
        (new Paymenthood())->onAjaxPaymenthood(new Event('onAjaxPaymentHood'));
    } catch (RequestEnded $ended) {
        exit; // a refusal's page, ended by close()
    }

    exit(3); // not reached: the action ends the request itself
}

// Nothing is printed before the end: the plugin sets response headers, which PHP refuses once output has started.
ob_start();

$failures   = 0;
$finished   = false;
$secrets    = [];
$outputs    = [];
$childLogs  = [];
$childCalls = [];
$allHeaders = [];
$lastEvent  = null;

// Code under test that ends the process (an exit where none is expected) must not pass for a clean run.
register_shutdown_function(static function () use (&$finished): void {
    if (!$finished) {
        echo "\nFAIL  the checks ended early: something ended the process before the last check.\n";

        exit(1);
    }
});

/** The command line has no getallheaders(). This one is a web server's, which gives what $allHeaders holds. */
if (!function_exists('getallheaders')) {
    function getallheaders(): array
    {
        return $GLOBALS['allHeaders'];
    }
}

function check(string $name, bool $condition): void
{
    global $failures;

    if (!$condition) {
        $failures++;
        echo "FAIL  $name\n";

        return;
    }

    echo "ok    $name\n";
}

function expect(string $name, string $expected, string $actual): void
{
    check($name . ($actual === $expected ? '' : " (expected $expected, got $actual)"), $actual === $expected);
}

function section(string $title): void
{
    echo "\n$title\n";
}

/** A value that must never be in a log, nor in a page the plugin prints. */
function secret(string $value): string
{
    global $secrets;
    $secrets[$value] = true;

    return $value;
}

function proofOf(int $orderId): string
{
    return OrderProof::make($orderId, $orderId === ORDER_ID ? ORDER_TOKEN : OTHER_TOKEN, SITE_SECRET);
}

/**
 * A shop connected to a project, in live mode, with two orders of this plugin's method that wait for their payment, and a
 * guest on the site. Its statuses: paid 2, pending 1, failed 4, cancelled 5; Phoca Cart gives a new order 1.
 */
function shop(array $connection = []): void
{
    World::reset();
    Shop::reset();
    World::$client = 'site';
    World::$user   = World::guest();
    World::$base   = 'https://shop.example/';
    World::$config = ['secret' => SITE_SECRET];

    World::$row->params      = '{"sandbox":"0","order_status_success":"2","order_status_pending":"1","order_status_failed":"4","order_status_cancelled":"5"}';
    World::$row->custom_data = json_encode(['paymenthood_connection' => $connection + [
        'project_id'                     => '5f0c9a1e-2b3c-4d5e-8f90-a1b2c3d4e5f6',
        'project_name'                   => 'Shop A',
        'live_app_id'                    => 'liveapp',
        'live_shop_id'                   => '6a1f0c3e-9b2d-4e5f-8a7b-1c2d3e4f5a6b',
        'live_token'                     => LIVE_KEY,
        'live_webhook_secret'            => LIVE_WEBHOOK_TOKEN,
        'live_webhook_signing_secret'    => LIVE_SIGNING_SECRET,
        'sandbox_app_id'                 => 'sandboxapp',
        'sandbox_shop_id'                => '7b2a1d4f-0c3e-4f6a-9b8c-2d3e4f5a6b7c',
        'sandbox_token'                  => SANDBOX_KEY,
        'sandbox_webhook_secret'         => SANDBOX_WEBHOOK_TOKEN,
        'sandbox_webhook_signing_secret' => SANDBOX_SIGNING_SECRET,
        'site_url'                       => 'https://shop.example/',
        'live_events_subscribed'         => '1',
        'sandbox_events_subscribed'      => '1',
    ]]);

    Shop::addOrder(ORDER_ID, ORDER_TOKEN, 7);
    Shop::addOrder(OTHER_ID, OTHER_TOKEN, 8);
    paymenthood();
}

/** The shop in sandbox mode, its statuses as shop()'s. */
function sandboxMode(): void
{
    World::$row->params = '{"sandbox":"1","order_status_success":"2","order_status_pending":"1","order_status_failed":"4","order_status_cancelled":"5"}';
}

/**
 * The order's payment noted on it, as the pay action notes it before it sends the buyer to pay ($app's PAYMENT_ID), with
 * $fields beside it (a revision, say).
 */
function bound(array $fields = [], string $app = 'liveapp'): void
{
    Shop::$orders[ORDER_ID]->params_payment = json_encode(['method' => 'paymenthood', 'ph_payment_id' => PAYMENT_ID, 'ph_app_id' => $app,
        'ph_detail_url' => 'https://console.paymenthood.com/apps/' . $app . '/payments/' . PAYMENT_ID] + $fields);
}

/** The stored connection with $fields changed, a field given null taken out. */
function storedConnection(array $fields): void
{
    $connection = array_merge(json_decode((string) World::$row->custom_data, true)['paymenthood_connection'], $fields);

    World::$row->custom_data = json_encode(['paymenthood_connection' => array_filter($connection, static function ($value): bool {
        return $value !== null;
    })]);
}

/**
 * Paymenthood's side: the order's payment is payment($payment), and each call is answered as $answers says ([code, body],
 * or a \Throwable for a call that gets no answer), by its kind: create, session, list, read, profiles, methods. 'reads'
 * answers the reads of a payment by its id one by one, in order ('read', or the payment, once they are used up).
 */
function paymenthood(array $payment = [], array $answers = []): void
{
    $payment = payment($payment);
    $reads   = 0;

    World::$http = static function (string $method, string $url) use ($payment, $answers, &$reads) {
        $path = (string) parse_url($url, PHP_URL_PATH);

        if ($method === 'POST' && preg_match('#^/v2/apps/[^/]+/payments$#', $path) === 1) {
            return $answers['create'] ?? [201, json_encode(openPayment())];
        }

        if ($method === 'POST' && preg_match('#^/v2/apps/[^/]+/payments/[^/]+/checkout-sessions$#', $path) === 1) {
            return $answers['session'] ?? [201, json_encode(['sessionId' => '06ABQ41C2NVJ7H5T', 'paymentId' => PAYMENT_ID, 'url' => CHECKOUT_URL,
                'status' => 'open', 'createTime' => '2026-12-02T10:00:00Z', 'expireTime' => '2026-12-03T10:00:00Z'])];
        }

        if ($method === 'GET' && preg_match('#^/v2/apps/[^/]+/payments$#', $path) === 1) {
            return $answers['list'] ?? [200, json_encode(['payments' => [$payment]])];
        }

        if ($method === 'GET' && preg_match('#^/v2/apps/[^/]+/payments/[^/]+$#', $path) === 1) {
            return $answers['reads'][$reads++] ?? $answers['read'] ?? [200, json_encode($payment)];
        }

        if ($method === 'GET' && preg_match('#^/v2/apps/[^/]+/payment-profiles$#', $path) === 1) {
            return $answers['profiles'] ?? [200, '[{"profileId":"9b1d2c3e-4f50-4a6b-8c7d-0e1f2a3b4c5d","name":"Stripe EUR","providerType":"Stripe","currency":"EUR","paymentMethodType":"CreditCard","canSaveMethods":true}]'];
        }

        if ($method === 'GET' && str_ends_with($path, '/payment-checkout-methods')) {
            return $answers['methods'] ?? [200, '[{"checkoutMethod":"CreditCard"}]'];
        }

        return [404, ''];
    };
}

/** One request to the plugin: what it printed. World and Shop hold the rest, and $lastEvent what the plugin put in its event. */
function run(string $event, string $method, array $query = [], array $arguments = []): string
{
    global $outputs, $lastEvent;

    World::request($method, $query);
    World::$httpCalls   = [];
    World::$queries     = [];
    World::$tableWrites = [];
    World::$logs        = [];
    Shop::request();
    http_response_code(200);

    $lastEvent = new Event($event, $arguments);
    ob_start();

    try {
        (new Paymenthood())->$event($lastEvent);
    } catch (RequestEnded $ended) {
        // ended as Joomla ends a request: after a redirect, or by close()
    } catch (\Throwable $unexpected) {
        ob_end_clean();

        throw $unexpected;
    }

    return $outputs[] = (string) ob_get_clean();
}

/** An event Paymenthood posts for a change of the order's payment: a CloudEvent of the app, as the merchant API v2 writes one. */
function cloudEvent(string $appId = 'liveapp', $type = 'payment.updated', ?array $data = null): string
{
    $event = [
        'specversion'     => '1.0',
        'id'              => '5f0c7f6e-2a8e-4c86-9a8c-0f1d4a0c2f11',
        'source'          => '/v2/apps/' . $appId,
        'type'            => $type,
        'subject'         => 'payments/' . PAYMENT_ID,
        'time'            => '2026-12-02T10:01:00.4410000Z',
        'datacontenttype' => 'application/json',
        'data'            => $data ?? ['paymentId' => PAYMENT_ID, 'revision' => '639010134724410000'],
    ];

    if ($type === null) {
        unset($event['type']);
    }

    return json_encode($event, JSON_UNESCAPED_SLASHES);
}

/**
 * The Standard Webhooks headers of a body signed with a secret at a time, made here as the specification says, apart
 * from the plugin's code. The secrets of these checks are base64, with whsec_ before it.
 */
function signed(string $body, string $secret, int $time, string $id = 'msg_2Lq8xVb4Jm0Rk7Tz'): array
{
    $key = base64_decode(substr($secret, 6), true);

    return [
        'webhook-id'        => secret($id),
        'webhook-timestamp' => (string) $time,
        'webhook-signature' => secret('v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $time . '.' . $body, (string) $key, true))),
    ];
}

/**
 * An event to the shop, with an app's token and the headers given ($_SERVER's, as most servers give them): what the
 * plugin printed.
 */
function webhook(string $body, ?array $headers, string $token = LIVE_WEBHOOK_TOKEN): string
{
    secret($body);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;

    foreach ($headers ?? [] as $name => $value) {
        $_SERVER['HTTP_' . strtoupper(strtr($name, '-', '_'))] = $value;
    }

    InputStream::install($body);

    try {
        return run('onPCPonPaymentWebhook', 'POST', [], ['eventData' => ['pluginname' => 'paymenthood'], 'paymentId' => 3]);
    } finally {
        InputStream::remove();
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_WEBHOOK_ID'], $_SERVER['HTTP_WEBHOOK_TIMESTAMP'], $_SERVER['HTTP_WEBHOOK_SIGNATURE']);
    }
}

/** The live app's event of the order's payment, signed now with the live shop's secret: what the plugin printed. */
function liveEvent(): string
{
    $body = cloudEvent();

    return webhook($body, signed($body, LIVE_SIGNING_SECRET, time()));
}

/** The sandbox app's event of the order's payment, with its token, signed now with the sandbox shop's secret. */
function sandboxEvent(): string
{
    $body = cloudEvent('sandboxapp');

    return webhook($body, signed($body, SANDBOX_SIGNING_SECRET, time()), SANDBOX_WEBHOOK_TOKEN);
}

/** An event of the live app, signed now: its type and data as given. */
function liveEventOf($type, ?array $data = null): string
{
    $body = cloudEvent('liveapp', $type, $data);

    return webhook($body, signed($body, LIVE_SIGNING_SECRET, time()));
}

/** The result page of a payment, where Paymenthood sends the buyer back, with $query in its address. */
function resultPage(array $query): string
{
    return run('onPCPafterRecievePayment', 'GET', RESULT_QUERY + $query, ['eventData' => ['pluginname' => 'paymenthood'], 'message' => [], 'mid' => 1]);
}

/** The result page of the order, with its proof. */
function ordersResultPage(): string
{
    return resultPage(['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
}

/** The card the result page shows, its HTML. */
function resultCard(): string
{
    global $lastEvent;

    return (string) ($lastEvent->getArgument('message')['payment_nodownload'] ?? '');
}

/** Phoca Cart's payment page of an order: the form the plugin adds to it. */
function payForm(int $orderId): string
{
    global $lastEvent;

    $view      = new PhocacartOrderView();
    $orderData = [
        'common'   => $view->getItemCommon($orderId),
        'bas'      => $view->getItemBaS($orderId, 1),
        'products' => $view->getItemProducts($orderId),
        'total'    => $view->getItemTotal($orderId),
    ];

    run('onPCPbeforeSetPaymentForm', 'GET', ['option' => 'com_phocacart', 'view' => 'payment'], [
        'eventData' => ['pluginname' => 'paymenthood'],
        'orderData' => $orderData,
        'form'      => '',
    ]);

    return (string) $lastEvent->getArgument('form');
}

/** The pay action of the plugin, run in a process of its own: what it did, as the child-pay part of this file tells it. */
function payInChild(string $scenario): array
{
    global $childLogs, $childCalls;

    $answer = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' child-pay ' . escapeshellarg($scenario)), true);
    $answer = is_array($answer) ? $answer : ['output' => '', 'code' => 0, 'location' => null, 'calls' => [], 'logs' => [], 'messages' => [],
        'statusChanges' => [], 'writes' => [], 'params' => []];

    $childLogs  = array_merge($childLogs, $answer['logs']);
    $childCalls = array_merge($childCalls, $answer['calls']);

    return $answer;
}

/** The calls of one method among $calls. */
function callsOf(array $calls, string $method): array
{
    return array_values(array_filter($calls, static function (array $call) use ($method): bool {
        return $call['method'] === $method;
    }));
}

/** The body of the first payment a pay action made, decoded. */
function paymentMade(array $paid): array
{
    $posts = callsOf($paid['calls'], 'POST');

    return json_decode((string) ($posts[0]['body'] ?? ''), true) ?: [];
}

function queried(string $table): bool
{
    foreach (World::$queries as $query) {
        if (strpos($query, $table) !== false) {
            return true;
        }
    }

    return false;
}

function logText(): string
{
    return implode("\n", World::$logs);
}

/** The priority of the last line logged that holds a text, in any check so far; null where none does. */
function levelOf(string $text): ?int
{
    for ($i = count(World::$allLogs) - 1; $i >= 0; $i--) {
        if (strpos(World::$allLogs[$i], $text) !== false) {
            return World::$allLevels[$i] ?? null;
        }
    }

    return null;
}

/** The query of an address, as PHP reads it. */
function queryOf(?string $url): array
{
    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

    return $query;
}

/** The retry page's Try again address, decoded, or ''. */
function retryLink(string $page): string
{
    return preg_match('/<a href="([^"]*)" id="ph_retry">/', $page, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
}

foreach ([SITE_SECRET, ORDER_TOKEN, OTHER_TOKEN, LIVE_WEBHOOK_TOKEN, SANDBOX_WEBHOOK_TOKEN, LIVE_SIGNING_SECRET, SANDBOX_SIGNING_SECRET,
    substr(LIVE_SIGNING_SECRET, 6), substr(SANDBOX_SIGNING_SECRET, 6), LIVE_KEY, SANDBOX_KEY, 'live.v1token', 'sandbox.v1token', CHECKOUT_URL,
    BUYER_EMAIL, 'paymentKey-of-the-request'] as $value) {
    secret($value);
}

// ---------------------------------------------------------------------------------------------------------------------
section('The signature of a webhook (WebhookSignature::verify)');

// The example of the Standard Webhooks specification, which GrayMint's own test (SignatureTest.cs) signs too.
$specSecret = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
$specId     = 'msg_p5jXN8AQM9LWM0D4loKWxJek';
$specTime   = '1614265330';
$specBody   = '{"test": 2432232314}';
$specSign   = 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=';
$now        = 1614265330;

function verify(?string $id, ?string $timestamp, ?string $signature, string $body, string $secret, int $now): string
{
    return WebhookSignature::verify($id, $timestamp, $signature, $body, $secret, $now);
}

expect('the specification\'s example is valid', 'valid', verify($specId, $specTime, $specSign, $specBody, $specSecret, $now));
expect('and with the same secret without whsec_', 'valid', verify($specId, $specTime, $specSign, $specBody, 'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', $now));
expect('a body with one byte more is a mismatch', 'mismatch', verify($specId, $specTime, $specSign, $specBody . ' ', $specSecret, $now));
expect('the same JSON written again (json_encode) is a mismatch', 'mismatch', verify($specId, $specTime, $specSign, json_encode(json_decode($specBody)), $specSecret, $now));
expect('another id is a mismatch', 'mismatch', verify('msg_p5jXN8AQM9LWM0D4loKWxJel', $specTime, $specSign, $specBody, $specSecret, $now));
expect('another timestamp, inside the window, is a mismatch', 'mismatch', verify($specId, '1614265331', $specSign, $specBody, $specSecret, $now));
expect('another secret is a mismatch', 'mismatch', verify($specId, $specTime, $specSign, $specBody, 'whsec_' . base64_encode(random_bytes(24)), $now));

expect('signed 300 seconds before the shop\'s clock is inside the window', 'valid', verify($specId, $specTime, $specSign, $specBody, $specSecret, $now + 300));
expect('signed 300 seconds after it too', 'valid', verify($specId, $specTime, $specSign, $specBody, $specSecret, $now - 300));
expect('signed 301 seconds before it is outside the window', 'outside_window', verify($specId, $specTime, $specSign, $specBody, $specSecret, $now + 301));
expect('signed 301 seconds after it too', 'outside_window', verify($specId, $specTime, $specSign, $specBody, $specSecret, $now - 301));

$difference = null;
WebhookSignature::verify($specId, $specTime, $specSign, $specBody, $specSecret, $now + 400, $difference);
$ahead = $difference;
WebhookSignature::verify($specId, $specTime, $specSign, $specBody, $specSecret, $now - 400, $difference);
check('the clocks\' difference is told, either way', $ahead === 400 && $difference === -400);

foreach (['the id' => 0, 'the timestamp' => 1, 'the signature' => 2] as $what => $index) {
    $absent = [$specId, $specTime, $specSign];
    $absent[$index] = null;
    expect("without $what it is missing", 'missing', verify($absent[0], $absent[1], $absent[2], $specBody, $specSecret, $now));
    $absent[$index] = '  ';
    expect("with $what blank too", 'missing', verify($absent[0], $absent[1], $absent[2], $specBody, $specSecret, $now));
}

foreach (['letters' => 'yesterday', 'a negative number' => '-1614265330', 'a fraction' => '1614265330.5', '13 digits' => '1614265330000',
    'a space before it' => ' 1614265330', 'a new line after it' => "1614265330\n"] as $what => $timestamp) {
    expect("a timestamp of $what is malformed", 'malformed', verify($specId, $timestamp, $specSign, $specBody, $specSecret, $now));
}

foreach (['no version' => 'g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=', 'a version alone' => 'v1', 'an empty signature' => 'v1,',
    'no comma' => 'v1g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=', 'version 2 alone' => 'v2,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
    'another version name' => 'V1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE='] as $what => $signature) {
    expect("a signature with $what is malformed", 'malformed', verify($specId, $specTime, $signature, $specBody, $specSecret, $now));
}

$wrongEntry = 'v1,' . base64_encode(random_bytes(32));
expect('two entries, the second the right one: valid', 'valid', verify($specId, $specTime, $wrongEntry . ' ' . $specSign, $specBody, $specSecret, $now));
expect('two entries, the first the right one: valid', 'valid', verify($specId, $specTime, $specSign . ' ' . $wrongEntry, $specBody, $specSecret, $now));
expect('two entries, neither the right one: a mismatch', 'mismatch', verify($specId, $specTime, $wrongEntry . ' ' . $wrongEntry, $specBody, $specSecret, $now));
expect('entries with more than one space between them: valid', 'valid', verify($specId, $specTime, $wrongEntry . '   ' . $specSign, $specBody, $specSecret, $now));
expect('a v2 entry beside the right v1 entry is not read: valid', 'valid', verify($specId, $specTime, 'v2,AAAA ' . $specSign, $specBody, $specSecret, $now));
expect('the right signature under v2, beside a wrong v1 entry, is not read: a mismatch', 'mismatch',
    verify($specId, $specTime, $wrongEntry . ' v2,' . substr($specSign, 3), $specBody, $specSecret, $now));
expect('the right signature in other letter case is a mismatch', 'mismatch', verify($specId, $specTime, 'v1,' . strtolower(substr($specSign, 3)), $specBody, $specSecret, $now));

// A secret in base64url (made before the standard one), whose bytes give both "-" and "_" there.
$urlBytes  = "\xfb\xff\xbf" . random_bytes(29);
$urlSecret = 'whsec_' . rtrim(strtr(base64_encode($urlBytes), '+/', '-_'), '=');
$urlSign   = 'v1,' . base64_encode(hash_hmac('sha256', $specId . '.' . $specTime . '.' . $specBody, $urlBytes, true));
check('(the base64url secret has - and _ in it, and no padding)', strpos($urlSecret, '-') !== false && strpos($urlSecret, '_', 6) !== false
    && strpos($urlSecret, '=') === false);
expect('a base64url secret is read as the bytes it stands for', 'valid', verify($specId, $specTime, $urlSign, $specBody, $urlSecret, $now));
expect('and as plain base64, padded, the same', 'valid', verify($specId, $specTime, $urlSign, $specBody, 'whsec_' . base64_encode($urlBytes), $now));

foreach (['not base64' => 'whsec_not*base64!', 'of a length base64 cannot have' => 'whsec_abcde', 'whsec_ alone' => 'whsec_'] as $what => $plainSecret) {
    $plainSign = 'v1,' . base64_encode(hash_hmac('sha256', $specId . '.' . $specTime . '.' . $specBody, $plainSecret, true));
    expect("a secret $what is its own text, whsec_ and all", 'valid', verify($specId, $specTime, $plainSign, $specBody, $plainSecret, $now));
}

$withoutPrefix = 'v1,' . base64_encode(hash_hmac('sha256', $specId . '.' . $specTime . '.' . $specBody, 'not*base64!', true));
expect('(and not that text without whsec_)', 'mismatch', verify($specId, $specTime, $withoutPrefix, $specBody, 'whsec_not*base64!', $now));

$emptyKeySign = 'v1,' . base64_encode(hash_hmac('sha256', $specId . '.' . $specTime . '.' . $specBody, '', true));
expect('an empty secret is never valid, not even with the signature of an empty key', 'mismatch', verify($specId, $specTime, $emptyKeySign, $specBody, '', $now));

check('a header is read from $_SERVER', WebhookSignature::header('webhook-id', ['HTTP_WEBHOOK_ID' => 'msg_1'], []) === 'msg_1');
check('and from getallheaders() where $_SERVER lacks it, its name in any case', WebhookSignature::header('webhook-id', [], ['Webhook-Id' => 'msg_2']) === 'msg_2'
    && WebhookSignature::header('webhook-timestamp', ['HTTP_WEBHOOK_TIMESTAMP' => ''], ['WEBHOOK-TIMESTAMP' => '3']) === '3');
check('$_SERVER first', WebhookSignature::header('webhook-id', ['HTTP_WEBHOOK_ID' => 'msg_1'], ['webhook-id' => 'msg_2']) === 'msg_1');
check('a header neither has is null, and one of a longer name is not it', WebhookSignature::header('webhook-id', [], []) === null
    && WebhookSignature::header('webhook-id', ['HTTP_WEBHOOK_IDS' => 'x'], ['webhook-ids' => 'y', 'x-webhook-id' => 'z']) === null);

// ---------------------------------------------------------------------------------------------------------------------
section('The proof of an order\'s buyer (OrderProof)');

$proof = OrderProof::make(ORDER_ID, ORDER_TOKEN, SITE_SECRET);
check('the proof is the HMAC-SHA256 of the order id and token, keyed with the site secret, in hex',
    $proof === hash_hmac('sha256', 'paymenthood-order|' . ORDER_ID . '|' . ORDER_TOKEN, SITE_SECRET) && preg_match('/^[0-9a-f]{64}$/D', $proof) === 1);
expect('the right proof is valid', 'valid', OrderProof::check(ORDER_ID, ORDER_TOKEN, SITE_SECRET, $proof));
expect('with one character changed it is wrong', 'wrong', OrderProof::check(ORDER_ID, ORDER_TOKEN, SITE_SECRET, substr($proof, 0, -1) . ($proof[63] === '0' ? '1' : '0')));
expect('in capitals it is wrong', 'wrong', OrderProof::check(ORDER_ID, ORDER_TOKEN, SITE_SECRET, strtoupper($proof)));
expect('another order\'s proof is wrong', 'wrong', OrderProof::check(ORDER_ID, ORDER_TOKEN, SITE_SECRET, proofOf(OTHER_ID)));
expect('the proof of the same id with another token is wrong', 'wrong', OrderProof::check(ORDER_ID, ORDER_TOKEN, SITE_SECRET, OrderProof::make(ORDER_ID, OTHER_TOKEN, SITE_SECRET)));
expect('a proof made with another site secret is wrong', 'wrong', OrderProof::check(ORDER_ID, ORDER_TOKEN, SITE_SECRET, OrderProof::make(ORDER_ID, ORDER_TOKEN, 'another site')));
expect('no proof is missing', 'missing', OrderProof::check(ORDER_ID, ORDER_TOKEN, SITE_SECRET, ''));
expect('a proof that is no text is missing', 'missing', OrderProof::check(ORDER_ID, ORDER_TOKEN, SITE_SECRET, [$proof]));
expect('a site without a secret takes no proof', 'no_site_secret', OrderProof::check(ORDER_ID, ORDER_TOKEN, '', OrderProof::make(ORDER_ID, ORDER_TOKEN, '')));
expect('an order without a token takes none', 'no_order_token', OrderProof::check(ORDER_ID, '', SITE_SECRET, hash_hmac('sha256', 'paymenthood-order|' . ORDER_ID . '|', SITE_SECRET)));
check('and nothing is made without the site secret, the order\'s token or its id', OrderProof::make(ORDER_ID, ORDER_TOKEN, '') === ''
    && OrderProof::make(ORDER_ID, '', SITE_SECRET) === '' && OrderProof::make(0, ORDER_TOKEN, SITE_SECRET) === '');

// ---------------------------------------------------------------------------------------------------------------------
section('An event is acted on only with an app\'s token and the signature of that app\'s shop');

shop();
$body   = cloudEvent();
$output = liveEvent();
check('the live app\'s event, with its token and signed with its shop\'s secret: its order is settled', http_response_code() === 200
    && Shop::$orders[ORDER_ID]->status_id === 2 && in_array('status 1001 2', Shop::$statusChanges, true)
    && json_decode($output, true) === ['received' => true, 'order_id' => ORDER_ID, 'new_status' => 2]);
check('the payment is read back from the live app, with its key, once, with a short wait', count(World::$httpCalls) === 1
    && World::$httpCalls[0]['method'] === 'GET' && World::$httpCalls[0]['url'] === MERCHANT_API . 'liveapp/payments/' . PAYMENT_ID
    && World::$httpCalls[0]['headers']['Authorization'] === 'Bearer ' . LIVE_KEY && World::$httpCalls[0]['timeout'] <= 10);
$read  = array_search('http GET ' . MERCHANT_API . 'liveapp/payments/' . PAYMENT_ID, World::$queries, true);
$start = array_search('transaction start', World::$queries, true);
check('before the order\'s row is locked: no call is made inside the transaction', $read !== false && $start !== false && $read < $start
    && preg_grep('/^http /', array_slice(World::$queries, $start)) === []);
check('the order\'s transaction id is the payment\'s id at PaymentHood', count(Shop::$history) === 1
    && strpos(Shop::$history[0], 'Transaction ID: ' . PAYMENT_ID) !== false);
check('the order had no payment noted, and a capture made for it, its amount and currency the order\'s, takes it: the payment, its app, its page at the console, which opens it by its id, the revision read, and that the order was confirmed for it are noted',
    Shop::paymentParams(ORDER_ID) === [
        'method'        => 'paymenthood',
        'ph_payment_id' => PAYMENT_ID,
        'ph_app_id'     => 'liveapp',
        'ph_detail_url' => 'https://console.paymenthood.com/apps/liveapp/payments/' . PAYMENT_ID,
        'ph_revision'   => '639010134724410000',
        'ph_paid'       => '1',
    ]);
check('the note comes after the history entry', Shop::$writes === ['table 1001 2', 'status 1001 2', 'history 1001 2', 'note 1001']);
check('and no word of a signature in the log', strpos(logText(), 'signature') === false);

shop();
Shop::$phocaParams = ['phoca_own' => 'kept'];
liveEvent();
check('the note is written onto params_payment as it is right then: what Phoca Cart wrote there meanwhile stays',
    (Shop::paymentParams(ORDER_ID)['phoca_own'] ?? '') === 'kept' && (Shop::paymentParams(ORDER_ID)['ph_payment_id'] ?? '') === PAYMENT_ID
    && in_array('columns 1001', Shop::$reads, true));

$prettyBody = json_encode(json_decode($body), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
$signedNow  = signed($body, LIVE_SIGNING_SECRET, time());

foreach ([
    'without the signature headers'                     => [null, 'missing'],
    'without webhook-signature'                         => [array_diff_key($signedNow, ['webhook-signature' => 1]), 'missing'],
    'without webhook-id'                                => [array_diff_key($signedNow, ['webhook-id' => 1]), 'missing'],
    'with a timestamp of letters'                       => [['webhook-timestamp' => 'now'] + $signedNow, 'malformed'],
    'with a signature of another version only'          => [['webhook-signature' => 'v2,' . substr($signedNow['webhook-signature'], 3)] + $signedNow, 'malformed'],
    'signed ten minutes ago'                            => [signed($body, LIVE_SIGNING_SECRET, time() - 600), 'outside_window'],
    'signed ten minutes ahead'                          => [signed($body, LIVE_SIGNING_SECRET, time() + 600), 'outside_window'],
    'signed with a secret that is not the shop\'s'      => [signed($body, 'whsec_' . base64_encode(random_bytes(32)), time()), 'mismatch'],
    'signed with the sandbox shop\'s secret'            => [signed($body, SANDBOX_SIGNING_SECRET, time()), 'mismatch'],
    'signed for another event'                          => [signed(cloudEvent('liveapp', 'payment.updated', ['paymentId' => 'OTHERPAYMENT0001', 'revision' => '1']), LIVE_SIGNING_SECRET, time()), 'mismatch'],
    'signed for the same JSON written otherwise'        => [signed($prettyBody, LIVE_SIGNING_SECRET, time()), 'mismatch'],
    'with another id than the one signed'               => [['webhook-id' => 'msg_another'] + $signedNow, 'mismatch'],
] as $what => [$headers, $reason]) {
    shop();
    $output = webhook($body, $headers);
    check("$what: 401, and nothing of any order is read or changed", http_response_code() === 401 && $output === ''
        && Shop::$reads === [] && Shop::$statusChanges === [] && World::$httpCalls === [] && !queried('#__phocacart_orders')
        && Shop::$orders[ORDER_ID]->status_id === 1);
    check("$what: one line in the log says why ($reason)", substr_count(logText(), 'invalid signature') === 1
        && strpos(logText(), 'Webhook rejected — invalid signature (' . $reason . ')') !== false);
}

shop();
webhook($body, signed($body, LIVE_SIGNING_SECRET, time() - 600));
check('outside the window, the log tells the clocks\' difference in seconds',
    preg_match('/minus the time it was signed at is (\d+) seconds/', logText(), $match) === 1 && abs((int) $match[1] - 600) <= 2);

shop();
webhook($body, signed($body, LIVE_SIGNING_SECRET, time() + 600));
check('either way', preg_match('/minus the time it was signed at is (-\d+) seconds/', logText(), $match) === 1 && abs((int) $match[1] + 600) <= 2);

shop();
webhook($body, signed($body, 'whsec_' . base64_encode(random_bytes(32)), time()));
check('a mismatch says that a secret rotated at the console needs a new connect', strpos(logText(), 'rotated at the PaymentHood console') !== false
    && strpos(logText(), 'Connect to another project, and choose the same project') !== false);

shop();
webhook($body, signed($body, LIVE_SIGNING_SECRET, time()), str_repeat('7', 64));
check('the token comes first: one of neither app is refused, and the signature is not looked at', http_response_code() === 401
    && strpos(logText(), 'invalid token') !== false && strpos(logText(), 'signature') === false && Shop::$reads === [] && World::$httpCalls === []);

shop();
webhook($body, signed($body, LIVE_SIGNING_SECRET, time()), SANDBOX_WEBHOOK_TOKEN);
check('the sandbox app\'s token names the sandbox app: the live shop\'s signature is then a mismatch', http_response_code() === 401
    && strpos(logText(), 'invalid signature (mismatch)') !== false && Shop::$statusChanges === [] && World::$httpCalls === []);

shop();
$allHeaders = ['Webhook-Id' => 'msg_2Lq8xVb4Jm0Rk7Tz'] + array_change_key_case(signed($body, LIVE_SIGNING_SECRET, time()), CASE_UPPER);
webhook($body, []);
$allHeaders = [];
check('a server that gives the headers by getallheaders() alone, in any case: settled', http_response_code() === 200
    && Shop::$orders[ORDER_ID]->status_id === 2);

shop(['live_webhook_signing_secret' => '', 'sandbox_webhook_signing_secret' => '']);
liveEvent();
check('a connection without its signing secrets is none: its events are refused, and nothing is read', http_response_code() === 401
    && strpos(logText(), 'invalid token') !== false && World::$httpCalls === [] && Shop::$statusChanges === []);

shop();
World::$dbFailsReads = true;
liveEvent();
World::$dbFailsReads = false;
check('a stored connection that cannot be read answers 500, never 401: the event comes again', http_response_code() === 500
    && strpos(logText(), 'the stored connection could not be read') !== false && strpos(logText(), 'invalid token') === false
    && World::$httpCalls === []);

// ---------------------------------------------------------------------------------------------------------------------
section('The app is the event\'s own; the sandbox app\'s events act only while the store is in sandbox mode');

shop();
$output = sandboxEvent();
check('in live mode, the sandbox app\'s event changes nothing, and notes nothing on the order (200, logged)', http_response_code() === 200
    && json_decode($output, true) === ['received' => true, 'order_id' => ORDER_ID, 'skipped' => true] && Shop::$orders[ORDER_ID]->status_id === 1
    && Shop::$statusChanges === [] && Shop::paymentParams(ORDER_ID) === [] && strpos(logText(), 'a payment of the sandbox app, while the store is live') !== false);

shop();
sandboxMode();
sandboxEvent();
check('in sandbox mode, it is taken: read back from the sandbox app with the sandbox key, and noted as the sandbox app\'s', http_response_code() === 200
    && Shop::$orders[ORDER_ID]->status_id === 2 && count(World::$httpCalls) === 1
    && World::$httpCalls[0]['url'] === MERCHANT_API . 'sandboxapp/payments/' . PAYMENT_ID
    && World::$httpCalls[0]['headers']['Authorization'] === 'Bearer ' . SANDBOX_KEY
    && (Shop::paymentParams(ORDER_ID)['ph_app_id'] ?? '') === 'sandboxapp'
    && (Shop::paymentParams(ORDER_ID)['ph_detail_url'] ?? '') === 'https://console.paymenthood.com/apps/sandboxapp/payments/' . PAYMENT_ID);

shop();
sandboxMode();
liveEvent();
check('the live app\'s event acts always: in sandbox mode too, read back with the live key', http_response_code() === 200
    && Shop::$orders[ORDER_ID]->status_id === 2 && World::$httpCalls[0]['url'] === MERCHANT_API . 'liveapp/payments/' . PAYMENT_ID
    && World::$httpCalls[0]['headers']['Authorization'] === 'Bearer ' . LIVE_KEY);

shop();
$otherSource = cloudEvent('sandboxapp');
webhook($otherSource, signed($otherSource, LIVE_SIGNING_SECRET, time()));
check('an event that names another app than the one of its token and signature is refused (400), and nothing is read',
    http_response_code() === 400 && World::$httpCalls === [] && Shop::$reads === [] && strpos(logText(), 'not an event of the live app') !== false);

// ---------------------------------------------------------------------------------------------------------------------
section('Events and payments that change no order');

shop();
$output = liveEventOf('test', ['shopId' => '6a1f0c3e-9b2d-4e5f-8a7b-1c2d3e4f5a6b']);
check('a test event is answered 200, and nothing is read or changed', http_response_code() === 200
    && json_decode($output, true) === ['received' => true] && World::$httpCalls === [] && Shop::$reads === [] && Shop::$statusChanges === []);

shop();
liveEventOf('refund.updated');
check('an event of another type, which this version does not handle, is skipped: 200, and nothing is read', http_response_code() === 200
    && World::$httpCalls === [] && Shop::$statusChanges === []);

foreach (['no type' => null, 'an empty type' => '', 'a type of blanks' => '   ', 'a type that is no text' => 7] as $what => $type) {
    shop();
    liveEventOf($type);
    check("an event with $what is refused (400), and nothing is read", http_response_code() === 400 && World::$httpCalls === []
        && strpos(logText(), 'the event has no type') !== false);
}

foreach ([
    'no payment'                    => ['revision' => '1'],
    'a payment id with a space'     => ['paymentId' => 'AB CD'],
    'a payment id with a slash'     => ['paymentId' => '../../apps'],
    'a payment id of 65 characters' => ['paymentId' => str_repeat('A', 65)],
] as $what => $data) {
    shop();
    liveEventOf('payment.updated', $data);
    check("an event that names $what is refused (400), and nothing is read", http_response_code() === 400 && World::$httpCalls === []);
}

shop();
paymenthood(['paymentId' => 'pay_Ab-9_z']);
liveEventOf('payment.updated', ['paymentId' => 'pay_Ab-9_z', 'revision' => '1']);
check('a payment id of letters, digits, _ and - is the form every path takes: read and settled', http_response_code() === 200
    && World::$httpCalls[0]['url'] === MERCHANT_API . 'liveapp/payments/pay_Ab-9_z' && Shop::$orders[ORDER_ID]->status_id === 2);

shop();
$notJson = 'this body is no JSON at all';
webhook($notJson, signed($notJson, LIVE_SIGNING_SECRET, time()));
check('a signed body that is no event is refused (400)', http_response_code() === 400 && World::$httpCalls === []);

// An event the shop will never act on is answered 200, logged as skipped: PaymentHood would send a refused one again.
foreach ([
    'a reference that is not an order id'           => [['referenceId' => 'order-1001'], 'names no order of the shop'],
    'a reference of ten digits'                     => [['referenceId' => '1000000001'], 'names no order of the shop'],
    'the reference of an order that does not exist' => [['referenceId' => '4040'], 'order not found'],
] as $what => [$fields, $why]) {
    shop();
    paymenthood($fields);
    $output = liveEvent();
    check("a payment with $what is skipped (200, logged), and no order changes", http_response_code() === 200
        && (json_decode($output, true)['skipped'] ?? null) === true && Shop::$statusChanges === []
        && Shop::$orders[ORDER_ID]->status_id === 1 && strpos(logText(), $why) !== false);
}

shop();
paymenthood(['referenceId' => '4040', 'readyForFulfillment' => false, 'review' => ['status' => 'held', 'reasons' => ['A rule']]]);
liveEvent();
check('the order is looked for before any other rule: a held payment of an order that does not exist is skipped as such',
    http_response_code() === 200 && strpos(logText(), 'order not found') !== false && strpos(logText(), 'captured but held') === false);

foreach ([
    'it is not the shop\'s (404)'           => [[404, problem(404, 'notFound', 'Payment \'06ABQ3Z1M8K2XRWD\' was not found.')], 200],
    'a fault at PaymentHood (500)'          => [[500, problem(500, 'internalError', 'Its trace id names it in PaymentHood\'s log.')], 502],
    'PaymentHood cannot be reached'         => [new RuntimeException('Could not resolve host: merchant-api.paymenthood.com'), 502],
    'the app is inactive (appInactive)'     => [[400, problem(400, 'appInactive', 'App is not active.')], 503],
    'the read answers another payment'      => [[200, json_encode(payment(['paymentId' => 'OTHERPAYMENT0001']))], 502],
    'the read answers no status'            => [[200, json_encode(array_diff_key(payment(), ['status' => 1]))], 502],
    'the read answers no revision'          => [[200, json_encode(array_diff_key(payment(), ['revision' => 1]))], 502],
    'the read answers a revision that is not digits' => [[200, json_encode(payment(['revision' => 'AAAAAAAADF0=']))], 502],
] as $what => [$read, $code]) {
    shop();
    paymenthood([], ['read' => $read]);
    liveEvent();
    check("a payment that cannot be taken as read, as $what: $code, nothing changes, and the log names no payment the request named",
        http_response_code() === $code && Shop::$statusChanges === [] && Shop::paymentParams(ORDER_ID) === [] && !queried('#__phocacart_orders')
        && strpos(logText(), PAYMENT_ID) === false);
}

shop();
paymenthood([], ['read' => [500, problem(500, 'internalError', 'The secret ' . LIVE_SIGNING_SECRET . ', its key ' . substr(SANDBOX_SIGNING_SECRET, 6)
    . ' and the token ' . LIVE_WEBHOOK_TOKEN . ' are of no use here.')]]);
liveEvent();
check('a refusal of the read is logged with every secret the plugin holds cut out', strpos(logText(), 'are of no use here') !== false
    && strpos(logText(), LIVE_SIGNING_SECRET) === false && strpos(logText(), substr(SANDBOX_SIGNING_SECRET, 6)) === false
    && strpos(logText(), LIVE_WEBHOOK_TOKEN) === false && substr_count(logText(), '[removed]') === 3);

shop();
paymenthood(['status' => 'refunding']);
liveEvent();
check('a status this version does not know takes no action: 200, nothing changed or noted, and logged', http_response_code() === 200
    && Shop::$statusChanges === [] && Shop::paymentParams(ORDER_ID) === [] && strpos(logText(), 'a payment status this version does not know') !== false);

shop();
bound();
World::$componentParams['com_phocacart']['default_order_status'] = 7;
Shop::$orders[ORDER_ID]->status_id = 7;
paymenthood(['status' => 'refunding']);
liveEvent();
check('not even for an order of that payment at the status Phoca Cart gives a new order, which is not the pending one: nothing noted either',
    http_response_code() === 200 && Shop::$orders[ORDER_ID]->status_id === 7 && Shop::$statusChanges === [] && Shop::$writes === []);

// ---------------------------------------------------------------------------------------------------------------------
section('The payment is read before the lock, and an older read never wins: every read processed notes its revision');

foreach ([
    'the same as the one processed last'           => '639010134724410000',
    'older than the one processed last'            => '639010134724410005',
    'older, of fewer digits than that one'         => '1639010134724410000',
] as $what => $noted) {
    shop();
    bound(['ph_revision' => $noted]);
    liveEvent();
    check("a capture whose revision is $what changes nothing: 200, logged, the note as it was", http_response_code() === 200
        && Shop::$orders[ORDER_ID]->status_id === 1 && Shop::$statusChanges === [] && Shop::$writes === []
        && Shop::paymentParams(ORDER_ID)['ph_revision'] === $noted && strpos(logText(), 'is not newer than the one processed last') !== false);
    // a payment's events come close together and the first one's read takes the newest: the rest are expected
    check("... logged as information, not as a warning", levelOf('is not newer than the one processed last') === \Joomla\CMS\Log\Log::INFO);
}

foreach ([
    'newer than the one processed last'            => '639010134724409999',
    'newer, of more digits than that one'          => '99',
] as $what => $noted) {
    shop();
    bound(['ph_revision' => $noted]);
    liveEvent();
    check("a capture whose revision is $what settles the order, and its revision is noted", http_response_code() === 200
        && Shop::$orders[ORDER_ID]->status_id === 2 && Shop::paymentParams(ORDER_ID)['ph_revision'] === '639010134724410000');
}

shop();
bound(['ph_revision' => '639010134724409000']);
Shop::$orders[ORDER_ID]->status_id = 2;
paymenthood(['readyForFulfillment' => false, 'review' => ['status' => 'held', 'reasons' => ['A rule']], 'revision' => '639010134724410005']);
liveEvent();
check('a read that changes no status (a hold) notes its revision all the same, after the hold\'s line in the order\'s history',
    http_response_code() === 200 && Shop::$statusChanges === ['history 1001 2'] && Shop::$writes === ['history 1001 2', 'note 1001']
    && Shop::paymentParams(ORDER_ID)['ph_revision'] === '639010134724410005');

paymenthood(['readyForFulfillment' => false, 'refundedAmount' => ['value' => '25.00', 'currency' => 'EUR'], 'revision' => '639010134724410001']);
liveEvent();
check('so a read older than it, which comes after it, never wins: a refund read before the hold changes nothing', http_response_code() === 200
    && Shop::$orders[ORDER_ID]->status_id === 2 && Shop::$statusChanges === [] && Shop::paymentParams(ORDER_ID)['ph_revision'] === '639010134724410005');

shop();
Shop::$orders[ORDER_ID]->status_id = 5;
bound(['ph_revision' => '639010134724410005']);
liveEvent();
check('nor does a stale capture ever reconfirm an order a later refund cancelled', Shop::$orders[ORDER_ID]->status_id === 5 && Shop::$statusChanges === []);

// ---------------------------------------------------------------------------------------------------------------------
section('An order with no payment noted is taken only by a capture made for it');

foreach ([
    'failed'     => ['status' => 'failed', 'readyForFulfillment' => false],
    'canceled'   => ['status' => 'canceled', 'readyForFulfillment' => false],
    'expired'    => ['status' => 'expired', 'readyForFulfillment' => false],
    'refunded'   => ['readyForFulfillment' => false, 'refundedAmount' => ['value' => '25.00', 'currency' => 'EUR']],
    'disputed'   => ['readyForFulfillment' => false, 'dispute' => ['status' => 'open']],
    'authorized' => ['status' => 'authorized', 'readyForFulfillment' => false, 'capturedAmount' => null],
] as $what => $fields) {
    shop();
    paymenthood($fields);
    liveEvent();
    check("a payment that is $what never touches an order with no payment noted: 200, nothing changes, nothing is noted", http_response_code() === 200
        && Shop::$orders[ORDER_ID]->status_id === 1 && Shop::$statusChanges === [] && Shop::paymentParams(ORDER_ID) === []
        && strpos(logText(), 'the order has no payment noted') !== false);
}

foreach ([
    'of another amount'   => ['amount' => ['value' => '20.00', 'currency' => 'EUR']],
    'in another currency' => ['amount' => ['value' => '25.00', 'currency' => 'USD'], 'capturedAmount' => ['value' => '25.00', 'currency' => 'USD']],
    'of no amount'        => ['amount' => null],
] as $what => $fields) {
    shop();
    paymenthood($fields);
    liveEvent();
    check("nor does a capture made $what, whatever it captured: not noted, not settled", http_response_code() === 200
        && Shop::$orders[ORDER_ID]->status_id === 1 && Shop::$statusChanges === [] && Shop::paymentParams(ORDER_ID) === []
        && strpos(logText(), 'this capture was not made for its total in its currency') !== false);
}

shop();
Shop::$orders[ORDER_ID]->status_id = 9;
liveEvent();
check('a capture made for an order that awaits it no more (shipped, say) is noted on it, and changes nothing', Shop::$orders[ORDER_ID]->status_id === 9
    && Shop::$statusChanges === [] && (Shop::paymentParams(ORDER_ID)['ph_payment_id'] ?? '') === PAYMENT_ID);

// ---------------------------------------------------------------------------------------------------------------------
section('One payment per order, of this plugin\'s method');

shop();
Shop::$orders[ORDER_ID]->payment_id = 4;
$output = liveEvent();
check('an order paid with another payment method is never acted on: skipped (200, logged), nothing changes', http_response_code() === 200
    && json_decode($output, true) === ['received' => true, 'order_id' => ORDER_ID, 'skipped' => true]
    && Shop::$statusChanges === [] && Shop::$orders[ORDER_ID]->status_id === 1 && Shop::paymentParams(ORDER_ID) === []
    && strpos(logText(), 'the order is paid with another payment method') !== false && count(World::$httpCalls) === 1);

shop();
Shop::$orders[ORDER_ID]->params_payment = json_encode(['method' => 'paymenthood', 'ph_payment_id' => 'OTHERPAYMENT0001', 'ph_app_id' => 'liveapp']);
$output = liveEvent();
check('nor an event of another payment than the one noted on the order: skipped (200, logged), nothing changes, nothing is noted',
    http_response_code() === 200 && (json_decode($output, true)['skipped'] ?? null) === true
    && Shop::$statusChanges === [] && Shop::paymentParams(ORDER_ID)['ph_payment_id'] === 'OTHERPAYMENT0001'
    && strpos(logText(), 'the order has another payment, OTHERPAYMENT0001') !== false);
check('... logged as a warning', levelOf('the order has another payment, OTHERPAYMENT0001') === \Joomla\CMS\Log\Log::WARNING);

shop();
bound([], 'sandboxapp');
sandboxMode();
liveEvent();
check('nor one of the same id in another app', http_response_code() === 200 && Shop::$statusChanges === []
    && Shop::paymentParams(ORDER_ID)['ph_app_id'] === 'sandboxapp');

shop();
bound(['kept' => 'x']);
liveEvent();
check('the payment noted on the order is taken, and the order\'s other params stay', http_response_code() === 200
    && Shop::$orders[ORDER_ID]->status_id === 2 && (Shop::paymentParams(ORDER_ID)['kept'] ?? '') === 'x');

// ---------------------------------------------------------------------------------------------------------------------
section('A payment\'s state, put onto the order it is noted on (paid 2, pending 1, failed 4, cancelled 5)');

foreach ([
    'captured, ready for fulfilment'   => [[], 2],
    'captured, a won dispute'          => [['dispute' => ['status' => 'won']], 2],
    'captured, refunded'               => [['readyForFulfillment' => false, 'refundedAmount' => ['value' => '25.00', 'currency' => 'EUR']], 5],
    'captured, a lost dispute'         => [['readyForFulfillment' => false, 'dispute' => ['status' => 'lost']], 5],
    'failed'                           => [['status' => 'failed', 'readyForFulfillment' => false, 'failureReason' => 'Declined'], 4],
    'expired'                          => [['status' => 'expired', 'readyForFulfillment' => false], 4],
    'canceled: the Cancelled status'   => [['status' => 'canceled', 'readyForFulfillment' => false], 5],
] as $what => [$fields, $status]) {
    shop();
    bound();
    paymenthood($fields);
    $answer = json_decode(liveEvent(), true);
    check("$what: the order takes the status $status", http_response_code() === 200 && Shop::$orders[ORDER_ID]->status_id === $status
        && ($answer['new_status'] ?? null) === $status);
}

foreach ([
    'captured, held for review'      => ['readyForFulfillment' => false, 'review' => ['status' => 'held', 'reasons' => ['A velocity rule']]],
    'captured, a refund on its way'  => ['readyForFulfillment' => false, 'pendingOperation' => 'refund'],
    'captured, an unknown outcome'   => ['readyForFulfillment' => false, 'lastOperationResult' => 'unknown'],
    'captured, a refund of nothing'  => ['readyForFulfillment' => false, 'refundedAmount' => ['value' => '0.00', 'currency' => 'EUR']],
    'captured, a refund in another currency than the capture\'s' => ['readyForFulfillment' => false, 'refundedAmount' => ['value' => '25.00', 'currency' => 'USD']],
    'captured, a refund of a capture that is not told' => ['readyForFulfillment' => false, 'capturedAmount' => null, 'refundedAmount' => ['value' => '25.00', 'currency' => 'EUR']],
] as $what => $fields) {
    shop();
    bound();
    Shop::$orders[ORDER_ID]->status_id = 2;
    paymenthood($fields);
    $answer = json_decode(liveEvent(), true);
    check("$what: a paid order stays as it is, until it is settled, its history noting the hold", http_response_code() === 200
        && Shop::$orders[ORDER_ID]->status_id === 2 && Shop::$statusChanges === ['history 1001 2'] && ($answer['noted'] ?? null) === true
        && strpos(Shop::$history[0] ?? '', "Order status kept by PaymentHood Webhook process: the payment is not ready to fulfil.\nPayment State: held\n") === 0
        && strpos(logText(), 'held') !== false);
}

shop();
bound();
World::$componentParams['com_phocacart']['default_order_status'] = 7;
Shop::$orders[ORDER_ID]->status_id = 7;
paymenthood(['readyForFulfillment' => false, 'review' => ['status' => 'held', 'reasons' => ['A velocity rule']]]);
liveEvent();
check('a held payment changes no status of an order that awaits its payment either: its history notes it', http_response_code() === 200
    && Shop::$orders[ORDER_ID]->status_id === 7 && Shop::$statusChanges === ['history 1001 7']);

foreach (['created', 'pending', 'authorized'] as $notPaid) {
    shop();
    bound();
    paymenthood(['status' => $notPaid, 'readyForFulfillment' => false, 'capturedAmount' => null]);
    liveEvent();
    check("$notPaid: an order waiting for its payment stays pending", http_response_code() === 200 && Shop::$orders[ORDER_ID]->status_id === 1
        && Shop::$statusChanges === [] && strpos(logText(), 'the order is at that status already') !== false);
}

foreach ([
    'below the order\'s total'      => ['capturedAmount' => ['value' => '20.00', 'currency' => 'EUR']],
    'in another currency'           => ['capturedAmount' => ['value' => '25.00', 'currency' => 'USD']],
    'that is not told'              => ['capturedAmount' => null],
    'that is no amount'             => ['capturedAmount' => '25.00'],
    'that is missing'               => null,
] as $what => $fields) {
    shop();
    bound();
    paymenthood($fields ?? [], $fields === null ? ['read' => [200, json_encode(array_diff_key(payment(), ['capturedAmount' => 1]))]] : []);
    liveEvent();
    check("a capture $what does not settle the order: left as it is, and logged", http_response_code() === 200
        && Shop::$orders[ORDER_ID]->status_id === 1 && Shop::$statusChanges === []
        && strpos(logText(), 'the captured amount is not the order\'s whole total in its currency') !== false);
}

shop();
paymenthood(['capturedAmount' => ['value' => '25.5', 'currency' => 'EUR']]);
liveEvent();
check('a capture above the order\'s total settles it', Shop::$orders[ORDER_ID]->status_id === 2);

// ---------------------------------------------------------------------------------------------------------------------
section('An order whose total or currency cannot be used is never settled');

foreach ([
    'an explicit zero brutto row, though its products add up to 25.00' => [[(object) ['type' => 'brutto', 'amount' => '0', 'amount_currency' => '0']], null, 'EUR'],
    'no totals and no products'                                         => [[], [], 'EUR'],
    'a total that is not finite'                                        => [[(object) ['type' => 'brutto', 'amount' => '0', 'amount_currency' => '1e999']], null, 'EUR'],
    'no currency'                                                       => [null, null, ''],
] as $what => [$totals, $products, $currency]) {
    shop();
    bound();

    if ($totals !== null) {
        Shop::$totals[ORDER_ID] = $totals;
    }

    if ($products !== null) {
        Shop::$products[ORDER_ID] = $products;
    }

    Shop::$orders[ORDER_ID]->currency_code = $currency;
    liveEvent();
    check("an order with $what is never settled, not even by a capture of zero: logged", http_response_code() === 200
        && Shop::$orders[ORDER_ID]->status_id === 1 && Shop::$statusChanges === []
        && strpos(logText(), 'total or currency is missing, zero or cannot be used') !== false);
}

shop();
Shop::$totals[ORDER_ID] = [(object) ['type' => 'brutto', 'amount' => '0', 'amount_currency' => '0']];
paymenthood(['amount' => ['value' => '0.00', 'currency' => 'EUR'], 'capturedAmount' => ['value' => '0.00', 'currency' => 'EUR']]);
liveEvent();
check('nor is an order with no payment noted taken by a capture of zero made for its zero total', Shop::$orders[ORDER_ID]->status_id === 1
    && Shop::paymentParams(ORDER_ID) === []);

$moneyOf  = new ReflectionMethod(Paymenthood::class, 'moneyOf');
$amountOf = new ReflectionMethod(Paymenthood::class, 'amountOf');
$moneyOf->setAccessible(true);
$amountOf->setAccessible(true);
$money = static fn (string $value, string $currency) => $moneyOf->invoke(null, ['value' => $value, 'currency' => $currency]);

check('an amount of v2 is read in its currency\'s decimals', $money('25.00', 'EUR') === ['25.00', 'EUR'] && $money('25.5', 'EUR') === ['25.50', 'EUR']
    && $money('1234', 'JPY') === ['1234', 'JPY'] && $money('1.5', 'KWD') === ['1.500', 'KWD'] && $money(str_repeat('9', 30), 'EUR') === [str_repeat('9', 30) . '.00', 'EUR']);
check('and refused with more decimals than its currency has, or as no decimal string of a currency\'s code', $money('25.001', 'EUR') === null
    && $money('1234.5', 'JPY') === null && $money('-1.00', 'EUR') === null && $money('25,00', 'EUR') === null && $money(str_repeat('9', 31), 'EUR') === null
    && $money('25.00', 'eur') === null && $moneyOf->invoke(null, ['value' => 25, 'currency' => 'EUR']) === null);
check('an order\'s total is refused where its minor units reach PHP_INT_MAX, or it is not above zero, or not finite', $amountOf->invoke(null, 25.0, 'EUR') === '25.00'
    && $amountOf->invoke(null, PHP_INT_MAX / 100, 'EUR') === null && $amountOf->invoke(null, PHP_INT_MAX / 100, 'KWD') === null
    && $amountOf->invoke(null, 0.0, 'EUR') === null && $amountOf->invoke(null, -1.0, 'EUR') === null
    && $amountOf->invoke(null, INF, 'EUR') === null && $amountOf->invoke(null, NAN, 'EUR') === null);

// ---------------------------------------------------------------------------------------------------------------------
section('A settled order is never moved back; a refund in whole or a lost dispute moves a paid one, whatever status the shop gave it');

foreach ([
    'a paid order, by a failed payment'               => [2, ['status' => 'failed', 'readyForFulfillment' => false]],
    'a paid order, by a canceled payment'             => [2, ['status' => 'canceled', 'readyForFulfillment' => false]],
    'a paid order, by an expired payment'             => [2, ['status' => 'expired', 'readyForFulfillment' => false]],
    'a paid order, by a payment not paid yet'         => [2, ['status' => 'created', 'readyForFulfillment' => false]],
    'a failed order, by a capture'                    => [4, []],
    'a refunded order, by a stale capture'            => [5, []],
    'a refunded order, by a payment not paid yet'     => [5, ['status' => 'pending', 'readyForFulfillment' => false]],
    'a shipped order (the shop\'s own status), by a capture' => [9, []],
    'a shipped order, by a failed payment'            => [9, ['status' => 'failed', 'readyForFulfillment' => false]],
] as $what => [$status, $fields]) {
    shop();
    bound();
    Shop::$orders[ORDER_ID]->status_id = $status;
    paymenthood($fields);
    liveEvent();
    check("$what: it stays at $status, and nothing of Phoca Cart's runs", http_response_code() === 200 && Shop::$orders[ORDER_ID]->status_id === $status
        && Shop::$statusChanges === [] && strpos(logText(), 'is never moved back') !== false);
}

shop();
World::$componentParams['com_phocacart']['default_order_status'] = 7;
Shop::$orders[ORDER_ID]->status_id = 7;
liveEvent();
check('an order at the status Phoca Cart gives a new order awaits its payment: a capture settles it', Shop::$orders[ORDER_ID]->status_id === 2);

// What a status change and a kept status write in the order's history.
$changed = static fn (string $state, string $facts): string => "Order status changed by PaymentHood Webhook process.\nPayment State: $state\n"
    . $facts . "\nTransaction ID: " . PAYMENT_ID;
$kept    = static fn (string $state, string $facts): string => "Order status kept by PaymentHood Webhook process: the payment is not ready to"
    . " fulfil.\nPayment State: $state\n" . $facts . "\nTransaction ID: " . PAYMENT_ID;
$part    = ['readyForFulfillment' => false, 'refundedAmount' => ['value' => '3.75', 'currency' => 'EUR']];
$opened  = ['readyForFulfillment' => false, 'dispute' => ['status' => 'open', 'reason' => 'fraudulent']];
$review  = ['readyForFulfillment' => false, 'review' => ['status' => 'held', 'reasons' => ['A velocity rule']]];

foreach ([
    'a refund in whole' => ['readyForFulfillment' => false, 'refundedAmount' => ['value' => '25.00', 'currency' => 'EUR']],
    'a lost dispute'    => ['readyForFulfillment' => false, 'dispute' => ['status' => 'lost']],
] as $what => $fields) {
    foreach ([2 => 'a paid order', 9 => 'an order the shop moved on to its own status (shipped, say)'] as $status => $which) {
        shop();
        bound();
        Shop::$orders[ORDER_ID]->status_id = $status;
        paymenthood($fields);
        liveEvent();
        check("$which is moved by $what: cancelled", Shop::$orders[ORDER_ID]->status_id === 5);
    }
}

// A part refunded or an open dispute takes back no more than a part, or nothing yet: a paid order is kept at its status, and
// its history says it, once.
foreach ([
    'a part refunded' => [$part, $kept('part_refunded', "Captured: 25.00 EUR\nRefunded: 3.75 EUR")],
    'an open dispute' => [$opened, $kept('dispute_open', "Captured: 25.00 EUR\nDispute: open, reason: fraudulent")],
] as $what => [$fields, $history]) {
    foreach ([2 => 'a paid order', 9 => 'an order the shop moved on to its own status (shipped, say)'] as $status => $which) {
        shop();
        bound();
        Shop::$orders[ORDER_ID]->status_id = $status;
        paymenthood($fields);
        $answer = json_decode(liveEvent(), true);
        check("$which, by $what: kept at its status, never cancelled, its history saying it", Shop::$orders[ORDER_ID]->status_id === $status
            && Shop::$statusChanges === ['history 1001 ' . $status] && Shop::$history === [$history] && ($answer['noted'] ?? null) === true);
    }
}

// ---------------------------------------------------------------------------------------------------------------------
section('A store\'s first read of a payment that shows several steps at once (pending 1, cancelled 5)');

// The pay action noted the payment on its order, which awaits it; the payment's first event reads it captured and then
// refunded, disputed or held. It is never paid: one whose money went back is cancelled, its history naming the amounts; one
// the merchant must look at stays pending, its history saying what the payment tells, once.
foreach ([
    'captured and refunded in whole: cancelled, its history naming what was captured and refunded'
        => [['readyForFulfillment' => false, 'refundedAmount' => ['value' => '25.00', 'currency' => 'EUR']], 5,
            $changed('refunded', "Captured: 25.00 EUR\nRefunded: 25.00 EUR")],
    'captured, its dispute lost: cancelled, its history naming what was captured and the dispute'
        => [['readyForFulfillment' => false, 'dispute' => ['status' => 'lost', 'reason' => 'fraudulent']], 5,
            $changed('dispute_lost', "Captured: 25.00 EUR\nDispute: lost, reason: fraudulent")],
    'captured, a part refunded: pending, a note of what was captured and refunded'
        => [$part, 1, $kept('part_refunded', "Captured: 25.00 EUR\nRefunded: 3.75 EUR")],
    'captured, a dispute open: pending, a note of what was captured and the dispute\'s reason'
        => [$opened, 1, $kept('dispute_open', "Captured: 25.00 EUR\nDispute: open, reason: fraudulent")],
    'captured, a part refunded and a dispute open: pending, a note of both'
        => [$part + $opened, 1, $kept('dispute_open', "Captured: 25.00 EUR\nRefunded: 3.75 EUR\nDispute: open, reason: fraudulent")],
    'captured, held for review: pending, a note of the capture and the hold'
        => [$review, 1, $kept('held', "Captured: 25.00 EUR\nHeld for review")],
    'captured, a refund on its way: pending, a note of the capture and the refund to come'
        => [['readyForFulfillment' => false, 'pendingOperation' => 'refund'], 1, $kept('held', "Captured: 25.00 EUR\nOn its way: refund")],
    'captured, an outcome not known yet: pending, a note of the capture and the outcome'
        => [['readyForFulfillment' => false, 'lastOperationResult' => 'unknown'], 1,
            $kept('held', "Captured: 25.00 EUR\nOutcome of its last operation: not known yet")],
    'authorized and held for review: pending, a note of the hold'
        => [['status' => 'authorized', 'capturedAmount' => null] + $review, 1, $kept('authorized', 'Held for review')],
] as $what => [$fields, $status, $history]) {
    shop();
    bound();
    paymenthood($fields);
    $answer = json_decode(liveEvent(), true);
    check("a first read, $what", http_response_code() === 200 && Shop::$orders[ORDER_ID]->status_id === $status
        && Shop::$history === [$history] && !in_array('status 1001 2', Shop::$statusChanges, true)
        && ($status === 1 ? Shop::$statusChanges === ['history 1001 1'] && ($answer['noted'] ?? null) === true
            : ($answer['new_status'] ?? null) === $status)
        && (Shop::paymentParams(ORDER_ID)['ph_revision'] ?? '') === '639010134724410000');

    // A newer read that tells the same: its revision noted, nothing more changed or written in the history.
    paymenthood($fields + ['revision' => '639010134724420000']);
    liveEvent();
    check('... and read again, at a newer revision: nothing more changed or noted', http_response_code() === 200
        && Shop::$orders[ORDER_ID]->status_id === $status && Shop::$statusChanges === [] && Shop::$history === []
        && (Shop::paymentParams(ORDER_ID)['ph_revision'] ?? '') === '639010134724420000');
}

shop();
bound();
paymenthood($part);
liveEvent();
paymenthood(['readyForFulfillment' => false, 'refundedAmount' => ['value' => '6.25', 'currency' => 'EUR'], 'revision' => '639010134724420000']);
liveEvent();
check('a larger part refunded since is noted again, the order still pending', Shop::$orders[ORDER_ID]->status_id === 1
    && Shop::$history === [$kept('part_refunded', "Captured: 25.00 EUR\nRefunded: 6.25 EUR")]);

// An order kept for the merchant, which the merchant then moves on: only a changed fact acts on it.
foreach (['a part refunded' => $part, 'an open dispute' => $opened] as $what => $fields) {
    foreach ([2 => 'paid', 9 => 'shipped'] as $status => $which) {
        shop();
        bound();
        paymenthood($fields);
        liveEvent();
        Shop::$orders[ORDER_ID]->status_id = $status;
        paymenthood($fields + ['revision' => '639010134724420000']);
        liveEvent();
        check("an order kept pending for $what, which the merchant then marked $which: the same read again, newer, changes and notes"
            . ' nothing', Shop::$orders[ORDER_ID]->status_id === $status && Shop::$statusChanges === [] && Shop::$history === []
            && strpos(logText(), 'its history told this already') !== false);
    }
}

// What the history told of a hold goes once nothing holds the order, so a later hold that tells the same is told again.
shop();
bound();
paymenthood($review);
liveEvent();
paymenthood(['revision' => '639010134724420000']);
liveEvent();
check('a hold released: the order paid, and what its history told of the hold gone', Shop::$orders[ORDER_ID]->status_id === 2
    && (Shop::paymentParams(ORDER_ID)['ph_noted'] ?? 'kept') === '');
paymenthood($review + ['revision' => '639010134724430000']);
liveEvent();
check('... so a later hold that tells the same is told again, the paid order kept', Shop::$orders[ORDER_ID]->status_id === 2
    && Shop::$history === [$kept('held', "Captured: 25.00 EUR\nHeld for review")]);

// A revision an earlier version processed with no note: taken again for the note alone.
shop();
bound(['ph_revision' => '639010134724410000']);
paymenthood($review);
liveEvent();
check('a hold at the very revision 1.2.0 processed with no note is noted now, the order as it is', Shop::$orders[ORDER_ID]->status_id === 1
    && Shop::$history === [$kept('held', "Captured: 25.00 EUR\nHeld for review")] && (Shop::paymentParams(ORDER_ID)['ph_noted'] ?? '') !== '');
liveEvent();
check('... once', Shop::$history === [] && Shop::$statusChanges === [] && strpos(logText(), 'is not newer than the one processed last') !== false);

shop();
bound();
paymenthood($part);
resultPage(['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
check('the return reads it first: the same note, the order pending, the card pending', Shop::$orders[ORDER_ID]->status_id === 1
    && Shop::$history === [str_replace('Webhook process', 'CatchProviderReturn', $kept('part_refunded', "Captured: 25.00 EUR\nRefunded: 3.75 EUR"))]
    && strpos(resultCard(), 'Payment Pending') !== false);
paymenthood($part + ['revision' => '639010134724420000']);
liveEvent();
check('... and the event after it, newer, notes nothing more: its history told it', Shop::$orders[ORDER_ID]->status_id === 1
    && Shop::$history === [] && (Shop::paymentParams(ORDER_ID)['ph_revision'] ?? '') === '639010134724420000');

// An order is confirmed for its payment once: a person may put it back to pending, and no read confirms it again (its
// success's notifications, stock and invoice run once).
shop();
bound();
liveEvent();
Shop::$orders[ORDER_ID]->status_id = 1;
paymenthood(['revision' => '639010134724420000']);
liveEvent();
check('an order confirmed for its payment, which a person put back to pending: the same capture read again, newer, never'
    . ' confirms it again, and its revision is noted', Shop::$orders[ORDER_ID]->status_id === 1 && Shop::$statusChanges === []
    && (Shop::paymentParams(ORDER_ID)['ph_revision'] ?? '') === '639010134724420000' && (Shop::paymentParams(ORDER_ID)['ph_paid'] ?? '') === '1'
    && strpos(logText(), 'is never confirmed again') !== false);

// A reversal that changes no status (the order cancelled already, or failed) is said in the order's history, once.
foreach ([
    'refunded in whole, of an order 1.2.0 cancelled for a part of it refunded'
        => [5, ['readyForFulfillment' => false, 'refundedAmount' => ['value' => '25.00', 'currency' => 'EUR']], 'refunded',
            "Captured: 25.00 EUR\nRefunded: 25.00 EUR"],
    'its dispute lost, of an order cancelled by hand'
        => [5, ['readyForFulfillment' => false, 'dispute' => ['status' => 'lost', 'reason' => 'fraudulent']], 'dispute_lost',
            "Captured: 25.00 EUR\nDispute: lost, reason: fraudulent"],
    'refunded in whole, of an order failed'
        => [4, ['readyForFulfillment' => false, 'refundedAmount' => ['value' => '25.00', 'currency' => 'EUR']], 'refunded',
            "Captured: 25.00 EUR\nRefunded: 25.00 EUR"],
] as $what => [$status, $fields, $state, $facts]) {
    shop();
    bound(['ph_revision' => '639010134724400000']);
    Shop::$orders[ORDER_ID]->status_id = $status;
    paymenthood($fields);
    liveEvent();
    check("a payment $what: the order as it is, its history saying it", Shop::$orders[ORDER_ID]->status_id === $status
        && Shop::$statusChanges === ['history 1001 ' . $status] && Shop::$history === ["Order status kept by PaymentHood Webhook"
        . " process: its money went back.\nPayment State: $state\n$facts\nTransaction ID: " . PAYMENT_ID]);
    paymenthood($fields + ['revision' => '639010134724420000']);
    liveEvent();
    check('... once', Shop::$history === [] && Shop::$orders[ORDER_ID]->status_id === $status);
}

shop();
bound();
Shop::$orders[ORDER_ID]->status_id = 5;
paymenthood($part);
resultPage(['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
check('the return of an order cancelled by hand whose payment has a part refunded: shown cancelled, never "Refunded"',
    strpos(resultCard(), 'Payment Cancelled') !== false && strpos(resultCard(), 'Payment Refunded') === false);

// The card says what the payment ended, never what a status id shared by failed and cancelled happens to say.
foreach (['a part refunded' => $part, 'an open dispute' => $opened] as $what => $fields) {
    shop();
    World::$row->params = '{"sandbox":"0","order_status_success":"2","order_status_pending":"1","order_status_failed":"5","order_status_cancelled":"5"}';
    bound();
    Shop::$orders[ORDER_ID]->status_id = 5;
    paymenthood($fields);
    resultPage(['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
    check("failed and cancelled one status: an order cancelled by hand whose payment has $what is shown cancelled, never failed",
        strpos(resultCard(), 'Payment Cancelled') !== false && strpos(resultCard(), 'Payment Failed') === false);
}

// A reversal the plugin applied never cancels again: the merchant may reopen the order, and the same read, newer, changes
// nothing but the revision noted.
shop();
bound();
paymenthood(['readyForFulfillment' => false, 'refundedAmount' => ['value' => '25.00', 'currency' => 'EUR']]);
liveEvent();
$cancelled = Shop::$orders[ORDER_ID]->status_id;
Shop::$orders[ORDER_ID]->status_id = 1;
paymenthood(['readyForFulfillment' => false, 'refundedAmount' => ['value' => '25.00', 'currency' => 'EUR'], 'revision' => '639010134724420000']);
liveEvent();
check('an order a refund in whole cancelled, reopened by the merchant: the same refund read again, newer, never cancels it again',
    $cancelled === 5 && Shop::$orders[ORDER_ID]->status_id === 1 && Shop::$statusChanges === [] && Shop::$history === []
    && (Shop::paymentParams(ORDER_ID)['ph_revision'] ?? '') === '639010134724420000');

// The very revision 1.2.0 processed with a reversal and no line: its line now, never a change of status.
foreach ([5 => 'cancelled', 1 => 'reopened since'] as $status => $what) {
    shop();
    bound(['ph_revision' => '639010134724410000']);
    Shop::$orders[ORDER_ID]->status_id = $status;
    paymenthood(['readyForFulfillment' => false, 'refundedAmount' => ['value' => '25.00', 'currency' => 'EUR']]);
    liveEvent();
    check("a refund in whole at the very revision 1.2.0 processed, the order $what: its line now, its status as it is",
        Shop::$orders[ORDER_ID]->status_id === $status && Shop::$statusChanges === ['history 1001 ' . $status]
        && Shop::$history === ["Order status kept by PaymentHood Webhook process: its money went back.\nPayment State: refunded\n"
        . "Captured: 25.00 EUR\nRefunded: 25.00 EUR\nTransaction ID: " . PAYMENT_ID]);
    liveEvent();
    check('... once', Shop::$history === [] && Shop::$statusChanges === []);
}

// ---------------------------------------------------------------------------------------------------------------------
section('The change is made whole and once: in one transaction, the order\'s row locked');

shop();
liveEvent();
$lock  = array_search('sql SELECT * FROM `#__phocacart_orders` WHERE `id` = 1001 FOR UPDATE', World::$queries, true);
$start = array_search('transaction start', World::$queries, true);
$end   = array_search('transaction commit', World::$queries, true);
check('the order\'s row is locked in a transaction, which is committed after the change', $start !== false && $lock !== false && $end !== false
    && $start < $lock && $lock < $end && !in_array('transaction rollback', World::$queries, true)
    && Shop::$writes === ['table 1001 2', 'status 1001 2', 'history 1001 2', 'note 1001']);

liveEvent();
check('the same event again changes nothing: notifications and history run once', http_response_code() === 200 && Shop::$statusChanges === []
    && Shop::$writes === []);

foreach (['changeStatus' => 'the notifications', 'setHistory' => 'the history', 'note' => 'the note of the payment'] as $step => $what) {
    shop();

    if ($step === 'note') {
        World::$dbFailsWrites = true;
    } else {
        Shop::$failing = [$step];
    }

    liveEvent();
    World::$dbFailsWrites = false;
    check("$what failing: 500, so it comes again, and nothing of the change is kept", http_response_code() === 500
        && Shop::$orders[ORDER_ID]->status_id === 1 && Shop::$statusChanges === [] && Shop::$writes === [] && Shop::$history === []
        && Shop::paymentParams(ORDER_ID) === [] && in_array('transaction rollback', World::$queries, true));

    $output = liveEvent();
    check("$what failing: the event again makes the whole change, once", http_response_code() === 200
        && Shop::$orders[ORDER_ID]->status_id === 2 && Shop::$writes === ['table 1001 2', 'status 1001 2', 'history 1001 2', 'note 1001']
        && count(Shop::$history) === 1 && (Shop::paymentParams(ORDER_ID)['ph_payment_id'] ?? '') === PAYMENT_ID
        && json_decode($output, true) === ['received' => true, 'order_id' => ORDER_ID, 'new_status' => 2]);
}

// ---------------------------------------------------------------------------------------------------------------------
section('The payment page');

shop();
$form = payForm(ORDER_ID);
$link = preg_match('/<a href="([^"]*)" id="ph_pay_btn">/', $form, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
check('Continue to pay leads to the pay action, with the order and its proof', strpos($link, 'https://shop.example/index.php?') === 0
    && queryOf($link) == PAY_QUERY + ['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
check('the log says there is a pay address, and not what it is', strpos(logText(), 'hasPayUrl=true') !== false
    && strpos(logText(), proofOf(ORDER_ID)) === false && strpos(logText(), 'action=pay') === false);

shop();
$_SERVER['HTTP_HOST'] = 'requesters-own-host.example';
payForm(ORDER_ID);
unset($_SERVER['HTTP_HOST']);
check('nor the host the request names', strpos(logText(), 'requesters-own-host') === false);
check('the app\'s gateways are asked for the order\'s currency with the key, and their icons of the console without it', count(World::$httpCalls) === 2
    && World::$httpCalls[0]['url'] === MERCHANT_API . 'liveapp/payment-profiles?currency=EUR'
    && World::$httpCalls[0]['headers']['Authorization'] === 'Bearer ' . LIVE_KEY
    && World::$httpCalls[1]['url'] === 'https://console-api.paymenthood.com/api/apps/liveapp/payment-profiles/payment-checkout-methods'
    && !isset(World::$httpCalls[1]['headers']['Authorization']));

/** The pay address of the payment page's form, decoded, or ''. */
function payLink(string $form): string
{
    return preg_match('/<a href="([^"]*)" id="ph_pay_btn">/', $form, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
}

shop();
$_SERVER['HTTP_HOST'] = 'another-host.example';
World::$base          = 'https://another-host.example/';
$form = payForm(ORDER_ID);
unset($_SERVER['HTTP_HOST']);
check('the pay address is the site\'s own, the one the connect stored, whatever host the request names',
    strpos(payLink($form), 'https://shop.example/index.php?') === 0);

shop();
World::$config['live_site'] = 'https://www.shop.example/';
check('Joomla\'s $live_site, where it is https, comes first', strpos(payLink(payForm(ORDER_ID)), 'https://www.shop.example/index.php?') === 0);

shop();
World::$config['live_site'] = 'http://www.shop.example';
check('a $live_site that is not https is not used: the stored address is', strpos(payLink(payForm(ORDER_ID)), 'https://shop.example/index.php?') === 0);

shop();
storedConnection(['site_url' => null]);
$form = payForm(ORDER_ID);
check('with neither, the page has no pay address, and the log says to connect again', strpos($form, 'id="ph_pay_btn"') !== false
    && strpos($form, 'action=pay') === false && strpos(logText(), 'the site\'s own address is not known') !== false
    && strpos(logText(), 'Connect again') !== false);

foreach (['live' => false, 'sandbox' => true] as $mode => $isSandbox) {
    shop();
    storedConnection([$mode . '_events_subscribed' => '']);

    if ($isSandbox) {
        sandboxMode();
    }

    check("in $mode mode, an app whose events the connect could not register is not offered: no form, and nothing is asked",
        payForm(ORDER_ID) === '' && World::$httpCalls === []);

    shop();
    storedConnection([$mode . '_events_subscribed' => '']);

    if (!$isSandbox) {
        sandboxMode();
    }

    check('while the other mode\'s app is', strpos(payForm(ORDER_ID), 'id="ph_pay_btn"') !== false);
}

$twoGateways = '[{"profileId":"p1","providerType":"Stripe","currency":"EUR","canSaveMethods":true},'
    . '{"profileId":"p2","providerType":"PayPal","currency":"EUR","canSaveMethods":false},'
    . '{"profileId":"p3","providerType":"Stripe","currency":"EUR","paymentMethodType":"ElectronicCheck","canSaveMethods":true}]';
$consoleList = json_encode([
    ['checkoutMethod' => 'CreditCard', 'paymentCheckoutMethodItems' => []],
    ['checkoutMethod' => 'ProviderHostedPage', 'paymentCheckoutMethodItems' => [
        ['paymentProfile' => ['paymentProvider' => ['provider' => 'Stripe', 'iconUri1' => STRIPE_ICON, 'iconUri2' => '']]],
        ['paymentProfile' => ['paymentProvider' => ['provider' => 'Adyen', 'iconUri1' => STRIPE_ICON, 'iconUri2' => '']]],
    ]],
]);

shop();
paymenthood([], ['profiles' => [200, $twoGateways], 'methods' => [200, $consoleList]]);
$form = payForm(ORDER_ID);
check('the gateways shown are those v2 lists for the currency, once per provider, with the console\'s icon where it has one',
    substr_count($form, 'class="ph-method-tile') === 2 && substr_count($form, 'alt="Stripe"') === 1
    && strpos($form, '<span class="ph-icon ph-icon-name">PayPal</span>') !== false && strpos($form, 'Adyen') === false
    && strpos($form, '<span class="ph-icon ph-icon-card">') === false);
check('(the icon is the console\'s)', strpos($form, STRIPE_ICON) !== false && strpos($form, 'id="ph_pay_btn"') !== false);

shop();
paymenthood([], ['profiles' => [200, $twoGateways], 'methods' => [200, json_encode([['checkoutMethod' => 'ProviderHostedPage', 'paymentCheckoutMethodItems' => [
    ['paymentProfile' => ['paymentProvider' => ['provider' => 'Stripe', 'iconUri1' => 'https://cdn.paymenthood.example/icons/stripe.svg?sig=an-icon-signature#frag', 'iconUri2' => '']]],
]]])]]);
payForm(ORDER_ID);
check('an icon that cannot be fetched is logged by its address without its query', strpos(logText(), 'HTTP 404 for https://cdn.paymenthood.example/icons/stripe.svg') !== false
    && strpos(logText(), 'an-icon-signature') === false && strpos(logText(), '#frag') === false);

shop();
paymenthood([], ['profiles' => [200, $twoGateways], 'methods' => [500, '']]);
$form = payForm(ORDER_ID);
check('the console\'s list failing never takes the pay button away when v2 found gateways: they are named', strpos($form, 'id="ph_pay_btn"') !== false
    && strpos($form, '<span class="ph-icon ph-icon-name">Stripe</span>') !== false && strpos($form, '<span class="ph-icon ph-icon-name">PayPal</span>') !== false);

// no gateway takes the order's currency: no wait mends it, so the page says so, never "temporarily unavailable"
foreach ([
    'v2 lists none for the currency'                  => [200, '[]'],
    'v2 refuses the currency (invalidPaymentProfile)' => [400, problem(400, 'invalidPaymentProfile', 'Can not find any profile for the app for specific currency.')],
] as $what => $profiles) {
    shop();
    paymenthood([], ['profiles' => $profiles]);
    $form = payForm(ORDER_ID);
    check("$what: PaymentHood is not offered: no pay button, and the page says the store can't take payments in the currency",
        strpos($form, 'id="ph_pay_btn"') === false && strpos($form, 'This store can&#039;t take payments in EUR right now.') !== false
        && strpos($form, 'temporarily unavailable') === false && count(World::$httpCalls) === 1);
}

foreach ([
    'the app is inactive (appInactive)'               => [400, problem(400, 'appInactive', 'App is not active.')],
    'v2 cannot be reached'                            => new RuntimeException('Could not resolve host: merchant-api.paymenthood.com'),
    'v2 refuses otherwise (400 invalidRequest)'       => [400, problem(400, 'invalidRequest', '\'EUR\' is no currency PaymentHood takes.')],
] as $what => $profiles) {
    shop();
    paymenthood([], ['profiles' => $profiles]);
    $form = payForm(ORDER_ID);
    check("$what: PaymentHood is not offered: no pay button, and the notice that the service is unavailable", strpos($form, 'id="ph_pay_btn"') === false
        && strpos($form, 'temporarily unavailable') !== false && count(World::$httpCalls) === 1);
}

foreach ([
    'an explicit zero total'  => static function (): void { Shop::$totals[ORDER_ID] = [(object) ['type' => 'brutto', 'amount' => '0', 'amount_currency' => '0']]; },
    'no currency'             => static function (): void { Shop::$orders[ORDER_ID]->currency_code = ''; },
] as $what => $change) {
    shop();
    $change();
    $form = payForm(ORDER_ID);
    check("an order of $what: not offered, nothing asked, and the log says why", strpos($form, 'id="ph_pay_btn"') === false
        && strpos($form, 'temporarily unavailable') !== false && World::$httpCalls === []
        && strpos(logText(), 'total or currency is missing, zero or cannot be used') !== false);
}

shop();
World::$config = [];
$form = payForm(ORDER_ID);
check('a site without a secret gets no pay address, and the log says why', strpos($form, '<button type="button" id="ph_pay_btn"') !== false
    && strpos($form, 'action=pay') === false && strpos(logText(), 'without a pay link: the site has no secret') !== false);

// ---------------------------------------------------------------------------------------------------------------------
section('The pay action pays for an order only with its proof');

$refusals = [];

foreach ([
    'without a proof'                                 => [ORDER_ID, [], 'carries no proof'],
    'with an empty proof'                             => [ORDER_ID, ['ph_proof' => ''], 'carries no proof'],
    'with a wrong proof'                              => [ORDER_ID, ['ph_proof' => str_repeat('0', 64)], 'is wrong'],
    'with another order\'s proof'                     => [ORDER_ID, ['ph_proof' => proofOf(OTHER_ID)], 'is wrong'],
    'with the proof in an array'                      => [ORDER_ID, ['ph_proof' => [proofOf(ORDER_ID)]], 'carries no proof'],
    'with the proof of an earlier order of that id'   => [ORDER_ID, ['ph_proof' => OrderProof::make(ORDER_ID, 'an-earlier-token', SITE_SECRET)], 'is wrong'],
    'for an order that does not exist'                => [4040, ['ph_proof' => proofOf(ORDER_ID)], 'does not exist'],
] as $what => [$orderId, $extra, $why]) {
    shop();
    $output = run('onAjaxPaymentHood', 'GET', PAY_QUERY + ['order_id' => (string) $orderId] + $extra);
    $refusals[] = $output;
    check("$what: 403, and the page says the link is not valid", http_response_code() === 403 && World::$closed
        && strpos($output, 'PLG_PCP_PAYMENTHOOD_PAYMENT_LINK_INVALID') !== false);
    check("$what: no payment is made, nothing is changed and the buyer goes nowhere", World::$httpCalls === [] && Shop::location() === null
        && Shop::$statusChanges === [] && Shop::$reads === ['common ' . $orderId] && World::$session->all() === []);
    check("$what: the log names the order and the reason, not the proof", strpos(logText(), '[Pay] refused') !== false
        && strpos(logText(), $why) !== false && strpos(logText(), 'orderId=' . $orderId) !== false
        && strpos(logText(), proofOf(ORDER_ID)) === false && strpos(logText(), proofOf(OTHER_ID)) === false);
}

check('the refusal tells nothing of the order: the page is the same whatever the reason', count(array_unique($refusals)) === 1);

shop();
World::$config = [];
$output = run('onAjaxPaymentHood', 'GET', PAY_QUERY + ['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
check('a site without a secret pays for nothing, and logs it as an error', http_response_code() === 403 && World::$httpCalls === []
    && strpos($output, 'PLG_PCP_PAYMENTHOOD_PAYMENT_LINK_INVALID') !== false && strpos(logText(), 'the site has no secret') !== false);

$otherMethod = payInChild('other-method');
check('an order of another payment method: the link is not valid, and nothing is asked of PaymentHood', $otherMethod['calls'] === []
    && strpos($otherMethod['output'], 'PLG_PCP_PAYMENTHOOD_PAYMENT_LINK_INVALID') !== false);

$paid  = payInChild('created');
$posts = callsOf($paid['calls'], 'POST');
check('with its proof: the order\'s payment is made in the live app, with its key', count($posts) === 2
    && $posts[0]['url'] === MERCHANT_API . 'liveapp/payments' && $posts[0]['headers']['Authorization'] === 'Bearer ' . LIVE_KEY
    && ($posts[0]['headers']['Content-Type'] ?? '') === 'application/json');
check('once per order: its reference is the order\'s id, its amount and currency the order\'s, its customer the buyer\'s user',
    paymentMade($paid) === [
        'referenceId' => (string) ORDER_ID,
        'amount'      => ['value' => '25.00', 'currency' => 'EUR'],
        'captureMode' => 'automatic',
        'customer'    => ['customerId' => '7', 'givenName' => 'Ann', 'familyName' => 'Buyer', 'email' => BUYER_EMAIL],
        'order'       => ['id' => (string) ORDER_ID, 'description' => 'Order #' . ORDER_ID],
        'returnUrl'   => RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID),
    ]);
check('then a checkout session of it, and the buyer is sent to its link', ($posts[1]['url'] ?? '') === MERCHANT_API . 'liveapp/payments/' . PAYMENT_ID . '/checkout-sessions'
    && ($posts[1]['body'] ?? '') === '{}' && $paid['location'] === CHECKOUT_URL && $paid['statusChanges'] === [] && $paid['writes'] === ['note 1001']);
check('the order notes its payment, its app and the payment\'s page at the console', $paid['params'] === [
    'method'        => 'paymenthood',
    'ph_payment_id' => PAYMENT_ID,
    'ph_app_id'     => 'liveapp',
    'ph_detail_url' => 'https://console.paymenthood.com/apps/liveapp/payments/' . PAYMENT_ID,
]);

$guest = payInChild('guest');
check('a guest is the customer of their order, so a second click is the same input', (paymentMade($guest)['customer']['customerId'] ?? '') === 'guest-' . ORDER_ID
    && $guest['location'] === CHECKOUT_URL);

$phone = payInChild('phone');
check('a telephone in E.164 is sent, its spaces and brackets taken out', (paymentMade($phone)['customer']['telephone'] ?? '') === '+14155550123');

$localPhone = payInChild('local-phone');
check('one that is not in E.164 is left out', !array_key_exists('telephone', paymentMade($localPhone)['customer'] ?? ['telephone' => 1]));

$conflict = payInChild('conflict');
check('the order\'s payment made with other input, of the order\'s amount and currency, is gone on with: read by its reference, then a session of it',
    array_column($conflict['calls'], 'method') === ['POST', 'GET', 'POST']
    && $conflict['calls'][1]['url'] === MERCHANT_API . 'liveapp/payments?referenceId=' . ORDER_ID . '&pageSize=1'
    && $conflict['location'] === CHECKOUT_URL);

$otherAmount = payInChild('conflict-other-amount');
check('one of another amount is not paid for the order: back to the checkout, told so, and no session', $otherAmount['location'] === CHECKOUT_PAGE
    && array_column($otherAmount['calls'], 'method') === ['POST', 'GET'] && $otherAmount['params'] === []
    && in_array('PLG_PCP_PAYMENTHOOD_PAYMENT_SESSION_EXPIRED', array_column($otherAmount['messages'], 'message'), true));

$alreadyPaid = payInChild('already-paid');
check('an order paid already sends the buyer to its result page, with its proof, and makes no session',
    $alreadyPaid['location'] === RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID) && count($alreadyPaid['calls']) === 1);

$authorized = payInChild('authorized');
check('an authorized payment is received, awaiting its confirmation: the buyer goes to the result page, and no session is made',
    $authorized['location'] === RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID) && count($authorized['calls']) === 1);

$ended = payInChild('ended');
check('an order whose payment has ended is not paid again: the buyer goes back to the checkout, told so', $ended['location'] === CHECKOUT_PAGE
    && in_array('PLG_PCP_PAYMENTHOOD_PAYMENT_SESSION_EXPIRED', array_column($ended['messages'], 'message'), true) && count($ended['calls']) === 1);

foreach ([
    'created-other-amount'      => 'a payment made of another amount',
    'created-other-currency'    => 'a payment made in another currency',
    'method-changed'            => 'an order whose payment method changed before its row was locked',
    'edited-meanwhile'          => 'an order whose total changed before its row was locked',
    'currency-edited-meanwhile' => 'an order whose currency changed before its row was locked',
] as $scenario => $what) {
    $notOrders = payInChild($scenario);
    check("$what is not paid for the order, nor noted on it: back to the checkout, told so, and no session",
        $notOrders['location'] === CHECKOUT_PAGE && $notOrders['params'] === [] && $notOrders['writes'] === []
        && array_column($notOrders['calls'], 'method') === ['POST']
        && in_array('PLG_PCP_PAYMENTHOOD_PAYMENT_SESSION_EXPIRED', array_column($notOrders['messages'], 'message'), true));
}

$settledMeanwhile = payInChild('settled-meanwhile');
check('an order paid meanwhile, found so with its row locked, gets no session and nothing noted: to its result page',
    $settledMeanwhile['location'] === RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID) && $settledMeanwhile['params'] === []
    && array_column($settledMeanwhile['calls'], 'method') === ['POST']);

foreach ([
    'paid-other-amount'              => [['POST'], 'a captured payment of another amount'],
    'authorized-other-amount'        => [['POST'], 'an authorized payment of another amount'],
    'conflict-captured-other-amount' => [['POST', 'GET'], 'a captured payment of other input and another amount'],
] as $scenario => [$methods, $what]) {
    $paidElsewise = payInChild($scenario);
    check("$what may be the order's, its status first: the result page, never the checkout, and it is not noted",
        $paidElsewise['location'] === RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID) && $paidElsewise['params'] === []
        && array_column($paidElsewise['calls'], 'method') === $methods && $paidElsewise['messages'] === []);
}

foreach ([
    'big-order'   => 'an order whose id is longer than the 9 digits a reference names',
    'zero-total'  => 'an order whose total is zero',
    'no-currency' => 'an order without a currency',
] as $scenario => $what) {
    $unpaid = payInChild($scenario);
    check("$what is not paid: 400, nothing asked of PaymentHood, and the log says why", $unpaid['code'] === 400 && $unpaid['calls'] === []
        && $unpaid['location'] === null && strpos(implode("\n", $unpaid['logs']), 'no payment starts') !== false);
}

foreach ([
    'other-app'            => [RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID), 'captured'],
    'other-app-open'       => [RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID), 'still open to pay'],
    'other-app-inactive'   => [RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID), 'of an inactive app'],
    'other-app-gone'       => [RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID), 'of an app the shop is not connected to'],
    'other-app-ended'      => [CHECKOUT_PAGE, 'that has ended'],
    'other-app-unreadable' => [null, 'that cannot be read'],
] as $scenario => [$location, $what]) {
    $otherApps = payInChild($scenario);
    $reads     = callsOf($otherApps['calls'], 'GET');
    check("an order with a payment of the other app $what: " . ($location === null ? 'the buyer is asked to try again' : ($location === CHECKOUT_PAGE ? 'back to the checkout' : 'to its result page')) . ', and no payment is made',
        $otherApps['location'] === $location && ($location !== null || $otherApps['code'] === 503) && callsOf($otherApps['calls'], 'POST') === []
        && ($scenario === 'other-app-gone' ? $reads === [] : count($reads) === 1 && $reads[0]['url'] === MERCHANT_API . 'sandboxapp/payments/' . PAYMENT_ID
            && $reads[0]['headers']['Authorization'] === 'Bearer ' . SANDBOX_KEY));
}

$otherNoted = payInChild('other-payment-noted');
check('a payment of an order with another payment noted is not paid for it, and the note stays: back to the checkout, and no session',
    $otherNoted['location'] === CHECKOUT_PAGE && ($otherNoted['params']['ph_payment_id'] ?? '') === 'OTHERPAYMENT0001'
    && $otherNoted['writes'] === [] && array_column($otherNoted['calls'], 'method') === ['POST']);

$siteless = payInChild('no-site-url');
check('a shop whose own address is not known pays for nothing and calls nobody: the notice, addressed relative to the pay action, and the log says to connect again',
    $siteless['calls'] === [] && $siteless['location'] === RESULT_PATH . '&ph_error=inactive&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID)
    && strpos(implode("\n", $siteless['logs']), 'Connect again') !== false);

foreach ([
    'live-site'      => ['https://www.shop.example/', 'Joomla\'s $live_site, where it is https, makes the return address'],
    'live-site-http' => ['https://shop.example/', 'a $live_site that is not https is not used: the stored address makes it'],
    'request-host'   => ['https://shop.example/', 'the host the pay action\'s request names plays no part in it'],
] as $scenario => [$site, $what]) {
    $paidThere = payInChild($scenario);
    check($what, (paymentMade($paidThere)['returnUrl'] ?? '') === $site . RESULT_PATH . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID)
        && $paidThere['location'] === CHECKOUT_URL);
}

$eventsMissing = payInChild('events-missing');
check('an app whose events the connect could not register pays for nothing and calls nobody: the notice', $eventsMissing['calls'] === []
    && $eventsMissing['location'] === RESULT_URL . '&ph_error=inactive&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID));

$eventsElsewhere = payInChild('events-missing-other');
check('while the other mode\'s app missing its events changes nothing of this one', $eventsElsewhere['location'] === CHECKOUT_URL);

foreach (['paid-order' => [RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID), 'a paid order goes to its result page'],
    'failed-order' => [CHECKOUT_PAGE, 'a failed order goes back to the checkout']] as $scenario => [$location, $what]) {
    $settled = payInChild($scenario);
    check("the order's own state comes first: $what, and nothing is asked of PaymentHood", $settled['calls'] === [] && $settled['location'] === $location);
}

foreach ([
    'inactive'          => 'an app that is not active (appInactive)',
    'inactive-session'  => 'an app found not active at the checkout session',
    'conflict-inactive' => 'an app found not active at the lookup of a payment of other input',
] as $scenario => $what) {
    $unavailable = payInChild($scenario);
    check("$what sends the buyer to the result page's notice that the service is unavailable, with the proof",
        $unavailable['location'] === RESULT_URL . '&ph_error=inactive&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID));
}

// no gateway takes the order's currency: no wait mends it, so the page says so, never "temporarily unavailable"
$unavailable = payInChild('no-gateway');
check('no gateway of the app that takes the order\'s currency (invalidPaymentProfile) sends the buyer to the result page\'s notice of the currency, with the proof',
    $unavailable['location'] === RESULT_URL . '&ph_error=currency&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID));

check('and the log names the currency no gateway takes', strpos(implode("\n", $unavailable['logs']), 'No gateway of the app takes this payment (EUR)') !== false);

$retryPages = [];

foreach ([
    'failure'             => 'a payment PaymentHood fails to make (500)',
    'unreachable'         => 'a payment whose answer never came (a timeout)',
    'invalid-request'     => 'a payment refused otherwise (400 invalidRequest)',
    'lookup-fails'        => 'a payment of other input that cannot be read',
    'session-fails'       => 'a checkout session PaymentHood fails to make',
    'session-unreachable' => 'a checkout session whose answer never came',
    'wrong-reference'     => 'an answer for another reference',
    'no-id'               => 'an answer without a payment id',
    'empty-body'          => 'a 201 with an empty body',
    'null-body'           => 'a 200 whose body is null',
    'invalid-body'        => 'a 201 whose body is no JSON',
    'unknown-status'      => 'a payment of a status this version does not know',
    'no-status'           => 'a payment without a status',
    'no-amount'           => 'a payment without an amount',
    'malformed-amount'    => 'a payment of an amount this version cannot read',
    'amount-no-currency'  => 'a payment of an amount without its currency',
    'lookup-refused-quoting' => 'a lookup of a payment of other input refused, its detail quoting the request',
    'note-fails'          => 'a payment that cannot be noted on its order',
    'redirected'          => 'a payment answered with a redirect (307), which is not followed',
] as $scenario => $what) {
    $retry = payInChild($scenario);
    $retryPages[] = $retry['output'];
    check("$what: never expired, the buyer is asked to try again for the same order (503)", $retry['code'] === 503 && $retry['location'] === null
        && strpos($retry['output'], 'PLG_PCP_PAYMENTHOOD_PAYMENT_PAGE_UNAVAILABLE') !== false
        && queryOf(retryLink($retry['output'])) == PAY_QUERY + ['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]
        && strpos(retryLink($retry['output']), 'https://shop.example/index.php?') === 0
        && !in_array('PLG_PCP_PAYMENTHOOD_PAYMENT_SESSION_EXPIRED', array_column($retry['messages'], 'message'), true));

    // Only a payment the order's own, in its amount and of a known status, is noted, and only one noted gets a session.
    $noted = in_array($scenario, ['session-fails', 'session-unreachable'], true);
    check("$what: " . ($noted ? 'the payment made is noted on the order all the same' : 'nothing is noted on the order, and no session is asked for'),
        $noted ? ($retry['params']['ph_payment_id'] ?? '') === PAYMENT_ID
            : $retry['params'] === [] && count(callsOf($retry['calls'], 'POST')) === 1);
}

check('a refusal\'s detail reaches the log with the order\'s proof and the buyer\'s own data cut out', strpos(implode("\n", $childLogs), 'code=invalidRequest') !== false
    && strpos(implode("\n", $childLogs), 'ph_proof=[removed]') !== false);
check('and so does a refusal of the lookup of a payment of other input, with every secret the plugin holds cut out too',
    strpos(implode("\n", $childLogs), 'Not a list of') !== false && strpos(implode("\n", $childLogs), LIVE_WEBHOOK_TOKEN) === false);

$v1 = payInChild('v1-connection');
check('a shop connected by an earlier version (v1 tokens) pays for nothing and calls nobody: the buyer sees the notice, its address relative, as that connection stored no site address',
    $v1['calls'] === [] && $v1['location'] === RESULT_PATH . '&ph_error=inactive&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID));

// ---------------------------------------------------------------------------------------------------------------------
section('The result page shows, syncs and remembers an order only with its proof');

$refusals = [];

foreach ([
    'without a proof'                     => [ORDER_ID, [], false],
    'with a wrong proof'                  => [ORDER_ID, ['ph_proof' => str_repeat('a', 64)], false],
    'with another order\'s proof'         => [ORDER_ID, ['ph_proof' => proofOf(OTHER_ID)], false],
    'for an order that does not exist'    => [4040, ['ph_proof' => proofOf(ORDER_ID)], false],
    'with the notice of an inactive app, without a proof' => [ORDER_ID, ['ph_error' => 'inactive'], false],
    'without a proof, though the visitor\'s session holds that order' => [ORDER_ID, [], true],
] as $what => [$orderId, $extra, $inSession]) {
    shop();

    if ($inSession) {
        // What Phoca Cart's checkout leaves in the buyer's session.
        World::$session->set('infodata', ['order_id' => $orderId, 'order_token' => ORDER_TOKEN, 'user_id' => 7], 'phocaCart');
    }

    $sessionBefore = World::$session->all();
    $output        = resultPage(['order_id' => (string) $orderId] + $extra);
    $refusals[]    = $output;
    check("$what: 403, and the page says the link is not valid", http_response_code() === 403 && World::$closed
        && strpos($output, 'PLG_PCP_PAYMENTHOOD_PAYMENT_LINK_INVALID') !== false);
    check("$what: nothing of the order is shown, synced or written into the session", $lastEvent->getArgument('message') === []
        && World::$httpCalls === [] && Shop::$statusChanges === [] && World::$session->all() === $sessionBefore
        && Shop::$reads === ['common ' . $orderId]);
    check("$what: the log names the order, not the proof", strpos(logText(), 'Result page refused') !== false
        && strpos(logText(), 'orderId=' . $orderId) !== false && strpos(logText(), proofOf(ORDER_ID)) === false);
}

check('the refusal is the same page whatever the reason', count(array_unique($refusals)) === 1);

shop();
ordersResultPage();
$card = resultCard();
$info = World::$session->get('infodata', null, 'phocaCart');
check('with its proof: the order\'s payment is read by its reference, once, with a short wait, and the order is synced',
    http_response_code() === 200 && count(World::$httpCalls) === 1
    && World::$httpCalls[0]['url'] === MERCHANT_API . 'liveapp/payments?referenceId=1001&pageSize=1'
    && World::$httpCalls[0]['headers']['Authorization'] === 'Bearer ' . LIVE_KEY && World::$httpCalls[0]['timeout'] <= 10
    && Shop::$orders[ORDER_ID]->status_id === 2 && (Shop::paymentParams(ORDER_ID)['ph_payment_id'] ?? '') === PAYMENT_ID);
check('its confirmation is shown, of the amount charged in its currency, without the Sandbox badge of a live payment',
    strpos($card, 'Payment Successful') !== false && strpos($card, '#1001') !== false && strpos($card, 'class="phrc-continue"') === false
    && strpos($card, '<p class="phrc-amt">&euro;25.00</p>') !== false && strpos($card, '<p class="phrc-cur">EUR</p>') !== false
    && strpos($card, 'class="phrc-sandbox"') === false);
check('and it goes into the visitor\'s session for Phoca Cart\'s info page, though the session had ended', is_array($info)
    && $info['order_id'] === ORDER_ID && $info['order_token'] === ORDER_TOKEN && $info['user_id'] === 7);

shop();
bound();
ordersResultPage();
check('an order with its payment noted: that payment is read by its id, from its app', count(World::$httpCalls) === 1
    && World::$httpCalls[0]['url'] === MERCHANT_API . 'liveapp/payments/' . PAYMENT_ID && World::$httpCalls[0]['timeout'] <= 10
    && Shop::$orders[ORDER_ID]->status_id === 2);

shop();
bound([], 'sandboxapp');
ordersResultPage();
check('one noted of the sandbox app is read from it, but a live store takes nothing of it', count(World::$httpCalls) === 1
    && World::$httpCalls[0]['url'] === MERCHANT_API . 'sandboxapp/payments/' . PAYMENT_ID
    && World::$httpCalls[0]['headers']['Authorization'] === 'Bearer ' . SANDBOX_KEY && Shop::$orders[ORDER_ID]->status_id === 1);
check('its card bears the Sandbox badge of the app it was read from, though the store is live, and no Continue link',
    strpos(resultCard(), 'class="phrc-sandbox"') !== false && strpos(resultCard(), 'class="phrc-continue"') === false);

shop();
sandboxMode();
bound();
ordersResultPage();
check('one of the live app, read while the store is in sandbox mode, bears none: the live app\'s payments act always',
    strpos(resultCard(), 'class="phrc-sandbox"') === false && strpos(resultCard(), 'Payment Successful') !== false);

shop();
paymenthood(['paymentId' => 'OTHERPAYMENT0001'], ['read' => [200, json_encode(payment(['paymentId' => 'OTHERPAYMENT0001']))]]);
bound();
ordersResultPage();
check('a return for another payment than the one noted changes nothing', Shop::$orders[ORDER_ID]->status_id === 1 && Shop::$statusChanges === []
    && strpos(resultCard(), 'Payment Pending') !== false);

shop();
bound();
paymenthood(openPayment());
ordersResultPage();
$card     = resultCard();
$continue = preg_match('/<a href="([^"]*)" class="phrc-continue">/', $card, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
check('a payment noted on the order, still open to pay: pending, with Continue Payment through the pay action, the site\'s own address and the order\'s proof',
    strpos($card, 'Payment Pending') !== false && queryOf($continue) == PAY_QUERY + ['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]
    && strpos($continue, 'https://shop.example/index.php?') === 0 && Shop::$statusChanges === []);

shop();
paymenthood(openPayment());
ordersResultPage();
check('one found by the reference of an order with no payment noted is not the decision\'s: no Continue link', strpos(resultCard(), 'Payment Pending') !== false
    && strpos(resultCard(), 'class="phrc-continue"') === false && Shop::paymentParams(ORDER_ID) === []);

shop();
sandboxMode();
bound([], 'liveapp');
paymenthood(openPayment());
ordersResultPage();
check('nor one of an app the store does not take payments in now (the mode switched since)', strpos(resultCard(), 'class="phrc-continue"') === false);

foreach ([
    'an authorized payment: received, awaiting confirmation' => [['status' => 'authorized', 'readyForFulfillment' => false, 'capturedAmount' => null], 'Payment Received', 1],
    'a refunded payment: named refunded'                     => [['readyForFulfillment' => false, 'refundedAmount' => ['value' => '25.00', 'currency' => 'EUR']], 'Payment Refunded', 5],
    'a canceled payment: cancelled'                          => [['status' => 'canceled', 'readyForFulfillment' => false], 'Payment Cancelled', 5],
    'an expired payment: failed'                             => [['status' => 'expired', 'readyForFulfillment' => false], 'Payment Failed', 4],
] as $what => [$fields, $title, $status]) {
    shop();
    bound();
    paymenthood($fields);
    ordersResultPage();
    check("$what, without Continue Payment, and the order at $status", strpos(resultCard(), $title) !== false
        && strpos(resultCard(), 'class="phrc-continue"') === false && Shop::$orders[ORDER_ID]->status_id === $status);
}

shop();
paymenthood([], ['list' => [200, '{"payments":[]}']]);
ordersResultPage();
check('an order with no payment yet: pending, and nothing changes', strpos(resultCard(), 'Payment Pending') !== false && Shop::$statusChanges === []);

shop();
paymenthood([], ['list' => [400, problem(400, 'appInactive', 'App is not active.')]]);
ordersResultPage();
check('an app found inactive at the return: the notice that the service is unavailable, as at the pay action', strpos(resultCard(), 'Service Unavailable') !== false
    && Shop::$statusChanges === []);

shop();
paymenthood([], ['list' => new RuntimeException('Operation timed out after 30001 milliseconds')]);
ordersResultPage();
check('a lookup that fails is no outcome: pending, never failed or expired', strpos(resultCard(), 'Payment Pending') !== false
    && strpos(resultCard(), 'Payment Failed') === false && Shop::$statusChanges === []);

// A lookup that is not certain (it fails, finds nothing, or reads a status this version does not know) acts on nothing, and
// the card shows the order as the decision left it: the payment's state only where the payment was taken as the order's.
$timeout = new RuntimeException('Operation timed out after 30001 milliseconds');

foreach ([
    'a paid order whose lookup fails'                        => [2, [], ['list' => $timeout], 'Payment Successful'],
    'a paid order whose payment is not found'                => [2, [], ['list' => [200, '{"payments":[]}']], 'Payment Successful'],
    'a paid order whose payment reads a status this version does not know' => [2, ['status' => 'refunding'], [], 'Payment Successful'],
    'a failed order whose lookup fails'                      => [4, [], ['list' => $timeout], 'Payment Failed'],
    'a cancelled order whose lookup fails'                   => [5, [], ['list' => $timeout], 'Payment Cancelled'],
    'a cancelled order whose payment reads captured'         => [5, [], [], 'Payment Cancelled'],
    'an order that awaits its payment, of a short capture'   => [1, ['capturedAmount' => ['value' => '20.00', 'currency' => 'EUR']], [], 'Payment Pending'],
    'an order that awaits its payment, held for review'      => [1, ['readyForFulfillment' => false, 'review' => ['status' => 'held', 'reasons' => ['A rule']]], [], 'Payment Pending'],
    'an order of the shop\'s own status, its payment captured' => [9, [], [], 'Payment Successful'],
    'an order of the shop\'s own status whose lookup fails'  => [9, [], ['list' => $timeout], 'Payment Successful'],
    'an order with no payment noted, its payment found authorized' => [1, ['status' => 'authorized', 'readyForFulfillment' => false, 'capturedAmount' => null], [], 'Payment Pending'],
] as $what => [$status, $fields, $answers, $title]) {
    shop();
    Shop::$orders[ORDER_ID]->status_id = $status;
    paymenthood($fields, $answers);
    ordersResultPage();
    check("the card shows the order as it is, $what: $title, and the order stays at $status", strpos(resultCard(), $title) !== false
        && Shop::$orders[ORDER_ID]->status_id === $status && Shop::$statusChanges === []);
}

shop();
paymenthood(['status' => 'refunding']);
ordersResultPage();
check('a payment found of a status this version does not know is an uncertain lookup: nothing is acted on, or noted',
    Shop::$orders[ORDER_ID]->status_id === 1 && Shop::$statusChanges === [] && strpos(resultCard(), 'Payment Pending') !== false
    && count(World::$httpCalls) === 1 && !in_array('transaction start', World::$queries, true) && Shop::paymentParams(ORDER_ID) === []);

shop();
bound();
World::$componentParams['com_phocacart']['default_order_status'] = 7;
Shop::$orders[ORDER_ID]->status_id = 7;
paymenthood(openPayment());
ordersResultPage();
check('the return acts only on a payment that has ended: an open one leaves an order at Phoca Cart\'s new-order status as it is',
    Shop::$orders[ORDER_ID]->status_id === 7 && Shop::$statusChanges === [] && strpos(resultCard(), 'class="phrc-continue"') !== false);

shop();
bound();
World::$base = 'https://another-host.example/';
paymenthood(openPayment());
ordersResultPage();
check('Continue Payment is the site\'s own address, whatever host the request names', strpos(resultCard(), 'href="https://shop.example/index.php?') !== false
    && strpos(resultCard(), 'another-host') === false);

// The order in USD, charged 27.50 USD, of 25.00 in the shop's base currency.
shop();
Shop::$orders[ORDER_ID]->currency_code          = 'USD';
Shop::$orders[ORDER_ID]->currency_exchange_rate = 1.1;
Shop::$totals[ORDER_ID]                         = [(object) ['type' => 'brutto', 'amount' => '25.00', 'amount_currency' => '27.50']];
bound();
paymenthood(['amount' => ['value' => '27.50', 'currency' => 'USD'], 'capturedAmount' => ['value' => '27.50', 'currency' => 'USD']]);
ordersResultPage();
check('the card shows the amount charged and its currency, never the amount in the shop\'s base currency', Shop::$orders[ORDER_ID]->status_id === 2
    && strpos(resultCard(), '<p class="phrc-amt">$27.50</p>') !== false && strpos(resultCard(), '<p class="phrc-cur">USD</p>') !== false
    && strpos(resultCard(), '25.00') === false);

shop();
Shop::$orders[ORDER_ID]->currency_code = 'CHF';
Shop::$totals[ORDER_ID]                = [(object) ['type' => 'brutto', 'amount' => '25.00', 'amount_currency' => '23.40']];
paymenthood([], ['list' => [200, '{"payments":[]}']]);
ordersResultPage();
check('and with no payment read, the order\'s total in its own currency, as the pay action charges it, its code alone where it has no symbol',
    strpos(resultCard(), '<p class="phrc-amt">23.40</p>') !== false && strpos(resultCard(), '<p class="phrc-cur">CHF</p>') !== false);

shop();
resultPage(['ph_error' => 'inactive', 'order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
check('the notice of an inactive app, with the proof, is shown, and nothing is asked or changed',
    strpos(resultCard(), 'Service Unavailable') !== false && World::$httpCalls === [] && Shop::$statusChanges === [] && World::$session->all() === []);

shop();
resultPage(['ph_error' => 'currency', 'order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
check('the notice of no gateway in the order\'s currency, with the proof: it says so, never "temporarily", and nothing is asked',
    strpos(resultCard(), 'This store can\'t take payments in this currency right now.') !== false
    && strpos(resultCard(), 'temporarily') === false && World::$httpCalls === [] && Shop::$statusChanges === []);

shop();
World::$session->set('infodata', ['order_id' => ORDER_ID, 'order_token' => ORDER_TOKEN, 'user_id' => 7], 'phocaCart');
resultPage([]);
check('an address without an order shows the order of the visitor\'s own checkout, from their session, as before',
    strpos(resultCard(), '#1001') !== false && Shop::$orders[ORDER_ID]->status_id === 2);

shop();
World::$config = [];
ordersResultPage();
check('a site without a secret shows no order, and logs it as an error', http_response_code() === 403 && World::$httpCalls === []
    && strpos(logText(), 'Result page refused — the site has no secret') !== false);

// ---------------------------------------------------------------------------------------------------------------------
section('An amount in its currency\'s decimals: JPY none, USD two, KWD three');

$jpy = payInChild('jpy');
check('a JPY order of 1234.00 is paid as "1234", and its payment of "1234" is the order\'s: noted, and a session of it',
    (paymentMade($jpy)['amount'] ?? null) === ['value' => '1234', 'currency' => 'JPY'] && $jpy['location'] === CHECKOUT_URL
    && ($jpy['params']['ph_payment_id'] ?? '') === PAYMENT_ID && strpos(implode("\n", $jpy['logs']), 'amount=1234 JPY') !== false);

$usd = payInChild('usd');
check('a USD order of 12.5 is paid as "12.50", and its payment of "12.50" is the order\'s',
    (paymentMade($usd)['amount'] ?? null) === ['value' => '12.50', 'currency' => 'USD'] && $usd['location'] === CHECKOUT_URL
    && ($usd['params']['ph_payment_id'] ?? '') === PAYMENT_ID);

$fraction = payInChild('jpy-fraction');
check('a JPY total with a fraction of a yen (a tax\'s, 1234.56) is paid as Phoca Cart shows it, rounded half up to "1235", and its'
    . ' payment of "1235" is the order\'s: noted, and a session of it',
    (paymentMade($fraction)['amount'] ?? null) === ['value' => '1235', 'currency' => 'JPY'] && $fraction['location'] === CHECKOUT_URL
    && ($fraction['params']['ph_payment_id'] ?? '') === PAYMENT_ID);

$orderCharge = new ReflectionMethod(Paymenthood::class, 'orderCharge');
$orderCharge->setAccessible(true);
$chargeOf = static fn (string $currency, string $total, float $rate = 1.0) => $orderCharge->invoke(null,
    (object) ['currency_code' => $currency, 'currency_exchange_rate' => $rate], [], [(object) ['type' => 'brutto', 'amount' => $total, 'amount_currency' => '0']]);

check('an order is charged in its own currency\'s decimals, rounded once, half up: JPY 1000 at a rate of 1.1 is "1100", KWD 1.234'
    . ' keeps its third decimal, JPY 1234.56 is "1235", 100.004 and 100.01 yen alike "100", USD 12.345 "12.35"',
    $chargeOf('JPY', '1000', 1.1) === ['1100', 'JPY'] && $chargeOf('KWD', '1.234') === ['1.234', 'KWD'] && $chargeOf('USD', '12.5') === ['12.50', 'USD']
    && $chargeOf('JPY', '1234.56') === ['1235', 'JPY'] && $chargeOf('JPY', '100.004') === ['100', 'JPY']
    && $chargeOf('JPY', '100.01') === ['100', 'JPY'] && $chargeOf('USD', '12.345') === ['12.35', 'USD']);
check('and one that is no money in its currency\'s decimals is charged nothing: 0.4 yen', $chargeOf('JPY', '0.4') === null);

/**
 * The order in JPY, of 1234 yen (1234.00, as Phoca Cart keeps it), and its payment in JPY as v2 writes it: "1234"; $fields
 * and $answers as paymenthood() takes them.
 */
function yenOrder(array $fields = [], array $answers = []): void
{
    Shop::$orders[ORDER_ID]->currency_code = 'JPY';
    Shop::$totals[ORDER_ID]                = [(object) ['type' => 'brutto', 'amount' => '1234.00', 'amount_currency' => '0']];
    paymenthood($fields + ['amount' => ['value' => '1234', 'currency' => 'JPY'], 'capturedAmount' => ['value' => '1234', 'currency' => 'JPY'], 'fees' => null], $answers);
}

shop();
bound();
yenOrder();
liveEvent();
check('a JPY capture read back as "1234" settles the order of 1234.00 yen: paid', http_response_code() === 200 && Shop::$orders[ORDER_ID]->status_id === 2);

shop();
yenOrder();
liveEvent();
check('and takes the JPY order with no payment noted, as it was made for its total', Shop::$orders[ORDER_ID]->status_id === 2
    && (Shop::paymentParams(ORDER_ID)['ph_payment_id'] ?? '') === PAYMENT_ID);

shop();
bound();
yenOrder(['capturedAmount' => ['value' => '1233', 'currency' => 'JPY']]);
liveEvent();
check('a JPY capture of a yen less does not: left as it is', Shop::$orders[ORDER_ID]->status_id === 1
    && strpos(logText(), 'the captured amount is not the order\'s whole total in its currency') !== false);

shop();
bound();
Shop::$orders[ORDER_ID]->status_id = 2;
yenOrder(['readyForFulfillment' => false, 'refundedAmount' => ['value' => '1234', 'currency' => 'JPY']]);
liveEvent();
check('a JPY refund of its whole amount, read back in whole yen, moves the paid order: cancelled', Shop::$orders[ORDER_ID]->status_id === 5);

shop();
bound();
Shop::$orders[ORDER_ID]->status_id = 2;
yenOrder(['readyForFulfillment' => false, 'refundedAmount' => ['value' => '500', 'currency' => 'JPY']]);
liveEvent();
check('a JPY refund of a part of it keeps the paid order, its history naming both amounts in whole yen',
    Shop::$orders[ORDER_ID]->status_id === 2 && Shop::$history === [$kept('part_refunded', "Captured: 1,234 JPY\nRefunded: 500 JPY")]);

shop();
bound();
yenOrder();
ordersResultPage();
check('the result card shows the yen charged with no decimals', strpos(resultCard(), '<p class="phrc-amt">&yen;1,234</p>') !== false
    && strpos(resultCard(), '<p class="phrc-cur">JPY</p>') !== false && strpos(resultCard(), '1,234.00') === false);

shop();
yenOrder([], ['profiles' => [200, '[{"profileId":"9b1d2c3e-4f50-4a6b-8c7d-0e1f2a3b4c5d","name":"Stripe JPY","providerType":"Stripe","currency":"JPY","paymentMethodType":"CreditCard","canSaveMethods":true}]']]);
$form = payForm(ORDER_ID);
check('the payment page\'s button names the yen with no decimals, and so does its log', strpos($form, ' 1,234 JPY') !== false
    && strpos($form, '1,234.00') === false && strpos(logText(), 'amount=1234 JPY') !== false);

// ---------------------------------------------------------------------------------------------------------------------
section('The return from the checkout page logs nothing the requester sent');

foreach ([
    'a payment id in its form'   => PAYMENT_ID,
    'a value of another form'    => '<script>x</script> 06AB',
] as $what => $given) {
    shop();
    run('onPCPbeforeCheckPayment', 'GET', ['paymentId' => $given, 'paymentKey' => 'paymentKey-of-the-request'], ['eventData' => ['pluginname' => 'paymenthood'], 'paymentId' => 3]);
    check("$what: the return is logged, and neither it nor the key", strpos(logText(), 'customer returned from PaymentHood') !== false
        && strpos(logText(), (string) $given) === false && strpos(logText(), 'paymentId') === false && strpos(logText(), 'paymentKey') === false);
}

// ---------------------------------------------------------------------------------------------------------------------
section('A shop connected by an earlier version, with v1 tokens, makes no call with them');

shop();
World::$row->custom_data = json_encode(['paymenthood_connection' => v1Connection()]);
liveEvent();
check('its webhooks are refused (401), and nothing is read', http_response_code() === 401 && strpos(logText(), 'invalid token') !== false
    && World::$httpCalls === [] && Shop::$statusChanges === []);

shop();
World::$row->custom_data = json_encode(['paymenthood_connection' => v1Connection()]);
check('its payment page adds no form, and asks nothing', payForm(ORDER_ID) === '' && World::$httpCalls === []);

shop();
World::$row->custom_data = json_encode(['paymenthood_connection' => v1Connection()]);
ordersResultPage();
check('its result page asks nothing, and changes nothing', strpos(resultCard(), 'Payment Pending') !== false && World::$httpCalls === []
    && Shop::$statusChanges === []);

// ---------------------------------------------------------------------------------------------------------------------
section('Every call that carries a key goes through curl or stream alone, and follows no redirect');

/** Whether a call carries a key or a token, as its Bearer. */
function keyed(array $call): bool
{
    return str_starts_with((string) ($call['headers']['Authorization'] ?? ''), 'Bearer ');
}

/** Whether there are calls, and each went through $transport (curl or stream, where only $transport is named) following no redirect. */
function keptToNoRedirect(array $calls, ?string $transport = null): bool
{
    return $calls !== [] && array_reduce($calls, static fn (bool $ok, array $call): bool => $ok && $call['followsRedirects'] === false
        && ($transport === null ? in_array($call['transport'], ['curl', 'stream'], true) : $call['transport'] === $transport), true);
}

$socketFirst = payInChild('socket-first');
check('a site without curl, whose Joomla takes its socket transport first: the pay action\'s payment and its checkout session go through stream, following no redirect, and the buyer goes to pay',
    count(callsOf($socketFirst['calls'], 'POST')) === 2 && keptToNoRedirect(array_values(array_filter($socketFirst['calls'], 'keyed')), 'stream')
    && $socketFirst['location'] === CHECKOUT_URL);

shop();
World::$transports = ['socket', 'stream'];
$keyedCalls        = [];
payForm(ORDER_ID);
$keyedCalls = array_merge($keyedCalls, array_filter(World::$httpCalls, 'keyed'));
bound();
ordersResultPage();
$keyedCalls = array_merge($keyedCalls, array_filter(World::$httpCalls, 'keyed'));
liveEvent();
$keyedCalls = array_values(array_merge($keyedCalls, array_filter(World::$httpCalls, 'keyed')));
check('and so do the payment page\'s list of gateways, an event\'s read of its payment and the result page\'s, there too',
    keptToNoRedirect($keyedCalls, 'stream') && count(array_filter($keyedCalls, static fn (array $call): bool => str_contains($call['url'], '/payment-profiles?'))) === 1
    && count(array_filter($keyedCalls, static fn (array $call): bool => str_ends_with($call['url'], '/payments/' . PAYMENT_ID))) >= 2);

$noTransport  = payInChild('no-safe-transport');
$retryPages[] = $noTransport['output'];
check('a site with neither curl nor stream makes no call with a key: the pay action asks the buyer to try again, as where PaymentHood cannot be reached (503)',
    array_filter($noTransport['calls'], 'keyed') === [] && $noTransport['code'] === 503 && $noTransport['params'] === []
    && strpos($noTransport['output'], 'PLG_PCP_PAYMENTHOOD_PAYMENT_PAGE_UNAVAILABLE') !== false);

shop();
World::$transports = ['socket'];
bound();
liveEvent();
check('and an event there, whose payment cannot be read, is answered 502 for PaymentHood to send again, its order as it was',
    http_response_code() === 502 && array_filter(World::$httpCalls, 'keyed') === [] && Shop::$statusChanges === []);
http_response_code(200);

$redirected = payInChild('redirected');
check('a payment answered with a redirect (307): the redirect is not followed, its call kept to curl or stream, and the buyer asked to try again',
    keptToNoRedirect(array_values(array_filter($redirected['calls'], 'keyed'))) && count($redirected['calls']) === 1 && $redirected['code'] === 503);

// The client itself: whatever the method, a call with a key takes that path, so a call added later cannot slip past it; a
// call without one (the console's anonymous lists) takes Joomla's own choice.
shop();
World::$transports = ['socket', 'stream'];
World::$http       = static fn (): array => [204, ''];
World::$httpCalls  = [];

foreach (['GET' => null, 'POST' => (object) [], 'PUT' => (object) [], 'DELETE' => null] as $method => $body) {
    \Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\ApiClient::send($method, MERCHANT_API . 'liveapp/anything', LIVE_KEY, $body);
}

\Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\ApiClient::send('GET', 'https://console-api.paymenthood.com/api/apps/liveapp/payment-profiles/payment-checkout-methods');
check('the client sends a call with a key, whatever its method, through stream alone, following no redirect; one without a key as Joomla chooses',
    count(World::$httpCalls) === 5 && keptToNoRedirect(array_slice(World::$httpCalls, 0, 4), 'stream') && World::$httpCalls[4]['transport'] === 'socket');

// And every call of the plugin goes through that client: no other code of it opens a connection, and the one other that asks
// Joomla for an HTTP client (the providers' icons) sends no key.
$bypasses = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../src', FilesystemIterator::SKIP_DOTS)) as $file) {
    $code = (string) file_get_contents((string) $file);

    if (basename((string) $file) !== 'ApiClient.php' && (
        preg_match('/\b(curl_init|curl_exec|fsockopen|stream_socket_client|stream_context_create)\s*\(|(file_get_contents|fopen)\s*\(\s*[\'"]https?:/', $code) === 1
        || (strpos($code, 'HttpFactory') !== false && stripos($code, 'Authorization') !== false)
    )) {
        $bypasses[] = basename((string) $file);
    }
}

check('every call that carries a key goes through the client\'s one method: no other code of the plugin calls out with a key', $bypasses === []);

$allKeyed = array_values(array_filter(array_merge(World::$allHttpCalls, $childCalls), 'keyed'));
check(sprintf('every call this file\'s runs made with a key (%d: payments, sessions, reads, lists of gateways) kept to curl or stream, following no redirect', count($allKeyed)),
    count($allKeyed) > 100 && keptToNoRedirect($allKeyed));

// ---------------------------------------------------------------------------------------------------------------------
section('Nothing secret is written down');

$proofs  = [proofOf(ORDER_ID), proofOf(OTHER_ID)];
$written = [
    'a log'                     => array_merge(World::$allLogs, $childLogs),
    // The retry pages hold the pay address of their own order, its proof in it, which is their buyer's own: they are left out.
    'a page the plugin printed' => array_merge($outputs, [$paid['output'], $alreadyPaid['output'], $ended['output'], $v1['output'], $authorized['output']]),
];

foreach ($written as $where => $texts) {
    $found = [];

    foreach ($texts as $text) {
        foreach (array_merge(array_keys($secrets), $proofs) as $value) {
            if ($value !== '' && strpos((string) $text, (string) $value) !== false) {
                $found[] = $value;
            }
        }
    }

    check(sprintf('%s never holds a secret, a key, a token, a proof, a payer\'s link, the buyer\'s e-mail, a signature header or an event\'s body (%d texts, %d values)',
        $where, count($texts), count($secrets) + count($proofs)) . ($found === [] ? '' : ': found ' . implode(', ', array_slice(array_unique($found), 0, 3))),
        $found === [] && count($texts) > 20 && count($secrets) > 20);
}

check('a retry page holds no secret but its own order\'s pay address', array_filter($retryPages, static function (string $page) use ($secrets): bool {
    foreach (array_keys($secrets) as $value) {
        if ($value !== '' && strpos($page, (string) $value) !== false) {
            return true;
        }
    }

    return strpos($page, proofOf(OTHER_ID)) !== false;
}) === [] && count($retryPages) === 20);

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";
ob_end_flush();
$finished = true;

exit($failures === 0 ? 0 : 1);
