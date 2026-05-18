<?php
/**
 * Custom form field — renders the Paymenthood log file inside the plugin
 * settings page so the admin never has to leave the browser.
 */

namespace Joomla\Plugin\PhocacartPayment\Paymenthood\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;

use function dirname;
use function htmlspecialchars;
use function rtrim;

class LogviewerField extends FormField
{
    protected $type = 'Logviewer';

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

        return '<div class="alert alert-info p-2 mb-2" style="font-size:11px;font-family:monospace">'
            . '<strong>' . Text::_('PLG_PCP_PAYMENTHOOD_LOG_LABEL') . ':</strong> '
            . htmlspecialchars($logFile, ENT_QUOTES, 'UTF-8')
            . '</div>';
    }

    public function getLabel(): string
    {
        return '';
    }

    private function getPluginRootPath(): string
    {
        return dirname(__DIR__, 2);
    }

    private function getDefaultLogPath(): string
    {
        return dirname($this->getPluginRootPath(), 3) . '/administrator/logs';
    }
}
