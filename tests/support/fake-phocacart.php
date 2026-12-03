<?php
// Stand-ins for the parts of Phoca Cart that the buyer's pages and the webhook touch, for the plain-PHP checks in
// tests/webhook-order-check.php: its orders (PhocacartOrderView, and #__phocacart_orders as the database gives it, a lock
// of a row included) and their status (PhocacartOrderStatus), kept in memory, with a note of every order looked up and
// every status changed; its payment methods (#__phocacart_payment_methods); and a transaction, whose rollback takes back
// what it changed of them. And two things of PHP that the command line lacks: the body of a request (php://input) and the
// headers sent (header()). No Phoca Cart and no web server.
//
// Load it after fake-joomla.php, and before the plugin.

namespace PaymenthoodChecks {

    // For the command-line checks alone: these classes carry Phoca Cart's names and must never meet the real ones.
    if (PHP_SAPI !== 'cli') {
        exit;
    }

    /** The shop's orders, and what the plugin did with them and with the response during one check. */
    final class Shop
    {
        /** @var array<int, \stdClass> The rows of #__phocacart_orders, by id */
        public static array $orders = [];

        /** @var array<int, string> #__phocacart_payment_methods: each method's plugin name, by its id */
        public static array $paymentMethods = [];

        /** @var callable|null What another request does the moment an order's row is locked (its status changed, say). */
        public static $onLock = null;

        /** @var array<int, array> An order's products (getItemProducts) where it has its own, by id: else one lamp of 25.00. */
        public static array $products = [];

        /** @var array<int, array> An order's totals (getItemTotal) where it has its own, by id: else a brutto row of 25.00. */
        public static array $totals = [];

        /** What Phoca Cart's changeStatus writes into the order's params_payment of its own, where it is set. */
        public static array $phocaParams = [];

        /** Every lookup of an order: "common 1001", "products 1001", "lock 1001"... */
        public static array $reads = [];

        /** Every change of an order's status: "table 1001 2", "status 1001 2", "history 1001 2". */
        public static array $statusChanges = [];

        /** Every write of an order, in order: its status changes, as above, and the note of its payment ("note 1001"). */
        public static array $writes = [];

        /** The comment of every history entry, in order. */
        public static array $history = [];

        /** The billing address every order has (getItemBaS). */
        public static array $billing = [];

        /** Phoca Cart's steps that fail, once each: 'changeStatus', 'setHistory'. */
        public static array $failing = [];

        /** Every header the plugin sent, as it sent it. */
        public static array $headers = [];

        /** The body of the request, which php://input gives while InputStream is in place. */
        public static string $body = '';

        public static function reset(): void
        {
            self::$orders         = [];
            self::$paymentMethods = [3 => 'paymenthood', 4 => 'cod'];
            self::$onLock         = null;
            self::$products       = [];
            self::$totals         = [];
            self::$phocaParams    = [];
            self::$reads          = [];
            self::$statusChanges  = [];
            self::$writes         = [];
            self::$history        = [];
            self::$billing        = ['name_first' => 'Ann', 'name_last' => 'Buyer', 'email' => 'ann@buyer.example'];
            self::$failing        = [];
            self::$headers        = [];
            self::$body           = '';

            World::$tables          = new ShopTables();
            World::$componentParams = ['com_phocacart' => ['default_order_status' => 1]];
        }

        /** Clears what was noted of a request, and keeps the orders. */
        public static function request(): void
        {
            self::$reads         = [];
            self::$statusChanges = [];
            self::$writes        = [];
            self::$history       = [];
            self::$headers       = [];
        }

        /** An order waiting for its payment, of 25.00 EUR, paid with the payment method 3 (this plugin's). */
        public static function addOrder(int $id, string $token, int $userId = 0): \stdClass
        {
            return self::$orders[$id] = (object) [
                'id'                     => $id,
                'order_token'            => $token,
                'order_number'           => 'PH-' . $id,
                'user_id'                => $userId,
                'status_id'              => 1,
                'payment_id'             => 3,
                'shipping_id'            => 0,
                'currency_code'          => 'EUR',
                'currency_exchange_rate' => 1,
                'date'                   => '2026-11-28 10:00:00',
                'params_shipping'        => '',
                'params_payment'         => '',
            ];
        }

        /** What the order's params_payment holds, decoded. */
        public static function paymentParams(int $id): array
        {
            $params = json_decode((string) (self::$orders[$id]->params_payment ?? ''), true);

            return is_array($params) ? $params : [];
        }

        /** The Location the plugin sent the browser to, or null. */
        public static function location(): ?string
        {
            foreach (array_reverse(self::$headers) as $header) {
                if (stripos($header, 'Location: ') === 0) {
                    return substr($header, 10);
                }
            }

            return null;
        }

        /** Throws where the step was set to fail, once. */
        public static function step(string $name): void
        {
            if (in_array($name, self::$failing, true)) {
                self::$failing = array_values(array_diff(self::$failing, [$name]));

                throw new \RuntimeException('Phoca Cart\'s ' . $name . ' fails in this check.');
            }
        }
    }

    /** #__phocacart_orders and #__phocacart_payment_methods as the database gives them, and a transaction over Shop. */
    final class ShopTables
    {
        private ?array $snapshot = null;

        /** @param FakeQuery|string $query */
        public function read($query): ?object
        {
            if (is_string($query)) {
                // The plugin's lock of an order's row: SELECT * FROM #__phocacart_orders WHERE id = N FOR UPDATE.
                if (preg_match('/^SELECT \* FROM `#__phocacart_orders` WHERE `id` = (\d+) FOR UPDATE$/', $query, $match) !== 1) {
                    throw new \LogicException('A query the stand-in does not know: ' . $query);
                }

                Shop::$reads[] = 'lock ' . $match[1];

                // What another request did meanwhile, which the lock is the first to see.
                if (Shop::$onLock !== null) {
                    (Shop::$onLock)((int) $match[1]);
                    Shop::$onLock = null;
                }

                return isset(Shop::$orders[(int) $match[1]]) ? clone Shop::$orders[(int) $match[1]] : null;
            }

            $table = trim($query->table, '`');
            $where = implode(' AND ', $query->wheres);

            if ($table === '#__phocacart_payment_methods' && preg_match('/^`id` = (\d+)$/', $where, $match) === 1) {
                $method = Shop::$paymentMethods[(int) $match[1]] ?? null;

                return $method === null ? null : (object) ['method' => $method];
            }

            // An order's columns, as they are now: the plugin reads its params_payment again before it writes it.
            if ($table === '#__phocacart_orders' && preg_match('/^`id` = (\d+)$/', $where, $match) === 1 && isset(Shop::$orders[(int) $match[1]])) {
                Shop::$reads[] = 'columns ' . $match[1];
                $row           = new \stdClass();

                foreach ($query->columns as $column) {
                    $name       = trim($column, '`');
                    $row->$name = Shop::$orders[(int) $match[1]]->$name ?? null;
                }

                return $row;
            }

            return null;
        }

        /** An UPDATE of an order's params_payment: the one the plugin writes. */
        public function write(FakeQuery $query): void
        {
            $where = implode(' AND ', $query->wheres);

            if (trim($query->table, '`') !== '#__phocacart_orders' || preg_match('/^`id` = (\d+)$/', $where, $match) !== 1) {
                throw new \LogicException('An UPDATE the stand-in does not know: ' . $query->table . ' ' . $where);
            }

            foreach ($query->sets as $set) {
                if (preg_match('/^`params_payment` = \'(.*)\'$/s', $set, $value) !== 1) {
                    throw new \LogicException('A SET the stand-in does not know: ' . $set);
                }

                if (isset(Shop::$orders[(int) $match[1]])) {
                    Shop::$orders[(int) $match[1]]->params_payment = str_replace("''", "'", $value[1]);
                    Shop::$writes[] = 'note ' . (int) $match[1];
                }
            }
        }

        public function begin(): void
        {
            $orders = [];

            foreach (Shop::$orders as $id => $order) {
                $orders[$id] = clone $order;
            }

            $this->snapshot = [$orders, Shop::$statusChanges, Shop::$writes, Shop::$history];
        }

        public function commit(): void
        {
            $this->snapshot = null;
        }

        /** What the transaction changed is taken back: the orders, their status changes, their writes and their history. */
        public function rollback(): void
        {
            if ($this->snapshot !== null) {
                [Shop::$orders, Shop::$statusChanges, Shop::$writes, Shop::$history] = $this->snapshot;
                $this->snapshot = null;
            }
        }
    }

    /** php://input, giving Shop::$body. In place for one request at a time: it answers no other php:// stream. */
    final class InputStream
    {
        /** @var resource|null */
        public $context;

        private int $position = 0;

        public static function install(string $body): void
        {
            Shop::$body = $body;
            stream_wrapper_unregister('php');
            stream_wrapper_register('php', self::class);
        }

        public static function remove(): void
        {
            stream_wrapper_restore('php');
        }

        public function stream_open($path, $mode, $options, &$openedPath): bool
        {
            return $path === 'php://input';
        }

        public function stream_read($count)
        {
            $chunk           = (string) substr(Shop::$body, $this->position, $count);
            $this->position += strlen($chunk);

            return $chunk;
        }

        public function stream_eof(): bool
        {
            return $this->position >= strlen(Shop::$body);
        }

        public function stream_stat(): array
        {
            return [];
        }
    }
}

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Extension {

    // The plugin calls header() by its short name, which PHP looks for in the plugin's namespace first: this one notes
    // the header, which the command line itself does not keep, and sends it on.
    function header(string $header, bool $replace = true, int $responseCode = 0): void
    {
        \PaymenthoodChecks\Shop::$headers[] = $header;
        \header($header, $replace, $responseCode);
    }
}

namespace {

    use PaymenthoodChecks\Shop;

    /** An order's parts, as Phoca Cart gives them: its row, its addresses, its products and its totals. */
    class PhocacartOrderView
    {
        public function getItemCommon($orderId)
        {
            Shop::$reads[] = 'common ' . (int) $orderId;

            return isset(Shop::$orders[(int) $orderId]) ? clone Shop::$orders[(int) $orderId] : false;
        }

        public function getItemBaS($orderId, $billing = 0)
        {
            Shop::$reads[] = 'bas ' . (int) $orderId;

            return ['b' => Shop::$billing, 's' => []];
        }

        public function getItemProducts($orderId)
        {
            Shop::$reads[] = 'products ' . (int) $orderId;

            return Shop::$products[(int) $orderId] ?? [(object) ['title' => 'A lamp', 'alias' => 'a-lamp', 'netto' => '25.00', 'quantity' => 1]];
        }

        public function getItemTotal($orderId)
        {
            Shop::$reads[] = 'total ' . (int) $orderId;

            return Shop::$totals[(int) $orderId] ?? [(object) ['type' => 'brutto', 'amount' => '25.00', 'amount_currency' => '0']];
        }
    }

    /**
     * Phoca Cart's status changes, noted, and kept on the order's row: each step may be set to fail (Shop::$failing), and
     * changeStatus writes the order's params_payment of its own where Shop::$phocaParams says so.
     */
    class PhocacartOrderStatus
    {
        public static function changeStatusInOrderTable($orderId, $statusId)
        {
            Shop::$statusChanges[] = Shop::$writes[] = 'table ' . (int) $orderId . ' ' . (int) $statusId;
            Shop::$orders[(int) $orderId]->status_id = (int) $statusId;

            return true;
        }

        public static function changeStatus($orderId, $statusId, $orderToken = '', $notifyUser = -1, $notifyOthers = -1, $emailSend = -1, $stockMovements = '0', $changeUserGroup = '0', $changePointsNeeded = '0', $changePointsReceived = '0')
        {
            Shop::step('changeStatus');
            Shop::$statusChanges[] = Shop::$writes[] = 'status ' . (int) $orderId . ' ' . (int) $statusId;

            if (Shop::$phocaParams !== []) {
                Shop::$orders[(int) $orderId]->params_payment = json_encode(Shop::$phocaParams + Shop::paymentParams((int) $orderId));
            }

            return false;
        }

        public static function setHistory($orderId, $statusId, $notify, $comment)
        {
            Shop::step('setHistory');
            Shop::$statusChanges[] = Shop::$writes[] = 'history ' . (int) $orderId . ' ' . (int) $statusId;
            Shop::$history[]       = (string) $comment;

            return true;
        }
    }

    /** Phoca Cart's currency of the visitor's cart (its session's): EUR in these checks. */
    class PhocacartCurrency
    {
        public static function getCurrency($id = 0, $orderId = 0)
        {
            return (object) ['id' => 1, 'code' => 'EUR'];
        }
    }
}
