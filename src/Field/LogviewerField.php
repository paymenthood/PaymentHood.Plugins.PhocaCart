<?php
/**
 * Custom form field — renders the Paymenthood log file inside the plugin
 * settings page so the admin never has to leave the browser.
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\AdminTheme;
use Joomla\Plugin\PhocacartPayment\Paymenthood\Helper\AssetVersion;

use function dirname;
use function htmlspecialchars;
use function rtrim;

class LogviewerField extends FormField
{
    protected $type = 'Logviewer';

    private const STYLESHEET_PATH = 'plugins/pcp/paymenthood/media/css/setupbutton.css';

    private const SCRIPT_PATH = 'plugins/pcp/paymenthood/media/js/setupbutton.js';

    public function getInput(): string
    {
        $app = Factory::getApplication();
        $app->getLanguage()->load(
            'plg_pcp_paymenthood',
            $this->getPluginRootPath(),
            null,
            false,
            true
        );

        $logPath = $app->get('log_path', $this->getDefaultLogPath());
        $logFile = rtrim($logPath, '/\\') . DIRECTORY_SEPARATOR . 'plg_pcp_paymenthood.php';

        $this->loadAssets();

        return '<div class="card mb-3 ph-log-card ph-card-disconnected">'
            . '<div class="card-body ph-card-disconnected-body">'
            . '<p class="ph-log-path">' . htmlspecialchars($logFile, ENT_QUOTES, 'UTF-8') . '</p>'
            . '</div>'
            . '</div>';
    }

    private function getPluginRootPath(): string
    {
        return dirname(__DIR__, 2);
    }

    private function loadAssets(): void
    {
        static $loaded = false;

        if ($loaded) {
            return;
        }

        $document = Factory::getApplication()->getDocument();
        $document->addStyleSheet(AssetVersion::url(self::STYLESHEET_PATH));
        $document->addScript(AssetVersion::url(self::SCRIPT_PATH));
        AdminTheme::register();
        $loaded = true;
    }

    private function getDefaultLogPath(): string
    {
        return dirname($this->getPluginRootPath(), 3) . '/administrator/logs';
    }
}
