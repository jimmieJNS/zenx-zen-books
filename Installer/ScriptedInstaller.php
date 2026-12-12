<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;
class ScriptedInstaller extends ScriptedInstallBase
{
    protected function executeInstall()
    {
        global $db;
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/admin/includes/classes/JnsChecksManager.php';
        JnsChecksManager::ensureSchema();
        zen_deregister_admin_pages(['toolsJnsChecks']);
        zen_register_admin_page('toolsJnsChecks', 'BOX_TOOLS_JNS_CHECKS', 'FILENAME_JNS_CHECKS', '', 'tools', 'Y', 21);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES . " (profile_id, page_key) VALUES (1, 'toolsJnsChecks')");
        parent::executeInstall();
    }
    protected function executeUninstall()
    {
        // Keep all financial data (bills, payments, register, audit) on uninstall.
        zen_deregister_admin_pages(['toolsJnsChecks']);
        parent::executeUninstall();
    }
}
