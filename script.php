<?php
/**
 * Paymenthood plugin install/update script.
 *
 * Automatically creates (or corrects) the PhocaCart payment method row
 * so merchants don't have to configure type=1 manually.
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerScript;

class PlgPcpPaymenthoodInstallerScript extends InstallerScript
{
    public function install($parent): void
    {
        $this->ensurePaymentMethod();
    }

    public function update($parent): void
    {
        $this->ensurePaymentMethod();
        $this->carryOverConnection();
    }

    /**
     * Earlier versions kept the shop's connection to its Paymenthood project in the plugin's params,
     * where the settings form was. Loading the connection moves a whole one to where it is kept now
     * (ConnectionStore), so a connected shop goes on taking payments through the update.
     *
     * Should this not run, or fail, the plugin does the same on its first request: it must never
     * stop the update.
     */
    private function carryOverConnection(): void
    {
        try {
            $store = 'Joomla\\Plugin\\PhocacartPayment\\Paymenthood\\Helper\\ConnectionStore';

            if (!class_exists($store)) {
                $file = JPATH_PLUGINS . '/pcp/paymenthood/src/Helper/ConnectionStore.php';

                if (!is_file($file)) {
                    return;
                }

                require_once $file;
            }

            $store::load();
        } catch (\Throwable $e) {
            // The plugin carries the connection over itself, with its first request.
        }
    }

    private function ensurePaymentMethod(): void
    {
        $db = Factory::getDbo();

        // Check if the payment_methods table exists (PhocaCart may not be installed yet)
        $tables = $db->getTableList();
        $prefix = $db->getPrefix();
        $table  = $prefix . 'phocacart_payment_methods';

        if (!in_array($table, $tables, true)) {
            return;
        }

        // Check if our row already exists
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__phocacart_payment_methods'))
            ->where($db->quoteName('alias') . ' = ' . $db->quote('paymenthood'));
        $db->setQuery($query);
        $existing = $db->loadResult();

        $imagePath = 'plugins/pcp/paymenthood/images/logos/paymenthood-logo-dark.png';

        if ($existing) {
            // Ensure type, published, and image are set correctly
            $db->setQuery(
                $db->getQuery(true)
                   ->update($db->quoteName('#__phocacart_payment_methods'))
                   ->set($db->quoteName('type') . ' = 1')
                   ->set($db->quoteName('published') . ' = 1')
                   ->set($db->quoteName('image') . ' = ' . $db->quote($imagePath))
                   ->where($db->quoteName('id') . ' = ' . (int) $existing)
            );
            $db->execute();
            return;
        }

        // Insert the payment method row with correct defaults
        $row = (object) [
            'title'       => 'Paymenthood',
            'alias'       => 'paymenthood',
            'method'      => 'paymenthood',
            'type'        => 1,
            'published'   => 1,
            'ordering'    => 1,
            'default'     => 0,
            'tax_id'      => 0,
            'cost'        => '0.0000',
            'cost_additional' => '0.0000',
            'operator'    => '+',
            'calculation_type' => 0,
            'lowest_amount'    => '0.0000',
            'highest_amount'   => '0.0000',
            'active_amount'    => 0,
            'active_country'   => 0,
            'active_region'    => 0,
            'active_zone'      => 0,
            'active_shipping'  => 0,
            'active_currency'  => 0,
            'access'      => 1,
            'privacy'     => 0,
            'language'    => '*',
            'image'       => $imagePath,
            'params'      => '{}',
        ];

        $db->insertObject('#__phocacart_payment_methods', $row);
    }
}
