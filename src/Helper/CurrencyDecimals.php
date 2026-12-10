<?php
/**
 * How many decimals each currency has (its ISO 4217 minor unit: JPY none, USD two, KWD three), and an amount written in
 * them as PaymentHood's merchant API v2 takes and writes one: a decimal string of the currency's decimals ("1234" of JPY,
 * "12.50" of USD). The table mirrors PaymentHood's own (CurrencyMinorUnits), so the plugin sends what PaymentHood takes.
 *
 * Pure: no I/O and no globals, so tests/currency-decimals-check.php checks it outside Joomla.
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Helper;

\defined('_JEXEC') or die;

use function chunk_split;
use function explode;
use function is_string;
use function ltrim;
use function max;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_pad;
use function stripos;
use function strcmp;
use function strlen;
use function strrev;
use function strtoupper;
use function substr;
use function substr_replace;
use function trim;

final class CurrencyDecimals
{
    // ISO 4217's currencies whose minor unit is not two decimals; every other currency has two
    private const NOT_TWO = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'PYG' => 0,
        'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
        'CLF' => 4, 'UYW' => 4,
    ];

    /** The decimals of a currency's ISO 4217 code, in any case ("jpy" too). */
    public static function of(string $currency): int
    {
        return self::NOT_TWO[strtoupper(trim($currency))] ?? 2;
    }

    /**
     * An amount of the shop (a float, as Phoca Cart keeps it) as v2 takes it: rounded once, half up, to its currency's
     * decimals, as Phoca Cart shows the buyer the total ("1234" of JPY, "12.50" of USD; a yen fraction a tax left, 1234.56,
     * is "1235", and 12.505 dollars "12.51", as two decimals were before yen). The float is read at its 15 significant
     * digits, which a double holds exactly, so its noise (1233.9999999999998) is none and a large amount has none either.
     */
    public static function format(float $amount, string $currency): string
    {
        $decimals = self::of($currency);
        $text     = sprintf('%.15G', $amount);

        // Past 15 digits, or below 0.0001, a double writes an exponent: its fixed form, to more decimals than any currency has.
        if (stripos($text, 'E') !== false) {
            $text = rtrim(rtrim(sprintf('%.10F', $amount), '0'), '.');
        }

        $negative           = $text[0] === '-';
        [$whole, $fraction] = explode('.', ltrim($text, '-')) + [1 => ''];
        $digits             = $whole . str_pad(substr($fraction, 0, $decimals), $decimals, '0');

        if (strlen($fraction) > $decimals && $fraction[$decimals] >= '5') {
            $i = strlen($digits) - 1;

            while ($i >= 0 && $digits[$i] === '9') {
                $digits[$i] = '0';
                $i--;
            }

            $digits = $i < 0 ? '1' . $digits : substr_replace($digits, (string) ((int) $digits[$i] + 1), $i, 1);
        }

        $digits = str_pad(ltrim($digits, '0'), $decimals + 1, '0', STR_PAD_LEFT);
        $text   = $decimals === 0 ? $digits : substr($digits, 0, -$decimals) . '.' . substr($digits, -$decimals);

        return $negative && trim($digits, '0') !== '' ? '-' . $text : $text;
    }

    /**
     * An amount as v2 writes it (a decimal string, "1234" of JPY, "12.50" of USD), in its currency's decimals, or null where
     * it is no decimal string or has more decimals than its currency (which PaymentHood never writes).
     */
    public static function read($value, string $currency): ?string
    {
        if (!is_string($value) || preg_match('/^([0-9]{1,30})(?:\.([0-9]{1,30}))?$/D', $value, $match) !== 1) {
            return null;
        }

        $whole    = ltrim($match[1], '0');
        $fraction = rtrim($match[2] ?? '', '0');
        $decimals = self::of($currency);

        return strlen($fraction) > $decimals ? null : self::written($whole !== '' ? $whole : '0', $fraction, $decimals);
    }

    /** How two amounts of format() or read() compare, as numbers (-1, 0 or 1): "25.5" is more than "25.00". */
    public static function compare(string $a, string $b): int
    {
        [$aWhole, $aFraction] = explode('.', $a) + [1 => ''];
        [$bWhole, $bFraction] = explode('.', $b) + [1 => ''];

        $length = max(strlen($aFraction), strlen($bFraction));
        $aDigits = ltrim($aWhole . str_pad($aFraction, $length, '0'), '0');
        $bDigits = ltrim($bWhole . str_pad($bFraction, $length, '0'), '0');

        return strlen($aDigits) !== strlen($bDigits) ? strlen($aDigits) <=> strlen($bDigits) : strcmp($aDigits, $bDigits) <=> 0;
    }

    /** An amount of format() or read() as a page shows it: its thousands grouped, its decimals as they are ("1,234.50"). */
    public static function display(string $amount): string
    {
        [$whole, $fraction] = explode('.', $amount) + [1 => ''];
        $grouped = strrev(rtrim(chunk_split(strrev($whole), 3, ','), ','));

        return $fraction === '' ? $grouped : $grouped . '.' . $fraction;
    }

    /** A whole part and a fraction (its trailing zeros gone) written in $decimals: padded to them, never cut. */
    private static function written(string $whole, string $fraction, int $decimals): string
    {
        $fraction = strlen($fraction) < $decimals ? str_pad($fraction, $decimals, '0') : $fraction;

        return $fraction === '' ? $whole : $whole . '.' . $fraction;
    }
}
