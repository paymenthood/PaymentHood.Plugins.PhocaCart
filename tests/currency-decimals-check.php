<?php
// Plain-PHP checks of CurrencyDecimals: each currency's decimals (its ISO 4217 minor unit, as PaymentHood's own table has
// them), an amount of the shop written in them as the merchant API v2 takes it, and one v2 writes read back. No Joomla
// needed:
//   php tests/currency-decimals-check.php
// Exits 1 when an expectation fails.
//
// PaymentHood refuses an amount written with more decimals than its currency has ("1234.00" of JPY), so every amount the
// plugin sends is written in its currency's decimals, and a fraction the currency can't hold (a yen fraction) is sent as
// it is, to be refused, never rounded into another amount than the order's.

use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\CurrencyDecimals;

// A check for the command line, and nothing a web server should answer with. (The plugin's zip leaves tests/ out.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

define('_JEXEC', 1);

require __DIR__ . '/../src/Helper/CurrencyDecimals.php';

$failures = 0;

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

function expect(string $name, $expected, $actual): void
{
    check($name . ($actual === $expected ? '' : ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')'), $actual === $expected);
}

echo "\nThe decimals of a currency\n";

foreach (['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'] as $code) {
    expect("$code has none", 0, CurrencyDecimals::of($code));
}

foreach (['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'] as $code) {
    expect("$code has three", 3, CurrencyDecimals::of($code));
}

foreach (['CLF', 'UYW'] as $code) {
    expect("$code has four", 4, CurrencyDecimals::of($code));
}

foreach (['USD', 'EUR', 'GBP', 'CHF', 'IRR', 'XYZ', ''] as $code) {
    expect("'$code' has two, as every other code", 2, CurrencyDecimals::of($code));
}

expect('a code is read in any case, its spaces trimmed', 0, CurrencyDecimals::of(' jpy '));

echo "\nAn amount of the shop, as v2 takes it\n";

expect('1234.00 of JPY is "1234"', '1234', CurrencyDecimals::format(1234.00, 'JPY'));
expect('12.5 of USD is "12.50"', '12.50', CurrencyDecimals::format(12.5, 'USD'));
expect('12 of USD is "12.00"', '12.00', CurrencyDecimals::format(12.0, 'USD'));
expect('1.5 of KWD is "1.500"', '1.500', CurrencyDecimals::format(1.5, 'KWD'));
expect('1.234 of KWD is "1.234", its third decimal kept', '1.234', CurrencyDecimals::format(1.234, 'KWD'));
expect('0.5 of CLF is "0.5000"', '0.5000', CurrencyDecimals::format(0.5, 'CLF'));
expect('a float\'s noise is no fraction: 1233.9999999999998 of JPY is "1234"', '1234', CurrencyDecimals::format(1233.9999999999998, 'JPY'));
expect('nor is 0.1 + 0.2 of USD more than "0.30"', '0.30', CurrencyDecimals::format(0.1 + 0.2, 'USD'));
expect('a yen fraction is rounded once, half up, as Phoca Cart shows it: 1234.56 is "1235"', '1235', CurrencyDecimals::format(1234.56, 'JPY'));
expect('and 1234.49999 is "1234"', '1234', CurrencyDecimals::format(1234.49999, 'JPY'));
expect('a third decimal of USD too: 12.505 is "12.51", as two decimals were before yen', '12.51', CurrencyDecimals::format(12.505, 'USD'));
expect('999.995 of USD carries: "1000.00"', '1000.00', CurrencyDecimals::format(999.995, 'USD'));
expect('rounded once, never first to other decimals: 1.4999999994 of JPY is "1"', '1', CurrencyDecimals::format(1.4999999994, 'JPY'));
expect('a large amount has no float\'s noise: 100000000.01 of USD is "100000000.01"', '100000000.01', CurrencyDecimals::format(100000000.01, 'USD'));
expect('a large amount is written in full', '123456789.00', CurrencyDecimals::format(123456789.0, 'EUR'));

echo "\nAn amount v2 writes, read back\n";

expect('"1234" of JPY is 1234', '1234', CurrencyDecimals::read('1234', 'JPY'));
expect('"12.50" of USD is 12.50', '12.50', CurrencyDecimals::read('12.50', 'USD'));
expect('"12.5" of USD is 12.50', '12.50', CurrencyDecimals::read('12.5', 'USD'));
expect('"25" of EUR is 25.00', '25.00', CurrencyDecimals::read('25', 'EUR'));
expect('"1.5" of KWD is 1.500', '1.500', CurrencyDecimals::read('1.5', 'KWD'));
expect('"1234.0" of JPY is 1234: a zero is no fraction', '1234', CurrencyDecimals::read('1234.0', 'JPY'));
expect('"007.50" of USD is 7.50', '7.50', CurrencyDecimals::read('007.50', 'USD'));
expect('"0.00" of EUR is 0.00', '0.00', CurrencyDecimals::read('0.00', 'EUR'));

foreach ([
    'a yen fraction'                  => ['1234.5', 'JPY'],
    'a third decimal of USD'          => ['12.505', 'USD'],
    'a negative amount'               => ['-1.00', 'EUR'],
    'a comma'                         => ['25,00', 'EUR'],
    'an exponent'                     => ['1e3', 'EUR'],
    'spaces'                          => [' 25.00', 'EUR'],
    'a point with no decimals'        => ['25.', 'EUR'],
    'no whole part'                   => ['.50', 'EUR'],
    'more than 30 digits'             => [str_repeat('9', 31), 'EUR'],
    'a number, not a string'          => [25, 'EUR'],
    'nothing'                         => [null, 'EUR'],
] as $what => [$value, $currency]) {
    expect("$what is not read", null, CurrencyDecimals::read($value, $currency));
}

echo "\nTwo amounts compared, as numbers\n";

expect('"1234" is "1234"', 0, CurrencyDecimals::compare('1234', '1234'));
expect('"1233" is less than "1234"', -1, CurrencyDecimals::compare('1233', '1234'));
expect('"25.50" is more than "25.00"', 1, CurrencyDecimals::compare('25.50', '25.00'));
expect('"100.00" is more than "99.99"', 1, CurrencyDecimals::compare('100.00', '99.99'));
expect('"1234" is less than "1234.56"', -1, CurrencyDecimals::compare('1234', '1234.56'));
expect('"0.00" is "0"', 0, CurrencyDecimals::compare('0.00', '0'));
expect('"0.01" is more than "0"', 1, CurrencyDecimals::compare('0.01', '0'));
expect('beyond what an int holds too', -1, CurrencyDecimals::compare(str_repeat('9', 29) . '8.00', str_repeat('9', 30) . '.00'));

echo "\nAn amount on a page\n";

expect('"1234" is "1,234"', '1,234', CurrencyDecimals::display('1234'));
expect('"1234567.50" is "1,234,567.50"', '1,234,567.50', CurrencyDecimals::display('1234567.50'));
expect('"123.450" is "123.450"', '123.450', CurrencyDecimals::display('123.450'));
expect('"0.50" is "0.50"', '0.50', CurrencyDecimals::display('0.50'));

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";

exit($failures === 0 ? 0 : 1);
