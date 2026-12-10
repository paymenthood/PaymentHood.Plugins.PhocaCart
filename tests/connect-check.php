<?php
// Plain-PHP checks for connecting the shop to a Paymenthood project: who may start, complete and remove a connection,
// what is asked of the console and stored, when the shops are told their events address, and what never reaches a log, a
// message or the settings page. No Joomla needed:
//   php tests/connect-check.php
// Exits 1 when an expectation fails.
//
// Joomla is replaced by the stand-ins in tests/support/fake-joomla.php. So these check the plugin's own decisions, and
// not what Joomla does around them (com_ajax, its session, the Save of com_plugins).

use Joomla\Event\Event;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Extension\Paymenthood;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Field\SetupbuttonField;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\ConnectionStore;
use PaymenthoodChecks\RequestEnded;
use PaymenthoodChecks\World;

// A check for the command line, and nothing a web server should answer with. (The manifest does not install tests/.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

define('_JEXEC', 1);
define('JPATH_ROOT', __DIR__ . '/no-site-here');
// Joomla 5.0, so drawing the settings also puts AdminTheme's script on the page
define('JVERSION', '5.0.3');

require __DIR__ . '/support/fake-joomla.php';
require __DIR__ . '/../src/Helper/AdminTheme.php';
require __DIR__ . '/../src/Helper/ApiClient.php';
require __DIR__ . '/../src/Helper/AssetVersion.php';
require __DIR__ . '/../src/Helper/ConnectionStore.php';
require __DIR__ . '/../src/Helper/CurrencyDecimals.php';
require __DIR__ . '/../src/Helper/ProviderIconHelper.php';
require __DIR__ . '/../src/Helper/WebhookSignature.php';
require __DIR__ . '/../src/Extension/Paymenthood.php';
require __DIR__ . '/../src/Field/SetupbuttonField.php';
require __DIR__ . '/../script.php';

const CONNECT_QUERY = ['option' => 'com_ajax', 'group' => 'pcp', 'plugin' => 'paymenthoodphocacart', 'format' => 'raw'];
const PUBLIC_QUERY  = ['option' => 'com_ajax', 'group' => 'pcp', 'plugin' => 'paymenthood', 'format' => 'raw'];
const PROJECT_A     = '5f0c9a1e-2b3c-4d5e-8f90-a1b2c3d4e5f6';
const PROJECT_B     = '0a1b2c3d-4e5f-4a6b-9c8d-7e6f5a4b3c2d';
const EVENTS_URL    = 'https://shop.example/index.php?option=com_phocacart&view=response&task=response.paymentwebhook&type=paymenthood';
// Where a shop's key retires itself at PaymentHood, the key that calls it as the Bearer.
const SHOP_KEY_URL  = 'https://console-api.paymenthood.com/api/shop-keys/current';

/** The id of the shop a project's app joined: a GUID, as the console gives it. */
function shopIdOf(string $prefix, string $mode): string
{
    $hash = md5($prefix . '/' . $mode);

    return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-4' . substr($hash, 13, 3) . '-8' . substr($hash, 17, 3) . '-' . substr($hash, 20, 12);
}

/** A connection as this version stores it, of a project whose apps and keys begin with $prefix. */
function v2Connection(string $prefix): array
{
    $connection = ['project_id' => PROJECT_A, 'project_name' => 'Shop A'];

    foreach (['live', 'sandbox'] as $mode) {
        $connection[$mode . '_app_id']                 = $prefix . ($mode === 'live' ? 'app' : 'app_sandbox');
        $connection[$mode . '_shop_id']                = shopIdOf($prefix, $mode);
        $connection[$mode . '_token']                  = 'ph_' . $mode . '_' . $prefix . '_key';
        $connection[$mode . '_webhook_signing_secret'] = 'whsec_' . $prefix . '_' . $mode;
        $connection[$mode . '_webhook_secret']         = str_repeat($mode === 'live' ? '1' : '2', 64);
        $connection[$mode . '_events_subscribed']      = '1';
    }

    return $connection + ['site_url' => 'https://shop.example/'];
}

/** A connection as version 1.1.0 stored it: v1 tokens, and no shop. */
function v1Connection(): array
{
    return [
        'project_id'                     => PROJECT_B,
        'project_name'                   => 'Shop B',
        'live_app_id'                    => 'oldapp',
        'live_token'                     => 'old.live.v1token',
        'live_webhook_signing_secret'    => 'whsec_old_live',
        'live_webhook_secret'            => 'oldlivewebhooktoken',
        'sandbox_app_id'                 => 'oldapp_sandbox',
        'sandbox_token'                  => 'old.sandbox.v1token',
        'sandbox_webhook_signing_secret' => 'whsec_old_sandbox',
        'sandbox_webhook_secret'         => 'oldsandboxwebhooktoken',
    ];
}

// The public checkout action ends with exit, so it runs in a process of its own (see the end of this file). It prints its
// answer, then a line of the calls it made: each one's address, and whether it carried the sandbox app's key, or any.
if (str_starts_with($argv[1] ?? '', 'child-checkoutmethods')) {
    // Phoca Cart's currency of the visitor's cart.
    class PhocacartCurrency
    {
        public static function getCurrency($id = 0, $orderId = 0)
        {
            return (object) ['id' => 1, 'code' => 'EUR'];
        }
    }

    $variant = $argv[1];

    World::reset();
    World::$client = 'site';
    World::$user   = World::guest();
    World::$row->custom_data = json_encode(['paymenthood_connection' => $variant === 'child-checkoutmethods-v1' ? v1Connection() : v2Connection('')]);
    World::$http = static function (string $method, string $url, $body, array $headers) use ($variant) {
        if (strpos($url, '/payment-profiles?currency=') !== false) {
            return $variant === 'child-checkoutmethods-unread'
                ? new RuntimeException('Could not resolve host: merchant-api.paymenthood.com')
                : [200, json_encode([['profileId' => 'p1', 'providerType' => 'Stripe', 'currency' => 'EUR']])];
        }

        return [200, json_encode([
            ['checkoutMethod' => 'CreditCard', 'paymentCheckoutMethodItems' => [
                ['paymentProfile' => ['paymentProvider' => ['provider' => 'Stripe', 'iconUri1' => 'data:image/png;base64,AAAA']]],
                ['paymentProfile' => ['paymentProvider' => ['provider' => 'Adyen', 'iconUri1' => 'data:image/png;base64,BBBB']]],
            ]],
            ['checkoutMethod' => 'ProviderHostedPage', 'paymentCheckoutMethodItems' => [
                ['paymentProfile' => ['paymentProvider' => ['provider' => 'PayPal', 'iconUri1' => 'data:image/png;base64,CCCC']]],
            ]],
        ])];
    };
    World::request('GET', PUBLIC_QUERY + ['shop' => 'phocacart', 'action' => 'checkoutmethods']);

    register_shutdown_function(static function (): void {
        echo "\n" . json_encode(array_map(static fn (array $call): array => [
            'url'        => $call['url'],
            'sandboxKey' => ($call['headers']['Authorization'] ?? '') === 'Bearer ph_sandbox__key',
            'withKey'    => isset($call['headers']['Authorization']),
        ], World::$httpCalls));
    });

    (new Paymenthood())->onAjaxPaymenthood(new Event('onAjaxPaymentHood'));

    exit(3); // not reached: the action ends the request itself
}

// Nothing is printed before the end: the plugin sets response headers, which PHP refuses once output has started.
ob_start();

$failures = 0;
$finished = false;
$secrets  = [];
$outputs  = [];

// Code under test that ends the process (an exit where none is expected) must not pass for a clean run.
register_shutdown_function(static function () use (&$finished): void {
    if (!$finished) {
        echo "\nFAIL  the checks ended early: something ended the process before the last check.\n";

        exit(1);
    }
});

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

function section(string $title): void
{
    echo "\n$title\n";
}

/** A value that must never be in a log, a message, a page or an address the browser is left with. */
function secret(string $value): string
{
    global $secrets;
    $secrets[$value] = true;

    return $value;
}

/** One request to the plugin: what it printed. World holds the rest (redirect, messages, calls, the row). */
function run(string $event, string $method, array $query = [], array $post = [], array $arguments = []): string
{
    global $outputs;

    World::request($method, $query, $post);
    ob_start();

    try {
        (new Paymenthood())->$event(new Event($event, $arguments));
    } catch (RequestEnded $ended) {
        // ended as Joomla ends a request: after a redirect, or by close()
    } catch (\Throwable $unexpected) {
        ob_end_clean();

        throw $unexpected;
    }

    return $outputs[] = (string) ob_get_clean();
}

function start(?array $post = null, string $method = 'POST', array $query = []): string
{
    return run('onAjaxPaymentHoodPhocacart', $method, CONNECT_QUERY + ['action' => 'connect'] + $query, $post ?? [World::FORM_TOKEN => '1']);
}

function comeBack(array $query, string $method = 'GET'): string
{
    return run('onAjaxPaymentHoodPhocacart', $method, CONNECT_QUERY + ['action' => 'connectreturn'] + $query);
}

function disconnect(?array $post = null): string
{
    return run('onAjaxPaymentHoodPhocacart', 'POST', CONNECT_QUERY + ['action' => 'disconnect'], $post ?? [World::FORM_TOKEN => '1']);
}

/** The pending connect in the session, its state and verifier noted as secrets. */
function pending(): ?array
{
    $pending = World::$session->get(World::PENDING_KEY);

    if (is_array($pending)) {
        secret((string) $pending['state']);
        secret((string) $pending['code_verifier']);
    }

    return is_array($pending) ? $pending : null;
}

/** The stored connection, its keys, secrets and tokens noted as secrets. */
function stored(): ?array
{
    $data       = json_decode((string) World::$row->custom_data, true);
    $connection = is_array($data) ? ($data['paymenthood_connection'] ?? null) : null;

    if (is_array($connection)) {
        foreach (['live', 'sandbox'] as $mode) {
            foreach (['_token', '_webhook_secret', '_webhook_signing_secret'] as $field) {
                if (($connection[$mode . $field] ?? '') !== '') {
                    secret($connection[$mode . $field]);
                }
            }
        }
    }

    return is_array($connection) ? $connection : null;
}

function messageKeys(): string
{
    return implode(' | ', array_map(static function (array $message): string {
        return $message['type'] . ':' . $message['message'];
    }, World::$messages));
}

function settingsUrl(): string
{
    return World::$base . 'index.php?option=com_plugins&task=plugin.edit&extension_id=' . World::EXTENSION_ID;
}

/**
 * The answer of POST /api/projects/{id}/connections to a v2 connect, for a project whose apps and keys begin with $prefix,
 * and whose shops are $shop's.
 */
function projectAnswer(string $projectId, string $name, string $prefix, int $issue = 1, ?string $shop = null): string
{
    $apps = [];

    foreach (['live' => false, 'sandbox' => true] as $mode => $isSandbox) {
        $key    = secret('ph_' . $mode . '_' . $prefix . '_key' . $issue);
        $apps[] = [
            'appId'                => $prefix . ($isSandbox ? 'app_sandbox' : 'app'),
            'shopId'               => shopIdOf($shop ?? $prefix, $mode),
            'authorizationCode'    => $key,
            'apiKey'               => $key,
            'webhookSigningSecret' => secret('whsec_' . $prefix . '_' . $mode),
            'isSandbox'            => $isSandbox,
        ];
    }

    return json_encode(['projectId' => $projectId, 'projectName' => $name, 'apps' => $apps]);
}

/**
 * Paymenthood's side: the project API answers $code and $body; a shop's event subscription answers $putCode; a shop's key
 * that retires itself is retired (204); an app has a gateway or none (the console's anonymous list of its checkout
 * methods), and is active or not (v2's app, whose own isSetupCompleted, the console's onboarding, says no to show it is
 * not what the settings ask).
 */
function paymenthoodAnswers(int $code, string $body, int $putCode = 200, bool $hasGateway = true, bool $isActive = true, ?array $appAnswer = null): void
{
    World::$http = static function (string $method, string $url) use ($code, $body, $putCode, $hasGateway, $isActive, $appAnswer) {
        if ($method === 'POST' && substr($url, -12) === '/connections') {
            return [$code, $body];
        }

        if ($method === 'DELETE' && $url === SHOP_KEY_URL) {
            return [204, ''];
        }

        if ($method === 'PUT') {
            return [$putCode, $putCode < 300 ? '{"url":"' . EVENTS_URL . '","authorizationHeaderScheme":"Bearer","authorizationHeaderParameter":"****","isSigningEnabled":true}'
                : '{"typeName":"System.ArgumentException","message":"An events address is https."}'];
        }

        if (str_ends_with($url, '/payment-checkout-methods')) {
            return [200, $hasGateway ? '[{"checkoutMethod":"ProviderHostedPage","paymentCheckoutMethodItems":[]}]' : '[]'];
        }

        return $appAnswer ?? [200, json_encode(['appId' => 'x', 'isSandbox' => false, 'isActive' => $isActive, 'isSetupCompleted' => false])];
    };
}

/** A whole connect, from the button to the return from the console. */
function connect(string $projectId, string $answer, string $code = 'console.code.1'): void
{
    paymenthoodAnswers(200, $answer);
    start();
    $state = (string) (pending()['state'] ?? '');
    World::$httpCalls = [];
    comeBack(['paymenthood_state' => $state, 'projectId' => $projectId, 'authorizationCode' => secret($code)]);
}

function callsOf(string $method): array
{
    return array_values(array_filter(World::$httpCalls, static function (array $call) use ($method): bool {
        return $call['method'] === $method;
    }));
}

/** The event subscriptions that name an events address: a connection's own, not the end of a shop's events. */
function subscriptionsSet(): array
{
    return array_values(array_filter(callsOf('PUT'), static function (array $call): bool {
        return (json_decode((string) $call['body'], true)['url'] ?? null) !== null;
    }));
}

/**
 * Whether a text holds a word of an answer or of a transport's error, as the stand-ins below give them: the answer's body
 * mark, its message or type name, or a transport's error text. A log has the status and a reason of the plugin's own alone.
 */
function holdsAnswerText(string $text): bool
{
    foreach (['mark-of-the-answer-body', 'TypeName', 'InvalidOperationException', 'AuthenticationException', 'Message=', 'No such key',
        'Could not resolve host', 'timed out', 'No transport driver', '[removed]'] as $word) {
        if (strpos($text, $word) !== false) {
            return true;
        }
    }

    return false;
}

/** A call as "METHOD address key", and its subscription's events address ("url=..."): what a check of their order compares. */
function callLine(array $call): string
{
    $body = is_string($call['body']) ? json_decode($call['body'], true) : null;

    return $call['method'] . ' ' . $call['url'] . ' ' . substr((string) ($call['headers']['Authorization'] ?? ''), strlen('Bearer '))
        . (is_array($body) && array_key_exists('url', $body) ? ' url=' . ($body['url'] ?? 'null') : '');
}

function invokePrivate(string $method)
{
    $reflection = new ReflectionMethod(Paymenthood::class, $method);
    $reflection->setAccessible(true);

    return $reflection->invoke(new Paymenthood());
}

/**
 * What the public checkout action answered, run in a process of its own (see its start at the top of this file), and the
 * calls it made: [its answer decoded, the calls].
 */
function checkoutMethodsInChild(string $child): array
{
    $printed = explode("\n", (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($child)), 2);

    return [json_decode($printed[0], true), json_decode($printed[1] ?? '', true) ?? []];
}

foreach (v1Connection() as $field => $value) {
    if (str_ends_with($field, '_token') || str_ends_with($field, '_secret')) {
        secret($value);
    }
}

// ---------------------------------------------------------------------------------------------------------------------
section('Only an administrator who may edit plugins reaches a connect action');

$noCoreEdit   = World::administrator();
$noCoreEdit->allowed = ['core.login.admin', 'core.manage@com_plugins'];
$noCoreManage = World::administrator();
$noCoreManage->allowed = ['core.login.admin', 'core.edit@com_plugins'];
$noAdminLogin = World::administrator();
$noAdminLogin->allowed = ['core.manage@com_plugins', 'core.edit@com_plugins'];

$outsiders = [
    'a guest in the administrator'                         => ['administrator', World::guest()],
    'a guest on the site'                                  => ['site', World::guest()],
    'a signed-in user with every permission, on the site'  => ['site', World::administrator()],
    'an administrator who may not edit plugins'            => ['administrator', $noCoreEdit],
    'an administrator who may not enter com_plugins'       => ['administrator', $noCoreManage],
    'a user who may not sign in to the administrator'      => ['administrator', $noAdminLogin],
];

foreach ($outsiders as $who => [$client, $user]) {
    foreach (['connect', 'connectreturn', 'disconnect'] as $action) {
        // A connected shop with a connect on its way, both made by a real administrator.
        World::reset();
        connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
        start();
        $pendingBefore = pending();
        $rowBefore     = clone World::$row;
        World::$httpCalls = [];
        World::$dbWrites  = [];

        World::$client = $client;
        World::$user   = $user;

        if ($action === 'connect') {
            $output = start();
        } elseif ($action === 'disconnect') {
            $output = disconnect();
        } else {
            $output = comeBack(['paymenthood_state' => $pendingBefore['state'], 'projectId' => PROJECT_B, 'authorizationCode' => 'outsider.code']);
        }

        check("$who: $action is refused with a plain page", strpos($output, 'PLG_PCP_PAYMENTHOOD_CONNECT_NOT_ALLOWED') !== false
            && World::$closed && World::$redirect === null && World::$messages === []);
        check("$who: $action reads and changes nothing", World::$httpCalls === [] && World::$dbWrites === []
            && World::$row == $rowBefore && World::$session->get(World::PENDING_KEY) === $pendingBefore);
        check("$who: $action tells nothing of the plugin", strpos($output, (string) World::EXTENSION_ID) === false
            && strpos($output, 'extension_id') === false && strpos($output, PROJECT_A) === false);
    }
}

// ---------------------------------------------------------------------------------------------------------------------
section('Starting a connect');

World::reset();
start([]);
check('without the form token nothing starts', pending() === null && World::$redirect === settingsUrl()
    && messageKeys() === 'error:JINVALID_TOKEN');

World::reset();
start([], 'POST', [World::FORM_TOKEN => '1']);
check('the form token in the address is not the form token of a POST', pending() === null && messageKeys() === 'error:JINVALID_TOKEN');

World::reset();
start([], 'GET', [World::FORM_TOKEN => '1']);
check('a GET starts nothing, token or not', pending() === null && messageKeys() === 'error:JINVALID_TOKEN');

World::reset();
start();
$pending  = pending();
$redirect = (string) World::$redirect;
parse_str((string) parse_url($redirect, PHP_URL_QUERY), $consoleQuery);
$returnUrl = (string) ($consoleQuery['returnUrl'] ?? '');
check('the browser goes to the console\'s connect page', strpos($redirect, 'https://console.paymenthood.com/connect?returnUrl=') === 0);
check('which is asked for the keys of the merchant API v2', ($consoleQuery['apiVersion'] ?? '') === '2'
    && array_keys($consoleQuery) === ['returnUrl', 'codeChallenge', 'apiVersion']);
check('the state is 32 random bytes in hex', $pending !== null && preg_match('/^[0-9a-f]{64}$/D', $pending['state']) === 1);
check('the verifier is 32 random bytes in base64url without padding', $pending !== null
    && preg_match('/^[A-Za-z0-9_-]{43}$/D', $pending['code_verifier']) === 1);
check('the challenge is the SHA-256 of the verifier in base64url without padding', ($consoleQuery['codeChallenge'] ?? '')
    === rtrim(strtr(base64_encode(hash('sha256', $pending['code_verifier'], true)), '+/', '-_'), '='));
check('the return address is the administrator callback with the state', $returnUrl === 'https://shop.example/administrator/'
    . 'index.php?option=com_ajax&group=pcp&plugin=paymenthoodphocacart&format=raw&action=connectreturn&paymenthood_state=' . $pending['state']);
check('the verifier and the form token are not in the address', strpos($redirect, $pending['code_verifier']) === false
    && strpos($redirect, World::FORM_TOKEN) === false);
check('the pending connect names its administrator and its time', $pending['user_id'] === 7 && abs(time() - $pending['created']) <= 2);
check('and the site\'s own address, as this administrator\'s request gives it', $pending['site_url'] === 'https://shop.example/');
check('starting stores nothing and calls nobody', World::$dbWrites === [] && World::$httpCalls === []);

$firstState = $pending['state'];
start();
check('a new start replaces the pending connect', pending()['state'] !== $firstState);

foreach ([
    'http://shop.example/administrator/'      => false,
    'http://192.168.1.5/administrator/'       => false,
    'http://localhost/administrator/'         => true,
    'http://127.0.0.1:8080/administrator/'    => true,
    'https://shop.example/shop/administrator/' => true,
] as $base => $allowed) {
    World::reset();
    World::$base = $base;
    start();
    check(($allowed ? 'a connect starts from ' : 'no connect starts from ') . $base, $allowed
        ? pending() !== null && strpos((string) World::$redirect, 'https://console.paymenthood.com/connect?') === 0
        : pending() === null && messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_HTTPS_REQUIRED');
}

// ---------------------------------------------------------------------------------------------------------------------
section('The return from the console: the checks before the server is called');

World::reset();
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'));
comeBack(['paymenthood_state' => str_repeat('a', 64), 'projectId' => PROJECT_A, 'authorizationCode' => 'code']);
check('a return with no pending connect is refused', messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_NOT_PENDING'
    && World::$httpCalls === [] && stored() === null && World::$redirect === settingsUrl());

World::reset();
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'));
start();
$state = pending()['state'];
World::$user = World::administrator(8);
comeBack(['paymenthood_state' => $state, 'projectId' => PROJECT_A, 'authorizationCode' => 'code']);
check('a pending connect of another administrator is not this one\'s', messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_NOT_PENDING'
    && World::$httpCalls === [] && stored() === null);

World::reset();
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'));
start();
$old            = pending();
$old['created'] = time() - 901;
World::$session->set(World::PENDING_KEY, $old);
comeBack(['paymenthood_state' => $old['state'], 'projectId' => PROJECT_A, 'authorizationCode' => 'code']);
check('a pending connect older than 15 minutes is refused and forgotten', messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_EXPIRED'
    && World::$httpCalls === [] && stored() === null && pending() === null);

World::reset();
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'));
start();
$fresh            = pending();
$fresh['created'] = time() - 899;
World::$session->set(World::PENDING_KEY, $fresh);
comeBack(['paymenthood_state' => $fresh['state'], 'projectId' => PROJECT_A, 'authorizationCode' => secret('code.in.time')]);
check('a pending connect just under 15 minutes old still connects', stored() !== null);

foreach ([
    'another state'   => str_repeat('b', 64),
    'no state'        => null,
    'an empty state'  => '',
    'a state in parts' => ['x'],
] as $what => $wrongState) {
    World::reset();
    paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'));
    start();
    $before = pending();
    $query  = ['projectId' => PROJECT_A, 'authorizationCode' => 'code'] + ($wrongState === null ? [] : ['paymenthood_state' => $wrongState]);
    comeBack($query);
    check("a return with $what is refused, and the pending connect stays", messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_STATE_MISMATCH'
        && World::$httpCalls === [] && stored() === null && World::$session->get(World::PENDING_KEY) === $before);
}

World::reset();
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'));
start();
$before = pending();
comeBack(['paymenthood_state' => $before['state'], 'projectId' => PROJECT_A, 'authorizationCode' => 'code'], 'POST');
check('a return that is not a GET is refused', messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RETURN'
    && World::$httpCalls === [] && stored() === null);

World::reset();
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'));
start();
comeBack(['paymenthood_state' => pending()['state'], 'error' => 'access_denied']);
check('Cancel at the console ends the connect and stores nothing', messageKeys() === 'warning:PLG_PCP_PAYMENTHOOD_CONNECT_CANCELLED'
    && World::$httpCalls === [] && stored() === null && pending() === null);

foreach ([
    'no project id'                    => ['authorizationCode' => 'code'],
    'a project id that is not a GUID'  => ['projectId' => 'my-project', 'authorizationCode' => 'code'],
    'a GUID with a line break'         => ['projectId' => PROJECT_A . "\n", 'authorizationCode' => 'code'],
    'a project id in parts'            => ['projectId' => [PROJECT_A], 'authorizationCode' => 'code'],
    'no code'                          => ['projectId' => PROJECT_A],
    'an empty code'                    => ['projectId' => PROJECT_A, 'authorizationCode' => ''],
    'a code with a line break'         => ['projectId' => PROJECT_A, 'authorizationCode' => "code\r\nX-Injected: 1"],
    'a code with a space'              => ['projectId' => PROJECT_A, 'authorizationCode' => 'co de'],
] as $what => $query) {
    World::reset();
    paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'));
    start();
    comeBack(['paymenthood_state' => pending()['state']] + $query);
    check("a return with $what is refused, and uses the pending connect up", messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RETURN'
        && World::$httpCalls === [] && stored() === null && pending() === null);
}

// ---------------------------------------------------------------------------------------------------------------------
section('A connect that succeeds');

World::reset();
World::$row->params = '{"sandbox":"0","order_status_success":"5"}';
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop <A>', 'a'));
start();
$pending = pending();
World::$httpCalls = [];
World::$dbWrites  = [];
$returnQuery = ['paymenthood_state' => $pending['state'], 'projectId' => PROJECT_A, 'authorizationCode' => secret('console.code.A')];
comeBack($returnQuery);
$connection = stored();
$post       = callsOf('POST');
$puts       = callsOf('PUT');

check('the server is called once, at the project\'s connections', count($post) === 1
    && $post[0]['url'] === 'https://console-api.paymenthood.com/api/projects/' . PROJECT_A . '/connections');
check('with the code as the bearer token and JSON both ways', count($post) === 1
    && ($post[0]['headers']['Authorization'] ?? '') === 'Bearer console.code.A'
    && ($post[0]['headers']['Content-Type'] ?? '') === 'application/json'
    && ($post[0]['headers']['Accept'] ?? '') === 'application/json');
check('and the verifier of this connect and the merchant API v2 in its body', count($post) === 1
    && json_decode((string) $post[0]['body'], true) === ['codeVerifier' => $pending['code_verifier'], 'apiVersion' => 2]);
check('the pending connect was gone before the server was called', count($post) === 1 && $post[0]['pendingConnect'] === null
    && pending() === null);
check('the whole answer is stored, and nothing else of a connection: each app\'s id, shop, v2 key and signing secret',
    $connection !== null
    && $connection['project_id'] === PROJECT_A && $connection['project_name'] === 'Shop <A>'
    && $connection['live_app_id'] === 'aapp' && $connection['live_shop_id'] === shopIdOf('a', 'live')
    && $connection['live_token'] === 'ph_live_a_key1' && $connection['live_webhook_signing_secret'] === 'whsec_a_live'
    && $connection['sandbox_app_id'] === 'aapp_sandbox' && $connection['sandbox_shop_id'] === shopIdOf('a', 'sandbox')
    && $connection['sandbox_token'] === 'ph_sandbox_a_key1' && $connection['sandbox_webhook_signing_secret'] === 'whsec_a_sandbox'
    && count($connection) === 15);
check('with the site\'s own address the connect started from, and both apps\' events noted as registered', $connection !== null
    && $connection['site_url'] === 'https://shop.example/' && $connection['live_events_subscribed'] === '1'
    && $connection['sandbox_events_subscribed'] === '1');
check('each app gets a webhook token of its own, 32 random bytes in hex', $connection !== null
    && preg_match('/^[0-9a-f]{64}$/D', $connection['live_webhook_secret']) === 1
    && preg_match('/^[0-9a-f]{64}$/D', $connection['sandbox_webhook_secret']) === 1
    && $connection['live_webhook_secret'] !== $connection['sandbox_webhook_secret']);
check('each app\'s shop is told its events address and its webhook token, with its own key', count($puts) === 2
    && $puts[0]['url'] === 'https://console-api.paymenthood.com/api/apps/aapp/shops/' . shopIdOf('a', 'live') . '/event-subscription'
    && $puts[0]['headers']['Authorization'] === 'Bearer ph_live_a_key1'
    && ($puts[0]['headers']['Content-Type'] ?? '') === 'application/json'
    && json_decode((string) $puts[0]['body'], true) === [
        'url'                          => EVENTS_URL,
        'authorizationHeaderScheme'    => 'Bearer',
        'authorizationHeaderParameter' => $connection['live_webhook_secret'],
    ]
    && $puts[1]['url'] === 'https://console-api.paymenthood.com/api/apps/aapp_sandbox/shops/' . shopIdOf('a', 'sandbox') . '/event-subscription'
    && $puts[1]['headers']['Authorization'] === 'Bearer ph_sandbox_a_key1'
    && json_decode((string) $puts[1]['body'], true) === [
        'url'                          => EVENTS_URL,
        'authorizationHeaderScheme'    => 'Bearer',
        'authorizationHeaderParameter' => $connection['sandbox_webhook_secret'],
    ]);
check('no app is patched, as version 1 did, and nothing else is called', callsOf('PATCH') === [] && count(World::$httpCalls) === 3);
check('the shops are told only after the connection is stored, then which were told is stored', array_search('PUT', array_column(World::$httpCalls, 'method'), true) === 1
    && World::$dbWrites === ['custom_data', 'custom_data']
    && strpos((string) $puts[0]['storedAtCall'], 'ph_live_a_key1') !== false
    && strpos((string) $puts[0]['storedAtCall'], '"live_events_subscribed":""') !== false);
check('the settings are not written: the sandbox switch stays as it was', World::$row->params === '{"sandbox":"0","order_status_success":"5"}');
check('the browser is left at the clean settings address', World::$redirect === settingsUrl());
check('with the project named in the message, escaped', messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(Shop &lt;A&gt;)');

World::$httpCalls = [];
comeBack($returnQuery);
check('the same return a second time connects nothing', messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_NOT_PENDING'
    && World::$httpCalls === [] && stored() === $connection);

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
check('a first connect leaves the sandbox switch at its default', World::$row->params === '{"sandbox":"1","order_status_success":"2"}'
    && World::$dbWrites === ['custom_data', 'custom_data']);

World::reset();
connect(PROJECT_A, json_encode(['projectId' => strtoupper(PROJECT_A), 'projectName' => '', 'apps' => json_decode(projectAnswer(PROJECT_A, '', 'a'), true)['apps']]));
check('a project without a name is named by its id', stored() !== null && stored()['project_name'] === ''
    && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(' . strtoupper(PROJECT_A) . ')');

// ---------------------------------------------------------------------------------------------------------------------
section('A connect that fails after the server was asked: nothing is stored, and what was stored before stays');

$apps = json_decode(projectAnswer(PROJECT_B, 'Shop B', 'b'), true)['apps'];

$refusals = [
    'the code has run out (401)'             => [401, '', 'PLG_PCP_PAYMENTHOOD_CONNECT_CODE_EXPIRED'],
    'the code is not this connect\'s (403)'  => [403, '', 'PLG_PCP_PAYMENTHOOD_CONNECT_REFUSED'],
    'the project is closed (400)'            => [400, '{"typeName":"PaymentHood.Services.Exceptions.ProjectClosedException","message":"closed"}', 'PLG_PCP_PAYMENTHOOD_CONNECT_PROJECT_CLOSED'],
    'another 400'                            => [400, '{"typeName":"ArgumentException","message":"The code was made for the merchant API v1"}', 'PLG_PCP_PAYMENTHOOD_CONNECT_API_ERROR(400)'],
    'a code used already (409)'              => [409, '{"typeName":"InvalidOperationException"}', 'PLG_PCP_PAYMENTHOOD_CONNECT_API_ERROR(409)'],
    'a server error (500)'                   => [500, 'oops', 'PLG_PCP_PAYMENTHOOD_CONNECT_API_ERROR(500)'],
    'an answer that is not JSON'             => [200, 'OK', 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an answer for another project'          => [200, projectAnswer(PROJECT_A, 'Shop A', 'b'), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an answer without the project id'       => [200, json_encode(['projectName' => 'Shop B', 'apps' => $apps]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an answer with one app'                 => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [$apps[0]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an answer with two live apps'           => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [$apps[0], $apps[0]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an answer with three apps'              => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [$apps[0], $apps[1], $apps[1]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an app without an id'                   => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [['appId' => ''] + $apps[0], $apps[1]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an app without a key'                   => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [$apps[0], array_diff_key($apps[1], ['apiKey' => 1])]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an app with a v1 token for its key'     => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [['apiKey' => 'b.live.v1token', 'authorizationCode' => 'b.live.v1token'] + $apps[0], $apps[1]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'a live key for the sandbox app'         => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [$apps[0], ['apiKey' => 'ph_live_b_key1'] + $apps[1]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'a key with a line break'                => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [['apiKey' => "ph_live_key\r\nX: 1"] + $apps[0], $apps[1]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an app without a shop'                  => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [array_diff_key($apps[0], ['shopId' => 1]), $apps[1]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'a shop id that is not a GUID'           => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [$apps[0], ['shopId' => '../../apps'] + $apps[1]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an app without a signing secret'        => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [$apps[0], array_diff_key($apps[1], ['webhookSigningSecret' => 1])]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an app whose kind is not true or false' => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [['isSandbox' => 'false'] + $apps[0], $apps[1]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
];

foreach ($refusals as $what => [$code, $body, $message]) {
    World::reset();
    connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
    $before = World::$row->custom_data;
    paymenthoodAnswers($code, $body);
    start();
    $state = pending()['state'];
    World::$httpCalls = [];
    World::$dbWrites  = [];
    comeBack(['paymenthood_state' => $state, 'projectId' => PROJECT_B, 'authorizationCode' => secret('console.code.B')]);
    check("$what: the message says so", messageKeys() === 'error:' . $message && World::$redirect === settingsUrl());
    check("$what: nothing is stored and no shop is told", World::$row->custom_data === $before && World::$dbWrites === []
        && count(World::$httpCalls) === 1 && pending() === null);
    check("$what: the log names no project the return named", strpos(implode("\n", World::$logs), PROJECT_B) === false);
}

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
$before = World::$row->custom_data;
World::$http = static function () {
    return new RuntimeException('Could not resolve host: console-api.paymenthood.com');
};
start();
$state = pending()['state'];
comeBack(['paymenthood_state' => $state, 'projectId' => PROJECT_B, 'authorizationCode' => secret('console.code.B')]);
check('the server cannot be reached: the message says so, nothing is stored', messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_API_UNREACHABLE'
    && World::$row->custom_data === $before && pending() === null);

// A transport that put the request into its error: the log still holds neither the code nor the verifier.
World::reset();
start();
$state    = pending()['state'];
$verifier = pending()['code_verifier'];
World::$http = static function (string $method, string $url, $body, array $headers) {
    return new RuntimeException('failed: ' . $headers['Authorization'] . ' ' . $body);
};
comeBack(['paymenthood_state' => $state, 'projectId' => PROJECT_B, 'authorizationCode' => secret('console.code.leaky')]);
check('a transport error that quotes the request is logged without the code and the verifier',
    strpos(implode("\n", World::$logs), 'console.code.leaky') === false && strpos(implode("\n", World::$logs), $verifier) === false
    && strpos(implode("\n", World::$logs), '[removed]') !== false);

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
$before = World::$row->custom_data;
paymenthoodAnswers(200, projectAnswer(PROJECT_B, 'Shop B', 'b'));
start();
$state = pending()['state'];
World::$httpCalls     = [];
World::$dbFailsWrites = true;
comeBack(['paymenthood_state' => $state, 'projectId' => PROJECT_B, 'authorizationCode' => secret('console.code.B')]);
check('the database refuses the write: the message says so, and no shop of the new connection is told', messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_SAVE_ERROR'
    && World::$row->custom_data === $before && subscriptionsSet() === []);
check('and the old connection, still the one stored, is not let go: no old key retired, no old shop\'s events ended',
    callsOf('DELETE') === [] && callsOf('PUT') === []);

World::reset();
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'), 400);
start();
comeBack(['paymenthood_state' => pending()['state'], 'projectId' => PROJECT_A, 'authorizationCode' => secret('console.code.A')]);
check('shops that cannot be told their events address: connected, and the connect says so as an error, with no word of success', stored() !== null
    && messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_WEBHOOK_WARNING(PLG_PCP_PAYMENTHOOD_MODE_LIVE, PLG_PCP_PAYMENTHOOD_MODE_SANDBOX)');
check('and the log says why, as PaymentHood said it', strpos(implode("\n", World::$logs), 'An events address is https.') !== false);
check('neither app is noted as registered: checkout offers neither until a reconnect', stored()['live_events_subscribed'] === ''
    && stored()['sandbox_events_subscribed'] === '' && invokePrivate('needsSetup') === true);
World::$row->params = '{"sandbox":"0"}';
World::request('GET');
check('(in live mode either)', invokePrivate('needsSetup') === true);

World::reset();
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'));
$answers     = World::$http;
World::$http = static function (string $method, string $url, $body, array $headers) use ($answers) {
    return $method === 'PUT' && strpos($url, '/apps/aapp_sandbox/') !== false
        ? new RuntimeException('Operation timed out after 30001 milliseconds: console-api.paymenthood.com')
        : $answers($method, $url, $body, $headers);
};
start();
comeBack(['paymenthood_state' => pending()['state'], 'projectId' => PROJECT_A, 'authorizationCode' => secret('console.code.A')]);
check('one shop that cannot be told: the error names its mode alone', messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_WEBHOOK_WARNING(PLG_PCP_PAYMENTHOOD_MODE_SANDBOX)'
    && stored()['live_events_subscribed'] === '1' && stored()['sandbox_events_subscribed'] === '');
World::request('GET');
check('checkout is not offered in sandbox mode', invokePrivate('needsSetup') === true);
World::$row->params = '{"sandbox":"0"}';
World::request('GET');
check('and is in live mode', invokePrivate('needsSetup') === false);

World::reset();
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'));
start();
$state       = pending()['state'];
World::$base = 'https://another-host.example/administrator/';
World::$httpCalls = [];
comeBack(['paymenthood_state' => $state, 'projectId' => PROJECT_A, 'authorizationCode' => secret('console.code.A')]);
check('the return\'s own host plays no part: the address stored and told is the one the connect started from', stored()['site_url'] === 'https://shop.example/'
    && count(callsOf('PUT')) === 2 && json_decode((string) callsOf('PUT')[0]['body'], true)['url'] === EVENTS_URL);

foreach ([
    'https://www.shop.example' => ['https://www.shop.example/index.php?option=com_phocacart&view=response&task=response.paymentwebhook&type=paymenthood', 'an https $live_site makes the events address'],
    'http://www.shop.example'  => [EVENTS_URL, 'a $live_site that is not https does not: the address the connect started from does'],
] as $liveSite => [$eventsUrl, $what]) {
    World::reset();
    World::$config['live_site'] = $liveSite;
    connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
    check($what, json_decode((string) (callsOf('PUT')[0]['body'] ?? ''), true)['url'] === $eventsUrl
        && json_decode((string) (callsOf('PUT')[1]['body'] ?? ''), true)['url'] === $eventsUrl);
}

World::reset();
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'));
start();
$withoutSite = pending();
unset($withoutSite['site_url']);
World::$session->set(World::PENDING_KEY, $withoutSite);
World::$httpCalls = [];
comeBack(['paymenthood_state' => $withoutSite['state'], 'projectId' => PROJECT_A, 'authorizationCode' => secret('console.code.A')]);
check('a connect started without the site\'s address (by an earlier version) and no $live_site: connected, no shop told, and the error says so',
    stored() !== null && stored()['site_url'] === '' && callsOf('PUT') === [] && stored()['live_events_subscribed'] === ''
    && messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_WEBHOOK_WARNING(PLG_PCP_PAYMENTHOOD_MODE_LIVE, PLG_PCP_PAYMENTHOOD_MODE_SANDBOX)');

// ---------------------------------------------------------------------------------------------------------------------
section('Connecting again, and connecting to another project');

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a', 1));
$first = stored();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A renamed', 'a', 2), 'console.code.2');
$again = stored();
$puts  = callsOf('PUT');
check('the same project again is connected, not skipped: its new keys and name are stored', $again !== null
    && $again['live_token'] === 'ph_live_a_key2' && $again['sandbox_token'] === 'ph_sandbox_a_key2' && $again['project_name'] === 'Shop A renamed');
check('its shops keep their webhook tokens, and are told them again with the new keys', $again !== null
    && $again['live_webhook_secret'] === $first['live_webhook_secret'] && $again['sandbox_webhook_secret'] === $first['sandbox_webhook_secret']
    && count($puts) === 2 && $puts[0]['headers']['Authorization'] === 'Bearer ph_live_a_key2'
    && json_decode((string) $puts[0]['body'], true)['authorizationHeaderParameter'] === $first['live_webhook_secret']);
check('and the message names no project that was replaced', messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(Shop A renamed)');

connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a', 3, 'a2'), 'console.code.3');
$otherShops = stored();
check('the same project, joined as other shops, gets new webhook tokens', $otherShops !== null
    && $otherShops['live_shop_id'] === shopIdOf('a2', 'live')
    && $otherShops['live_webhook_secret'] !== $first['live_webhook_secret']
    && $otherShops['sandbox_webhook_secret'] !== $first['sandbox_webhook_secret']);

connect(PROJECT_B, projectAnswer(PROJECT_B, 'Shop B', 'b'), 'console.code.4');
$other = stored();
$puts  = subscriptionsSet();
check('another project replaces the connection whole', $other !== null && $other['project_id'] === PROJECT_B
    && $other['live_app_id'] === 'bapp' && $other['sandbox_app_id'] === 'bapp_sandbox' && $other['live_token'] === 'ph_live_b_key1'
    && $other['live_shop_id'] === shopIdOf('b', 'live'));
check('its shops get new webhook tokens, never those of the project before', $other !== null
    && !in_array($other['live_webhook_secret'], [$otherShops['live_webhook_secret'], $otherShops['sandbox_webhook_secret']], true)
    && !in_array($other['sandbox_webhook_secret'], [$otherShops['live_webhook_secret'], $otherShops['sandbox_webhook_secret']], true)
    && json_decode((string) $puts[0]['body'], true)['authorizationHeaderParameter'] === $other['live_webhook_secret']);

// The site's own fields (its address, and which apps' events are registered) are the shop's, whatever the project.
$siteFields = array_flip(['site_url', 'live_events_subscribed', 'sandbox_events_subscribed']);
$leftovers  = array_filter(array_merge(array_values(array_diff_key($first, $siteFields)), array_values(array_diff_key($again, $siteFields)),
    array_values(array_diff_key($otherShops, $siteFields))), static function (string $value): bool {
        return $value !== '' && strpos((string) World::$row->custom_data, $value) !== false;
    });
check('nothing of the project before is left beside it', $leftovers === [] && count(array_diff_key($first, $siteFields)) === 12);
check('and the message says which project it replaced', messageKeys()
    === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(Shop B) PLG_PCP_PAYMENTHOOD_CONNECT_REPLACED(Shop A)');

// ---------------------------------------------------------------------------------------------------------------------
section('A connect that replaces a connection retires the keys of the one it replaces');

// The answer's body, which no message ever shows; the shops' pages at the console of project A's apps (prefix a).
const BODY_MARK = 'mark-of-the-answer-body';
$shopPage = [
    'live'    => 'https://console.paymenthood.com/apps/aapp/shops/' . shopIdOf('a', 'live'),
    'sandbox' => 'https://console.paymenthood.com/apps/aapp_sandbox/shops/' . shopIdOf('a', 'sandbox'),
];
$subscription = static function (string $prefix, string $mode, string $shop = ''): string {
    return 'https://console-api.paymenthood.com/api/apps/' . $prefix . ($mode === 'live' ? 'app' : 'app_sandbox') . '/shops/'
        . shopIdOf($shop !== '' ? $shop : $prefix, $mode) . '/event-subscription';
};

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
World::$logs = [];
connect(PROJECT_B, projectAnswer(PROJECT_B, 'Shop B', 'b'), 'console.code.B1');
$lines = array_map('callLine', World::$httpCalls);
$log   = implode("\n", World::$logs);
check('another project: once its answer is read, the old shops\' events end with the old keys and each old key retires itself, then the new shops are told',
    $lines === [
        'POST https://console-api.paymenthood.com/api/projects/' . PROJECT_B . '/connections console.code.B1',
        'PUT ' . $subscription('a', 'live') . ' ph_live_a_key1 url=null',
        'DELETE ' . SHOP_KEY_URL . ' ph_live_a_key1',
        'PUT ' . $subscription('a', 'sandbox') . ' ph_sandbox_a_key1 url=null',
        'DELETE ' . SHOP_KEY_URL . ' ph_sandbox_a_key1',
        'PUT ' . $subscription('b', 'live') . ' ph_live_b_key1 url=' . EVENTS_URL,
        'PUT ' . $subscription('b', 'sandbox') . ' ph_sandbox_b_key1 url=' . EVENTS_URL,
    ]);
check('the old connection is let go only once the new one is stored, so a connect whose store fails keeps it working',
    count(World::$httpCalls) === 7 && array_reduce(array_slice(World::$httpCalls, 1, 4), static fn (bool $ok, array $call): bool => $ok
        && strpos((string) $call['storedAtCall'], 'ph_live_b_key1') !== false && strpos((string) $call['storedAtCall'], 'ph_live_a_key1') === false, true));
check('the old shops\' events end and the old keys retire through curl or stream alone, following no redirect, within 10 seconds',
    array_reduce(array_slice(World::$httpCalls, 1, 4), static fn (bool $ok, array $call): bool => $ok
        && in_array($call['transport'], ['curl', 'stream'], true) && $call['followsRedirects'] === false
        && $call['timeout'] <= 10 && $call['connectTimeout'] <= 10, true));
check('the new connection is stored and its shops told as before, with no warning', stored() !== null && stored()['live_token'] === 'ph_live_b_key1'
    && stored()['live_events_subscribed'] === '1' && stored()['sandbox_events_subscribed'] === '1'
    && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(Shop B) PLG_PCP_PAYMENTHOOD_CONNECT_REPLACED(Shop A)');
check('the log says of each old app, by its id, that its key was retired', strpos($log, 'Connect: the replaced connection\'s key of app aapp was retired at PaymentHood.') !== false
    && strpos($log, 'Connect: the replaced connection\'s key of app aapp_sandbox was retired at PaymentHood.') !== false);

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a', 1));
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a', 2), 'console.code.A2');
check('a reconnect to the same shops: their events are not ended, as their new subscription replaces them, and the old keys are retired all the same',
    array_map('callLine', World::$httpCalls) === [
        'POST https://console-api.paymenthood.com/api/projects/' . PROJECT_A . '/connections console.code.A2',
        'DELETE ' . SHOP_KEY_URL . ' ph_live_a_key1',
        'DELETE ' . SHOP_KEY_URL . ' ph_sandbox_a_key1',
        'PUT ' . $subscription('a', 'live') . ' ph_live_a_key2 url=' . EVENTS_URL,
        'PUT ' . $subscription('a', 'sandbox') . ' ph_sandbox_a_key2 url=' . EVENTS_URL,
    ] && stored()['live_token'] === 'ph_live_a_key2' && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(Shop A)');

connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a', 3, 'a2'), 'console.code.A3');
check('the same apps joined as other shops: the old shops\' events end, as no new subscription replaces them, and the old keys are retired',
    array_map('callLine', World::$httpCalls) === [
        'POST https://console-api.paymenthood.com/api/projects/' . PROJECT_A . '/connections console.code.A3',
        'PUT ' . $subscription('a', 'live') . ' ph_live_a_key2 url=null',
        'DELETE ' . SHOP_KEY_URL . ' ph_live_a_key2',
        'PUT ' . $subscription('a', 'sandbox') . ' ph_sandbox_a_key2 url=null',
        'DELETE ' . SHOP_KEY_URL . ' ph_sandbox_a_key2',
        'PUT ' . $subscription('a', 'live', 'a2') . ' ph_live_a_key3 url=' . EVENTS_URL,
        'PUT ' . $subscription('a', 'sandbox', 'a2') . ' ph_sandbox_a_key3 url=' . EVENTS_URL,
    ]);

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a', 1));
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a', 1), 'console.code.A4');
check('a reconnect handed the very keys it holds retires none of them, and ends no events', callsOf('DELETE') === []
    && count(callsOf('PUT')) === 2 && subscriptionsSet() === callsOf('PUT') && stored()['live_token'] === 'ph_live_a_key1');

// Another connect stored its connection while this one's answer was on its way: that newer one is the one replaced, and let go.
World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
paymenthoodAnswers(200, projectAnswer(PROJECT_B, 'Shop B', 'b'));
$answers     = World::$http;
World::$http = static function (string $method, string $url, $body, array $headers) use ($answers) {
    if ($method === 'POST') {
        World::$row->custom_data = json_encode(['paymenthood_connection' => v2Connection('c')]);
    }

    return $answers($method, $url, $body, $headers);
};
start();
comeBack(['paymenthood_state' => pending()['state'], 'projectId' => PROJECT_B, 'authorizationCode' => secret('console.code.B6')]);
check('a connection another connect stored while this one\'s answer was on its way is the one let go, read just before the store',
    array_column(callsOf('DELETE'), 'headers') === [['Accept' => 'application/json', 'Authorization' => 'Bearer ph_live_c_key'],
        ['Accept' => 'application/json', 'Authorization' => 'Bearer ph_sandbox_c_key']] && stored()['live_token'] === 'ph_live_b_key1');

// An old key PaymentHood did not confirm retired: the new connection is stored and told all the same, and the administrator is
// told, beside the connect's own result, to revoke it if it is still active, with the old app's shop page at the console. The
// log has the status and a reason of the plugin's own, never a word of the answer or of the transport's error.
foreach ([
    'the old live key cannot reach PaymentHood' => ['live',
        new RuntimeException('Could not resolve host: console-api.paymenthood.com (Authorization: Bearer ph_live_a_key1)'),
        'reason=unreachable HTTP=none'],
    'the old sandbox key is answered 500' => ['sandbox',
        [500, '{"TypeName":"InvalidOperationException","Message":"' . BODY_MARK . '"}'], 'reason=unexpected_status HTTP=500'],
    'the old live key is refused (401)' => ['live',
        [401, '{"Message":"No such key: ph_live_a_key1 ' . BODY_MARK . '","TypeName":"AuthenticationException"}'],
        'reason=refused HTTP=401'],
] as $what => [$mode, $answer, $why]) {
    World::reset();
    connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
    paymenthoodAnswers(200, projectAnswer(PROJECT_B, 'Shop B', 'b'));
    $answers     = World::$http;
    World::$http = static function (string $method, string $url, $body, array $headers) use ($answers, $mode, $answer) {
        return $method === 'DELETE' && ($headers['Authorization'] ?? '') === 'Bearer ph_' . $mode . '_a_key1'
            ? $answer
            : $answers($method, $url, $body, $headers);
    };
    start();
    $state            = pending()['state'];
    World::$httpCalls = [];
    World::$logs      = [];
    comeBack(['paymenthood_state' => $state, 'projectId' => PROJECT_B, 'authorizationCode' => secret('console.code.B2')]);
    $appId    = $mode === 'live' ? 'aapp' : 'aapp_sandbox';
    $log      = implode("\n", World::$logs);
    $messages = implode("\n", array_column(World::$messages, 'message'));

    check("$what: the new connection is stored and its shops told all the same", stored() !== null && stored()['project_id'] === PROJECT_B
        && stored()['live_events_subscribed'] === '1' && stored()['sandbox_events_subscribed'] === '1' && count(callsOf('DELETE')) === 2
        && count(subscriptionsSet()) === 2);
    check("$what: the connect's message, then a warning that names the old app and links its shop's page",
        messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(Shop B) PLG_PCP_PAYMENTHOOD_CONNECT_REPLACED(Shop A)'
            . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_KEY_NOT_RETIRED(PLG_PCP_PAYMENTHOOD_MODE_' . strtoupper($mode) . ', ' . $shopPage[$mode] . ')');
    check("$what: the log says it of that old app, with its own reason and the status ($why)",
        strpos($log, "Connect: the replaced connection's key of app $appId was not retired at PaymentHood. $why") !== false);
    check("$what: no log line and no message holds a key, nor a word of the answer or of the transport's error",
        strpos($log . $messages, 'ph_live_a_key1') === false && strpos($log . $messages, 'ph_sandbox_a_key1') === false
        && strpos($log . $messages, 'ph_live_b_key1') === false && !holdsAnswerText($log . $messages));
}

// The connect's own error is its result: the warning comes beside it.
World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
paymenthoodAnswers(200, projectAnswer(PROJECT_B, 'Shop B', 'b'), 400);
$answers     = World::$http;
World::$http = static function (string $method, string $url, $body, array $headers) use ($answers) {
    return $method === 'DELETE' && ($headers['Authorization'] ?? '') === 'Bearer ph_sandbox_a_key1' ? [503, ''] : $answers($method, $url, $body, $headers);
};
start();
comeBack(['paymenthood_state' => pending()['state'], 'projectId' => PROJECT_B, 'authorizationCode' => secret('console.code.B3')]);
check('no shop can be told and an old key not retired: the connect\'s error, then a warning of each old shop\'s events and of that key',
    stored()['project_id'] === PROJECT_B
    && messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_WEBHOOK_WARNING(PLG_PCP_PAYMENTHOOD_MODE_LIVE, PLG_PCP_PAYMENTHOOD_MODE_SANDBOX)'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED(PLG_PCP_PAYMENTHOOD_MODE_LIVE, ' . $shopPage['live'] . ')'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED(PLG_PCP_PAYMENTHOOD_MODE_SANDBOX, ' . $shopPage['sandbox'] . ')'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_KEY_NOT_RETIRED(PLG_PCP_PAYMENTHOOD_MODE_SANDBOX, ' . $shopPage['sandbox'] . ')');

// A reconnect whose old shop's events PaymentHood did not confirm ended, though its key retired: the events' warning alone.
World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
paymenthoodAnswers(200, projectAnswer(PROJECT_B, 'Shop B', 'b'));
$answers     = World::$http;
World::$http = static function (string $method, string $url, $body, array $headers) use ($answers) {
    return $method === 'PUT' && ($headers['Authorization'] ?? '') === 'Bearer ph_live_a_key1' ? [500, '{}'] : $answers($method, $url, $body, $headers);
};
start();
World::$logs = [];
comeBack(['paymenthood_state' => pending()['state'], 'projectId' => PROJECT_B, 'authorizationCode' => secret('console.code.B7')]);
check('an old shop\'s events not confirmed ended, its key retired: the connect\'s message, then the events\' warning of that old app',
    stored()['project_id'] === PROJECT_B && count(callsOf('DELETE')) === 2
    && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(Shop B) PLG_PCP_PAYMENTHOOD_CONNECT_REPLACED(Shop A)'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED(PLG_PCP_PAYMENTHOOD_MODE_LIVE, ' . $shopPage['live'] . ')'
    && strpos(implode("\n", World::$logs), "Connect: the replaced connection's events of the shop " . shopIdOf('a', 'live')
        . ' in app aapp were not confirmed stopped. reason=unexpected_status HTTP=500') !== false);

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
$before = World::$row->custom_data;
paymenthoodAnswers(403, '');
start();
$state            = pending()['state'];
World::$httpCalls = [];
comeBack(['paymenthood_state' => $state, 'projectId' => PROJECT_B, 'authorizationCode' => secret('console.code.B4')]);
check('a connect the server refuses retires nothing and ends no events: the old connection stays, working', callsOf('DELETE') === []
    && callsOf('PUT') === [] && World::$row->custom_data === $before && messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_REFUSED');

World::reset();
World::$row->custom_data = json_encode(['paymenthood_connection' => v1Connection()]);
World::request('GET');
connect(PROJECT_B, projectAnswer(PROJECT_B, 'Shop B', 'b'), 'console.code.B5');
check('a store connected by v1 tokens, connected again: no token of the old connection is sent anywhere, nor any key retired',
    stored()['live_token'] === 'ph_live_b_key1' && callsOf('DELETE') === [] && count(World::$httpCalls) === 3
    && array_filter(World::$httpCalls, static fn (array $call): bool => str_contains(($call['headers']['Authorization'] ?? '') . $call['body'], 'v1token')) === []);

// ---------------------------------------------------------------------------------------------------------------------
section('Disconnecting');

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
$first = stored();
start();
World::$httpCalls = [];
disconnect([]);
check('without the form token nothing is removed', stored() === $first && messageKeys() === 'error:JINVALID_TOKEN');

World::$logs = [];
disconnect();
$puts    = callsOf('PUT');
$deletes = callsOf('DELETE');
$log     = implode("\n", World::$logs);
check('with it the whole connection is removed, and a connect on its way ends', World::$row->custom_data === ''
    && pending() === null && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS' && World::$redirect === settingsUrl());
check('each app\'s shop is first told to post its events no more, with its own key, while the connection is still stored', count($puts) === 2
    && $puts[0]['url'] === 'https://console-api.paymenthood.com/api/apps/aapp/shops/' . shopIdOf('a', 'live') . '/event-subscription'
    && $puts[0]['headers']['Authorization'] === 'Bearer ph_live_a_key1' && json_decode((string) $puts[0]['body'], true) === ['url' => null]
    && $puts[1]['url'] === 'https://console-api.paymenthood.com/api/apps/aapp_sandbox/shops/' . shopIdOf('a', 'sandbox') . '/event-subscription'
    && $puts[1]['headers']['Authorization'] === 'Bearer ph_sandbox_a_key1' && json_decode((string) $puts[1]['body'], true) === ['url' => null]
    && strpos((string) $puts[0]['storedAtCall'], 'ph_live_a_key1') !== false && strpos((string) $puts[1]['storedAtCall'], 'ph_live_a_key1') !== false);
check('then each app\'s key retires itself at PaymentHood, with itself as the Bearer, after its own shop\'s events end and while the connection is still stored',
    array_column(World::$httpCalls, 'method') === ['PUT', 'DELETE', 'PUT', 'DELETE'] && count($deletes) === 2
    && $deletes[0]['url'] === SHOP_KEY_URL && $deletes[0]['headers']['Authorization'] === 'Bearer ph_live_a_key1'
    && $deletes[1]['url'] === SHOP_KEY_URL && $deletes[1]['headers']['Authorization'] === 'Bearer ph_sandbox_a_key1'
    && strpos((string) $deletes[0]['storedAtCall'], 'ph_live_a_key1') !== false && strpos((string) $deletes[1]['storedAtCall'], 'ph_sandbox_a_key1') !== false);
check('each with no body, JSON accepted, and following no redirect, as it carries the key', count($deletes) === 2
    && array_reduce($deletes, static fn (bool $ok, array $call): bool => $ok && $call['body'] === null && !isset($call['headers']['Content-Type'])
        && ($call['headers']['Accept'] ?? '') === 'application/json' && $call['followsRedirects'] === false, true));
check('both retired (204): the disconnect\'s message alone, and the log says it of each app by its id',
    messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS'
    && strpos($log, 'Disconnect: the key of app aapp was retired at PaymentHood.') !== false
    && strpos($log, 'Disconnect: the key of app aapp_sandbox was retired at PaymentHood.') !== false);
check('each shop\'s end of events and each key\'s DELETE wait 10 seconds at most, to connect and in all',
    count($puts) === 2 && array_reduce(array_merge($puts, $deletes), static fn (bool $ok, array $call): bool => $ok
        && $call['timeout'] <= 10 && $call['connectTimeout'] <= 10, true));
check('the log has each call\'s status and a reason of the plugin\'s own: the events stopped, the keys retired',
    strpos($log, 'Disconnect: the events of the shop ' . shopIdOf('a', 'live') . ' in app aapp were stopped. reason=stopped HTTP=200') !== false
    && strpos($log, 'Disconnect: the events of the shop ' . shopIdOf('a', 'sandbox') . ' in app aapp_sandbox were stopped. reason=stopped HTTP=200') !== false
    && strpos($log, 'Disconnect: the key of app aapp was retired at PaymentHood. reason=retired HTTP=204') !== false
    && strpos($log, 'Disconnect: the key of app aapp_sandbox was retired at PaymentHood. reason=retired HTTP=204') !== false);
check('the settings are not written', World::$row->params === '{"sandbox":"1","order_status_success":"2"}');
World::request('GET');
check('the plugin then has no app and no key to take a payment with', invokePrivate('needsSetup') === true
    && invokePrivate('getActiveCredentials') === ['app_id' => '', 'token' => '']);

connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'), 'console.code.5');
check('connecting after a disconnect makes new webhook tokens', stored() !== null
    && stored()['live_webhook_secret'] !== $first['live_webhook_secret']);

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
paymenthoodAnswers(200, '', 500);
World::$httpCalls = [];
World::$logs      = [];
disconnect();
check('shops that cannot be told: disconnected all the same, as it is best effort', World::$row->custom_data === ''
    && count(callsOf('PUT')) === 2);
check('and their keys are retired all the same, each after its shop was asked', array_column(World::$httpCalls, 'method') === ['PUT', 'DELETE', 'PUT', 'DELETE']);
check('and the admin is told, of each app, that its events may still come, though its key retired, with its shop\'s page',
    messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED(PLG_PCP_PAYMENTHOOD_MODE_LIVE, ' . $shopPage['live'] . ')'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED(PLG_PCP_PAYMENTHOOD_MODE_SANDBOX, ' . $shopPage['sandbox'] . ')'
    && strpos(implode("\n", World::$logs), 'Disconnect: the events of the shop ' . shopIdOf('a', 'live')
        . ' in app aapp were not confirmed stopped. reason=unexpected_status HTTP=500') !== false);

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
World::$http = static function (string $method, string $url, $body, array $headers) {
    if ($method === 'DELETE') {
        return [204, ''];
    }

    return ($headers['Authorization'] ?? '') === 'Bearer ph_sandbox_a_key1' ? [202, ''] : [200, '{}'];
};
disconnect();
check('an end of events answered 202, not 200, is not confirmed: the events\' warning of that app alone',
    messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED(PLG_PCP_PAYMENTHOOD_MODE_SANDBOX, ' . $shopPage['sandbox'] . ')');

// Joomla takes its socket transport where curl is missing, and that one follows a redirect with the request's headers.
World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
World::$transports = ['socket', 'stream'];
World::$httpCalls  = [];
disconnect();
check('a site without curl: each shop\'s end of events and each key\'s DELETE go through stream, never the socket transport, following no redirect',
    array_column(World::$httpCalls, 'method') === ['PUT', 'DELETE', 'PUT', 'DELETE']
    && array_values(array_unique(array_column(World::$httpCalls, 'transport'))) === ['stream']
    && !in_array(true, array_column(World::$httpCalls, 'followsRedirects'), true)
    && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS');

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
World::$transports = ['socket'];
World::$httpCalls  = [];
World::$logs       = [];
disconnect();
check('a site with neither curl nor stream: no call is made with a key, the shop is disconnected, and each app gets both warnings',
    World::$httpCalls === [] && World::$row->custom_data === ''
    && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED(PLG_PCP_PAYMENTHOOD_MODE_LIVE, ' . $shopPage['live'] . ')'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_KEY_NOT_RETIRED(PLG_PCP_PAYMENTHOOD_MODE_LIVE, ' . $shopPage['live'] . ')'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED(PLG_PCP_PAYMENTHOOD_MODE_SANDBOX, ' . $shopPage['sandbox'] . ')'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_KEY_NOT_RETIRED(PLG_PCP_PAYMENTHOOD_MODE_SANDBOX, ' . $shopPage['sandbox'] . ')'
    && substr_count(implode("\n", World::$logs), 'reason=no_safe_transport HTTP=none') === 4);

World::reset();
World::$transports = ['socket', 'stream'];
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
check('a connect\'s subscriptions, which carry the shops\' keys, go through stream too, never the socket transport, following no redirect',
    count(subscriptionsSet()) === 2 && array_values(array_unique(array_column(subscriptionsSet(), 'transport'))) === ['stream']
    && !in_array(true, array_column(subscriptionsSet(), 'followsRedirects'), true) && stored()['live_events_subscribed'] === '1');

// Another administrator's connect stored a newer connection while this disconnect's calls were on their way: it stays.
World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
$newer       = json_encode(['paymenthood_connection' => v2Connection('n')]);
World::$http = static function (string $method, string $url, $body, array $headers) use ($newer) {
    if ($method === 'DELETE' && ($headers['Authorization'] ?? '') === 'Bearer ph_live_a_key1') {
        World::$row->custom_data = $newer;
    }

    return $method === 'DELETE' ? [204, ''] : [200, '{}'];
};
World::$httpCalls = [];
disconnect();
check('a connection another connect stored while the disconnect\'s calls were on their way is kept, and the admin is told so',
    World::$row->custom_data === $newer && messageKeys() === 'warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_KEPT_NEWER');
check('and every call of the disconnect was made with the connection it read at its start, never the newer one',
    array_map('callLine', World::$httpCalls) === [
        'PUT ' . $subscription('a', 'live') . ' ph_live_a_key1 url=null',
        'DELETE ' . SHOP_KEY_URL . ' ph_live_a_key1',
        'PUT ' . $subscription('a', 'sandbox') . ' ph_sandbox_a_key1 url=null',
        'DELETE ' . SHOP_KEY_URL . ' ph_sandbox_a_key1',
    ]);

// One app's key that PaymentHood did not confirm retired: the shop forgets it all the same, and the administrator is told to
// revoke it if it is still active, with its shop's page at the console. Only 204 is retired; the log has the status and a
// reason of the plugin's own, never a word of the answer or of the transport's error.
foreach ([
    'the live app\'s key cannot reach PaymentHood' => ['live',
        new RuntimeException('Could not resolve host: console-api.paymenthood.com (Authorization: Bearer ph_live_a_key1)'),
        'reason=unreachable HTTP=none'],
    'the sandbox app\'s key is answered 500' => ['sandbox',
        [500, '{"TypeName":"InvalidOperationException","Message":"' . BODY_MARK . '"}'], 'reason=unexpected_status HTTP=500'],
    'the live app\'s key is refused (401)' => ['live',
        [401, '{"Data":{},"Cause":null,"Message":"No such key: ph_live_a_key1 ' . BODY_MARK . '","TypeName":"AuthenticationException","TypeFullName":"System.Security.Authentication.AuthenticationException"}'],
        'reason=refused HTTP=401'],
    'the sandbox app\'s key is answered with a redirect (307)' => ['sandbox', [307, ''], 'reason=redirect HTTP=307'],
    'the live app\'s key is answered 200, not 204' => ['live', [200, '{"retired":true}'], 'reason=unexpected_status HTTP=200'],
] as $what => [$mode, $answer, $why]) {
    World::reset();
    connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
    World::$http = static function (string $method, string $url, $body, array $headers) use ($mode, $answer) {
        if ($method === 'DELETE') {
            return ($headers['Authorization'] ?? '') === 'Bearer ph_' . $mode . '_a_key1' ? $answer : [204, ''];
        }

        return [200, '{}'];
    };
    World::$httpCalls = [];
    World::$logs      = [];
    disconnect();
    $appId = $mode === 'live' ? 'aapp' : 'aapp_sandbox';
    $other = $mode === 'live' ? 'aapp_sandbox' : 'aapp';
    $log   = implode("\n", World::$logs);

    check("$what: disconnected all the same, and both keys were asked to retire", World::$row->custom_data === ''
        && array_column(World::$httpCalls, 'method') === ['PUT', 'DELETE', 'PUT', 'DELETE'] && World::$redirect === settingsUrl());
    check("$what: the disconnect's message, then a warning that names that app and its shop's page, and not the other",
        messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_KEY_NOT_RETIRED(PLG_PCP_PAYMENTHOOD_MODE_'
            . strtoupper($mode) . ', ' . $shopPage[$mode] . ')');
    check("$what: the log says it of that app, with its own reason and the status ($why), and of the other that it was retired",
        strpos($log, "Disconnect: the key of app $appId was not retired at PaymentHood. $why") !== false
        && strpos($log, "Disconnect: the key of app $other was retired at PaymentHood.") !== false);
    check("$what: no log line and no message holds the key, nor a word of the answer or of the transport's error",
        strpos($log . implode("\n", array_column(World::$messages, 'message')), 'ph_live_a_key1') === false
        && strpos($log . implode("\n", array_column(World::$messages, 'message')), 'ph_sandbox_a_key1') === false
        && !holdsAnswerText($log . implode("\n", array_column(World::$messages, 'message'))));
}

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
World::$http = static function () {
    return new RuntimeException('Connection timed out after 10001 milliseconds');
};
World::$httpCalls = [];
World::$logs      = [];
disconnect();
check('PaymentHood cannot be reached at all: disconnected all the same, with both warnings for each app, live first',
    World::$row->custom_data === '' && count(callsOf('DELETE')) === 2
    && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED(PLG_PCP_PAYMENTHOOD_MODE_LIVE, ' . $shopPage['live'] . ')'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_KEY_NOT_RETIRED(PLG_PCP_PAYMENTHOOD_MODE_LIVE, ' . $shopPage['live'] . ')'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED(PLG_PCP_PAYMENTHOOD_MODE_SANDBOX, ' . $shopPage['sandbox'] . ')'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_KEY_NOT_RETIRED(PLG_PCP_PAYMENTHOOD_MODE_SANDBOX, ' . $shopPage['sandbox'] . ')'
    && !holdsAnswerText(implode("\n", World::$logs)));

// A key that is no v2 key is PaymentHood's in no way: the check of its form comes before any call, so nothing at all is sent
// with it, and nothing is told of it.
World::reset();
World::$row->custom_data = json_encode(['paymenthood_connection' => ['live_token' => secret('ph_a_live_key_of_no_mode')] + v2Connection('a')]);
paymenthoodAnswers(200, '');
World::request('GET');
disconnect();
check('a key that is no v2 key (neither ph_live_ nor ph_sandbox_) is sent nowhere, not even to end its shop\'s events; the other app\'s is retired',
    World::$row->custom_data === '' && array_map('callLine', World::$httpCalls) === [
        'PUT ' . $subscription('a', 'sandbox') . ' ph_sandbox_a_key url=null',
        'DELETE ' . SHOP_KEY_URL . ' ph_sandbox_a_key',
    ] && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS');

// A v2 key in the other app's slot is still a key PaymentHood holds: retired, and named by its own mode where it is not.
World::reset();
World::$row->custom_data = json_encode(['paymenthood_connection' => ['live_token' => secret('ph_sandbox_in_the_live_slot')] + v2Connection('a')]);
World::$http = static function (string $method, string $url, $body, array $headers) {
    if ($method === 'DELETE') {
        return ($headers['Authorization'] ?? '') === 'Bearer ph_sandbox_in_the_live_slot' ? [500, '{}'] : [204, ''];
    }

    return [200, '{}'];
};
World::request('GET');
disconnect();
check('a v2 key in the other app\'s slot is retired all the same; not retired, its warning names its own mode, with its slot\'s shop page',
    World::$row->custom_data === '' && in_array('DELETE ' . SHOP_KEY_URL . ' ph_sandbox_in_the_live_slot', array_map('callLine', World::$httpCalls), true)
    && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_KEY_NOT_RETIRED(PLG_PCP_PAYMENTHOOD_MODE_SANDBOX, ' . $shopPage['live'] . ')');

// A connection held in part (no shop, no sandbox app): its v2 key is retired all the same; its events cannot be ended without
// its shop's id, which the admin is told, with the console's apps page, as no shop's page can be named.
World::reset();
World::$row->custom_data = json_encode(['paymenthood_connection' => ['project_id' => PROJECT_A, 'live_app_id' => 'aapp', 'live_token' => secret('ph_live_partial_key')]]);
paymenthoodAnswers(200, '');
World::request('GET');
World::$logs = [];
disconnect();
check('a connection held in part: its v2 key is retired, and the events\' warning links the console\'s apps, for want of the shop\'s id',
    World::$row->custom_data === '' && array_map('callLine', World::$httpCalls) === ['DELETE ' . SHOP_KEY_URL . ' ph_live_partial_key']
    && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS'
        . ' | warning:PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED(PLG_PCP_PAYMENTHOOD_MODE_LIVE, https://console.paymenthood.com/apps)'
    && strpos(implode("\n", World::$logs), 'Disconnect: the events of the shop (none) in app aapp were not confirmed stopped. reason=no_shop_id HTTP=none') !== false);

World::reset();
World::$row->custom_data = json_encode(['paymenthood_connection' => v1Connection()]);
paymenthoodAnswers(200, '');
World::request('GET');
disconnect();
check('a connection of v1 tokens (1.1.0): no token is sent anywhere, the connection is removed, and the disconnect\'s message alone',
    World::$httpCalls === [] && World::$row->custom_data === '' && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS');

// The warnings' words, the same in the five plugins, with the shop's page as the link: Joomla shows a message as HTML.
// Read as Joomla reads a language file (LanguageHelper::parseIniFile).
$language = array_map(static fn (string $text): string => str_replace('\"', '"', $text),
    parse_ini_string((string) file_get_contents(__DIR__ . '/../language/en-GB/plg_pcp_paymenthood.ini'), false, INI_SCANNER_RAW));
$shopLink = '<a href="' . $shopPage['live'] . '" target="_blank" rel="noopener noreferrer">its shop\'s page</a>';

foreach ([
    'PLG_PCP_PAYMENTHOOD_DISCONNECT_KEY_NOT_RETIRED'    => 'PaymentHood could not confirm that the store\'s key of the Live app was retired; if it is still active, revoke it in the PaymentHood console, on its shop\'s page.',
    'PLG_PCP_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED' => 'PaymentHood could not confirm that the store\'s events of the Live app were stopped, so it may still send them; stop them in the PaymentHood console, on its shop\'s page.',
] as $key => $words) {
    $text = sprintf($language[$key] ?? '', 'Live', $shopPage['live']);
    check("the warning $key says, of the app named: \"$words\", its shop's page the link", strip_tags($text) === $words && strpos($text, $shopLink) !== false);
}

check('a disconnect that kept a newer connection says so', ($language['PLG_PCP_PAYMENTHOOD_DISCONNECT_KEPT_NEWER'] ?? '')
    === 'The store was connected again while it was being disconnected, so that newer connection was kept.');
check('a disconnect the database refused no longer says the shop is still connected, as its keys may be retired already',
    strpos($language['PLG_PCP_PAYMENTHOOD_DISCONNECT_ERROR'] ?? 'still connected', 'still connected') === false
    && strpos($language['PLG_PCP_PAYMENTHOOD_DISCONNECT_ERROR'] ?? '', 'retired') !== false);

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
$before = World::$row->custom_data;
World::$dbFailsWrites = true;
disconnect();
check('the database refuses the write: still connected, and the message says so', World::$row->custom_data === $before
    && messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_DISCONNECT_ERROR');

// ---------------------------------------------------------------------------------------------------------------------
section('The public com_ajax event connects nothing');

// The hole of the old flow: a visitor with the form token of their own session, a project of their own and its code.
foreach ([
    'a guest on the site'                 => ['site', World::guest()],
    'a guest in the administrator'        => ['administrator', World::guest()],
    'an administrator, by the old address' => ['administrator', World::administrator()],
] as $who => [$client, $user]) {
    foreach ([[], ['shop' => 'phocacart'], ['action' => 'connect'], ['action' => 'connectreturn'], ['action' => 'disconnect']] as $extra) {
        World::reset();
        connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
        start();
        $pendingBefore = pending();
        $rowBefore     = clone World::$row;
        World::$httpCalls = [];
        World::$dbWrites  = [];
        World::$client    = $client;
        World::$user      = $user;
        paymenthoodAnswers(200, projectAnswer(PROJECT_B, 'A visitor\'s project', 'b'));

        $output = run('onAjaxPaymentHood', 'GET', PUBLIC_QUERY + $extra + [
            World::FORM_TOKEN   => '1',
            'paymenthood_state' => $pendingBefore['state'],
            'projectId'         => PROJECT_B,
            'authorizationCode' => 'visitor.code',
        ]);

        check("$who, with " . ($extra === [] ? 'no action' : http_build_query($extra)) . ': nothing happens', $output === ''
            && World::$httpCalls === [] && World::$dbWrites === [] && World::$row == $rowBefore && World::$redirect === null
            && World::$session->get(World::PENDING_KEY) === $pendingBefore);
    }
}

// ---------------------------------------------------------------------------------------------------------------------
section('Payments and events use the stored connection');

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
$connection = stored();
World::request('GET');
check('sandbox mode takes the sandbox app and its key', invokePrivate('getActiveCredentials') === ['app_id' => 'aapp_sandbox', 'token' => 'ph_sandbox_a_key1']
    && invokePrivate('needsSetup') === false);
World::$row->params = '{"sandbox":"0"}';
World::request('GET');
check('live mode takes the live app and its key', invokePrivate('getActiveCredentials') === ['app_id' => 'aapp', 'token' => 'ph_live_a_key1']);

$webhook = ['eventData' => ['pluginname' => 'paymenthood'], 'paymentId' => 1];

foreach (['live', 'sandbox'] as $mode) {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $connection[$mode . '_webhook_secret'];
    World::$logs = [];
    run('onPCPonPaymentWebhook', 'POST', [], [], $webhook);
    check("an event with the $mode app's token passes the token check in live mode, as the app is the event's, to the check of its signature next",
        strpos(implode("\n", World::$logs), 'invalid token') === false
        && strpos(implode("\n", World::$logs), 'invalid signature (missing)') !== false);
}

$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . str_repeat('9', 64);
World::$logs = [];
run('onPCPonPaymentWebhook', 'POST', [], [], $webhook);
check('one with a token of neither app does not', strpos(implode("\n", World::$logs), 'invalid token') !== false);

// What a Save of the settings does to the row: params becomes the form's own fields, and nothing else of it stays.
World::$row->params = '{"sandbox":"0","order_status_success":"2","order_status_pending":"1","order_status_failed":"3","order_status_cancelled":"3"}';
World::request('GET');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $connection['live_webhook_secret'];
World::$logs = [];
run('onPCPonPaymentWebhook', 'POST', [], [], $webhook);
check('after a Save of the settings the keys and the webhook tokens are all there', ConnectionStore::load() === $connection
    && strpos(implode("\n", World::$logs), 'invalid token') === false);
unset($_SERVER['HTTP_AUTHORIZATION']);

[$methods, $calls] = checkoutMethodsInChild('child-checkoutmethods');
check('the checkout\'s public action answers the console\'s list of the stored sandbox app, kept to the providers v2 lists for the cart\'s currency',
    $methods === [['checkoutMethod' => 'CreditCard', 'paymentCheckoutMethodItems' => [
        ['paymentProfile' => ['paymentProvider' => ['provider' => 'Stripe', 'iconUri1' => 'data:image/png;base64,AAAA', 'iconUri2' => '']]],
    ]]]);
check('v2\'s list asked with the sandbox app\'s key and the cart\'s currency, the console\'s without a key', count($calls) === 2
    && $calls[0]['url'] === 'https://merchant-api.paymenthood.com/v2/apps/app_sandbox/payment-profiles?currency=EUR' && $calls[0]['sandboxKey'] === true
    && $calls[1]['url'] === 'https://console-api.paymenthood.com/api/apps/app_sandbox/payment-profiles/payment-checkout-methods' && $calls[1]['withKey'] === false);

[$methods, $calls] = checkoutMethodsInChild('child-checkoutmethods-unread');
check('where v2\'s list cannot be read, it offers nothing, and asks no more', $methods === [] && count($calls) === 1);

// ---------------------------------------------------------------------------------------------------------------------
section('The settings page shows the connection and holds nothing secret');

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop <b>A</b>', 'a'));
$connection = stored();
World::request('GET');
World::$httpCalls = [];
World::$dbWrites  = [];
$page = (new SetupbuttonField())->getInput();
$outputs[] = $page;
$gets = callsOf('GET');

check('it says which project the shop is connected to, the name escaped', strpos($page, 'PLG_PCP_PAYMENTHOOD_CONNECTED_TO_PROJECT') !== false
    && strpos($page, 'Shop &lt;b&gt;A&lt;/b&gt;') !== false && strpos($page, 'Shop <b>A</b>') === false);
check('with the project id and both app ids as text', strpos($page, '<dd>' . PROJECT_A . '</dd>') !== false
    && strpos($page, '<dd>aapp</dd>') !== false && strpos($page, '<dd>aapp_sandbox</dd>') !== false);
check('with a button for another project and one to disconnect, which post with the form token', substr_count($page, 'action=connect"') === 1
    && substr_count($page, 'action=disconnect"') === 1 && substr_count($page, 'data-ph-token="' . World::FORM_TOKEN . '"') === 2
    && strpos($page, 'PLG_PCP_PAYMENTHOOD_CONNECT_ANOTHER') !== false && strpos($page, 'PLG_PCP_PAYMENTHOOD_DISCONNECT_CONFIRM') !== false);
check('with the links to both apps\' gateways at the console', strpos($page, 'href="https://console.paymenthood.com/apps/aapp/gateways"') !== false
    && strpos($page, 'href="https://console.paymenthood.com/apps/aapp_sandbox/gateways"') !== false);
check('both apps have a gateway, as the console\'s list of their checkout methods tells, whatever v2\'s onboarding says',
    substr_count($page, 'ph-gateway-card--ready') === 2 && strpos($page, 'PLG_PCP_PAYMENTHOOD_GATEWAYS_MANAGE') !== false
    && strpos($page, 'ph-project-expired') === false && strpos($page, 'ph-events-missing') === false);
check('it has no field at all, hidden or not', stripos($page, '<input') === false && stripos($page, 'type="hidden"') === false
    && stripos($page, '<form') === false && stripos($page, 'type="submit"') === false);
check('showing it starts no connect, stores nothing and only reads the apps\' status', pending() === null && World::$dbWrites === []
    && callsOf('POST') === [] && callsOf('PUT') === [] && count($gets) === 4);
check('each app is read from the merchant API v2 with its own key, and its gateways from the console\'s anonymous list', count($gets) === 4
    && $gets[0]['url'] === 'https://merchant-api.paymenthood.com/v2/apps/aapp_sandbox' && $gets[0]['headers']['Authorization'] === 'Bearer ph_sandbox_a_key1'
    && $gets[1]['url'] === 'https://console-api.paymenthood.com/api/apps/aapp_sandbox/payment-profiles/payment-checkout-methods'
    && !isset($gets[1]['headers']['Authorization'])
    && $gets[2]['url'] === 'https://merchant-api.paymenthood.com/v2/apps/aapp' && $gets[2]['headers']['Authorization'] === 'Bearer ph_live_a_key1'
    && $gets[3]['url'] === 'https://console-api.paymenthood.com/api/apps/aapp/payment-profiles/payment-checkout-methods'
    && !isset($gets[3]['headers']['Authorization']));

// Other apps than those above: the field keeps an app's status for the rest of the request.
World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop C', 'c'));
paymenthoodAnswers(200, '', 200, false, false);
World::request('GET');
$page = (new SetupbuttonField())->getInput();
$outputs[] = $page;
check('apps of a project that is not active say so on their cards, whatever their gateways, and are never ready',
    substr_count($page, 'ph-gateway-card--incomplete') === 2 && substr_count($page, 'PLG_PCP_PAYMENTHOOD_GATEWAYS_INACTIVE') === 2
    && strpos($page, 'ph-gateway-card--ready') === false);
check('a live app that is not active shows the project\'s renewal, at its billing page at the console', strpos($page, 'ph-project-expired') !== false
    && strpos($page, 'href="https://console.paymenthood.com/apps/capp/billing"') !== false);

// Active apps with no gateway (an empty list of checkout methods): their setup is asked for, at their gateways page.
World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop H', 'h'));
paymenthoodAnswers(200, '', 200, false, true);
World::request('GET');
$page = (new SetupbuttonField())->getInput();
$outputs[] = $page;
check('apps without a gateway ask for their setup, at their gateways page', substr_count($page, 'ph-gateway-card--incomplete') === 2
    && strpos($page, 'PLG_PCP_PAYMENTHOOD_GATEWAYS_SETUP') !== false && strpos($page, 'PLG_PCP_PAYMENTHOOD_GATEWAYS_INACTIVE') === false
    && strpos($page, 'href="https://console.paymenthood.com/apps/happ/gateways"') !== false);

// A list of methods that is no list (an error object) is "could not be read", never "no gateway" nor "ready".
World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop I', 'i'));
World::$http = static function (string $method, string $url) {
    if (str_ends_with($url, '/payment-checkout-methods')) {
        return [200, '{"error":"unexpected"}'];
    }

    return [200, json_encode(['appId' => 'x', 'isSandbox' => false, 'isActive' => true, 'isSetupCompleted' => false])];
};
World::request('GET');
$page = (new SetupbuttonField())->getInput();
$outputs[] = $page;
check('a list of checkout methods that is no list: the cards say the apps could not be read', substr_count($page, 'PLG_PCP_PAYMENTHOOD_GATEWAYS_UNREACHABLE') === 2
    && strpos($page, 'ph-gateway-card--ready') === false && strpos($page, 'PLG_PCP_PAYMENTHOOD_GATEWAYS_SETUP_INCOMPLETE') === false);

// nor a list with a method that is no checkout method ([null]), with the shop's currency unknown
World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop J', 'j'));
World::$http = static function (string $method, string $url) {
    if (str_ends_with($url, '/payment-checkout-methods')) {
        return [200, '[null]'];
    }

    return [200, json_encode(['appId' => 'x', 'isSandbox' => false, 'isActive' => true, 'isSetupCompleted' => false])];
};
World::request('GET');
$page = (new SetupbuttonField())->getInput();
$outputs[] = $page;
check('a list of checkout methods with one that is no method: the cards say the apps could not be read, never ready',
    substr_count($page, 'PLG_PCP_PAYMENTHOOD_GATEWAYS_UNREACHABLE') === 2
    && strpos($page, 'ph-gateway-card--ready') === false && strpos($page, 'PLG_PCP_PAYMENTHOOD_GATEWAYS_SETUP_INCOMPLETE') === false);

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop D', 'd'));
paymenthoodAnswers(200, '', 200, true, true, [400, json_encode(['status' => 400, 'code' => 'appInactive', 'detail' => 'App is not active.'])]);
World::request('GET');
$page = (new SetupbuttonField())->getInput();
check('an app refused as inactive (appInactive) shows the project\'s renewal too', strpos($page, 'ph-project-expired') !== false
    && strpos($page, 'href="https://console.paymenthood.com/apps/dapp/billing"') !== false);

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop G', 'g'));
World::$http = static function (string $method, string $url) {
    return str_ends_with($url, '/payment-checkout-methods')
        ? new RuntimeException('Operation timed out after 3001 milliseconds: console-api.paymenthood.com')
        : [400, json_encode(['status' => 400, 'code' => 'appInactive', 'detail' => 'App is not active.'])];
};
World::request('GET');
$page = (new SetupbuttonField())->getInput();
check('and so does one whose checkout methods cannot be read meanwhile', strpos($page, 'ph-project-expired') !== false
    && strpos($page, 'href="https://console.paymenthood.com/apps/gapp/billing"') !== false);

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop E', 'e'));
paymenthoodAnswers(200, '', 200, true, true, [401, json_encode(['status' => 401, 'code' => 'unauthenticated'])]);
World::request('GET');
$page = (new SetupbuttonField())->getInput();
check('an app whose status is refused otherwise is never shown as active: the card says it could not be read', strpos($page, 'ph-project-expired') === false
    && strpos($page, 'ph-gateway-card--ready') === false && substr_count($page, 'PLG_PCP_PAYMENTHOOD_GATEWAYS_UNREACHABLE') === 2);

World::reset();
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop F', 'f'));
$answers     = World::$http;
World::$http = static function (string $method, string $url, $body, array $headers) use ($answers) {
    return $method === 'PUT' && strpos($url, '/apps/fapp_sandbox/') !== false
        ? [400, '{"typeName":"System.ArgumentException","message":"An events address is https."}']
        : $answers($method, $url, $body, $headers);
};
start();
comeBack(['paymenthood_state' => pending()['state'], 'projectId' => PROJECT_A, 'authorizationCode' => secret('console.code.F')]);
World::request('GET');
$page = (new SetupbuttonField())->getInput();
$outputs[] = $page;
check('an app whose events the connect could not register says so on its card, and how to mend it; the other app is ready',
    strpos($page, 'ph-gateway-card--sandbox ph-gateway-card--incomplete') !== false && strpos($page, 'ph-gateway-card--live ph-gateway-card--ready') !== false
    && substr_count($page, 'ph-events-missing') === 1 && substr_count($page, 'PLG_PCP_PAYMENTHOOD_EVENTS_NOT_REGISTERED_HELP') === 1
    && substr_count($page, 'PLG_PCP_PAYMENTHOOD_EVENTS_NOT_REGISTERED<') === 1);

// Version 1.0.0 kept its connection in the settings: it means "Reconnect" too, and a connect or a disconnect takes it out.
$params100 = ['sandbox' => '0', 'order_status_success' => '5', 'project_id' => PROJECT_B, 'live_app_id' => 'oldapp',
    'live_token' => secret('old.live.v1key'), 'sandbox_app_id' => 'oldapp_sandbox', 'sandbox_token' => secret('old.sandbox.v1key')];

World::reset();
World::$row->params = json_encode($params100);
World::request('GET');
World::$httpCalls = [];
$page = (new SetupbuttonField())->getInput();
$outputs[] = $page;
check('a connection version 1.0.0 kept in the settings asks for a reconnect too, and calls nobody', strpos($page, 'PLG_PCP_PAYMENTHOOD_RECONNECT_NOTICE') !== false
    && World::$httpCalls === []);

connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
check('a connect takes 1.0.0\'s tokens out of the settings, in the UPDATE of the connection, and the settings themselves stay', stored() !== null
    && World::$row->params === '{"sandbox":"0","order_status_success":"5"}' && World::$dbWrites === ['custom_data', 'params', 'custom_data']);

World::reset();
World::$row->params = json_encode($params100);
World::request('GET');
disconnect();
check('and so does a disconnect', World::$row->params === '{"sandbox":"0","order_status_success":"5"}' && World::$row->custom_data === ''
    && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS');

World::reset();
World::request('GET');
$page = (new SetupbuttonField())->getInput();
check('a shop that is not connected gets the Connect button alone', substr_count($page, 'action=connect"') === 1
    && strpos($page, 'action=disconnect') === false && strpos($page, 'PLG_PCP_PAYMENTHOOD_CONNECTED_TO_PROJECT') === false
    && strpos($page, 'PLG_PCP_PAYMENTHOOD_RECONNECT') === false && strpos($page, ' disabled') === false && pending() === null);

World::reset();
World::$row->enabled = 0;
World::request('GET');
$page = (new SetupbuttonField())->getInput();
check('while the plugin is disabled the button is too, and the page says why', strpos($page, ' disabled>') !== false
    && strpos($page, 'PLG_PCP_PAYMENTHOOD_CONNECT_ENABLE_FIRST') !== false);

$manifest   = simplexml_load_file(__DIR__ . '/../paymenthood.xml');
$fieldNames = [];
$hidden     = 0;

foreach ($manifest->xpath('//field') as $field) {
    $fieldNames[] = (string) $field['name'];
    $hidden      += (string) $field['type'] === 'hidden' ? 1 : 0;
}

check('the settings form has no hidden field and none for a part of the connection', $hidden === 0
    && array_intersect($fieldNames, ['project_id', 'project_name', 'sandbox_app_id', 'sandbox_token', 'live_app_id', 'live_token',
        'sandbox_shop_id', 'live_shop_id', 'sandbox_webhook_secret', 'live_webhook_secret', 'sandbox_webhook_signing_secret',
        'live_webhook_signing_secret']) === []);

// ---------------------------------------------------------------------------------------------------------------------
section('A shop connected by version 1.1.0 or earlier, with v1 tokens, counts as not connected');

World::reset();
World::$row->custom_data = json_encode(['paymenthood_connection' => v1Connection()]);
World::request('GET');
check('it has no app and no key to take a payment with', invokePrivate('needsSetup') === true
    && invokePrivate('getActiveCredentials') === ['app_id' => '', 'token' => '']);

foreach (['live', 'sandbox'] as $mode) {
    World::$row->custom_data = json_encode(['paymenthood_connection' => [$mode . '_token' => secret('a.' . $mode . '.v1token')] + v2Connection('a')]);
    World::request('GET');
    check("a connection whole but for its $mode token, not one of v2 (ph_), is none either", invokePrivate('needsSetup') === true
        && ConnectionStore::load() === [] && ConnectionStore::needsReconnect() === true);
}

World::$row->custom_data = json_encode(['paymenthood_connection' => v1Connection()]);
World::request('GET');

$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer oldlivewebhooktoken';
World::$logs = [];
run('onPCPonPaymentWebhook', 'POST', [], [], $webhook);
check('its webhooks are refused, and nothing is asked of PaymentHood with its tokens', http_response_code() === 401
    && strpos(implode("\n", World::$logs), 'invalid token') !== false && World::$httpCalls === []);
unset($_SERVER['HTTP_AUTHORIZATION']);
http_response_code(200);

World::request('GET');
World::$httpCalls = [];
World::$dbWrites  = [];
$page = (new SetupbuttonField())->getInput();
$outputs[] = $page;
check('the settings page asks for a reconnect: its notice, and the one Connect button named Reconnect', strpos($page, 'PLG_PCP_PAYMENTHOOD_RECONNECT_NOTICE') !== false
    && preg_match('/&#128279;&nbsp;PLG_PCP_PAYMENTHOOD_RECONNECT\s*<\/button>/', $page) === 1 && substr_count($page, 'action=connect"') === 1
    && strpos($page, 'action=disconnect') === false && strpos($page, 'PLG_PCP_PAYMENTHOOD_CONNECTED_TO_PROJECT') === false);
check('and calls nobody, and writes nothing', World::$httpCalls === [] && World::$dbWrites === []);

[$methods, $calls] = checkoutMethodsInChild('child-checkoutmethods-v1');
check('the checkout\'s public action offers nothing, and asks nothing of PaymentHood', $methods === [] && $calls === []);

connect(PROJECT_B, projectAnswer(PROJECT_B, 'Shop B', 'b'), 'console.code.6');
check('a reconnect stores a whole v2 connection in its place, with nothing of the old one', stored() !== null
    && stored()['live_token'] === 'ph_live_b_key1' && strpos((string) World::$row->custom_data, 'v1token') === false
    && strpos((string) World::$row->custom_data, 'oldlivewebhooktoken') === false && count(callsOf('PUT')) === 2
    && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(Shop B)');

// Version 1.0.0 kept its connection in the settings: neither the plugin nor its update carries it over.
World::reset();
World::$row->params = json_encode(['sandbox' => '0', 'project_id' => PROJECT_B, 'live_app_id' => 'oldapp', 'live_token' => secret('old.live.key'),
    'sandbox_app_id' => 'oldapp_sandbox', 'sandbox_token' => secret('old.sandbox.key')]);
$paramsBefore = World::$row->params;
World::request('GET');
(new PlgPcpPaymenthoodInstallerScript())->update(null);
World::request('GET');
check('a connection version 1.0.0 kept in the settings is no connection, and neither the update nor a request writes anything',
    invokePrivate('needsSetup') === true && World::$dbWrites === [] && World::$row->custom_data === '' && World::$row->params === $paramsBefore);

// ---------------------------------------------------------------------------------------------------------------------
section('Every call to PaymentHood has its time limits');

if (defined('CURLOPT_CONNECTTIMEOUT')) {
    $unbounded = array_filter(World::$allHttpCalls, static function (array $call): bool {
        return !is_int($call['timeout']) || $call['timeout'] < 1 || $call['timeout'] > 30
            || !is_int($call['connectTimeout']) || $call['connectTimeout'] < 1 || $call['connectTimeout'] > 10;
    });
    check(sprintf('each waits 10 seconds at most to connect and 30 in all (%d calls)', count(World::$allHttpCalls)),
        $unbounded === [] && count(World::$allHttpCalls) > 50);
} else {
    echo "skip  PHP's curl is not loaded here: the connect's own time limit cannot be checked\n";
}

// A call that carries a key or the console's code (as its Bearer) goes through curl or stream alone, following no redirect:
// Joomla's socket transport would follow one with the request's headers.
$withBearer = array_values(array_filter(World::$allHttpCalls, static function (array $call): bool {
    return str_starts_with((string) ($call['headers']['Authorization'] ?? ''), 'Bearer ');
}));
$astray     = array_filter($withBearer, static function (array $call): bool {
    return !in_array($call['transport'], ['curl', 'stream'], true) || $call['followsRedirects'] !== false;
});
check(sprintf('every call that carries a key or the console\'s code (%d: the connect\'s exchange, the settings\' reads, the subscriptions, the retirements) kept to curl or stream, following no redirect',
    count($withBearer)), count($withBearer) > 50 && $astray === []);

// ---------------------------------------------------------------------------------------------------------------------
section('Nothing secret is written down');

$written = [
    'a log'                 => World::$allLogs,
    'a message'             => array_column(World::$allMessages, 'message'),
    'a page'                => $outputs,
    'the settings address'  => [settingsUrl()],
];

foreach ($written as $where => $texts) {
    $found = [];

    foreach ($texts as $text) {
        foreach (array_keys($secrets) as $value) {
            if (strpos((string) $text, (string) $value) !== false) {
                $found[] = $value;
            }
        }

        // The marks of a callback address or its query string. (A page has the buttons' own addresses, which hold neither.)
        foreach (['paymenthood_state=', 'authorizationCode=', '?option=com_ajax'] as $marker) {
            if ($where !== 'a page' && strpos((string) $text, $marker) !== false) {
                $found[] = $marker;
            }
        }
    }

    check(sprintf('%s never holds a code, a verifier, a state, a key, a webhook token or a callback address (%d texts, %d secrets)',
        $where, count($texts), count($secrets)) . ($found === [] ? '' : ': found ' . implode(', ', array_slice(array_unique($found), 0, 3))),
        $found === [] && count($texts) > 0 && count($secrets) > 20);
}

// ---------------------------------------------------------------------------------------------------------------------
// The connect names the shop's default currency, in which the console adds the Test provider to the sandbox app; a shop
// whose currency can't be read sends none, and the connect goes on.
// Phoca Cart's currencies, as far as the connect reads them; declared here, as the checkout action's child process declares
// its own
if (!class_exists('PhocacartCurrency')) {
    class PhocacartCurrency
    {
        public static string $defaultCode = '';

        public static function getDefaultCurrencyCode()
        {
            return self::$defaultCode !== '' ? self::$defaultCode : false;
        }
    }
}

foreach (['eur' => 'EUR', 'EURO' => null, '' => null] as $default => $sent) {
    PhocacartCurrency::$defaultCode = (string) $default;
    World::reset();
    start();
    parse_str((string) parse_url((string) World::$redirect, PHP_URL_QUERY), $consoleQuery);
    check(sprintf('a shop whose default currency is "%s": %s', $default, $sent === null ? 'no currency' : 'currency=' . $sent),
        ($consoleQuery['apiVersion'] ?? '') === '2' && ($consoleQuery['currency'] ?? null) === $sent);
}

// The settings' cards in the shop's currency: an app's setup is complete once a gateway of it takes the currency, as the
// checkout asks (version 2's list, with the app's own key); where none does, the card names the currency.
PhocacartCurrency::$defaultCode = 'EUR';
// prefixes no check above uses: the field keeps an app's status for the rest of the request
foreach (['eur' => true, 'eurnone' => false] as $prefix => $hasOne) {
    World::reset();
    connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop ' . strtoupper($prefix), $prefix));
    World::$http = static function (string $method, string $url) use ($hasOne) {
        if (str_contains($url, '/payment-profiles?currency=EUR')) {
            return [200, $hasOne ? '[{"profileId":"profile-1","providerType":"Test","paymentMethodType":null}]' : '[]'];
        }

        return [200, json_encode(['appId' => 'x', 'isSandbox' => false, 'isActive' => true, 'isSetupCompleted' => false])];
    };
    World::request('GET');
    World::$httpCalls = [];
    $page  = (new SetupbuttonField())->getInput();
    $lists = array_values(array_filter(callsOf('GET'), static fn (array $call): bool => str_contains($call['url'], '/payment-profiles')));
    check($hasOne ? 'an app with a gateway in the shop\'s currency is ready, as version 2\'s list with its own key tells'
        : 'an app with none in the shop\'s currency asks for its setup, naming the currency',
        count($lists) >= 2 && array_reduce($lists, static function (bool $ok, array $call) use ($prefix): bool {
            // each app's list, in the currency, with its own key (an app whose setup is incomplete is read again, as before)
            $sandbox = $call['url'] === "https://merchant-api.paymenthood.com/v2/apps/{$prefix}app_sandbox/payment-profiles?currency=EUR";
            $live    = $call['url'] === "https://merchant-api.paymenthood.com/v2/apps/{$prefix}app/payment-profiles?currency=EUR";

            return $ok && ($sandbox || $live)
                && $call['headers']['Authorization'] === ($sandbox ? "Bearer ph_sandbox_{$prefix}_key1" : "Bearer ph_live_{$prefix}_key1");
        }, true)
        && ($hasOne ? substr_count($page, 'ph-gateway-card--ready') === 2
            : substr_count($page, 'ph-gateway-card--incomplete') === 2 && substr_count($page, 'PLG_PCP_PAYMENTHOOD_GATEWAYS_NO_GATEWAY_FOR') === 2));
}

// a gateway that does not read as one makes the list unreadable, never a gateway: the cards say the apps could not be read
World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop Bad', 'eurbad'));
World::$http = static function (string $method, string $url) {
    if (str_contains($url, '/payment-profiles?currency=EUR')) {
        return [200, '[null]'];
    }

    return [200, json_encode(['appId' => 'x', 'isSandbox' => false, 'isActive' => true, 'isSetupCompleted' => false])];
};
World::request('GET');
$page = (new SetupbuttonField())->getInput();
check('a list of gateways with one that is no gateway: the cards say the apps could not be read, never ready',
    substr_count($page, 'PLG_PCP_PAYMENTHOOD_GATEWAYS_UNREACHABLE') === 2 && strpos($page, 'ph-gateway-card--ready') === false);
PhocacartCurrency::$defaultCode = '';

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";
ob_end_flush();
$finished = true;

exit($failures === 0 ? 0 : 1);
