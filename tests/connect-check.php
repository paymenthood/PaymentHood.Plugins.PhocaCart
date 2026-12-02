<?php
// Plain-PHP checks for connecting the shop to a Paymenthood project: who may start, complete and remove a connection,
// what is stored and when, and what never reaches a log, a message or the settings page. No Joomla needed:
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
require __DIR__ . '/../src/Helper/AssetVersion.php';
require __DIR__ . '/../src/Helper/ConnectionStore.php';
require __DIR__ . '/../src/Helper/WebhookSignature.php';
require __DIR__ . '/../src/Extension/Paymenthood.php';
require __DIR__ . '/../src/Field/SetupbuttonField.php';
require __DIR__ . '/../script.php';

const CONNECT_QUERY = ['option' => 'com_ajax', 'group' => 'pcp', 'plugin' => 'paymenthoodphocacart', 'format' => 'raw'];
const PUBLIC_QUERY  = ['option' => 'com_ajax', 'group' => 'pcp', 'plugin' => 'paymenthood', 'format' => 'raw'];
const PROJECT_A     = '5f0c9a1e-2b3c-4d5e-8f90-a1b2c3d4e5f6';
const PROJECT_B     = '0a1b2c3d-4e5f-4a6b-9c8d-7e6f5a4b3c2d';

// The public checkout action ends with exit, so it runs in a process of its own (see the end of this file).
if (($argv[1] ?? '') === 'child-checkoutmethods') {
    World::reset();
    World::$client = 'site';
    World::$user   = World::guest();
    World::$row->custom_data = json_encode(['paymenthood_connection' => [
        'project_id'     => PROJECT_A,
        'live_app_id'    => 'liveapp',
        'live_token'     => 'live.key',
        'sandbox_app_id' => 'sandboxapp',
        'sandbox_token'  => 'sandbox.key',
    ]]);
    World::$http = static function (string $method, string $url, $body, array $headers): array {
        return [200, json_encode([['checkoutMethod' => 'CreditCard', 'askedAt' => $url, 'askedWith' => $headers['Authorization'] ?? '']])];
    };
    World::request('GET', PUBLIC_QUERY + ['shop' => 'phocacart', 'action' => 'checkoutmethods']);
    (new Paymenthood())->onAjaxPaymenthood(new Event('onAjaxPaymenthood'));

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
    return run('onAjaxPaymenthoodPhocacart', $method, CONNECT_QUERY + ['action' => 'connect'] + $query, $post ?? [World::FORM_TOKEN => '1']);
}

function comeBack(array $query, string $method = 'GET'): string
{
    return run('onAjaxPaymenthoodPhocacart', $method, CONNECT_QUERY + ['action' => 'connectreturn'] + $query);
}

function disconnect(?array $post = null): string
{
    return run('onAjaxPaymenthoodPhocacart', 'POST', CONNECT_QUERY + ['action' => 'disconnect'], $post ?? [World::FORM_TOKEN => '1']);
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

/** The answer of POST /api/projects/{id}/connections for a project whose apps and keys begin with $prefix. */
function projectAnswer(string $projectId, string $name, string $prefix, int $issue = 1): string
{
    return json_encode([
        'projectId'   => $projectId,
        'projectName' => $name,
        'apps'        => [
            [
                'appId'                => $prefix . 'app',
                'authorizationCode'    => secret($prefix . '.live.key' . $issue),
                'webhookSigningSecret' => secret('whsec_' . $prefix . '_live'),
                'isSandbox'            => false,
            ],
            [
                'appId'                => $prefix . 'app_sandbox',
                'authorizationCode'    => secret($prefix . '.sandbox.key' . $issue),
                'webhookSigningSecret' => secret('whsec_' . $prefix . '_sandbox'),
                'isSandbox'            => true,
            ],
        ],
    ]);
}

/** Paymenthood's side: the project API answers $code and $body; an app's PATCH answers $patchCode. */
function paymenthoodAnswers(int $code, string $body, int $patchCode = 200): void
{
    World::$http = static function (string $method, string $url) use ($code, $body, $patchCode) {
        if ($method === 'POST' && substr($url, -12) === '/connections') {
            return [$code, $body];
        }

        if ($method === 'PATCH') {
            return [$patchCode, ''];
        }

        return [200, '{"isConnectFirstGateway":true,"isActive":true}'];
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

function invokePrivate(string $method)
{
    $reflection = new ReflectionMethod(Paymenthood::class, $method);
    $reflection->setAccessible(true);

    return $reflection->invoke(new Paymenthood());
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
$patches    = callsOf('PATCH');

check('the server is called once, at the project\'s connections', count($post) === 1
    && $post[0]['url'] === 'https://console-api.paymenthood.com/api/projects/' . PROJECT_A . '/connections');
check('with the code as the bearer token and JSON both ways', count($post) === 1
    && ($post[0]['headers']['Authorization'] ?? '') === 'Bearer console.code.A'
    && ($post[0]['headers']['Content-Type'] ?? '') === 'application/json'
    && ($post[0]['headers']['Accept'] ?? '') === 'application/json');
check('and the verifier of this connect in its body', count($post) === 1
    && json_decode((string) $post[0]['body'], true) === ['codeVerifier' => $pending['code_verifier']]);
check('the pending connect was gone before the server was called', count($post) === 1 && $post[0]['pendingConnect'] === null
    && pending() === null);
check('the whole answer is stored, and nothing else of a connection', $connection !== null
    && $connection['project_id'] === PROJECT_A && $connection['project_name'] === 'Shop <A>'
    && $connection['live_app_id'] === 'aapp' && $connection['live_token'] === 'a.live.key1'
    && $connection['live_webhook_signing_secret'] === 'whsec_a_live'
    && $connection['sandbox_app_id'] === 'aapp_sandbox' && $connection['sandbox_token'] === 'a.sandbox.key1'
    && $connection['sandbox_webhook_signing_secret'] === 'whsec_a_sandbox' && count($connection) === 10);
check('each app gets a webhook token of its own, 32 random bytes in hex', $connection !== null
    && preg_match('/^[0-9a-f]{64}$/D', $connection['live_webhook_secret']) === 1
    && preg_match('/^[0-9a-f]{64}$/D', $connection['sandbox_webhook_secret']) === 1
    && $connection['live_webhook_secret'] !== $connection['sandbox_webhook_secret']);
check('each app is told its webhook token, with its own key', count($patches) === 2
    && $patches[0]['url'] === 'https://console-api.paymenthood.com/api/apps/aapp'
    && $patches[0]['headers']['Authorization'] === 'Bearer a.live.key1'
    && json_decode((string) $patches[0]['body'], true) === [
        'webhookAuthorizationHeaderScheme'    => ['value' => 'Bearer'],
        'webhookAuthorizationHeaderParameter' => ['value' => $connection['live_webhook_secret']],
    ]
    && $patches[1]['url'] === 'https://console-api.paymenthood.com/api/apps/aapp_sandbox'
    && $patches[1]['headers']['Authorization'] === 'Bearer a.sandbox.key1'
    && json_decode((string) $patches[1]['body'], true)['webhookAuthorizationHeaderParameter']['value'] === $connection['sandbox_webhook_secret']);
check('the apps are told only after the connection is stored', array_search('PATCH', array_column(World::$httpCalls, 'method'), true) === 1
    && World::$dbWrites === ['custom_data']);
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
    && World::$dbWrites === ['custom_data']);

World::reset();
connect(PROJECT_A, json_encode(['projectId' => strtoupper(PROJECT_A), 'projectName' => '', 'apps' => json_decode(projectAnswer(PROJECT_A, '', 'a'), true)['apps']]));
check('a project without a name is named by its id', stored() !== null && stored()['project_name'] === ''
    && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(' . strtoupper(PROJECT_A) . ')');

// ---------------------------------------------------------------------------------------------------------------------
section('A connect that fails after the server was asked: nothing is stored, and what was stored before stays');

$apps = json_decode(projectAnswer(PROJECT_B, 'Shop B', 'b'), true)['apps'];

$refusals = [
    'the code has run out (401)'            => [401, '', 'PLG_PCP_PAYMENTHOOD_CONNECT_CODE_EXPIRED'],
    'the code is not this connect\'s (403)' => [403, '', 'PLG_PCP_PAYMENTHOOD_CONNECT_REFUSED'],
    'the project is closed (400)'           => [400, '{"typeName":"PaymentHood.Services.Exceptions.ProjectClosedException","message":"closed"}', 'PLG_PCP_PAYMENTHOOD_CONNECT_PROJECT_CLOSED'],
    'another 400'                           => [400, '{"typeName":"ArgumentException"}', 'PLG_PCP_PAYMENTHOOD_CONNECT_API_ERROR(400)'],
    'a server error (500)'                  => [500, 'oops', 'PLG_PCP_PAYMENTHOOD_CONNECT_API_ERROR(500)'],
    'an answer that is not JSON'            => [200, 'OK', 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an answer for another project'         => [200, projectAnswer(PROJECT_A, 'Shop A', 'b'), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an answer without the project id'      => [200, json_encode(['projectName' => 'Shop B', 'apps' => $apps]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an answer with one app'                => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [$apps[0]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an answer with two live apps'          => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [$apps[0], $apps[0]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an answer with three apps'             => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [$apps[0], $apps[1], $apps[1]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an app without an id'                  => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [['appId' => ''] + $apps[0], $apps[1]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'an app without a key'                  => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [$apps[0], array_diff_key($apps[1], ['authorizationCode' => 1])]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
    'a key with a line break'               => [200, json_encode(['projectId' => PROJECT_B, 'projectName' => 'Shop B', 'apps' => [['authorizationCode' => "key\r\nX: 1"] + $apps[0], $apps[1]]]), 'PLG_PCP_PAYMENTHOOD_CONNECT_INVALID_RESPONSE'],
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
    check("$what: nothing is stored and no app is told", World::$row->custom_data === $before && World::$dbWrites === []
        && count(World::$httpCalls) === 1 && pending() === null);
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
check('the database refuses the write: the message says so, and no app is told', messageKeys() === 'error:PLG_PCP_PAYMENTHOOD_CONNECT_SAVE_ERROR'
    && World::$row->custom_data === $before && callsOf('PATCH') === []);

World::reset();
paymenthoodAnswers(200, projectAnswer(PROJECT_A, 'Shop A', 'a'), 500);
start();
comeBack(['paymenthood_state' => pending()['state'], 'projectId' => PROJECT_A, 'authorizationCode' => secret('console.code.A')]);
check('an app that cannot be told its webhook token: connected, with a warning', stored() !== null
    && messageKeys() === 'warning:PLG_PCP_PAYMENTHOOD_CONNECT_WEBHOOK_WARNING(PLG_PCP_PAYMENTHOOD_MODE_LIVE, PLG_PCP_PAYMENTHOOD_MODE_SANDBOX)'
        . ' | message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(Shop A)');

// ---------------------------------------------------------------------------------------------------------------------
section('Connecting again, and connecting to another project');

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a', 1));
$first = stored();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A renamed', 'a', 2), 'console.code.2');
$again   = stored();
$patches = callsOf('PATCH');
check('the same project again is connected, not skipped: its new keys and name are stored', $again !== null
    && $again['live_token'] === 'a.live.key2' && $again['sandbox_token'] === 'a.sandbox.key2' && $again['project_name'] === 'Shop A renamed');
check('its apps keep their webhook tokens, and are told them again with the new keys', $again !== null
    && $again['live_webhook_secret'] === $first['live_webhook_secret'] && $again['sandbox_webhook_secret'] === $first['sandbox_webhook_secret']
    && count($patches) === 2 && $patches[0]['headers']['Authorization'] === 'Bearer a.live.key2'
    && json_decode((string) $patches[0]['body'], true)['webhookAuthorizationHeaderParameter']['value'] === $first['live_webhook_secret']);
check('and the message names no project that was replaced', messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(Shop A renamed)');

connect(PROJECT_B, projectAnswer(PROJECT_B, 'Shop B', 'b'), 'console.code.3');
$other   = stored();
$patches = callsOf('PATCH');
check('another project replaces the connection whole', $other !== null && $other['project_id'] === PROJECT_B
    && $other['live_app_id'] === 'bapp' && $other['sandbox_app_id'] === 'bapp_sandbox' && $other['live_token'] === 'b.live.key1');
check('its apps get new webhook tokens, never those of the project before', $other !== null
    && !in_array($other['live_webhook_secret'], [$first['live_webhook_secret'], $first['sandbox_webhook_secret']], true)
    && !in_array($other['sandbox_webhook_secret'], [$first['live_webhook_secret'], $first['sandbox_webhook_secret']], true)
    && json_decode((string) $patches[0]['body'], true)['webhookAuthorizationHeaderParameter']['value'] === $other['live_webhook_secret']);

$leftovers = array_filter(array_merge(array_values($first), array_values($again)), static function (string $value): bool {
    return $value !== '' && strpos((string) World::$row->custom_data, $value) !== false;
});
check('nothing of the project before is left beside it', $leftovers === []);
check('and the message says which project it replaced', messageKeys()
    === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(Shop B) PLG_PCP_PAYMENTHOOD_CONNECT_REPLACED(Shop A renamed)');

// ---------------------------------------------------------------------------------------------------------------------
section('Disconnecting');

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
$first = stored();
start();
World::$httpCalls = [];
disconnect([]);
check('without the form token nothing is removed', stored() === $first && messageKeys() === 'error:JINVALID_TOKEN');

disconnect();
check('with it the whole connection is removed, and a connect on its way ends', World::$row->custom_data === ''
    && pending() === null && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_DISCONNECT_SUCCESS' && World::$redirect === settingsUrl());
check('the settings are not written and nobody is called', World::$row->params === '{"sandbox":"1","order_status_success":"2"}'
    && World::$httpCalls === []);
World::request('GET');
check('the plugin then has no app and no key to take a payment with', invokePrivate('needsSetup') === true
    && invokePrivate('getActiveCredentials') === ['app_id' => '', 'token' => '']);

connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'), 'console.code.4');
check('connecting after a disconnect makes new webhook tokens', stored() !== null
    && stored()['live_webhook_secret'] !== $first['live_webhook_secret']);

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

        $output = run('onAjaxPaymenthood', 'GET', PUBLIC_QUERY + $extra + [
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
section('Payments and webhooks use the stored connection');

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
$connection = stored();
World::request('GET');
check('sandbox mode takes the sandbox app and its key', invokePrivate('getActiveCredentials') === ['app_id' => 'aapp_sandbox', 'token' => 'a.sandbox.key1']
    && invokePrivate('needsSetup') === false);
World::$row->params = '{"sandbox":"0"}';
World::request('GET');
check('live mode takes the live app and its key', invokePrivate('getActiveCredentials') === ['app_id' => 'aapp', 'token' => 'a.live.key1']);

$webhook = ['eventData' => ['pluginname' => 'paymenthood'], 'paymentId' => 1];
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $connection['live_webhook_secret'];
World::$logs = [];
run('onPCPonPaymentWebhook', 'POST', [], [], $webhook);
check('a webhook with the live app\'s token passes the token check in live mode, to the check of its signature next',
    strpos(implode("\n", World::$logs), 'invalid token') === false
    && strpos(implode("\n", World::$logs), 'invalid signature (missing)') !== false);

$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $connection['sandbox_webhook_secret'];
World::$logs = [];
run('onPCPonPaymentWebhook', 'POST', [], [], $webhook);
check('one with the sandbox app\'s token does not', strpos(implode("\n", World::$logs), 'invalid token') !== false);

// What a Save of the settings does to the row: params becomes the form's own fields, and nothing else of it stays.
World::$row->params = '{"sandbox":"0","order_status_success":"2","order_status_pending":"1","order_status_failed":"3","order_status_cancelled":"3"}';
World::request('GET');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $connection['live_webhook_secret'];
World::$logs = [];
run('onPCPonPaymentWebhook', 'POST', [], [], $webhook);
check('after a Save of the settings the keys and the webhook tokens are all there', ConnectionStore::load() === $connection
    && strpos(implode("\n", World::$logs), 'invalid token') === false);
unset($_SERVER['HTTP_AUTHORIZATION']);

$childOutput = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' child-checkoutmethods');
$methods     = json_decode($childOutput, true);
check('the checkout\'s public action still answers, with the stored sandbox app and key', is_array($methods)
    && ($methods[0]['checkoutMethod'] ?? '') === 'CreditCard'
    && ($methods[0]['askedAt'] ?? '') === 'https://console-api.paymenthood.com/api/apps/sandboxapp/payment-profiles/payment-checkout-methods'
    && ($methods[0]['askedWith'] ?? '') === 'Bearer sandbox.key');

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

check('it says which project the shop is connected to, the name escaped', strpos($page, 'PLG_PCP_PAYMENTHOOD_CONNECTED_TO_PROJECT') !== false
    && strpos($page, 'Shop &lt;b&gt;A&lt;/b&gt;') !== false && strpos($page, 'Shop <b>A</b>') === false);
check('with the project id and both app ids as text', strpos($page, '<dd>' . PROJECT_A . '</dd>') !== false
    && strpos($page, '<dd>aapp</dd>') !== false && strpos($page, '<dd>aapp_sandbox</dd>') !== false);
check('with a button for another project and one to disconnect, which post with the form token', substr_count($page, 'action=connect"') === 1
    && substr_count($page, 'action=disconnect"') === 1 && substr_count($page, 'data-ph-token="' . World::FORM_TOKEN . '"') === 2
    && strpos($page, 'PLG_PCP_PAYMENTHOOD_CONNECT_ANOTHER') !== false && strpos($page, 'PLG_PCP_PAYMENTHOOD_DISCONNECT_CONFIRM') !== false);
check('with the links to both apps at the console', strpos($page, 'href="https://console.paymenthood.com/aapp"') !== false
    && strpos($page, 'href="https://console.paymenthood.com/aapp_sandbox"') !== false);
check('it has no field at all, hidden or not', stripos($page, '<input') === false && stripos($page, 'type="hidden"') === false
    && stripos($page, '<form') === false && stripos($page, 'type="submit"') === false);
check('showing it starts no connect, stores nothing and only reads the apps\' status', pending() === null && World::$dbWrites === []
    && callsOf('POST') === [] && callsOf('PATCH') === [] && count(callsOf('GET')) === 2);

World::reset();
World::request('GET');
$page = (new SetupbuttonField())->getInput();
check('a shop that is not connected gets the Connect button alone', substr_count($page, 'action=connect"') === 1
    && strpos($page, 'action=disconnect') === false && strpos($page, 'PLG_PCP_PAYMENTHOOD_CONNECTED_TO_PROJECT') === false
    && strpos($page, ' disabled') === false && pending() === null);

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
        'sandbox_webhook_secret', 'live_webhook_secret', 'sandbox_webhook_signing_secret', 'live_webhook_signing_secret']) === []);

// ---------------------------------------------------------------------------------------------------------------------
section('An update of the plugin: a connection that an earlier version kept in the settings');

$oldConnection = [
    'project_id'             => PROJECT_B,
    'sandbox_app_id'         => 'oldapp_sandbox',
    'sandbox_token'          => secret('old.sandbox.key'),
    'live_app_id'            => 'oldapp',
    'live_token'             => secret('old.live.key'),
    'sandbox_webhook_secret' => secret('oldsandboxwebhooktoken'),
    'live_webhook_secret'    => secret('oldlivewebhooktoken'),
];
$settings     = ['sandbox' => '0', 'order_status_success' => '5'];
$settingsJson = '{"sandbox":"0","order_status_success":"5"}';
$carriedOver  = [
    'project_id'                     => PROJECT_B,
    'project_name'                   => '',
    'live_app_id'                    => 'oldapp',
    'live_token'                     => 'old.live.key',
    'live_webhook_signing_secret'    => '',
    'live_webhook_secret'            => 'oldlivewebhooktoken',
    'sandbox_app_id'                 => 'oldapp_sandbox',
    'sandbox_token'                  => 'old.sandbox.key',
    'sandbox_webhook_signing_secret' => '',
    'sandbox_webhook_secret'         => 'oldsandboxwebhooktoken',
];

/** A shop as an earlier version left it: its settings, and among them what that version kept of a connection. */
function updatedShop(array $settings, array $kept): void
{
    World::reset();
    World::$row->params = json_encode($settings + $kept);
    World::request('GET');
}

// The first request after the update is a buyer's, on the public site.
updatedShop($settings, $oldConnection);
World::$client = 'site';
World::$user   = World::guest();
check('the first request after the update finds the shop connected, with its own app and key', invokePrivate('getActiveCredentials')
    === ['app_id' => 'oldapp', 'token' => 'old.live.key']);
check('the whole connection is in its new place, its project name empty', stored() == $carriedOver && count(stored()) === 10);
check('the old values left the settings only after that, and the settings themselves stayed', World::$dbWrites === ['custom_data', 'params']
    && World::$row->params === $settingsJson);

World::$dbWrites = [];
World::request('GET');
check('the next request writes nothing', invokePrivate('needsSetup') === false && World::$dbWrites === []);

$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer oldlivewebhooktoken';
World::$logs = [];
run('onPCPonPaymentWebhook', 'POST', [], [], $webhook);
check('its webhooks pass the token check as before the update, and the log says their signatures are not checked',
    strpos(implode("\n", World::$logs), 'invalid token') === false
    && strpos(implode("\n", World::$logs), 'its signature is not checked') !== false
    && strpos(implode("\n", World::$logs), 'empty body') !== false);
unset($_SERVER['HTTP_AUTHORIZATION']);

// The first request after the update is the administrator's, who opens the settings.
updatedShop($settings + ['merchant_id' => 'a-setting-of-a-still-older-version'], $oldConnection);
$page = (new SetupbuttonField())->getInput();
$outputs[] = $page;
check('the settings page shows it by its project id alone, as its name is not known', strpos($page, 'PLG_PCP_PAYMENTHOOD_CONNECTED_TO_PROJECT <strong>'
    . PROJECT_B . '</strong>') !== false && strpos($page, '<dd>' . PROJECT_B . '</dd>') !== false && strpos($page, '<dd>oldapp</dd>') !== false);
check('and the page neither keeps the old values in the settings nor puts them back', stored() == $carriedOver && World::$row->params === $settingsJson);

connect(PROJECT_B, projectAnswer(PROJECT_B, 'Shop B', 'old'), 'console.code.5');
check('connecting it again keeps the webhook tokens its apps already send, and learns its name', stored() !== null
    && stored()['live_webhook_secret'] === 'oldlivewebhooktoken' && stored()['sandbox_webhook_secret'] === 'oldsandboxwebhooktoken'
    && stored()['project_name'] === 'Shop B' && stored()['live_token'] === 'old.live.key1');

updatedShop($settings, array_diff_key($oldConnection, ['sandbox_webhook_secret' => 1, 'live_webhook_secret' => 1]));
check('a connection whose webhook tokens a Save had dropped is carried over without them', invokePrivate('needsSetup') === false
    && stored() == ['live_webhook_secret' => '', 'sandbox_webhook_secret' => ''] + $carriedOver);
connect(PROJECT_B, projectAnswer(PROJECT_B, 'Shop B', 'old'), 'console.code.6');
check('connecting it again then gives its apps webhook tokens', stored() !== null
    && preg_match('/^[0-9a-f]{64}$/D', stored()['live_webhook_secret']) === 1 && preg_match('/^[0-9a-f]{64}$/D', stored()['sandbox_webhook_secret']) === 1);

foreach ([
    'no project id'        => array_diff_key($oldConnection, ['project_id' => 1]),
    'a key missing'        => array_diff_key($oldConnection, ['live_token' => 1]),
    'an empty app id'      => ['sandbox_app_id' => ''] + $oldConnection,
    'the project id alone' => ['project_id' => PROJECT_B],
] as $what => $kept) {
    updatedShop($settings, $kept);
    check("a part of a connection ($what) is not carried over but removed, and the settings stay", invokePrivate('needsSetup') === true
        && World::$row->custom_data === '' && World::$dbWrites === ['params'] && World::$row->params === $settingsJson);
}

updatedShop($settings, ['project_id' => '', 'sandbox_app_id' => '', 'sandbox_token' => '', 'live_app_id' => '', 'live_token' => '']);
check('a shop that was never connected loses the empty values, without a word in the log', invokePrivate('needsSetup') === true
    && World::$row->params === $settingsJson && World::$logs === []);

updatedShop($settings, $oldConnection);
$paramsBefore = World::$row->params;
World::$dbFailsWrites = true;
check('while the database refuses the write, the shop works from the old values, which stay where they are', invokePrivate('getActiveCredentials')
    === ['app_id' => 'oldapp', 'token' => 'old.live.key'] && World::$row->params === $paramsBefore && World::$row->custom_data === '');
World::$dbFailsWrites = false;
World::request('GET');
check('and the connection is carried over once the database takes it', invokePrivate('needsSetup') === false && stored() == $carriedOver
    && World::$row->params === $settingsJson);

World::reset();
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'));
$current = World::$row->custom_data;
World::$row->params = json_encode($settings + $oldConnection);
World::$dbWrites    = [];
World::request('GET');
check('old values beside a connection in the new place are removed, and that connection stays', invokePrivate('getActiveCredentials')['app_id'] === 'aapp'
    && World::$row->custom_data === $current && World::$dbWrites === ['params'] && World::$row->params === $settingsJson);

updatedShop($settings, $oldConnection);
disconnect();
World::request('GET');
check('a disconnect right after the update removes it for good: the old values do not bring it back', invokePrivate('needsSetup') === true
    && World::$row->custom_data === '' && World::$row->params === $settingsJson);

updatedShop($settings, $oldConnection);
connect(PROJECT_A, projectAnswer(PROJECT_A, 'Shop A', 'a'), 'console.code.7');
check('a connect to another project right after the update replaces it whole', stored() !== null && stored()['project_id'] === PROJECT_A
    && strpos(World::$row->custom_data, 'oldapp') === false && strpos(World::$row->custom_data, 'oldlivewebhooktoken') === false
    && World::$row->params === $settingsJson
    && messageKeys() === 'message:PLG_PCP_PAYMENTHOOD_CONNECT_SUCCESS(Shop A) PLG_PCP_PAYMENTHOOD_CONNECT_REPLACED(' . PROJECT_B . ')');

updatedShop($settings, $oldConnection);
(new PlgPcpPaymenthoodInstallerScript())->update(null);
check('the update itself carries it over, before any request reaches the plugin', stored() == $carriedOver && World::$row->params === $settingsJson
    && World::$dbWrites === ['custom_data', 'params']);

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

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";
ob_end_flush();
$finished = true;

exit($failures === 0 ? 0 : 1);
