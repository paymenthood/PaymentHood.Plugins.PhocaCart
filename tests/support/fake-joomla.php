<?php
// Stand-ins for the parts of Joomla that the plugin touches, for the plain-PHP checks in tests/connect-check.php and
// tests/webhook-order-check.php: the application (client, user, input, session, configuration, messages, redirect), the
// database (the plugin's own row of #__extensions, kept in memory), the HTTP client, the log and the form token. No
// Joomla, no Phoca Cart, no database server and no network.
//
// They do what the real ones do only as far as the plugin uses them. What Joomla itself does with a request (com_ajax,
// its session, the Save of com_plugins) is not checked by them.

namespace PaymenthoodChecks {

    // For the command-line checks alone: these classes carry Joomla's names and must never meet the real ones.
    if (PHP_SAPI !== 'cli') {
        exit;
    }

    /** Thrown where Joomla would end the request: after a redirect, or by close(). */
    final class RequestEnded extends \Exception
    {
    }

    /** Everything the stand-ins read and record during one check. */
    final class World
    {
        public const EXTENSION_ID = 42;
        public const FORM_TOKEN   = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6';
        public const PENDING_KEY  = 'plg_pcp_paymenthood_pending_connect';

        public static string $client = 'administrator';
        public static ?\Joomla\CMS\User\User $user = null;
        public static string $method = 'GET';
        public static array $query = [];
        public static array $post = [];
        public static string $base = 'https://shop.example/administrator/';

        /** The plugin's row of #__extensions. */
        public static ?\stdClass $row = null;

        /** The columns of the row that were written, in order. */
        public static array $dbWrites = [];
        public static bool $dbFailsWrites = false;
        public static bool $dbFailsReads = false;

        /**
         * Every query the plugin set, of any table: "select #__phocacart_orders", for one; a query written out as "sql ...";
         * and "transaction start", "transaction commit" and "transaction rollback".
         */
        public static array $queries = [];

        /** Every UPDATE of another table than the plugin's row: its table and its SETs, as written. */
        public static array $tableWrites = [];

        /**
         * The tables of another extension (fake-phocacart.php's), which answer a query of theirs and take part in a
         * transaction: read(FakeQuery|string): ?object, write(FakeQuery): void, begin(), commit(), rollback().
         */
        public static ?object $tables = null;

        /** The options of the site's components (ComponentHelper::getParams), by component: ['com_phocacart' => [...]]. */
        public static array $componentParams = [];

        /** The site's configuration (configuration.php), as the application gives it: its secret, for one. */
        public static array $config = [];

        public static array $messages = [];
        public static ?string $redirect = null;
        public static bool $closed = false;
        public static array $logs = [];

        /** Every log line, every message and every call of all the checks so far: reset() keeps them. */
        public static array $allLogs = [];
        /** The priority of each of $allLogs' lines, at its index. */
        public static array $allLevels = [];
        public static array $allMessages = [];
        public static array $allHttpCalls = [];

        /** Every call the plugin made, with what the session held at that moment. */
        public static array $httpCalls = [];

        /** @var callable|null fn(string $method, string $url, ?string $body, array $headers): array{0: int, 1: string}|\Throwable */
        public static $http = null;

        /**
         * The HTTP transports the site has, in the order Joomla prefers them where a caller names none (curl first, then
         * the rest alphabetically: socket before stream).
         */
        public static array $transports = ['curl', 'socket', 'stream'];

        public static ?FakeApplication $app = null;
        public static ?FakeDatabase $db = null;
        public static ?\Joomla\CMS\Session\Session $session = null;

        /** A shop that was never connected, and an administrator who may edit plugins, signed in. */
        public static function reset(): void
        {
            self::$client        = 'administrator';
            self::$user          = self::administrator();
            self::$base          = 'https://shop.example/administrator/';
            self::$row           = (object) [
                'extension_id' => self::EXTENSION_ID,
                'enabled'      => 1,
                'params'       => '{"sandbox":"1","order_status_success":"2"}',
                'custom_data'  => '',
            ];
            self::$dbWrites      = [];
            self::$dbFailsWrites = false;
            self::$dbFailsReads  = false;
            self::$queries       = [];
            self::$tableWrites   = [];
            self::$tables        = null;
            self::$componentParams = [];
            self::$config        = [];
            self::$logs          = [];
            self::$httpCalls     = [];
            self::$http          = null;
            self::$transports    = ['curl', 'socket', 'stream'];
            self::$app           = new FakeApplication();
            self::$db            = new FakeDatabase();
            self::$session       = new \Joomla\CMS\Session\Session();
            self::request('GET');
        }

        /** The next request of the same browser: the session and the database stay, the rest starts over. */
        public static function request(string $method, array $query = [], array $post = []): void
        {
            self::$method   = $method;
            self::$query    = $query;
            self::$post     = $post;
            self::$messages = [];
            self::$redirect = null;
            self::$closed   = false;

            // The store keeps the connection for the length of a request.
            $cache = new \ReflectionProperty(\Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\ConnectionStore::class, 'connection');
            $cache->setAccessible(true);
            $cache->setValue(null, null);
        }

        public static function administrator(int $id = 7): \Joomla\CMS\User\User
        {
            $user          = new \Joomla\CMS\User\User();
            $user->id      = $id;
            $user->guest   = 0;
            $user->allowed = ['core.login.admin', 'core.manage@com_plugins', 'core.edit@com_plugins'];

            return $user;
        }

        public static function guest(): \Joomla\CMS\User\User
        {
            return new \Joomla\CMS\User\User();
        }
    }

    final class FakeApplication
    {
        public function isClient($identifier): bool
        {
            return World::$client === $identifier;
        }

        public function getIdentity()
        {
            return World::$user;
        }

        public function getInput(): FakeInput
        {
            return new FakeInput(array_merge(World::$query, World::$post));
        }

        public function getSession(): \Joomla\CMS\Session\Session
        {
            return World::$session;
        }

        public function getLanguage(): FakeLanguage
        {
            return new FakeLanguage();
        }

        public function getDocument(): FakeDocument
        {
            return new FakeDocument();
        }

        public function get($name, $default = null)
        {
            return array_key_exists($name, World::$config) ? World::$config[$name] : $default;
        }

        public function enqueueMessage($message, $type = 'message'): void
        {
            World::$messages[]    = ['type' => $type, 'message' => $message];
            World::$allMessages[] = ['type' => $type, 'message' => $message];
        }

        public function redirect($url, $status = 303): void
        {
            World::$redirect = $url;

            throw new RequestEnded('redirect');
        }

        public function close($code = 0): void
        {
            World::$closed = true;

            throw new RequestEnded('close');
        }
    }

    /** $input->get(...) reads the whole request; $input->get and $input->post are its two parts, as in Joomla. */
    final class FakeInput
    {
        private array $data;

        public function __construct(array $data)
        {
            $this->data = $data;
        }

        public function __get($name)
        {
            if ($name === 'get') {
                return new self(World::$query);
            }

            if ($name === 'post') {
                return new self(World::$post);
            }

            return null;
        }

        public function get($name, $default = null, $filter = 'cmd')
        {
            if (!array_key_exists($name, $this->data)) {
                return $default;
            }

            return self::clean($this->data[$name], strtoupper((string) $filter));
        }

        public function getCmd($name, $default = '')
        {
            return $this->get($name, $default, 'cmd');
        }

        public function getString($name, $default = '')
        {
            return $this->get($name, $default, 'string');
        }

        public function getInt($name, $default = 0)
        {
            return $this->get($name, $default, 'int');
        }

        public function getMethod(): string
        {
            return strtoupper(World::$method);
        }

        private static function clean($value, string $filter)
        {
            if ($filter === 'RAW') {
                return $value;
            }

            if (is_array($value)) {
                return array_map(static function ($item) use ($filter) {
                    return self::clean($item, $filter);
                }, $value);
            }

            switch ($filter) {
                case 'INT':
                    return (int) $value;
                case 'CMD':
                    return ltrim((string) preg_replace('/[^A-Z0-9_\.-]/i', '', (string) $value), '.');
                case 'ALNUM':
                    return (string) preg_replace('/[^A-Z0-9]/i', '', (string) $value);
                default:
                    return strip_tags((string) $value);
            }
        }
    }

    final class FakeLanguage
    {
        public function load(...$arguments): bool
        {
            return true;
        }
    }

    final class FakeDocument
    {
        public function getWebAssetManager(): self
        {
            return $this;
        }

        public function registerAndUseStyle(...$arguments): self
        {
            return $this;
        }

        public function registerAndUseScript(...$arguments): self
        {
            return $this;
        }

        public function addInlineScript(...$arguments): self
        {
            return $this;
        }
    }

    /** A cache that keeps nothing: the callback is called every time. */
    final class FakeCache
    {
        public function setCaching($enabled): void
        {
        }

        public function setLifeTime($minutes): void
        {
        }

        public function get($callback, $arguments = [], $id = false, $workarounds = false)
        {
            return $callback(...$arguments);
        }

        public function store($data, $id, $group = null): bool
        {
            return true;
        }

        public function clean($group = null, $mode = 'group'): bool
        {
            return true;
        }
    }

    /** The plugin's settings: the params column of its row, read when asked. */
    final class FakeParams
    {
        public function get($name, $default = null)
        {
            $params = json_decode((string) (World::$row->params ?? ''), true);

            return is_array($params) && array_key_exists($name, $params) ? $params[$name] : $default;
        }
    }

    /** A component's options, as ComponentHelper::getParams() gives them. */
    final class FakeRegistry
    {
        private array $values;

        public function __construct(array $values)
        {
            $this->values = $values;
        }

        public function get($name, $default = null)
        {
            return array_key_exists($name, $this->values) ? $this->values[$name] : $default;
        }
    }

    final class FakeQuery
    {
        public string $type = '';
        public array $columns = [];
        public string $table = '';
        public array $sets = [];
        public array $wheres = [];

        public function select($columns): self
        {
            $this->type    = 'select';
            $this->columns = array_merge($this->columns, (array) $columns);

            return $this;
        }

        public function from($table): self
        {
            $this->table = $table;

            return $this;
        }

        public function update($table): self
        {
            $this->type  = 'update';
            $this->table = $table;

            return $this;
        }

        public function set($set): self
        {
            $this->sets[] = $set;

            return $this;
        }

        public function where($where): self
        {
            $this->wheres[] = $where;

            return $this;
        }
    }

    /**
     * One table with one row, #__extensions with the plugin's own, and the tables World::$tables keeps (Phoca Cart's,
     * where fake-phocacart.php is loaded). A query for any other row finds nothing.
     */
    final class FakeDatabase
    {
        /** @var FakeQuery|string|null */
        private $query = null;

        public function getQuery($new = false): FakeQuery
        {
            return new FakeQuery();
        }

        /** No Phoca Cart here: the install script finds no table of it and leaves its payment method alone. */
        public function getTableList(): array
        {
            return ['jos_extensions'];
        }

        public function getPrefix(): string
        {
            return 'jos_';
        }

        public function quoteName($name)
        {
            return is_array($name) ? array_map([$this, 'quoteName'], $name) : '`' . $name . '`';
        }

        public function quote($text): string
        {
            return "'" . str_replace("'", "''", (string) $text) . "'";
        }

        public function setQuery($query): self
        {
            $this->query = $query;

            if ($query instanceof FakeQuery) {
                World::$queries[] = $query->type . ' ' . trim($query->table, '`');
            } elseif (is_string($query)) {
                World::$queries[] = 'sql ' . $query;
            }

            return $this;
        }

        public function transactionStart($asSavepoint = false): void
        {
            World::$queries[] = 'transaction start';
            World::$tables?->begin();
        }

        public function transactionCommit($toSavepoint = false): void
        {
            World::$queries[] = 'transaction commit';
            World::$tables?->commit();
        }

        public function transactionRollback($toSavepoint = false): void
        {
            World::$queries[] = 'transaction rollback';
            World::$tables?->rollback();
        }

        public function loadObject()
        {
            $query = $this->query;

            if (World::$dbFailsReads) {
                throw new \RuntimeException('The database refuses reads in this check.');
            }

            if (is_string($query) || ($query instanceof FakeQuery && $query->type === 'select' && !$this->isForThePluginRow($query))) {
                return World::$tables?->read($query);
            }

            if ($query === null || $query->type !== 'select' || !$this->isForThePluginRow($query)) {
                return null;
            }

            $object = new \stdClass();

            foreach ($query->columns as $column) {
                $name          = trim($column, '`');
                $object->$name = World::$row->$name ?? null;
            }

            return $object;
        }

        public function loadResult()
        {
            $object = $this->loadObject();

            return $object === null ? null : (array_values((array) $object)[0] ?? null);
        }

        public function execute(): bool
        {
            $query = $this->query;

            if (!$query instanceof FakeQuery || $query->type !== 'update') {
                return true;
            }

            if (World::$dbFailsWrites) {
                throw new \RuntimeException('The database refuses writes in this check.');
            }

            if (!$this->isForThePluginRow($query)) {
                World::$tableWrites[] = ['table' => trim($query->table, '`'), 'sets' => $query->sets];
                World::$tables?->write($query);

                return true;
            }

            foreach ($query->sets as $set) {
                if (preg_match('/^`(\w+)` = \'(.*)\'$/s', $set, $match) !== 1) {
                    throw new \LogicException('A SET the stand-in does not know: ' . $set);
                }

                World::$row->{$match[1]} = str_replace("''", "'", $match[2]);
                World::$dbWrites[]       = $match[1];
            }

            return true;
        }

        private function isForThePluginRow(FakeQuery $query): bool
        {
            if (World::$row === null || $query->table !== '`#__extensions`') {
                return false;
            }

            $where = implode(' AND ', $query->wheres);

            $byName = strpos($where, "`element` = 'paymenthood'") !== false
                && strpos($where, "`type` = 'plugin'") !== false
                && strpos($where, "`folder` = 'pcp'") !== false;

            return $byName || $where === '`extension_id` = ' . World::EXTENSION_ID;
        }
    }

    final class FakeHttp
    {
        /** The options HttpFactory::getHttp() was given: curl's own (transport.curl) among them. */
        private array $options;

        /** The transport Joomla chose: curl, socket or stream. */
        private string $transport;

        public function __construct(array $options = [], string $transport = 'curl')
        {
            $this->options   = $options;
            $this->transport = $transport;
        }

        /** The transport Joomla takes of $adapters (or of all it has, in its own order), as HttpFactory picks it; null for none. */
        public static function transportOf($adapters): ?string
        {
            foreach ($adapters === null ? World::$transports : (array) $adapters as $adapter) {
                if (in_array($adapter, World::$transports, true)) {
                    return $adapter;
                }
            }

            return null;
        }

        public function get($url, $headers = [], $timeout = null)
        {
            return $this->call('GET', $url, null, $headers, $timeout);
        }

        public function post($url, $data, $headers = [], $timeout = null)
        {
            return $this->call('POST', $url, $data, $headers, $timeout);
        }

        public function put($url, $data, $headers = [], $timeout = null)
        {
            return $this->call('PUT', $url, $data, $headers, $timeout);
        }

        public function delete($url, $headers = [], $timeout = null, $data = null)
        {
            return $this->call('DELETE', $url, $data, $headers, $timeout);
        }

        private function call(string $method, string $url, $body, array $headers, $timeout)
        {
            World::$httpCalls[] = [
                'method'         => $method,
                'url'            => $url,
                'body'           => $body,
                'headers'        => $headers,
                'pendingConnect' => World::$session->get(World::PENDING_KEY),
                'storedAtCall'   => World::$row->custom_data ?? null,
                // Joomla's transports wait $timeout for the connect and the whole call alike, unless curl is given its own.
                'timeout'        => $timeout,
                'connectTimeout' => defined('CURLOPT_CONNECTTIMEOUT')
                    ? ($this->options['transport.curl'][CURLOPT_CONNECTTIMEOUT] ?? $timeout)
                    : $timeout,
                'transport'      => $this->transport,
                // Curl and stream follow a redirect unless their follow_location option is false (curl's own option, where
                // given, decides for curl alone); Joomla's socket transport follows one, with the request's headers, whatever
                // it is told.
                'followsRedirects' => $this->transport === 'socket'
                    || ($this->options['follow_location'] ?? true) !== false
                    || (defined('CURLOPT_FOLLOWLOCATION') && ($this->options['transport.curl'][CURLOPT_FOLLOWLOCATION] ?? false) === true),
            ];
            World::$allHttpCalls[] = end(World::$httpCalls);

            // Among the queries too, so a check can tell a call from inside a transaction.
            World::$queries[] = 'http ' . $method . ' ' . $url;

            $answer = World::$http !== null
                ? (World::$http)($method, $url, $body, $headers)
                : new \RuntimeException('There is no network in the checks.');

            if ($answer instanceof \Throwable) {
                throw $answer;
            }

            return (object) ['code' => $answer[0], 'body' => $answer[1], 'headers' => []];
        }
    }
}

namespace Joomla\CMS {

    use PaymenthoodChecks\World;

    class Factory
    {
        public static function getApplication()
        {
            return World::$app;
        }

        public static function getDbo()
        {
            return World::$db;
        }

        public static function getSession()
        {
            return World::$session;
        }

        public static function getLanguage()
        {
            return new \PaymenthoodChecks\FakeLanguage();
        }

        public static function getDocument()
        {
            return new \PaymenthoodChecks\FakeDocument();
        }

        public static function getCache($group = '', $handler = 'callback', $storage = null)
        {
            return new \PaymenthoodChecks\FakeCache();
        }
    }
}

namespace Joomla\CMS\Component {

    use PaymenthoodChecks\World;

    class ComponentHelper
    {
        public static function getParams($option, $strict = false)
        {
            return new \PaymenthoodChecks\FakeRegistry(World::$componentParams[$option] ?? []);
        }
    }
}

namespace Joomla\CMS\User {

    class User
    {
        public $id = 0;
        public $guest = 1;

        /** @var string[] "action" or "action@asset" */
        public $allowed = [];

        public function authorise($action, $assetname = null)
        {
            return in_array($action . ($assetname !== null ? '@' . $assetname : ''), $this->allowed, true);
        }
    }
}

namespace Joomla\CMS\Session {

    use PaymenthoodChecks\World;

    /**
     * The session's data, and the form token that Joomla checks statically. A namespace given to get() or set() goes
     * before the name, as Joomla 4 does with it: Phoca Cart's own data is "phocaCart.infodata", for one.
     */
    class Session
    {
        private $data = [];

        public function get($name, $default = null, $namespace = '')
        {
            return $this->data[self::named($name, $namespace)] ?? $default;
        }

        public function set($name, $value = null, $namespace = '')
        {
            $name              = self::named($name, $namespace);
            $old               = $this->data[$name] ?? null;
            $this->data[$name] = $value;

            return $old;
        }

        /** Everything the session holds, by name: what a check compares before and after a request. */
        public function all(): array
        {
            return $this->data;
        }

        private static function named($name, $namespace): string
        {
            return (string) $namespace !== '' ? $namespace . '.' . $name : (string) $name;
        }

        public function has($name)
        {
            return isset($this->data[$name]);
        }

        public function remove($name)
        {
            $old = $this->data[$name] ?? null;
            unset($this->data[$name]);

            return $old;
        }

        public static function getFormToken($forceNew = false)
        {
            return World::FORM_TOKEN;
        }

        public static function checkToken($method = 'post')
        {
            return (bool) World::$app->getInput()->$method->get(World::FORM_TOKEN, '', 'alnum');
        }
    }
}

namespace Joomla\CMS\Uri {

    use PaymenthoodChecks\World;

    class Uri
    {
        public static function base($pathonly = false)
        {
            return $pathonly ? '/administrator' : World::$base;
        }

        public static function root($pathonly = false, $path = null)
        {
            return $pathonly ? '' : (string) preg_replace('#administrator/$#', '', World::$base);
        }
    }
}

namespace Joomla\CMS\Language {

    /** A text is its key, with what was put into it: a check then tells which message it was. */
    class Text
    {
        public static function _($string, ...$arguments)
        {
            return $string;
        }

        public static function sprintf($string, ...$arguments)
        {
            return $string . '(' . implode(', ', $arguments) . ')';
        }
    }
}

namespace Joomla\CMS\Log {

    use PaymenthoodChecks\World;

    class Log
    {
        public const ALL     = 30719;
        public const ERROR   = 8;
        public const WARNING = 16;
        public const INFO    = 64;

        public static function addLogger(...$arguments): void
        {
        }

        public static function add($entry, $priority = self::INFO, $category = '', $date = null, array $context = []): void
        {
            World::$logs[]      = (string) $entry;
            World::$allLogs[]   = (string) $entry;
            World::$allLevels[] = (int) $priority;
        }
    }
}

namespace Joomla\CMS\Http {

    /** Joomla's: the first transport of $adapters the site has (all it has, where none are named), or none. */
    class HttpFactory
    {
        public static function getHttp($options = [], $adapters = null)
        {
            $driver = self::getAvailableDriver($options, $adapters);

            if ($driver === false) {
                throw new \RuntimeException('No transport driver available.');
            }

            return $driver;
        }

        public static function getAvailableDriver($options = [], $default = null)
        {
            $transport = \PaymenthoodChecks\FakeHttp::transportOf($default);

            return $transport === null ? false : new \PaymenthoodChecks\FakeHttp(is_array($options) ? $options : [], $transport);
        }
    }
}

namespace Joomla\CMS\Plugin {

    class CMSPlugin
    {
        public $params;

        public function __construct()
        {
            $this->params = new \PaymenthoodChecks\FakeParams();
        }

        public function loadLanguage($extension = '', $basePath = '')
        {
            return true;
        }
    }
}

namespace Joomla\CMS\Form {

    class FormField
    {
    }
}

namespace Joomla\CMS\Installer {

    class InstallerScript
    {
    }
}

namespace Joomla\CMS\Layout {

    class FileLayout
    {
        private $file;

        public function __construct($layoutId, $basePath = null)
        {
            $this->file = $basePath . '/' . str_replace('.', '/', $layoutId) . '.php';
        }

        public function render($displayData = [])
        {
            ob_start();
            include $this->file;

            return (string) ob_get_clean();
        }
    }
}

namespace Joomla\Event {

    interface SubscriberInterface
    {
        public static function getSubscribedEvents(): array;
    }

    class Event
    {
        private $name;
        private $arguments;

        public function __construct($name, array $arguments = [])
        {
            $this->name      = $name;
            $this->arguments = $arguments;
        }

        public function getArgument($name, $default = null)
        {
            return $this->arguments[$name] ?? $default;
        }

        public function setArgument($name, $value)
        {
            $this->arguments[$name] = $value;

            return $this;
        }
    }
}
