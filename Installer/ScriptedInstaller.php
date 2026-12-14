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
    protected function executeUpgrade($oldVersion)
    {
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/admin/includes/classes/JnsChecksManager.php';
        JnsChecksManager::ensureSchema();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        // Remove menu/profile/config registration. Financial tables and private
        // files are intentionally retained; README/INSTRUCTIONS give exact
        // SQL and file-removal steps for a complete purge.
        zen_deregister_admin_pages(['toolsJnsChecks']);
        $db->Execute("DELETE FROM " . TABLE_ADMIN_PAGES_TO_PROFILES . " WHERE page_key='toolsJnsChecks'");
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $db->Execute("DELETE FROM {$prefix}configuration WHERE configuration_key LIKE 'JNS_CHECKS_%'");
        $db->Execute("DELETE FROM {$prefix}configuration_group WHERE configuration_group_title='Zen Books' AND configuration_group_description='Zen Books checks and bank settings'");
        parent::executeUninstall();
    }
}
