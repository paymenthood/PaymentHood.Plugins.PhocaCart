<?php
// Plain-PHP checks for what makes a request to the plugin genuine: a webhook is acted on only with Paymenthood's
// Standard Webhooks signature, made with the secret of the app whose token it carries, and an order named in the
// address of a buyer's page (the pay action, the result page) only with the proof of its buyer. No Joomla and no
// Phoca Cart needed:
//   php tests/webhook-order-check.php
// Exits 1 when an expectation fails.
//
// Joomla and Phoca Cart are replaced by the stand-ins in tests/support/. So these check the plugin's own decisions, and
// not what Joomla and Phoca Cart do around them (com_ajax, Phoca Cart's response task and info page, the session).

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
require __DIR__ . '/../src/Helper/AssetVersion.php';
require __DIR__ . '/../src/Helper/ConnectionStore.php';
require __DIR__ . '/../src/Helper/OrderProof.php';
require __DIR__ . '/../src/Helper/ProviderIconHelper.php';
require __DIR__ . '/../src/Helper/WebhookSignature.php';
require __DIR__ . '/../src/Extension/Paymenthood.php';

const SITE_SECRET           = 'Xq7pL2mN9rT4vW1z';
const ORDER_ID              = 1001;
const ORDER_TOKEN           = 'b5c1f3e0a9d84e2c7a61';
const OTHER_ID              = 1002;
const OTHER_TOKEN           = '7d2e9a4c1f6b80535e94';
const LIVE_WEBHOOK_TOKEN    = '4b9e1c7a2f6d8053e1a7c9b2d4f60817a3c5e7b9d1f2a4c6e8b0d2f4a6c8e0b2';
const SANDBOX_WEBHOOK_TOKEN = '9f8e7d6c5b4a39281706f5e4d3c2b1a0f9e8d7c6b5a4938271605f4e3d2c1b0a';
const PAY_QUERY             = ['option' => 'com_ajax', 'plugin' => 'paymenthood', 'group' => 'pcp', 'format' => 'raw', 'action' => 'pay', 'shop' => 'phocacart'];
const RESULT_QUERY          = ['option' => 'com_phocacart', 'view' => 'response', 'task' => 'response.paymentrecieve', 'type' => 'paymenthood', 'mid' => '1'];
const RESULT_URL            = 'https://shop.example/index.php?option=com_phocacart&view=response&task=response.paymentrecieve&type=paymenthood&mid=1';
const CHECKOUT_URL          = 'https://checkout.paymenthood.example/pay/77';

// What the console gives an app: "whsec_" and the base64 of 32 random bytes.
define('LIVE_SIGNING_SECRET', 'whsec_' . base64_encode(hash('sha256', 'the live app of the checks', true)));
define('SANDBOX_SIGNING_SECRET', 'whsec_' . base64_encode(hash('sha256', 'the sandbox app of the checks', true)));

// The pay action ends with exit once it made the payment, so it runs in a process of its own (see "The pay action").
if (($argv[1] ?? '') === 'child-pay') {
    shop();
    paymenthood('Captured', [
        'created'      => [200, json_encode(['paymentId' => 77, 'paymentState' => 'Pending', 'redirectUrl' => CHECKOUT_URL])],
        'already-paid' => [400, '{"TypeName":"PaymentReferenceAlreadyUsedException"}'],
        'inactive'     => [400, '{"TypeName":"AppInactiveException"}'],
    ][$argv[2] ?? ''] ?? [500, '']);
    World::request('GET', PAY_QUERY + ['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);

    ob_start();
    register_shutdown_function(static function (): void {
        $output = (string) ob_get_clean();

        echo json_encode([
            'output'        => $output,
            'code'          => http_response_code(),
            'location'      => Shop::location(),
            'calls'         => World::$httpCalls,
            'logs'          => World::$logs,
            'statusChanges' => Shop::$statusChanges,
        ]);
    });

    (new Paymenthood())->onAjaxPaymenthood(new Event('onAjaxPaymenthood'));

    exit(3); // not reached: the action ends the request itself
}

// Nothing is printed before the end: the plugin sets response headers, which PHP refuses once output has started.
ob_start();

$failures   = 0;
$finished   = false;
$secrets    = [];
$outputs    = [];
$childLogs  = [];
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

/** A shop connected to a project, in live mode, with two orders that wait for their payment, and a guest on the site. */
function shop(array $connection = []): void
{
    World::reset();
    Shop::reset();
    World::$client = 'site';
    World::$user   = World::guest();
    World::$base   = 'https://shop.example/';
    World::$config = ['secret' => SITE_SECRET];

    World::$row->params      = '{"sandbox":"0","order_status_success":"2","order_status_pending":"1","order_status_failed":"3","order_status_cancelled":"3"}';
    World::$row->custom_data = json_encode(['paymenthood_connection' => $connection + [
        'project_id'                     => '5f0c9a1e-2b3c-4d5e-8f90-a1b2c3d4e5f6',
        'project_name'                   => 'Shop A',
        'live_app_id'                    => 'liveapp',
        'live_token'                     => 'live.key',
        'live_webhook_secret'            => LIVE_WEBHOOK_TOKEN,
        'live_webhook_signing_secret'    => LIVE_SIGNING_SECRET,
        'sandbox_app_id'                 => 'sandboxapp',
        'sandbox_token'                  => 'sandbox.key',
        'sandbox_webhook_secret'         => SANDBOX_WEBHOOK_TOKEN,
        'sandbox_webhook_signing_secret' => SANDBOX_SIGNING_SECRET,
    ]]);

    Shop::addOrder(ORDER_ID, ORDER_TOKEN, 7);
    Shop::addOrder(OTHER_ID, OTHER_TOKEN, 8);
    paymenthood();
}

/**
 * Paymenthood's side: an order's payment is in $state, and a new hosted payment is answered with $hostedPage
 * ([code, body]).
 */
function paymenthood(string $state = 'Captured', array $hostedPage = [200, '{"paymentId":77,"redirectUrl":"' . CHECKOUT_URL . '"}']): void
{
    World::$http = static function (string $method, string $url) use ($state, $hostedPage): array {
        if ($method === 'POST' && str_ends_with($url, '/payments/hosted-page')) {
            return $hostedPage;
        }

        if ($method === 'GET' && strpos($url, '/payments/referenceId:') !== false) {
            return [200, json_encode(['paymentId' => 77, 'paymentState' => $state, 'transactionId' => 'tx-77', 'redirectUrl' => CHECKOUT_URL])];
        }

        if ($method === 'GET' && str_ends_with($url, '/payment-checkout-methods')) {
            return [200, '[{"checkoutMethod":"CreditCard"}]'];
        }

        return [404, ''];
    };
}

/** One request to the plugin: what it printed. World and Shop hold the rest, and $lastEvent what the plugin put in its event. */
function run(string $event, string $method, array $query = [], array $arguments = []): string
{
    global $outputs, $lastEvent;

    World::request($method, $query);
    World::$httpCalls = [];
    World::$queries   = [];
    World::$logs      = [];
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

/** The webhook body Paymenthood sends for a payment of the order. */
function webhookBody(int $orderId): string
{
    return '{"payment":{"paymentId":77,"referenceId":"' . $orderId . '","paymentState":"Captured"}}';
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
 * A webhook to the shop, with the app's token and the headers given ($_SERVER's, as most servers give them): what
 * the plugin printed.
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

/** The result page of a payment, where Paymenthood sends the buyer back, with $query in its address. */
function resultPage(array $query): string
{
    return run('onPCPafterRecievePayment', 'GET', RESULT_QUERY + $query, ['eventData' => ['pluginname' => 'paymenthood'], 'message' => [], 'mid' => 1]);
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
    global $childLogs;

    $answer = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' child-pay ' . escapeshellarg($scenario)), true);
    $answer = is_array($answer) ? $answer : ['output' => '', 'code' => 0, 'location' => null, 'calls' => [], 'logs' => [], 'statusChanges' => []];

    $childLogs = array_merge($childLogs, $answer['logs']);

    return $answer;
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

/** The query of an address, as PHP reads it. */
function queryOf(?string $url): array
{
    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

    return $query;
}

foreach ([SITE_SECRET, ORDER_TOKEN, OTHER_TOKEN, LIVE_WEBHOOK_TOKEN, SANDBOX_WEBHOOK_TOKEN, LIVE_SIGNING_SECRET, SANDBOX_SIGNING_SECRET,
    substr(LIVE_SIGNING_SECRET, 6), substr(SANDBOX_SIGNING_SECRET, 6), 'live.key', 'sandbox.key'] as $value) {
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
section('A webhook is acted on only with its signature, made with the secret of the app of its token');

shop();
$body   = webhookBody(ORDER_ID);
$output = webhook($body, signed($body, LIVE_SIGNING_SECRET, time()));
check('signed with the live app\'s secret, in live mode: its order is settled', http_response_code() === 200
    && Shop::$orders[ORDER_ID]->status_id === 2 && in_array('status 1001 2', Shop::$statusChanges, true)
    && json_decode($output, true) === ['received' => true, 'order_id' => ORDER_ID, 'new_status' => 2]);
check('with the payment\'s state asked of Paymenthood, as before', count(World::$httpCalls) === 1
    && strpos(World::$httpCalls[0]['url'], '/api/apps/liveapp/payments/referenceId:1001') !== false);
check('and no word of a signature in the log', strpos(logText(), 'signature') === false);

$prettyBody = "{\n  \"payment\": {\"paymentId\": 77, \"referenceId\": \"1001\", \"paymentState\": \"Captured\"}\n}";
$signedNow  = signed($body, LIVE_SIGNING_SECRET, time());

foreach ([
    'without the signature headers'                     => [null, 'missing'],
    'without webhook-signature'                         => [array_diff_key($signedNow, ['webhook-signature' => 1]), 'missing'],
    'without webhook-id'                                => [array_diff_key($signedNow, ['webhook-id' => 1]), 'missing'],
    'with a timestamp of letters'                       => [['webhook-timestamp' => 'now'] + $signedNow, 'malformed'],
    'with a signature of another version only'          => [['webhook-signature' => 'v2,' . substr($signedNow['webhook-signature'], 3)] + $signedNow, 'malformed'],
    'signed ten minutes ago'                            => [signed($body, LIVE_SIGNING_SECRET, time() - 600), 'outside_window'],
    'signed ten minutes ahead'                          => [signed($body, LIVE_SIGNING_SECRET, time() + 600), 'outside_window'],
    'signed with a secret that is not the app\'s'       => [signed($body, 'whsec_' . base64_encode(random_bytes(32)), time()), 'mismatch'],
    'signed with the sandbox app\'s secret'             => [signed($body, SANDBOX_SIGNING_SECRET, time()), 'mismatch'],
    'signed for another order\'s body'                  => [signed(webhookBody(OTHER_ID), LIVE_SIGNING_SECRET, time()), 'mismatch'],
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
check('a mismatch says that a secret rotated at the console needs a new connect', strpos(logText(), 'rotated at the Paymenthood console') !== false
    && strpos(logText(), 'Connect to another project, and choose the same project') !== false);

shop();
webhook($body, signed($body, LIVE_SIGNING_SECRET, time()), SANDBOX_WEBHOOK_TOKEN);
check('the token comes first: a wrong one is refused as before, and the signature is not looked at', http_response_code() === 401
    && strpos(logText(), 'invalid token') !== false && strpos(logText(), 'signature') === false && Shop::$reads === []);

shop();
World::$row->params = '{"sandbox":"1","order_status_success":"2"}';
webhook($body, signed($body, SANDBOX_SIGNING_SECRET, time()), SANDBOX_WEBHOOK_TOKEN);
check('in sandbox mode, the sandbox app\'s token and secret: settled', http_response_code() === 200 && Shop::$orders[ORDER_ID]->status_id === 2);

shop();
World::$row->params = '{"sandbox":"1","order_status_success":"2"}';
webhook($body, signed($body, LIVE_SIGNING_SECRET, time()), SANDBOX_WEBHOOK_TOKEN);
check('and the live app\'s secret then is a mismatch', http_response_code() === 401 && strpos(logText(), 'invalid signature (mismatch)') !== false
    && Shop::$statusChanges === []);

shop();
$allHeaders = ['Webhook-Id' => 'msg_2Lq8xVb4Jm0Rk7Tz'] + array_change_key_case(signed($body, LIVE_SIGNING_SECRET, time()), CASE_UPPER);
webhook($body, []);
$allHeaders = [];
check('a server that gives the headers by getallheaders() alone, in any case: settled', http_response_code() === 200
    && Shop::$orders[ORDER_ID]->status_id === 2);

shop(['live_webhook_signing_secret' => '', 'sandbox_webhook_signing_secret' => '']);
webhook($body, null);
$firstLog = logText();
webhook($body, signed($body, 'whsec_' . base64_encode(random_bytes(32)), time()));
check('a shop connected without a signing secret: the token alone is checked, as before', http_response_code() === 200
    && Shop::$orders[ORDER_ID]->status_id === 2);
check('and each webhook says in the log that its signature is not checked, and that connecting again fetches the secret',
    substr_count($firstLog, 'its signature is not checked') === 1 && substr_count(logText(), 'its signature is not checked') === 1
    && strpos($firstLog, 'Connect again (Connect to another project, and choose the same project)') !== false);

// ---------------------------------------------------------------------------------------------------------------------
section('The pay address carries the order\'s proof');

shop();
$form = payForm(ORDER_ID);
$link = preg_match('/<a href="([^"]*)" id="ph_pay_btn">/', $form, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
check('Continue to pay leads to the pay action, with the order and its proof', strpos($link, 'https://shop.example/index.php?') === 0
    && queryOf($link) == PAY_QUERY + ['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
check('the log says there is a pay address, and not what it is', strpos(logText(), 'hasPayUrl=true') !== false
    && strpos(logText(), proofOf(ORDER_ID)) === false && strpos(logText(), 'action=pay') === false);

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
    $output = run('onAjaxPaymenthood', 'GET', PAY_QUERY + ['order_id' => (string) $orderId] + $extra);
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
$output = run('onAjaxPaymenthood', 'GET', PAY_QUERY + ['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
check('a site without a secret pays for nothing, and logs it as an error', http_response_code() === 403 && World::$httpCalls === []
    && strpos($output, 'PLG_PCP_PAYMENTHOOD_PAYMENT_LINK_INVALID') !== false && strpos(logText(), 'the site has no secret') !== false);

$paid = payInChild('created');
$post = array_values(array_filter($paid['calls'], static function (array $call): bool {
    return $call['method'] === 'POST';
}));
$payment = json_decode((string) ($post[0]['body'] ?? ''), true);
check('with its proof: the hosted payment is made, for that order', count($post) === 1
    && str_ends_with($post[0]['url'], '/api/apps/liveapp/payments/hosted-page') && ($payment['referenceId'] ?? '') === (string) ORDER_ID);
check('the buyer comes back to the result page with the order and its proof', ($payment['returnUrl'] ?? '')
    === RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID));
check('the webhook address carries no proof: the webhook is checked by its signature', strpos((string) ($payment['webhookUrl'] ?? ''), 'ph_proof') === false
    && strpos((string) ($payment['webhookUrl'] ?? ''), 'task=response.paymentwebhook') !== false);
check('and the buyer is sent to Paymenthood\'s checkout', $paid['location'] === CHECKOUT_URL && $paid['statusChanges'] === []);

$alreadyPaid = payInChild('already-paid');
check('an order paid already sends the buyer to its result page, with its proof',
    $alreadyPaid['location'] === RESULT_URL . '&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID));

$inactive = payInChild('inactive');
check('an app that is not active sends the buyer to the result page\'s notice, with the proof',
    $inactive['location'] === RESULT_URL . '&ph_error=inactive&order_id=' . ORDER_ID . '&ph_proof=' . proofOf(ORDER_ID));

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
resultPage(['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
$card = (string) ($lastEvent->getArgument('message')['payment_nodownload'] ?? '');
$info = World::$session->get('infodata', null, 'phocaCart');
check('with its proof: the payment\'s state is asked of Paymenthood, and the order is synced', http_response_code() === 200
    && count(World::$httpCalls) === 1 && strpos(World::$httpCalls[0]['url'], '/payments/referenceId:1001') !== false
    && Shop::$orders[ORDER_ID]->status_id === 2);
check('its confirmation is shown', strpos($card, 'Payment Successful') !== false && strpos($card, '#1001') !== false);
check('and it goes into the visitor\'s session for Phoca Cart\'s info page, though the session had ended', is_array($info)
    && $info['order_id'] === ORDER_ID && $info['order_token'] === ORDER_TOKEN && $info['user_id'] === 7);

shop();
resultPage(['ph_error' => 'inactive', 'order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
check('the notice of an inactive app, with the proof, is shown, and nothing is asked or changed',
    strpos((string) ($lastEvent->getArgument('message')['payment_nodownload'] ?? ''), 'Service Unavailable') !== false
    && World::$httpCalls === [] && Shop::$statusChanges === [] && World::$session->all() === []);

shop();
World::$session->set('infodata', ['order_id' => ORDER_ID, 'order_token' => ORDER_TOKEN, 'user_id' => 7], 'phocaCart');
resultPage([]);
check('an address without an order shows the order of the visitor\'s own checkout, from their session, as before',
    strpos((string) ($lastEvent->getArgument('message')['payment_nodownload'] ?? ''), '#1001') !== false
    && Shop::$orders[ORDER_ID]->status_id === 2);

shop();
World::$config = [];
resultPage(['order_id' => (string) ORDER_ID, 'ph_proof' => proofOf(ORDER_ID)]);
check('a site without a secret shows no order, and logs it as an error', http_response_code() === 403 && World::$httpCalls === []
    && strpos(logText(), 'Result page refused — the site has no secret') !== false);

// ---------------------------------------------------------------------------------------------------------------------
section('Nothing secret is written down');

$proofs  = [proofOf(ORDER_ID), proofOf(OTHER_ID)];
$written = [
    'a log'                 => array_merge(World::$allLogs, $childLogs),
    'a page the plugin printed' => array_merge($outputs, [$paid['output'], $alreadyPaid['output'], $inactive['output']]),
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

    check(sprintf('%s never holds a secret, a key, a token, a proof, a signature header or a webhook\'s body (%d texts, %d values)',
        $where, count($texts), count($secrets) + count($proofs)) . ($found === [] ? '' : ': found ' . implode(', ', array_slice(array_unique($found), 0, 3))),
        $found === [] && count($texts) > 20 && count($secrets) > 20);
}

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";
ob_end_flush();
$finished = true;

exit($failures === 0 ? 0 : 1);
