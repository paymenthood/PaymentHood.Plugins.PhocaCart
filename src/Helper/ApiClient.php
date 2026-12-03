<?php
/**
 * The plugin's calls to PaymentHood: JSON both ways, a key as Bearer where one is given, and a time limit on each, so a
 * PaymentHood that does not answer never holds a buyer's page or the administrator's for long: 10 seconds to connect and
 * 30 in all, or less where the caller asks for less.
 *
 * A refusal of the merchant API v2 is a problem (RFC 9457): its status and its code tell what happened, and its detail is
 * for the log. The console API's refusals are its own JSON, which the log takes the same way.
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Http\HttpFactory;

use function defined;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function min;
use function preg_replace;
use function str_replace;
use function strtolower;

final class ApiClient
{
    public const CONNECT_TIMEOUT = 10;
    public const TIMEOUT         = 30;

    /**
     * One call: [its HTTP status, its body as decoded JSON, null where it has none]. A body given goes as JSON, where an
     * object stays one: (object) [] is {}. Throws \RuntimeException when no answer came.
     *
     * @param  mixed $body
     * @return array{0: int, 1: mixed}
     */
    public static function send(string $method, string $url, string $key = '', $body = null, int $timeout = self::TIMEOUT): array
    {
        $headers = ['Accept' => 'application/json'];
        $payload = '';

        if ($key !== '') {
            $headers['Authorization'] = 'Bearer ' . $key;
        }

        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload                 = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        // Joomla's transports take one timeout, for the connect and the whole call alike: curl is given the connect's apart.
        $http = HttpFactory::getHttp(
            defined('CURLOPT_CONNECTTIMEOUT') ? ['transport.curl' => [CURLOPT_CONNECTTIMEOUT => min(self::CONNECT_TIMEOUT, $timeout)]] : []
        );

        $response = match ($method) {
            'GET'  => $http->get($url, $headers, $timeout),
            'POST' => $http->post($url, $payload, $headers, $timeout),
            'PUT'  => $http->put($url, $payload, $headers, $timeout),
        };

        return [(int) $response->code, json_decode((string) $response->body, true)];
    }

    /** A v2 problem's code, or '' where the answer has none. */
    public static function problemCode($answer): string
    {
        return is_array($answer) && is_string($answer['code'] ?? null) ? $answer['code'] : '';
    }

    /** Whether a refusal is for an app that takes no payment now, its project unpaid or closed (the code appInactive). */
    public static function isAppInactive(int $status, $answer): bool
    {
        return $status >= 400 && self::problemCode($answer) === 'appInactive';
    }

    /**
     * What the log may say of an answer: its status, and of a refusal its code, detail, type, message and trace id, with the
     * secrets given cut out, as a detail may quote what was sent (a return address with its proof). Never the body itself.
     */
    public static function describe(int $status, $answer, array $secrets = []): string
    {
        $text = 'HTTP=' . $status;

        if (!is_array($answer)) {
            return $text;
        }

        foreach ($answer as $name => $value) {
            if (is_string($name) && is_string($value) && $value !== ''
                && in_array(strtolower($name), ['code', 'detail', 'typename', 'message', 'traceid'], true)) {
                $text .= ' ' . $name . '=' . self::redact($value, $secrets);
            }
        }

        return $text;
    }

    /** $text on one line, with every one of $secrets cut out. */
    public static function redact(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            if (is_string($secret) && $secret !== '') {
                $text = str_replace($secret, '[removed]', $text);
            }
        }

        return (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
    }
}
