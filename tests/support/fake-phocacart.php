<?php
// Stand-ins for the parts of Phoca Cart that the buyer's pages and the webhook touch, for the plain-PHP checks in
// tests/webhook-order-check.php: its orders (PhocacartOrderView) and their status (PhocacartOrderStatus), kept in
// memory, with a note of every order looked up and every status changed. And two things of PHP that the command line
// lacks: the body of a request (php://input) and the headers sent (header()). No Phoca Cart and no web server.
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

        /** Every lookup of an order: "common 1001", "products 1001"... */
        public static array $reads = [];

        /** Every change of an order's status: "table 1001 2", "status 1001 2", "history 1001 2" */
        public static array $statusChanges = [];

        /** Every header the plugin sent, as it sent it. */
        public static array $headers = [];

        /** The body of the request, which php://input gives while InputStream is in place. */
        public static string $body = '';

        public static function reset(): void
        {
            self::$orders        = [];
            self::$reads         = [];
            self::$statusChanges = [];
            self::$headers       = [];
            self::$body          = '';
        }

        /** Clears what was noted of a request, and keeps the orders. */
        public static function request(): void
        {
            self::$reads         = [];
            self::$statusChanges = [];
            self::$headers       = [];
        }

        /** An order waiting for its payment, of 25.00 EUR. */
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

            return ['b' => ['name_first' => 'Ann', 'name_last' => 'Buyer', 'email' => 'ann@buyer.example'], 's' => []];
        }

        public function getItemProducts($orderId)
        {
            Shop::$reads[] = 'products ' . (int) $orderId;

            return [(object) ['title' => 'A lamp', 'alias' => 'a-lamp', 'netto' => '25.00', 'quantity' => 1]];
        }

        public function getItemTotal($orderId)
        {
            Shop::$reads[] = 'total ' . (int) $orderId;

            return [(object) ['type' => 'brutto', 'amount' => '25.00', 'amount_currency' => '0']];
        }
    }

    /** Phoca Cart's status changes, noted, and kept on the order's row. */
    class PhocacartOrderStatus
    {
        public static function changeStatusInOrderTable($orderId, $statusId)
        {
            Shop::$statusChanges[] = 'table ' . (int) $orderId . ' ' . (int) $statusId;
            Shop::$orders[(int) $orderId]->status_id = (int) $statusId;

            return true;
        }

        public static function changeStatus($orderId, $statusId, $orderToken = '', $notifyUser = -1, $notifyOthers = -1, $emailSend = -1, $stockMovements = '0', $changeUserGroup = '0', $changePointsNeeded = '0', $changePointsReceived = '0')
        {
            Shop::$statusChanges[] = 'status ' . (int) $orderId . ' ' . (int) $statusId;

            return false;
        }

        public static function setHistory($orderId, $statusId, $notify, $comment)
        {
            Shop::$statusChanges[] = 'history ' . (int) $orderId . ' ' . (int) $statusId;

            return true;
        }
    }
}
