<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;
class ScriptedInstaller extends ScriptedInstallBase
{

    /** Rename legacy (pre-zenx_) tables to zenx_ names, preserving data.
     *  Runs on install/upgrade before schema creation.
     *  All-or-nothing recovery: if legacy tables hold books AND zenx_
     *  tables already exist, the zenx_ set is replaced only when it holds
     *  nothing but installer seeds (one default Operating account, seed
     *  settings, everything else empty). If the zenx_ set holds any real
     *  entry, nothing is renamed or dropped, the legacy tables are left
     *  untouched, and a warning flag is set for the admin page. Tables
     *  are never mixed table-by-table, so old bills can never attach to
     *  a vendor entered after the broken rename. */
    private function zenxRenameLegacyTables(): void
    {
        global $db;
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $map = [
            'jns_checks_bank_accounts' => 'zenx_checks_bank_accounts',
            'jns_checks_vendors' => 'zenx_checks_vendors',
            'jns_checks_bills' => 'zenx_checks_bills',
            'jns_checks_bill_lines' => 'zenx_checks_bill_lines',
            'jns_checks_bill_files' => 'zenx_checks_bill_files',
            'jns_checks_payments' => 'zenx_checks_payments',
            'jns_checks_payment_allocations' => 'zenx_checks_payment_allocations',
            'jns_checks_register_entries' => 'zenx_checks_register_entries',
            'jns_checks_reconciliations' => 'zenx_checks_reconciliations',
            'jns_checks_statement_files' => 'zenx_checks_statement_files',
            'jns_checks_statement_lines' => 'zenx_checks_statement_lines',
            'jns_checks_audit' => 'zenx_checks_audit',
            'jns_checks_settings' => 'zenx_checks_settings',
            'jns_checks_employees' => 'zenx_checks_employees',
            'jns_checks_employee_recurring' => 'zenx_checks_employee_recurring',
            'jns_checks_pay_runs' => 'zenx_checks_pay_runs',
            'jns_checks_pay_run_items' => 'zenx_checks_pay_run_items',
            'jns_checks_pay_run_lines' => 'zenx_checks_pay_run_lines',
        ];
        $exists = function (string $t) use ($db): bool {
            $r = $db->Execute("SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='" . zen_db_input($t) . "'");
            return (int)$r->fields['c'] > 0;
        };
        $rowCount = function (string $t) use ($db): int {
            $r = $db->Execute("SELECT COUNT(*) AS c FROM `" . $t . "`");
            return (int)$r->fields['c'];
        };
        // Locate each legacy table (prefixed name preferred) and new table.
        $legacy = []; $new = []; $legacyRows = 0; $anyNew = false;
        foreach ($map as $old => $cur) {
            $from = null;
            // Only this store's prefixed legacy name: an unprefixed
            // jns_checks_* set in the same database belongs to another
            // store and must never be renamed/taken.
            $cand = $prefix . $old;
            if ($cand !== $prefix . $cur && $exists($cand)) { $from = $cand; }
            $legacy[$cur] = $from;
            $new[$cur] = $exists($prefix . $cur) ? $prefix . $cur : null;
            if ($from !== null) $legacyRows += $rowCount($from);
            if ($new[$cur] !== null) $anyNew = true;
        }
        if ($legacyRows === 0) {
            // Clear a stale unrecovered-legacy warning once no legacy
            // tables with rows remain.
            $settings = $new['zenx_checks_settings'] ?? null;
            if ($settings !== null) {
                $db->Execute("DELETE FROM `" . $settings . "` WHERE setting_key='legacy_tables_unrecovered'");
            }
            return; // nothing to migrate/recover
        }
        if (!$anyNew) {
            foreach ($map as $old => $cur) {
                if ($legacy[$cur] !== null) $db->Execute("RENAME TABLE `" . $legacy[$cur] . "` TO `" . $prefix . $cur . "`");
            }
            return;
        }
        // Both sets exist and legacy holds books: replace the zenx_ set
        // only if it is seed-only.
        if ($this->zenxNewTablesSeedOnly($new, $rowCount, $db)) {
            foreach ($map as $old => $cur) {
                if ($new[$cur] !== null) $db->Execute("DROP TABLE `" . $new[$cur] . "`");
                if ($legacy[$cur] !== null) $db->Execute("RENAME TABLE `" . $legacy[$cur] . "` TO `" . $prefix . $cur . "`");
            }
            return;
        }
        // Real entries on both sides: touch nothing, warn the owner.
        $settings = $new['zenx_checks_settings'];
        if ($settings !== null) {
            $db->Execute("INSERT INTO `" . $settings . "` (setting_key, setting_value) VALUES ('legacy_tables_unrecovered', '" . zen_db_input(date('Y-m-d H:i:s')) . "') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        }
    }

    /** True when existing zenx_ tables hold only installer seeds. */
    private function zenxNewTablesSeedOnly(array $new, callable $rowCount, $db): bool
    {
        foreach ($new as $cur => $table) {
            if ($table === null) continue;
            if ($cur === 'zenx_checks_bank_accounts') {
                if ($rowCount($table) > 1) return false;
                if ($rowCount($table) === 1) {
                    $r = $db->Execute("SELECT * FROM `" . $table . "` LIMIT 1");
                    $a = $r->fields;
                    $seed = ($a['name'] ?? '') === 'Operating'
                        && trim((string)($a['bank_name'] ?? '')) === ''
                        && trim((string)($a['account_last4'] ?? '')) === ''
                        && (int)($a['opening_balance_cents'] ?? 0) === 0
                        && (int)($a['next_check_number'] ?? 1001) === 1001
                        && (int)($a['align_x'] ?? 0) === 0 && (int)($a['align_y'] ?? 0) === 0;
                    if (!$seed) return false;
                }
            } elseif ($cur === 'zenx_checks_settings') {
                // Seed keys only, and tax/style values still at defaults.
                $seedKeys = ['statement_retention_months','tax_ss_rate_bp','tax_ss_wage_base_cents','tax_medicare_rate_bp','tax_medicare_additional_rate_bp','tax_medicare_additional_threshold_cents','tax_futa_rate_bp','tax_futa_wage_base_cents','tax_suta_rate_bp','tax_suta_wage_base_cents','tax_state_rate_bp','tax_std_deduction_single_cents','tax_std_deduction_married_cents','tax_std_deduction_head_cents','tax_federal_brackets_json','timezone','service_model_prefix','labor_model_prefixes','labor_models','labor_installer_rates','excluded_order_status_ids','tax_year_note'];
                $rows = $db->Execute("SELECT setting_key, setting_value FROM `" . $table . "`");
                while (!$rows->EOF) {
                    $k = (string)$rows->fields['setting_key'];
                    $v = (string)$rows->fields['setting_value'];
                    if (!in_array($k, $seedKeys, true)) return false;
                    if ($k === 'tax_state_rate_bp' && (int)$v !== 0) return false;
                    if ($k === 'statement_retention_months' && $v !== '24') return false;
                    if ($k === 'excluded_order_status_ids' && $v !== '') return false;
                    $rows->MoveNext();
                }
            } elseif ($rowCount($table) > 0) {
                return false;
            }
        }
        return true;
    }

    /**
     * Rename migration: releases before v1.0.3 shipped under the legacy
     * plugin folder/identity JnsChecks; this release ships as ZenxChecks.
     * Configuration keys, tables, settings and merchant data are
     * preserved untouched. This removes the legacy plugin registration,
     * moves version history and admin-profile access to the new
     * identity, deregisters the legacy admin page(s), and rewrites any
     * stored set_function/use_function strings that named legacy
     * classes/functions. The legacy strings in this one method are the
     * only place the old identity remains, solely to find and migrate
     * it. After installing v1.0.6 the old plugin folder can be deleted.
     */
    private function migrateRenamedPlugin(): void
    {
        global $db;
        $legacyKey = 'JnsChecks';
        $legacyPages = ['toolsJnsChecks'];
        $newPage = 'toolsZenxChecks';
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $exists = static function (string $table) use ($db): bool {
            $row = $db->Execute("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . zen_db_input($table) . "' LIMIT 1");
            return !$row->EOF;
        };
        $versionsTable = defined('TABLE_PLUGIN_CONTROL_VERSIONS') ? TABLE_PLUGIN_CONTROL_VERSIONS : $prefix . 'plugin_control_versions';
        if ($exists($versionsTable)) {
            $db->Execute("INSERT IGNORE INTO " . $versionsTable . " (unique_key, version, author, zc_versions, infs) SELECT 'ZenxChecks', version, 'zenX', zc_versions, infs FROM " . $versionsTable . " WHERE unique_key = '" . zen_db_input($legacyKey) . "'");
            $db->Execute("DELETE FROM " . $versionsTable . " WHERE unique_key = '" . zen_db_input($legacyKey) . "'");
        }
        $pluginTable = defined('TABLE_PLUGIN_CONTROL') ? TABLE_PLUGIN_CONTROL : $prefix . 'plugin_control';
        if ($exists($pluginTable)) {
            $db->Execute("DELETE FROM " . $pluginTable . " WHERE unique_key = '" . zen_db_input($legacyKey) . "'");
        }
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES') ? TABLE_ADMIN_PAGES_TO_PROFILES : $prefix . 'admin_pages_to_profiles';
        foreach ($legacyPages as $legacyPage) {
            if ($newPage !== null && $exists($profilesTable)) {
                $db->Execute("INSERT IGNORE INTO " . $profilesTable . " (profile_id, page_key) SELECT profile_id, '" . zen_db_input($newPage) . "' FROM " . $profilesTable . " WHERE page_key = '" . zen_db_input($legacyPage) . "'");
                $db->Execute("DELETE FROM " . $profilesTable . " WHERE page_key = '" . zen_db_input($legacyPage) . "'");
            }
        }
        if ($legacyPages !== [] && function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages($legacyPages);
        }
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $prefix . 'configuration';
        if ($exists($configTable)) {
            $rows = $db->Execute("SELECT configuration_id, set_function, use_function FROM " . $configTable . " WHERE set_function LIKE '%jns%' OR set_function LIKE '%Jns%' OR use_function LIKE '%jns%' OR use_function LIKE '%Jns%'");
            $map = ['JnsChecks' => 'ZenxChecks', 'jns_lac_' => 'zenx_lac_'];
            while (!$rows->EOF) {
                $set = str_replace(array_keys($map), array_values($map), (string)($rows->fields['set_function'] ?? ''));
                $use = str_replace(array_keys($map), array_values($map), (string)($rows->fields['use_function'] ?? ''));
                if ($set !== (string)($rows->fields['set_function'] ?? '') || $use !== (string)($rows->fields['use_function'] ?? '')) {
                    $db->Execute("UPDATE " . $configTable . " SET set_function = '" . zen_db_input($set) . "', use_function = '" . zen_db_input($use) . "' WHERE configuration_id = " . (int)$rows->fields['configuration_id']);
                }
                $rows->MoveNext();
            }
        }
    }

    protected function executeInstall()
    {
        $this->migrateRenamedPlugin();
        $this->zenxRenameLegacyTables();
        global $db;
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/admin/includes/classes/ZenxChecksManager.php';
        ZenxChecksManager::ensureSchema();
        zen_deregister_admin_pages(['toolsZenxChecks']);
        zen_register_admin_page('toolsZenxChecks', 'BOX_TOOLS_ZENX_CHECKS', 'FILENAME_ZENX_CHECKS', '', 'tools', 'Y', 21);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES . " (profile_id, page_key) VALUES (1, 'toolsZenxChecks')");
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->migrateRenamedPlugin();
        $this->zenxRenameLegacyTables();
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/admin/includes/classes/ZenxChecksManager.php';
        ZenxChecksManager::ensureSchema();
        zen_deregister_admin_pages(['toolsZenxChecks']);
        zen_register_admin_page('toolsZenxChecks', 'BOX_TOOLS_ZENX_CHECKS', 'FILENAME_ZENX_CHECKS', '', 'tools', 'Y', 21);
        global $db;
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES . " (profile_id, page_key) VALUES (1, 'toolsZenxChecks')");
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        // Remove menu/profile/config registration. Financial tables and private
        // files are intentionally retained; README/INSTRUCTIONS give exact
        // SQL and file-removal steps for a complete purge.
        zen_deregister_admin_pages(['toolsZenxChecks', 'toolsJnsChecks']);
        $db->Execute("DELETE FROM " . TABLE_ADMIN_PAGES_TO_PROFILES . " WHERE page_key IN ('toolsZenxChecks', 'toolsJnsChecks')");
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $db->Execute("DELETE FROM {$prefix}configuration WHERE configuration_key LIKE 'JNS_CHECKS_%'");
        $db->Execute("DELETE FROM {$prefix}configuration_group WHERE configuration_group_title IN ('zenX Zen Books','Zen Books')");
        parent::executeUninstall();
    }
}
