<?php
/**
 * Where the shop's connection to a Paymenthood project is kept.
 *
 * The connection is the project id and name, both app ids, both API keys, both
 * webhook signing secrets and the shop's own two webhook tokens. It is one JSON
 * object in the `custom_data` column of the plugin's own row in #__extensions,
 * and never in the plugin's params, because Joomla's settings form is bound to
 * params and saves params:
 *
 *  - nothing of the connection can be in the admin page, not even as a hidden
 *    field, as the form never sees it;
 *  - a Save of the settings writes the form's own fields only, so it can drop
 *    neither a key nor a webhook token (it used to drop the webhook tokens, and
 *    every webhook then got 401);
 *  - one UPDATE writes or removes the whole connection, never a part of it.
 *
 * Earlier versions kept it in params. load() carries such a connection over, so
 * an update of the plugin does not take a connected shop offline.
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;

use function array_flip;
use function array_intersect_key;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;

final class ConnectionStore
{
    /** The connection's key inside custom_data. */
    private const DATA_KEY = 'paymenthood_connection';

    /** Without every one of these there is no connection. */
    private const REQUIRED_FIELDS = [
        'project_id',
        'live_app_id',
        'live_token',
        'sandbox_app_id',
        'sandbox_token',
    ];

    private const OPTIONAL_FIELDS = [
        'project_name',
        'live_webhook_signing_secret',
        'live_webhook_secret',
        'sandbox_webhook_signing_secret',
        'sandbox_webhook_secret',
    ];

    /**
     * What earlier versions kept in the plugin's params, under the names the connection still uses.
     * They knew no project name and no webhook signing secret.
     */
    private const LEGACY_PARAMS = [
        'project_id',
        'live_app_id',
        'live_token',
        'live_webhook_secret',
        'sandbox_app_id',
        'sandbox_token',
        'sandbox_webhook_secret',
    ];

    /** @var array<string, string>|null Request-scope copy of the stored connection */
    private static ?array $connection = null;

    /**
     * The stored connection, every field a string, or [] when the shop is not connected.
     *
     * @return array<string, string>
     */
    public static function load(): array
    {
        if (self::$connection !== null) {
            return self::$connection;
        }

        $row = self::getPluginRow();

        if (!$row) {
            return self::$connection = [];
        }

        $data       = json_decode((string) ($row->custom_data ?? ''), true);
        $connection = self::complete(is_array($data) ? ($data[self::DATA_KEY] ?? null) : null);

        return self::$connection = self::carryOver($row, $connection);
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

    /** Removes the stored connection. */
    public static function clear(): bool
    {
        return self::write(null);
    }

    /**
     * The plugin's own row in #__extensions (extension_id, enabled, params, custom_data),
     * found by the plugin's name and never by an id taken from a request.
     */
    public static function getPluginRow(): ?object
    {
        try {
            $db    = Factory::getDbo();
            $query = $db->getQuery(true)
                ->select($db->quoteName(['extension_id', 'enabled', 'params', 'custom_data']))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('paymenthood'))
                ->where($db->quoteName('type')    . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder')  . ' = ' . $db->quote('pcp'));
            $db->setQuery($query);

            return $db->loadObject() ?: null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * A connection with all its fields as strings, or [] when a required one is missing:
     * a part of a connection is never used and never stored.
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

        foreach (self::OPTIONAL_FIELDS as $field) {
            $value              = $stored[$field] ?? '';
            $connection[$field] = is_string($value) ? $value : '';
        }

        return $connection;
    }

    /**
     * Deals with what an earlier version left in the plugin's params, and gives the connection to use.
     *
     * A whole connection there (the project id, both app ids and both keys, with the webhook tokens it
     * had) is carried over as it is, all of it at once, when nothing is stored in the new place yet.
     * Its project name is not known and stays empty. A part of a connection is not carried over.
     * The old values go from params only after that: once the connection is in its new place, or
     * when there was nothing whole to carry.
     *
     * @param  array<string, string> $connection  What custom_data holds
     * @return array<string, string>
     */
    private static function carryOver(object $row, array $connection): array
    {
        $params = json_decode((string) ($row->params ?? ''), true);
        $legacy = is_array($params) ? array_intersect_key($params, array_flip(self::LEGACY_PARAMS)) : [];

        // The usual case: nothing of an earlier version is there, and nothing is written.
        if ($legacy === []) {
            return $connection;
        }

        if ($connection !== []) {
            // Already carried over, or connected since: only the old values are left to remove.
            self::removeLegacyParams($row);

            return $connection;
        }

        $whole = self::complete($legacy);

        if ($whole === []) {
            // Empty values are what an earlier version installed for a shop that was never connected:
            // only values that are there, without making a whole connection, are worth a line in the log.
            $hadValues = false;

            foreach ($legacy as $value) {
                $hadValues = $hadValues || (is_string($value) && $value !== '');
            }

            if (self::removeLegacyParams($row) && $hadValues) {
                self::log('Connection: a part of a connection left by an earlier version was removed from the settings. The shop is not connected.', Log::WARNING);
            }

            return [];
        }

        $legacy = $whole;

        // write() removes the old values itself, after the connection is in its new place.
        if (!self::write($legacy)) {
            self::log('Connection: the connection of an earlier version could not be carried over. It stays in the settings and is used from there for now. projectId=' . $legacy['project_id'], Log::ERROR);

            return $legacy;
        }

        self::log(
            'Connection: carried over from an earlier version. projectId=' . $legacy['project_id']
            . ' liveAppId=' . $legacy['live_app_id'] . ' sandboxAppId=' . $legacy['sandbox_app_id']
        );

        return $legacy;
    }

    /** Writes the connection into custom_data, or takes it out when it is null. */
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

        $json = $data === [] ? '' : json_encode($data);

        if ($json === false) {
            return false;
        }

        try {
            $db = Factory::getDbo();
            $db->setQuery(
                $db->getQuery(true)
                    ->update($db->quoteName('#__extensions'))
                    ->set($db->quoteName('custom_data') . ' = ' . $db->quote($json))
                    ->where($db->quoteName('extension_id') . ' = ' . (int) $row->extension_id)
            );
            $db->execute();
        } catch (\Exception $e) {
            return false;
        }

        self::$connection = $connection ?? [];

        // What an earlier version left in params goes now that the row holds what is right.
        // Left there, it would come back as the connection after a disconnect.
        self::removeLegacyParams($row);

        return true;
    }

    /**
     * Takes the values of an earlier version out of the plugin's params; the settings themselves stay.
     * Returns true when params holds none of them afterwards.
     */
    private static function removeLegacyParams(object $row): bool
    {
        $params = json_decode((string) ($row->params ?? ''), true);

        if (!is_array($params) || array_intersect_key($params, array_flip(self::LEGACY_PARAMS)) === []) {
            return true;
        }

        foreach (self::LEGACY_PARAMS as $name) {
            unset($params[$name]);
        }

        $json = $params === [] ? '{}' : json_encode($params);

        if ($json === false) {
            return false;
        }

        try {
            $db = Factory::getDbo();
            $db->setQuery(
                $db->getQuery(true)
                    ->update($db->quoteName('#__extensions'))
                    ->set($db->quoteName('params') . ' = ' . $db->quote($json))
                    ->where($db->quoteName('extension_id') . ' = ' . (int) $row->extension_id)
            );
            $db->execute();
        } catch (\Exception $e) {
            // Tried again with the next request; a Save of the settings drops them as well.
            return false;
        }

        return true;
    }

    private static function log(string $message, int $priority = Log::INFO): void
    {
        static $registered = false;

        if (!$registered) {
            Log::addLogger(
                ['text_file' => 'plg_pcp_paymenthood.php'],
                Log::ALL,
                ['plg_pcp_paymenthood']
            );
            $registered = true;
        }

        Log::add($message, $priority, 'plg_pcp_paymenthood');
    }
}
