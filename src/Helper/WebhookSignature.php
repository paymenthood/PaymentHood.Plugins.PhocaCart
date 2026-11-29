<?php
/**
 * The check of a webhook's signature, as the Standard Webhooks specification has it and as Paymenthood signs every
 * webhook: the headers webhook-id, webhook-timestamp and webhook-signature, the last the HMAC-SHA256 of
 * "{id}.{timestamp}.{raw body}" keyed with the app's webhook signing secret, in base64 after "v1,".
 *
 * Pure: no I/O and no globals, and the shop's clock is passed in, so tests/webhook-order-check.php checks it
 * outside Joomla.
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Helper;

\defined('_JEXEC') or die;

use function abs;
use function base64_decode;
use function base64_encode;
use function explode;
use function hash_equals;
use function hash_hmac;
use function is_string;
use function preg_match;
use function str_repeat;
use function strcasecmp;
use function strlen;
use function strncmp;
use function strpos;
use function strtoupper;
use function strtr;
use function substr;
use function trim;

final class WebhookSignature
{
    /** How far the signed time may be from the shop's clock, either way. */
    public const TOLERANCE_SECONDS = 300;

    private const SECRET_PREFIX = 'whsec_';

    /**
     * Whether a webhook is signed with the secret: 'valid', or why not.
     *
     *  - 'missing'        a header is absent or empty
     *  - 'malformed'      the timestamp is not 1 to 12 digits, or the signature holds no "v1,<signature>" entry
     *  - 'outside_window' signed more than TOLERANCE_SECONDS away from $now, either way
     *  - 'mismatch'       no v1 entry is the signature of this id, timestamp and body with this secret
     *
     * Entries of another version are not read, and every v1 entry is compared: none is skipped once one matched.
     *
     * @param string|null $id              The webhook-id header
     * @param string|null $timestamp       The webhook-timestamp header, in Unix seconds
     * @param string|null $signature       The webhook-signature header: "v1,<base64>" entries, a space between them
     * @param string      $rawBody         The body exactly as read from php://input. JSON decoded and encoded again
     *                                     is other bytes, which match nothing.
     * @param string      $secret          The app's webhook signing secret
     * @param int         $now             The shop's clock, in Unix seconds
     * @param int|null    $clockDifference $now minus the signed time, once the timestamp could be read
     */
    public static function verify(
        ?string $id,
        ?string $timestamp,
        ?string $signature,
        string $rawBody,
        string $secret,
        int $now,
        ?int &$clockDifference = null
    ): string {
        $clockDifference = null;

        foreach ([$id, $timestamp, $signature] as $header) {
            if ($header === null || trim($header) === '') {
                return 'missing';
            }
        }

        if (preg_match('/^[0-9]{1,12}$/D', $timestamp) !== 1) {
            return 'malformed';
        }

        $presented = [];

        foreach (explode(' ', $signature) as $entry) {
            $comma = strpos($entry, ',');

            if ($comma !== false && substr($entry, 0, $comma) === 'v1' && $comma + 1 < strlen($entry)) {
                $presented[] = substr($entry, $comma + 1);
            }
        }

        if ($presented === []) {
            return 'malformed';
        }

        $clockDifference = $now - (int) $timestamp;

        if (abs($clockDifference) > self::TOLERANCE_SECONDS) {
            return 'outside_window';
        }

        // An empty secret is an empty key, with which anybody can sign.
        if ($secret === '') {
            return 'mismatch';
        }

        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $rawBody, self::key($secret), true));
        $matched  = false;

        foreach ($presented as $candidate) {
            $equal   = hash_equals($expected, $candidate);
            $matched = $matched || $equal;
        }

        return $matched ? 'valid' : 'mismatch';
    }

    /**
     * A request header by its name, in any case: from $_SERVER (where webhook-id is HTTP_WEBHOOK_ID), or else from
     * what getallheaders() gave. Null when neither has it.
     *
     * @param array<string, mixed> $server  $_SERVER
     * @param array<string, mixed> $headers What getallheaders() gave, [] where there is no such function
     */
    public static function header(string $name, array $server, array $headers): ?string
    {
        $serverName = 'HTTP_' . strtoupper(strtr($name, '-', '_'));

        if (isset($server[$serverName]) && is_string($server[$serverName]) && $server[$serverName] !== '') {
            return $server[$serverName];
        }

        foreach ($headers as $headerName => $value) {
            if (is_string($headerName) && is_string($value) && strcasecmp($headerName, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The key a secret stands for, read as the server reads it (WebhookSigningSecrets.GetStandardKey): "whsec_" taken
     * off, base64url turned into base64, padded and decoded strictly. A secret that does not decode, or gives no
     * bytes, is its own text, "whsec_" and all.
     */
    private static function key(string $secret): string
    {
        $prefixLength = strlen(self::SECRET_PREFIX);
        $encoded      = strncmp($secret, self::SECRET_PREFIX, $prefixLength) === 0 ? substr($secret, $prefixLength) : $secret;
        $encoded      = strtr($encoded, '-_', '+/');
        $encoded     .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $key          = base64_decode($encoded, true);

        return $key === false || $key === '' ? $secret : $key;
    }
}
