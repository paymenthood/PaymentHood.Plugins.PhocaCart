<?php
/**
 * The proof that an address naming an order came from that order's buyer.
 *
 * Phoca Cart has no proof of its own for an order named in an address, so the plugin makes one: the HMAC-SHA256 of
 * "paymenthood-order|<order id>|<order token>" keyed with Joomla's site secret, in hex. Only the shop can make it,
 * as the site secret never leaves configuration.php, and it is one order's alone, as that order's own token is in
 * it. Every address the plugin makes for the buyer carries it, and a page that takes an order from its address acts
 * for that order only with it.
 *
 * Pure: no I/O and no globals, so tests/webhook-order-check.php checks it outside Joomla.
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Helper;

\defined('_JEXEC') or die;

use function hash_equals;
use function hash_hmac;
use function is_string;

final class OrderProof
{
    /**
     * The proof for an order, or '' when there is nothing to make it with: no order, an order without its token,
     * or a site without its secret. Made of less, it would be a proof that someone else could make too.
     */
    public static function make(int $orderId, string $orderToken, string $siteSecret): string
    {
        if ($orderId < 1 || $orderToken === '' || $siteSecret === '') {
            return '';
        }

        return hash_hmac('sha256', 'paymenthood-order|' . $orderId . '|' . $orderToken, $siteSecret);
    }

    /**
     * Whether what an address carries is the order's proof: 'valid', or why not.
     *
     *  - 'no_site_secret' the site has no secret, so no proof is ever valid
     *  - 'missing'        the address carries no proof, or not as text
     *  - 'no_order_token' the order has no token to check a proof with
     *  - 'wrong'          the address carries a proof, and it is not this order's
     *
     * @param mixed $presented What the address carries, as the request gave it
     */
    public static function check(int $orderId, string $orderToken, string $siteSecret, $presented): string
    {
        if ($siteSecret === '') {
            return 'no_site_secret';
        }

        if (!is_string($presented) || $presented === '') {
            return 'missing';
        }

        if ($orderToken === '') {
            return 'no_order_token';
        }

        $expected = self::make($orderId, $orderToken, $siteSecret);

        return $expected !== '' && hash_equals($expected, $presented) ? 'valid' : 'wrong';
    }
}
