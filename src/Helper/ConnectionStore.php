<?php
/**
 * Where the shop's connection to a PaymentHood project is kept.
 *
 * The connection is the project id and name and, for each of the project's two apps (live and sandbox), the app's id, the
 * shop the store joined in it, the shop's key of the merchant API v2, the shop's webhook signing secret and the store's own
 * webhook token. It is one JSON object in the `custom_data` column of the plugin's own row in #__extensions, and never in
 * the plugin's params, because Joomla's settings form is bound to params and saves params:
 *
 *  - nothing of the connection can be in the admin page, not even as a hidden field, as the form never sees it;
 *  - a Save of the settings writes the form's own fields only, so it can drop neither a key nor a webhook token;
 *  - one UPDATE writes or removes the whole connection, never a part of it.
 *
 * A connection made by an earlier version holds tokens of the merchant API v1, which this version does not call, in
 * custom_data (1.1.0) or in params (1.0.0): it is no connection (load() gives none), the settings page asks for a new
 * connect (needsReconnect()), and a connect or a disconnect takes 1.0.0's tokens out of params.
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;

use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function str_starts_with;

final class ConnectionStore
{
    /** The connection's key inside custom_data. */
    private const DATA_KEY = 'paymenthood_connection';

    /** How every key of the merchant API v2 begins (ph_live_..., ph_sandbox_...); a v1 token does not. */
    private const KEY_PREFIX = 'ph_';

    /** Without every one of these there is no connection. */
    private const REQUIRED_FIELDS = [
        'project_id',
        'live_app_id',
        'live_shop_id',
        'live_token',
        'live_webhook_signing_secret',
        'live_webhook_secret',
        'sandbox_app_id',
        'sandbox_shop_id',
        'sandbox_token',
        'sandbox_webhook_signing_secret',
        'sandbox_webhook_secret',
    ];

    /**
     * The site's own address (site_url) is the one the connect stored, from the administrator's own request; an app's
     * {mode}_events_subscribed is '1' once its shop's events address is registered.
     */
    private const OPTIONAL_FIELDS = [
        'project_name',
        'site_url',
        'live_events_subscribed',
        'sandbox_events_subscribed',
    ];

    /** What version 1.0.0 kept of a connection in the plugin's params, its v1 tokens among them. */
    private const LEGACY_PARAMS = [
        'project_id',
        'live_app_id',
        'live_token',
        'live_webhook_secret',
        'sandbox_app_id',
        'sandbox_token',
        'sandbox_webhook_secret',
    ];

    /** What clearIfStill() did: removed the connection, kept a newer one, or could not write. */
    public const CLEARED      = 1;
    public const KEPT_NEWER   = 2;
    public const CLEAR_FAILED = 0;

    /** The fields that tell one connection from another: a connection saved since has other keys or apps. */
    private const IDENTITY_FIELDS = ['live_app_id', 'live_token', 'sandbox_app_id', 'sandbox_token'];

    /** @var array<string, string>|null Request-scope copy of the stored connection */
    private static ?array $connection = null;

    /**
     * The stored connection, every field a string, or [] when the shop is not connected, or is by an earlier version.
     * Where the database cannot be read, [] (and tried again with the next call), or with $strict a \RuntimeException:
     * a webhook must not take a failure for a shop that is not connected.
     *
     * @return array<string, string>
     */
    public static function load(bool $strict = false): array
    {
        if (self::$connection !== null) {
            return self::$connection;
        }

        try {
            $row = self::readPluginRow();
        } catch (\Exception $e) {
            if ($strict) {
                throw new \RuntimeException('The stored connection could not be read: ' . $e->getMessage(), 0, $e);
            }

            return [];
        }

        return self::$connection = self::complete($row ? self::storedIn($row) : null);
    }

    /**
     * Whether a connection of an earlier version is stored, which this version cannot use: v1 tokens in custom_data, or
     * in the params where version 1.0.0 kept them.
     */
    public static function needsReconnect(): bool
    {
        if (self::load() !== []) {
            return false;
        }

        $row = self::getPluginRow();

        if (!$row) {
            return false;
        }

        $stored = self::storedIn($row);

        return (is_array($stored) && $stored !== []) || self::legacyParams($row) !== [];
    }

    /**
     * Stores a whole connection in place of the one stored before.
     * Returns false, and stores nothing, when a required field is missing or the row cannot be written.
     */
    public static function save(array $connection): bool
    {
        $connection = self::complete($connection);

        return $connection !== [] && self::write($connection);
    }

    /**
     * What custom_data holds of a connection now, whole or not, read past the request's copy: each of its fields that is a
     * string, [] where it holds none or cannot be read. load() then gives the whole connection of this same read.
     *
     * @return array<string, string>
     */
    public static function snapshot(): array
    {
        try {
            $row = self::readPluginRow();
        } catch (\Exception $e) {
            return [];
        }

        $stored           = $row ? self::storedIn($row) : null;
        self::$connection = self::complete($stored);

        return is_array($stored) ? array_filter($stored, 'is_string') : [];
    }

    /**
     * Removes the stored connection where it is still the one $snapshot read: read again here, past the request's copy, a
     * connection saved since (other keys or apps) is kept. One that is gone meanwhile is removed again, which changes nothing.
     *
     * @param  array<string, string> $snapshot What snapshot() read
     * @return int self::CLEARED, self::KEPT_NEWER or self::CLEAR_FAILED
     */
    public static function clearIfStill(array $snapshot): int
    {
        $now = self::snapshot();

        if (($now['live_token'] ?? '') !== '' || ($now['sandbox_token'] ?? '') !== '') {
            foreach (self::IDENTITY_FIELDS as $field) {
                if (($now[$field] ?? '') !== ($snapshot[$field] ?? '')) {
                    return self::KEPT_NEWER;
                }
            }
        }

        return self::write(null) ? self::CLEARED : self::CLEAR_FAILED;
    }

    /**
     * The plugin's own row in #__extensions (extension_id, enabled, params, custom_data),
     * found by the plugin's name and never by an id taken from a request. Null where it cannot be read.
     */
    public static function getPluginRow(): ?object
    {
        try {
            return self::readPluginRow();
        } catch (\Exception $e) {
            return null;
        }
    }

    /** The plugin's own row, or null where there is none: a database that fails throws. */
    private static function readPluginRow(): ?object
    {
        $db    = Factory::getDbo();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['extension_id', 'enabled', 'params', 'custom_data']))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('paymenthood'))
            ->where($db->quoteName('type')    . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder')  . ' = ' . $db->quote('pcp'));
        $db->setQuery($query);

        return $db->loadObject() ?: null;
    }

    /** What custom_data holds of a connection, whole or not, or null. */
    private static function storedIn(object $row): ?array
    {
        $data = json_decode((string) ($row->custom_data ?? ''), true);

        return is_array($data) && is_array($data[self::DATA_KEY] ?? null) ? $data[self::DATA_KEY] : null;
    }

    /** What version 1.0.0 left of a connection in the plugin's params: its values that are there. */
    private static function legacyParams(object $row): array
    {
        $params = json_decode((string) ($row->params ?? ''), true);

        return is_array($params)
            ? array_filter(array_intersect_key($params, array_flip(self::LEGACY_PARAMS)), static fn ($value): bool => is_string($value) && $value !== '')
            : [];
    }

    /**
     * A connection with all its fields as strings, or [] when a required one is missing or a key is not of the merchant
     * API v2: a part of a connection, or one this version cannot call with, is never used and never stored.
     *
     * @param  mixed $stored
     * @return array<string, string>
     */
    private static function complete($stored): array
    {
        if (!is_array($stored)) {
            return [];
        }

        $connection = [];

        foreach (self::REQUIRED_FIELDS as $field) {
            $value = $stored[$field] ?? '';

            if (!is_string($value) || $value === '') {
                return [];
            }

            $connection[$field] = $value;
        }

        if (!str_starts_with($connection['live_token'], self::KEY_PREFIX) || !str_starts_with($connection['sandbox_token'], self::KEY_PREFIX)) {
            return [];
        }

        foreach (self::OPTIONAL_FIELDS as $field) {
            $value              = $stored[$field] ?? '';
            $connection[$field] = is_string($value) ? $value : '';
        }

        return $connection;
    }

    /**
     * Writes the connection into custom_data, or takes it out when it is null, and in the same UPDATE takes 1.0.0's
     * connection out of params, where it is: the settings themselves stay.
     */
    private static function write(?array $connection): bool
    {
        $row = self::getPluginRow();

        if (!$row) {
            return false;
        }

        // Whatever else custom_data may hold stays as it is.
        $data = json_decode((string) ($row->custom_data ?? ''), true);

        if (!is_array($data)) {
            $data = [];
        }

        if ($connection === null) {
            unset($data[self::DATA_KEY]);
        } else {
            $data[self::DATA_KEY] = $connection;
        }

        $json   = $data === [] ? '' : json_encode($data);
        $params = json_decode((string) ($row->params ?? ''), true);
        $legacy = is_array($params) && array_intersect_key($params, array_flip(self::LEGACY_PARAMS)) !== [];
        $kept   = $legacy ? json_encode(array_diff_key($params, array_flip(self::LEGACY_PARAMS)) ?: new \stdClass()) : '';

        if ($json === false || $kept === false) {
            return false;
        }

        try {
            $db    = Factory::getDbo();
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('custom_data') . ' = ' . $db->quote($json))
                ->where($db->quoteName('extension_id') . ' = ' . (int) $row->extension_id);

            if ($legacy) {
                $query->set($db->quoteName('params') . ' = ' . $db->quote($kept));
            }

            $db->setQuery($query);
            $db->execute();
        } catch (\Exception $e) {
            return false;
        }

        self::$connection = $connection ?? [];

        return true;
    }
}
