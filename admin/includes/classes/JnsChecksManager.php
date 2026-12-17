<?php
/** Zen Books (JnsChecks) Phases 1-3 manager. Money = integer cents. MyISAM. */
class JnsChecksManager
{
    public static function timezone(): string {
        $tz = '';
        // Avoid a settings-table query before schema exists during install.
        try { $tz = self::tableExists('jns_checks_settings') ? self::zbSetting('timezone','') : ''; } catch (Throwable $e) { $tz=''; }
        if ($tz==='' || !in_array($tz, timezone_identifiers_list(), true)) $tz = date_default_timezone_get() ?: 'UTC';
        return $tz;
    }
    public static function now(): string { return (new DateTime('now', new DateTimeZone(self::timezone())))->format('Y-m-d H:i:s'); }
    public static function today(): string { return (new DateTime('now', new DateTimeZone(self::timezone())))->format('Y-m-d'); }
    public static function tableName(string $table): string { return (defined('DB_PREFIX') ? DB_PREFIX : '') . $table; }
    public static function tableExists(string $table): bool {
        $r=self::one("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='".self::esc(self::tableName($table))."'");
        return !empty($r);
    }
    public static function columnExists(string $table, string $column): bool {
        $r=self::one("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='".self::esc(self::tableName($table))."' AND COLUMN_NAME='".self::esc($column)."'");
        return !empty($r);
    }
    /** Translate unprefixed table names in plugin SQL to DB_PREFIX names.
     *  Only SQL outside quoted string literals is rewritten, so saved text
     *  (vendor names, memos, admin names) is never altered. */
    private static function prefixSql(string $sql): string {
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        if ($prefix==='') return $sql;
        $tables=['jns_checks_bank_accounts','jns_checks_vendors','jns_checks_bills','jns_checks_bill_lines','jns_checks_bill_files','jns_checks_payments','jns_checks_payment_allocations','jns_checks_register_entries','jns_checks_reconciliations','jns_checks_statement_files','jns_checks_statement_lines','jns_checks_audit','jns_checks_settings','jns_checks_employees','jns_checks_employee_recurring','jns_checks_pay_runs','jns_checks_pay_run_items','jns_checks_pay_run_lines','jns_time_clock_employees','jns_time_clock_events','configuration_group','configuration','admin_pages_to_profiles','admin','orders_products','orders_total','orders_status','orders','products'];
        $rewrite=function(string $chunk) use ($tables,$prefix): string {
            foreach($tables as $t){
                $chunk=preg_replace('/(?<![A-Za-z0-9_.])'.preg_quote($t,'/').'(?![A-Za-z0-9_])/', $prefix.$t, $chunk);
            }
            return $chunk;
        };
        // Split out single-quoted literals ('' and \' escapes) and copy them verbatim.
        $parts=preg_split("/('(?:[^'\\\\]|\\\\.|'')*')/", $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach($parts as $i=>$part){
            if($part==='' || $part[0]==="'") continue;
            $parts[$i]=$rewrite($part);
        }
        return implode('',$parts);
    }
    public static function cents($v): int { $v = str_replace([',','$',' '], '', trim((string)$v)); if ($v===''||!is_numeric($v)) return 0; return (int)round(((float)$v)*100); }
    public static function money(int $c): string { return ($c<0?'-$':'$') . number_format(abs($c)/100, 2); }
    public static function esc($s): string { global $db; return $db->prepare_input((string)$s); }
    private static function q(string $sql) { global $db; return $db->Execute(self::prefixSql($sql)); }
    private static function rows(string $sql): array { $r=self::q($sql); $o=[]; while(!$r->EOF){$o[]=$r->fields;$r->MoveNext();} return $o; }
    private static function one(string $sql) { $r=self::rows($sql); return $r[0] ?? null; }
    public static function dbQ(string $sql) { return self::q($sql); }
    public static function dbRows(string $sql): array { return self::rows($sql); }
    public static function dbOne(string $sql) { return self::one($sql); }
    /** True only for a complete, decodable PNG/JPEG (truncated files rejected). */
    public static function validSignatureImage(string $path): bool {
        $info=@getimagesize($path);
        if($info===false || !in_array($info[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG],true)) return false;
        $data=@file_get_contents($path);
        if($data===false || $data==='') return false;
        if($info[2]===IMAGETYPE_PNG && substr($data,-12)!==hex2bin('0000000049454e44ae426082')) return false; // IEND
        if($info[2]===IMAGETYPE_JPEG && substr($data,-2)!=="\xFF\xD9") return false; // EOI
        if(function_exists('imagecreatefromstring')){ $im=@imagecreatefromstring($data); if($im===false) return false; imagedestroy($im); }
        return true;
    }
    public static function validDate($d): bool { if(!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$d,$m)) return false; return checkdate((int)$m[2],(int)$m[3],(int)$m[1]); }

    public static function ensureSchema(): void
    {
        $t = [
        "CREATE TABLE IF NOT EXISTS jns_checks_bank_accounts (account_id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, bank_name VARCHAR(100) DEFAULT '', account_type VARCHAR(20) NOT NULL DEFAULT 'bank', account_last4 VARCHAR(4) DEFAULT '', opening_balance_cents BIGINT NOT NULL DEFAULT 0, opening_date DATE NULL, next_check_number INT NOT NULL DEFAULT 1001, check_stock_format VARCHAR(30) NOT NULL DEFAULT 'voucher', align_x INT NOT NULL DEFAULT 0, align_y INT NOT NULL DEFAULT 0, active TINYINT NOT NULL DEFAULT 1, sort_order INT NOT NULL DEFAULT 0, date_added DATETIME NULL) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_vendors (vendor_id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL, remit_name VARCHAR(150) DEFAULT '', address1 VARCHAR(150) DEFAULT '', address2 VARCHAR(150) DEFAULT '', city VARCHAR(100) DEFAULT '', state VARCHAR(50) DEFAULT '', postcode VARCHAR(20) DEFAULT '', country VARCHAR(100) DEFAULT 'United States', phone VARCHAR(50) DEFAULT '', email VARCHAR(150) DEFAULT '', account_number VARCHAR(100) DEFAULT '', default_terms_days INT NOT NULL DEFAULT 30, credit_limit_cents BIGINT NOT NULL DEFAULT 0, default_category VARCHAR(100) DEFAULT '', payee_type VARCHAR(20) NOT NULL DEFAULT 'vendor', is_1099 TINYINT NOT NULL DEFAULT 0, tax_id_last4 VARCHAR(4) DEFAULT '', manufacturers_id INT NULL, notes TEXT, active TINYINT NOT NULL DEFAULT 1, date_added DATETIME NULL, last_modified DATETIME NULL, KEY idx_name (name)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_bills (bill_id INT AUTO_INCREMENT PRIMARY KEY, vendor_id INT NOT NULL, invoice_number VARCHAR(100) NOT NULL, bill_date DATE NOT NULL, due_date DATE NULL, amount_cents BIGINT NOT NULL, amount_paid_cents BIGINT NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'open', memo VARCHAR(255) DEFAULT '', entered_by_admin_id INT NOT NULL DEFAULT 0, date_added DATETIME NULL, last_modified DATETIME NULL, UNIQUE KEY uq_vendor_invoice (vendor_id, invoice_number), KEY idx_status_due (status, due_date)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_bill_lines (line_id INT AUTO_INCREMENT PRIMARY KEY, bill_id INT NOT NULL, description VARCHAR(255) DEFAULT '', category VARCHAR(100) DEFAULT '', amount_cents BIGINT NOT NULL DEFAULT 0, KEY idx_bill (bill_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_bill_files (file_id INT AUTO_INCREMENT PRIMARY KEY, bill_id INT NOT NULL, original_filename VARCHAR(255) NOT NULL, stored_filename VARCHAR(255) NOT NULL, mime_type VARCHAR(100) DEFAULT '', file_size INT NOT NULL DEFAULT 0, sha256 VARCHAR(64) DEFAULT '', uploaded_by INT NOT NULL DEFAULT 0, uploaded_at DATETIME NULL, KEY idx_bill (bill_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_payments (payment_id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, vendor_id INT NOT NULL, payment_date DATE NOT NULL, method VARCHAR(20) NOT NULL DEFAULT 'check', check_number INT NULL, amount_cents BIGINT NOT NULL, memo VARCHAR(255) DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT 'printed', cleared_date DATE NULL, reconciliation_id INT NULL, void_reason VARCHAR(255) DEFAULT '', voided_by INT NULL, voided_at DATETIME NULL, replaces_payment_id INT NULL, run_token VARCHAR(64) DEFAULT '', created_by_admin_id INT NOT NULL DEFAULT 0, date_added DATETIME NULL, UNIQUE KEY uq_account_check (account_id, check_number), KEY idx_vendor (vendor_id), KEY idx_run (run_token)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_payment_allocations (allocation_id INT AUTO_INCREMENT PRIMARY KEY, payment_id INT NOT NULL, bill_id INT NOT NULL, amount_cents BIGINT NOT NULL, discount_cents BIGINT NOT NULL DEFAULT 0, KEY idx_payment (payment_id), KEY idx_bill (bill_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_register_entries (entry_id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, entry_date DATE NOT NULL, type VARCHAR(30) NOT NULL, payee_or_source VARCHAR(200) DEFAULT '', memo VARCHAR(255) DEFAULT '', amount_cents BIGINT NOT NULL, check_number INT NULL, payment_id INT NULL, source_ref VARCHAR(100) DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT 'uncleared', cleared_date DATE NULL, reconciliation_id INT NULL, created_by_admin_id INT NOT NULL DEFAULT 0, date_added DATETIME NULL, KEY idx_account_date (account_id, entry_date), KEY idx_source (source_ref)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_reconciliations (reconciliation_id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, statement_date DATE NULL, statement_ending_balance_cents BIGINT NOT NULL DEFAULT 0, beginning_balance_cents BIGINT NOT NULL DEFAULT 0, cleared_total_cents BIGINT NOT NULL DEFAULT 0, outstanding_checks_cents BIGINT NOT NULL DEFAULT 0, outstanding_deposits_cents BIGINT NOT NULL DEFAULT 0, difference_cents BIGINT NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'in_progress', statement_file_id INT NULL, started_by INT NULL, completed_by INT NULL, completed_at DATETIME NULL, notes TEXT) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_statement_files (file_id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, original_filename VARCHAR(255) DEFAULT '', stored_filename VARCHAR(255) DEFAULT '', file_type VARCHAR(10) DEFAULT '', file_size INT NOT NULL DEFAULT 0, sha256 VARCHAR(64) DEFAULT '', uploaded_by INT NULL, uploaded_at DATETIME NULL, period_start DATE NULL, period_end DATE NULL, ending_balance_cents BIGINT NULL, status VARCHAR(20) DEFAULT 'parsed') ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_statement_lines (line_id INT AUTO_INCREMENT PRIMARY KEY, file_id INT NOT NULL, line_date DATE NULL, description VARCHAR(255) DEFAULT '', check_number INT NULL, amount_cents BIGINT NOT NULL DEFAULT 0, fitid VARCHAR(100) DEFAULT '', matched_entry_id INT NULL, match_status VARCHAR(20) DEFAULT 'unmatched', match_reason VARCHAR(255) DEFAULT '', KEY idx_file (file_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_audit (audit_id INT AUTO_INCREMENT PRIMARY KEY, admin_id INT NOT NULL DEFAULT 0, admin_name VARCHAR(100) DEFAULT '', action VARCHAR(50) NOT NULL, entity_type VARCHAR(50) DEFAULT '', entity_id INT NOT NULL DEFAULT 0, detail TEXT, created_at DATETIME NULL, KEY idx_created (created_at)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($t as $sql) self::q($sql);

        // ---- Phases 2-3 schema ----
        $t2 = [
        "CREATE TABLE IF NOT EXISTS jns_checks_settings (setting_key VARCHAR(120) PRIMARY KEY, setting_value TEXT) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_employees (employee_id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL, address1 VARCHAR(150) DEFAULT '', address2 VARCHAR(150) DEFAULT '', city VARCHAR(100) DEFAULT '', state VARCHAR(50) DEFAULT '', postcode VARCHAR(20) DEFAULT '', hire_date DATE NULL, active TINYINT NOT NULL DEFAULT 1, pay_type VARCHAR(20) NOT NULL DEFAULT 'hourly', hourly_rate_cents BIGINT NOT NULL DEFAULT 0, salary_period_cents BIGINT NOT NULL DEFAULT 0, frequency VARCHAR(20) NOT NULL DEFAULT 'weekly', overtime_multiplier_bp INT NOT NULL DEFAULT 15000, overtime_threshold_x100 INT NOT NULL DEFAULT 4000, exempt TINYINT NOT NULL DEFAULT 0, w4_filing_status VARCHAR(20) NOT NULL DEFAULT 'single', w4_dependents_cents BIGINT NOT NULL DEFAULT 0, w4_other_income_cents BIGINT NOT NULL DEFAULT 0, w4_deductions_cents BIGINT NOT NULL DEFAULT 0, w4_extra_withholding_cents BIGINT NOT NULL DEFAULT 0, ssn_last4 VARCHAR(4) DEFAULT '', time_clock_employee_id INT NULL, notes TEXT, date_added DATETIME NULL, last_modified DATETIME NULL, KEY idx_active (active)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_employee_recurring (recurring_id INT AUTO_INCREMENT PRIMARY KEY, employee_id INT NOT NULL, kind VARCHAR(20) NOT NULL, label VARCHAR(100) NOT NULL, taxable TINYINT NOT NULL DEFAULT 1, pre_tax TINYINT NOT NULL DEFAULT 0, calc_type VARCHAR(20) NOT NULL DEFAULT 'fixed', amount_cents BIGINT NOT NULL DEFAULT 0, percent_bp INT NOT NULL DEFAULT 0, cap_cents BIGINT NOT NULL DEFAULT 0, start_date DATE NULL, stop_date DATE NULL, active TINYINT NOT NULL DEFAULT 1, date_added DATETIME NULL, KEY idx_emp (employee_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_pay_runs (run_id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, period_start DATE NOT NULL, period_end DATE NOT NULL, pay_date DATE NOT NULL, frequency VARCHAR(20) NOT NULL DEFAULT 'weekly', status VARCHAR(20) NOT NULL DEFAULT 'draft', notes VARCHAR(255) DEFAULT '', created_by_admin_id INT NOT NULL DEFAULT 0, finalized_by INT NULL, finalized_at DATETIME NULL, void_reason VARCHAR(255) DEFAULT '', date_added DATETIME NULL, KEY idx_status (status)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_pay_run_items (item_id INT AUTO_INCREMENT PRIMARY KEY, run_id INT NOT NULL, employee_id INT NOT NULL, hours_regular_x100 INT NOT NULL DEFAULT 0, hours_overtime_x100 INT NOT NULL DEFAULT 0, gross_cents BIGINT NOT NULL DEFAULT 0, pre_tax_deductions_cents BIGINT NOT NULL DEFAULT 0, taxable_wages_cents BIGINT NOT NULL DEFAULT 0, federal_tax_cents BIGINT NOT NULL DEFAULT 0, state_tax_cents BIGINT NOT NULL DEFAULT 0, ss_tax_cents BIGINT NOT NULL DEFAULT 0, ss_wages_cents BIGINT NOT NULL DEFAULT 0, medicare_tax_cents BIGINT NOT NULL DEFAULT 0, medicare_wages_cents BIGINT NOT NULL DEFAULT 0, post_tax_deductions_cents BIGINT NOT NULL DEFAULT 0, net_cents BIGINT NOT NULL DEFAULT 0, employer_ss_cents BIGINT NOT NULL DEFAULT 0, employer_medicare_cents BIGINT NOT NULL DEFAULT 0, employer_futa_cents BIGINT NOT NULL DEFAULT 0, employer_suta_cents BIGINT NOT NULL DEFAULT 0, ytd_gross_cents BIGINT NOT NULL DEFAULT 0, ytd_taxable_cents BIGINT NOT NULL DEFAULT 0, ytd_federal_cents BIGINT NOT NULL DEFAULT 0, ytd_ss_wages_cents BIGINT NOT NULL DEFAULT 0, ytd_ss_tax_cents BIGINT NOT NULL DEFAULT 0, ytd_medicare_wages_cents BIGINT NOT NULL DEFAULT 0, ytd_medicare_tax_cents BIGINT NOT NULL DEFAULT 0, ytd_state_cents BIGINT NOT NULL DEFAULT 0, ytd_net_cents BIGINT NOT NULL DEFAULT 0, check_number INT NULL, register_entry_id INT NULL, status VARCHAR(20) NOT NULL DEFAULT 'draft', void_reason VARCHAR(255) DEFAULT '', date_added DATETIME NULL, UNIQUE KEY uq_run_emp (run_id, employee_id), KEY idx_emp (employee_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jns_checks_pay_run_lines (line_id INT AUTO_INCREMENT PRIMARY KEY, item_id INT NOT NULL, kind VARCHAR(20) NOT NULL, label VARCHAR(100) NOT NULL, amount_cents BIGINT NOT NULL DEFAULT 0, taxable TINYINT NOT NULL DEFAULT 1, pre_tax TINYINT NOT NULL DEFAULT 0, hours_x100 INT NOT NULL DEFAULT 0, rate_cents BIGINT NOT NULL DEFAULT 0, sort_order INT NOT NULL DEFAULT 0, KEY idx_item (item_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($t2 as $sql) self::q($sql);
        // additive columns on Phase 1 tables (idempotent)
        $adds = [
          ['jns_checks_reconciliations','reopen_reason',"VARCHAR(255) DEFAULT ''"],
          ['jns_checks_reconciliations','reopened_by',"INT NULL"],
          ['jns_checks_reconciliations','reopened_at',"DATETIME NULL"],
          ['jns_checks_reconciliations','created_at',"DATETIME NULL"],
          ['jns_checks_reconciliations','updated_at',"DATETIME NULL"],
          ['jns_checks_statement_files','notes',"TEXT"],
          ['jns_checks_statement_files','duplicate_lines_skipped',"INT NOT NULL DEFAULT 0"],
          ['jns_checks_statement_lines','match_score',"INT NOT NULL DEFAULT 0"],
          ['jns_checks_statement_lines','ignore_reason',"VARCHAR(255) DEFAULT ''"],
          ['jns_checks_statement_lines','created_entry_id',"INT NULL"],
          ['jns_checks_statement_lines','duplicate_flag',"TINYINT NOT NULL DEFAULT 0"],
          ['jns_checks_statement_lines','account_id',"INT NOT NULL DEFAULT 0"],
          ['jns_checks_vendors','credit_limit_cents',"BIGINT NOT NULL DEFAULT 0"],
          ['jns_checks_vendors','payee_type',"VARCHAR(20) NOT NULL DEFAULT 'vendor'"],
        ];
        if (!self::columnExists('jns_checks_bank_accounts','account_type')) self::q("ALTER TABLE jns_checks_bank_accounts ADD COLUMN account_type VARCHAR(20) NOT NULL DEFAULT 'bank' AFTER bank_name");
        foreach ($adds as [$tbl,$col,$def]) {
            $exists = self::one("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$tbl' AND COLUMN_NAME='$col'");
            if (!$exists) self::q("ALTER TABLE $tbl ADD COLUMN $col $def");
        }
        // settings seeds (tax figures are ESTIMATES - verify with your accountant / IRS Pub 15-T)
        $seeds = [
          'statement_retention_months' => '24',
          'tax_ss_rate_bp' => '620', 'tax_ss_wage_base_cents' => '17610000',
          'tax_medicare_rate_bp' => '145', 'tax_medicare_additional_rate_bp' => '90', 'tax_medicare_additional_threshold_cents' => '20000000',
          'tax_futa_rate_bp' => '60', 'tax_futa_wage_base_cents' => '700000',
          'tax_suta_rate_bp' => '270', 'tax_suta_wage_base_cents' => '700000',
          'tax_state_rate_bp' => '0',
          'tax_std_deduction_single_cents' => '1500000', 'tax_std_deduction_married_cents' => '3000000', 'tax_std_deduction_head_cents' => '2250000',
          'tax_federal_brackets_json' => json_encode([
            'single'=>[[1192500,1000],[4847500,1200],[10335000,2200],[19730000,2400],[25052500,3200],[62635000,3500],[null,3700]],
            'married'=>[[2385000,1000],[9695000,1200],[20670000,2200],[39460000,2400],[50105000,3200],[75160000,3500],[null,3700]],
            'head'=>[[1700000,1000],[6485000,1200],[10335000,2200],[19730000,2400],[25050000,3200],[62635000,3500],[null,3700]],
          ]),
        ];
        $existingInstall = self::tableExists('jns_checks_bank_accounts') && self::one("SELECT account_id FROM jns_checks_bank_accounts LIMIT 1");
        $seeds['timezone'] = $existingInstall ? 'America/New_York' : (date_default_timezone_get() ?: 'UTC');
        $seeds['service_model_prefix'] = $existingInstall ? 'INST' : '';
        $seeds['excluded_order_status_ids'] = '';
        $seeds['tax_year_note'] = 'Seeded federal figures are 2025 estimates; verify for the current tax year.';
        foreach ($seeds as $k=>$v) self::q("INSERT IGNORE INTO jns_checks_settings (setting_key, setting_value) VALUES ('".self::esc($k)."','".self::esc($v)."')");
        // Hidden configuration group: reuse ours by title, never claim a fixed id.
        $group=self::one("SELECT configuration_group_id FROM configuration_group WHERE configuration_group_title='Zen Books' ORDER BY configuration_group_id LIMIT 1");
        if (!$group) {
            self::q("INSERT INTO configuration_group (configuration_group_title, configuration_group_description, sort_order, visible) VALUES ('Zen Books', 'Zen Books checks and bank settings', 0, 0)");
            global $db; $groupId=(int)$db->Insert_ID();
        } else $groupId=(int)$group['configuration_group_id'];
        $defs = [
            ['JNS_CHECKS_ALLOWED_PROFILES','1','Admin profile ids allowed to print/void/reconcile (comma list)'],
            ['JNS_CHECKS_SIGNATURE_ENABLED','0','Print signature image on checks (1=yes, 0=hand-sign)'],
            ['JNS_CHECKS_SIGNATURE_FILE','','Signature image stored filename (outside web root)'],
            ['JNS_CHECKS_DEFAULT_ACCOUNT_ID','0','Default bank account id'],
            ['JNS_CHECKS_STATEMENT_RETENTION_MONTHS','24','Statement retention months (0=keep forever)'],
        ];
        foreach ($defs as $d) {
            self::q("INSERT IGNORE INTO configuration (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added) VALUES ('".self::esc($d[0])."','".$d[0]."','".self::esc($d[1])."','".self::esc($d[2])."'," . $groupId . ",0,NOW())");
        }
        if (!self::one("SELECT account_id FROM jns_checks_bank_accounts LIMIT 1")) {
            self::q("INSERT INTO jns_checks_bank_accounts (name,bank_name,opening_balance_cents,opening_date,next_check_number,date_added) VALUES ('Operating','',0,'".self::today()."',1001,NOW())");
        }
    }

    public static function setting(string $k, string $def=''): string {
        if (defined($k)) return (string)constant($k);
        $r = self::one("SELECT configuration_value FROM configuration WHERE configuration_key='".self::esc($k)."'");
        return $r ? (string)$r['configuration_value'] : $def;
    }
    public static function setSetting(string $k, string $v): void {
        self::q("UPDATE configuration SET configuration_value='".self::esc($v)."', last_modified=NOW() WHERE configuration_key='".self::esc($k)."'");
    }
    public static function zbSetting(string $k, string $def=''): string {
        $r=self::one("SELECT setting_value FROM jns_checks_settings WHERE setting_key='".self::esc($k)."'");
        return $r ? (string)$r['setting_value'] : $def;
    }
    public static function setZbSetting(string $k, string $v): void {
        self::q("INSERT INTO jns_checks_settings (setting_key,setting_value) VALUES ('".self::esc($k)."','".self::esc($v)."') ON DUPLICATE KEY UPDATE setting_value='".self::esc($v)."'");
    }
    public static function currentAdmin(): array {
        $id = (int)($_SESSION['admin_id'] ?? 0);
        $r = $id ? self::one("SELECT admin_id, admin_name, admin_profile FROM admin WHERE admin_id=$id") : null;
        return $r ? ['id'=>(int)$r['admin_id'],'name'=>(string)$r['admin_name'],'profile'=>(int)$r['admin_profile']] : ['id'=>0,'name'=>'','profile'=>0];
    }
    public static function canMoney(): bool {
        $profile=self::currentAdmin()['profile'];
        if ($profile===1) return true; // Superuser can never be locked out.
        $allowed = array_map('intval', array_filter(array_map('trim', explode(',', self::setting('JNS_CHECKS_ALLOWED_PROFILES','1')))));
        return in_array($profile, $allowed, true);
    }
    public static function audit(string $action, string $type, int $id, array $detail=[]): void {
        $a = self::currentAdmin();
        self::q("INSERT INTO jns_checks_audit (admin_id,admin_name,action,entity_type,entity_id,detail,created_at) VALUES (".$a['id'].",'".self::esc($a['name'])."','".self::esc($action)."','".self::esc($type)."',$id,'".self::esc(json_encode($detail))."',NOW())");
    }
    public static function privateBase(): string { return dirname(rtrim(DIR_FS_CATALOG,'/')) . '/private/jns_checks'; }
    public static function privateDirIsSafe(): bool {
        $base=self::privateBase();
        $doc=isset($_SERVER['DOCUMENT_ROOT']) ? rtrim((string)$_SERVER['DOCUMENT_ROOT'],'/') : '';
        if ($doc==='') return true;
        // Resolve symlinks via the nearest existing ancestor of each path.
        $resolve=function(string $p): string {
            $p=rtrim(str_replace('\\','/',$p),'/');
            $suffix='';
            while($p!=='' && !file_exists($p)){ $suffix='/'.basename($p).$suffix; $p=dirname($p); }
            $real=$p!=='' ? realpath($p) : false;
            return rtrim(str_replace('\\','/',$real!==false?$real:$p),'/').$suffix;
        };
        $realBase=$resolve($base); $realDoc=$resolve($doc);
        // If private base is document root or below it, unsafe.
        return !($realBase===$realDoc || strpos($realBase.'/', $realDoc.'/')===0);
    }
    public static function privateDirError(): string {
        return self::privateDirIsSafe() ? '' : 'Private file storage would fall inside the web root on this subfolder install, so Zen Books refused to store the file. Move the store/private folder outside the document root or ask your host for a non-web-accessible private directory.';
    }
    public static function privateDir(string $sub=''): string {
        $base = self::privateBase();
        $dir = $sub ? $base.'/'.$sub : $base;
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        foreach(array_unique([$base,$dir]) as $d){
            if (is_dir($d)) {
                if (!is_file($d.'/.htaccess')) @file_put_contents($d.'/.htaccess',"<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
                if (!is_file($d.'/index.html')) @file_put_contents($d.'/index.html','');
            }
        }
        return $dir;
    }
    /** Order statuses excluded from profit/tax/deposit figures. Setting overrides name lookup. */
    public static function excludedOrderStatusIds(): array {
        $raw=self::tableExists('jns_checks_settings') ? trim(self::zbSetting('excluded_order_status_ids','')) : '';
        if ($raw!=='') return array_values(array_unique(array_filter(array_map('intval',explode(',',$raw)))));
        if (!self::tableExists('orders_status')) return [];
        $rows=self::rows("SELECT orders_status_id, orders_status_name FROM orders_status");
        $ids=[];
        foreach($rows as $r){ if (preg_match('/cancel|refund|quote/i',(string)$r['orders_status_name'])) $ids[]=(int)$r['orders_status_id']; }
        return array_values(array_unique($ids));
    }
    public static function excludedStatusSql(string $column='orders_status'): string {
        $ids=self::excludedOrderStatusIds();
        return $ids ? $column.' NOT IN ('.implode(',',$ids).')' : '1=1';
    }

    // Vendors / accounts / bills
    public static function accounts(): array { return self::rows("SELECT * FROM jns_checks_bank_accounts WHERE active=1 ORDER BY sort_order, account_id"); }
    public static function account(int $id) { return self::one("SELECT * FROM jns_checks_bank_accounts WHERE account_id=$id"); }
    public static function accountType($a): string { $t=is_array($a)?(string)($a['account_type']??'bank'):(string)$a; return in_array($t,['bank','paypal','cash','other'],true)?$t:'bank'; }
    public static function accountTypeLabel($a): string { return ['bank'=>'Bank','paypal'=>'PayPal','cash'=>'Cash','other'=>'Other'][self::accountType($a)]; }
    public static function accountLabel(array $a): string { $n=trim((string)$a['name']); $b=trim((string)($a['bank_name']??'')); return $b!=='' && stripos($n,$b)===false ? $n.' — '.$b : $n; }
    /** Add an account (bank, PayPal, cash, other). Returns [account_id,error]. */
    public static function addAccount(array $d): array {
        global $db;
        if (!self::canMoney()) return [0,'Not allowed for your admin profile.'];
        $name=trim((string)($d['name']??'')); if ($name==='') return [0,'Account name required.'];
        $type=self::accountType((string)($d['account_type']??'bank'));
        if (self::one("SELECT account_id FROM jns_checks_bank_accounts WHERE active=1 AND LOWER(name)='".self::esc(strtolower($name))."' AND account_type='".self::esc($type)."'")) return [0,'An active '.$name.' account already exists — not added twice.'];
        $open=self::validDate($d['opening_date']??'') ? $d['opening_date'] : self::today();
        $sort=(int)(self::one("SELECT COALESCE(MAX(sort_order),0)+1 AS s FROM jns_checks_bank_accounts")['s']??1);
        self::q("INSERT INTO jns_checks_bank_accounts (name,bank_name,account_type,account_last4,opening_balance_cents,opening_date,next_check_number,active,sort_order,date_added) VALUES ('".self::esc($name)."','".self::esc($d['bank_name']??'')."','".self::esc($type)."','".self::esc(substr(preg_replace('/\D/','',(string)($d['account_last4']??'')),-4))."',".self::cents($d['opening_balance']??'0').",'$open',".max(1,(int)($d['next_check_number']??1001)).",1,$sort,NOW())");
        $id=(int)$db->Insert_ID(); self::audit('account_create','bank_account',$id,['name'=>$name,'account_type'=>$type,'opening_balance_cents'=>self::cents($d['opening_balance']??'0'),'opening_date'=>$open]);
        return [$id,''];
    }
    public static function totalBalance(): int { $t=0; foreach(self::accounts() as $a) $t+=self::balance((int)$a['account_id']); return $t; }
    /**
     * Paired transfer between two Zen Books accounts: -amount out of source,
     * +amount into destination, same source_ref. Net across accounts is $0,
     * so a PayPal-to-bank transfer is never counted as new income twice.
     * Idempotent on $token. Returns [source_ref,error].
     */
    public static function transfer(int $fromId,int $toId,string $date,int $cents,string $memo='',string $token=''): array {
        if (!self::canMoney()) return ['','Not allowed for your admin profile.'];
        if ($fromId<=0||$toId<=0||$fromId===$toId) return ['','Pick two different accounts for the transfer.'];
        if ($cents<=0) return ['','Enter a transfer amount above $0.'];
        if (!self::validDate($date)) return ['','Enter a valid transfer date (YYYY-MM-DD).'];
        $from=self::account($fromId); $to=self::account($toId);
        if (!$from||!$to||!(int)$from['active']||!(int)$to['active']) return ['','Pick active accounts for the transfer.'];
        $token=preg_replace('/[^A-Za-z0-9_-]/','',$token); if ($token==='') $token=bin2hex(random_bytes(8));
        $ref='transfer-'.$token;
        if (self::one("SELECT entry_id FROM jns_checks_register_entries WHERE source_ref='".self::esc($ref)."'")) return [$ref,'']; // double-submit: already recorded once
        $memo=trim($memo);
        self::addRegisterEntry($fromId,$date,'transfer_out','Transfer to '.self::accountLabel($to),$memo,-$cents,$ref);
        self::addRegisterEntry($toId,$date,'transfer_in','Transfer from '.self::accountLabel($from),$memo,$cents,$ref);
        self::audit('account_transfer','bank_account',$fromId,['to_account_id'=>$toId,'amount_cents'=>$cents,'date'=>$date,'source_ref'=>$ref]);
        return [$ref,''];
    }
    /** Payee categories: 'vendor' = materials/supplies companies; 'contractor' = people/crews doing work for your business (paid via Bills/Pay Bills, 1099-tracked, never W-2 payroll). */
    public static function payeeType($d): string { $t=is_array($d)?($d['payee_type']??'vendor'):$d; return $t==='contractor' ? 'contractor' : 'vendor'; }
    public static function payeeTypeLabel($t): string { return self::payeeType($t)==='contractor' ? 'Contractor' : 'Vendor'; }
    public static function vendors(?string $type=null): array {
        $year=(int)date('Y'); $w=$type!==null ? " AND v.payee_type='".self::payeeType($type)."'" : '';
        return self::rows("SELECT v.*, COALESCE((SELECT SUM(b.amount_cents-b.amount_paid_cents) FROM jns_checks_bills b WHERE b.vendor_id=v.vendor_id AND b.status IN ('open','partial')),0) AS open_cents, COALESCE((SELECT SUM(p.amount_cents) FROM jns_checks_payments p WHERE p.vendor_id=v.vendor_id AND p.status<>'void' AND YEAR(p.payment_date)=$year),0) AS paid_ytd_cents, (SELECT COUNT(*) FROM jns_checks_bills b WHERE b.vendor_id=v.vendor_id) AS bills_n, (SELECT COUNT(*) FROM jns_checks_payments p WHERE p.vendor_id=v.vendor_id) AS payments_n FROM jns_checks_vendors v WHERE v.active=1$w ORDER BY v.name");
    }
    public static function vendor(int $id) { return self::one("SELECT * FROM jns_checks_vendors WHERE vendor_id=$id"); }
    public static function termsLabel($days): string { $d=(int)$days; return $d===0?'COD':'Net '.$d; }
    public static function termsDaysFromInput(array $d): int {
        $sel=(string)($d['terms_select']??'');
        if ($sel==='custom') return max(0,(int)($d['terms_custom_days']??30));
        if ($sel!=='' && is_numeric($sel)) return max(0,(int)$sel);
        return max(0,(int)($d['default_terms_days']??30));
    }
    public static function vendorOpenCents(int $id): int {
        $r=self::one("SELECT COALESCE(SUM(amount_cents-amount_paid_cents),0) AS open_cents FROM jns_checks_bills WHERE vendor_id=$id AND status IN ('open','partial')");
        return (int)($r['open_cents']??0);
    }
    /** Warning string if vendor open balance exceeds credit limit (0 limit = no limit set). */
    public static function creditWarning(array $v, ?int $openCents=null): string {
        $limit=(int)($v['credit_limit_cents']??0);
        if ($limit<=0) return '';
        $open=$openCents ?? self::vendorOpenCents((int)$v['vendor_id']);
        if ($open>$limit) return 'OVER CREDIT LIMIT: '.($v['name']??'Vendor').' open '.self::money($open).' vs limit '.self::money($limit).' ('.self::money($open-$limit).' over).';
        if ($open>= (int)($limit*0.9)) return 'Near credit limit: '.($v['name']??'Vendor').' open '.self::money($open).' of '.self::money($limit).' limit.';
        return '';
    }
    /** Days until due (negative = overdue), null if no due date. */
    public static function daysUntilDue($due): ?int {
        if (!$due || !self::validDate((string)$due)) return null;
        $today=new DateTime(self::today()); $d=new DateTime((string)$due);
        return (int)$today->diff($d)->format('%r%a');
    }
    public static function dueLabel($due): string {
        $n=self::daysUntilDue($due); if ($n===null) return '';
        if ($n<0) return 'OVERDUE '.abs($n).' day'.(abs($n)===1?'':'s');
        if ($n===0) return 'DUE TODAY';
        if ($n<=7) return 'Due in '.$n.' day'.($n===1?'':'s').' — due soon';
        return $n.' days left';
    }
    /** Open bills sorted by due date with due tracking, for dashboard/bills. */
    public static function dueTracker(): array {
        $rows=self::openBills();
        foreach($rows as &$r){ $r['days_left']=self::daysUntilDue($r['due_date']); $r['due_label']=self::dueLabel($r['due_date']); }
        unset($r);
        usort($rows,function($a,$b){ $ad=$a['due_date']??'9999-12-31'; $bd=$b['due_date']??'9999-12-31'; return strcmp((string)$ad,(string)$bd) ?: ((int)$a['bill_id']<=> (int)$b['bill_id']); });
        return $rows;
    }
    public static function addVendor(array $d): int {
        global $db;
        self::q("INSERT INTO jns_checks_vendors (name,remit_name,address1,address2,city,state,postcode,phone,email,account_number,default_terms_days,credit_limit_cents,default_category,payee_type,is_1099,notes,date_added,last_modified) VALUES ('".self::esc($d['name'])."','".self::esc($d['remit_name']??'')."','".self::esc($d['address1']??'')."','".self::esc($d['address2']??'')."','".self::esc($d['city']??'')."','".self::esc($d['state']??'')."','".self::esc($d['postcode']??'')."','".self::esc($d['phone']??'')."','".self::esc($d['email']??'')."','".self::esc($d['account_number']??'')."',".self::termsDaysFromInput($d).",".max(0,self::cents($d['credit_limit']??($d['credit_limit_cents']??0))).",'".self::esc($d['default_category']??'')."','".self::payeeType($d)."',".(!empty($d['is_1099'])||self::payeeType($d)==='contractor'?1:0).",'".self::esc($d['notes']??'')."',NOW(),NOW())");
        $id = (int)$db->Insert_ID(); self::audit('vendor_create','vendor',$id,['name'=>$d['name'],'payee_type'=>self::payeeType($d)]); return $id;
    }
    public static function updateVendor(int $id, array $d): void {
        if ($id<=0) return;
        self::q("UPDATE jns_checks_vendors SET name='".self::esc($d['name']??'')."',remit_name='".self::esc($d['remit_name']??'')."',address1='".self::esc($d['address1']??'')."',address2='".self::esc($d['address2']??'')."',city='".self::esc($d['city']??'')."',state='".self::esc($d['state']??'')."',postcode='".self::esc($d['postcode']??'')."',phone='".self::esc($d['phone']??'')."',email='".self::esc($d['email']??'')."',account_number='".self::esc($d['account_number']??'')."',default_terms_days=".self::termsDaysFromInput($d).",credit_limit_cents=".max(0,self::cents($d['credit_limit']??0)).",default_category='".self::esc($d['default_category']??'')."',payee_type='".self::payeeType($d)."',is_1099=".(!empty($d['is_1099'])||self::payeeType($d)==='contractor'?1:0).",notes='".self::esc($d['notes']??'')."',last_modified=NOW() WHERE vendor_id=$id");
        self::audit('vendor_update','vendor',$id,['name'=>$d['name']??'','payee_type'=>self::payeeType($d),'terms_days'=>self::termsDaysFromInput($d),'credit_limit_cents'=>max(0,self::cents($d['credit_limit']??0))]);
    }
    /** Vendors/contractors removed from the pick lists (active=0), for cleanup/reactivation. */
    public static function inactiveVendors(): array {
        return self::rows("SELECT v.*, (SELECT COUNT(*) FROM jns_checks_bills b WHERE b.vendor_id=v.vendor_id) AS bills_n, (SELECT COUNT(*) FROM jns_checks_payments p WHERE p.vendor_id=v.vendor_id) AS payments_n FROM jns_checks_vendors v WHERE v.active=0 ORDER BY v.name");
    }
    /** History guard counts for remove/deactivate: all bills, open bills, all payments. */
    public static function vendorUsage(int $id): array {
        $r=self::one("SELECT (SELECT COUNT(*) FROM jns_checks_bills WHERE vendor_id=$id) AS bills_n, (SELECT COUNT(*) FROM jns_checks_bills WHERE vendor_id=$id AND status IN ('open','partial')) AS open_bills_n, (SELECT COUNT(*) FROM jns_checks_payments WHERE vendor_id=$id) AS payments_n");
        return ['bills_n'=>(int)($r['bills_n']??0),'open_bills_n'=>(int)($r['open_bills_n']??0),'payments_n'=>(int)($r['payments_n']??0)];
    }
    /**
     * Remove a vendor/contractor from the cleanup list. Returns [message, error].
     * Guard: open/partial bills block removal entirely (pay or void them first).
     * Any bill/payment history => deactivate only (active=0): hidden from every
     * pick list, history/reports/1099 preserved, reactivatable below.
     * No history at all => row deleted permanently.
     */
    public static function removeVendor(int $id): array {
        $v=self::vendor($id);
        if (!$v) return ['','Vendor not found — it may already have been removed.'];
        $label=self::payeeTypeLabel($v['payee_type']??'vendor');
        $u=self::vendorUsage($id);
        if ($u['open_bills_n']>0) {
            return ['', $label.' "'.($v['name']??'').'" still has '.$u['open_bills_n'].' open bill'.($u['open_bills_n']===1?'':'s').' ('.self::money(self::vendorOpenCents($id)).' open) — pay or void those first, then remove. Nothing was changed.'];
        }
        if ($u['bills_n']>0 || $u['payments_n']>0) {
            self::q("UPDATE jns_checks_vendors SET active=0, last_modified=NOW() WHERE vendor_id=$id");
            self::audit('vendor_deactivate','vendor',$id,['name'=>$v['name'],'payee_type'=>self::payeeType($v['payee_type']??'vendor'),'bills_n'=>$u['bills_n'],'payments_n'=>$u['payments_n']]);
            return [$label.' "'.($v['name']??'').'" removed from the list (deactivated). Its '.$u['bills_n'].' bill'.($u['bills_n']===1?'':'s').' and '.$u['payments_n'].' payment'.($u['payments_n']===1?'':'s').' stay in history/reports; reactivate it any time under "Removed vendors" below.',''];
        }
        self::q("DELETE FROM jns_checks_vendors WHERE vendor_id=$id");
        self::audit('vendor_delete','vendor',$id,['name'=>$v['name'],'payee_type'=>self::payeeType($v['payee_type']??'vendor')]);
        return [$label.' "'.($v['name']??'').'" deleted — it had no bills or payments.',''];
    }
    /** Bring a deactivated vendor/contractor back onto the pick lists. Returns [message, error]. */
    public static function reactivateVendor(int $id): array {
        $v=self::vendor($id);
        if (!$v) return ['','Vendor not found.'];
        if ((int)($v['active']??1)===1) return [self::payeeTypeLabel($v['payee_type']??'vendor').' "'.($v['name']??'').'" is already active.',''];
        self::q("UPDATE jns_checks_vendors SET active=1, last_modified=NOW() WHERE vendor_id=$id");
        self::audit('vendor_reactivate','vendor',$id,['name'=>$v['name'],'payee_type'=>self::payeeType($v['payee_type']??'vendor')]);
        return [self::payeeTypeLabel($v['payee_type']??'vendor').' "'.($v['name']??'').'" reactivated — back on the list.',''];
    }
    public static function bills(string $status=''): array {
        $w = $status ? "WHERE b.status='".self::esc($status)."'" : '';
        return self::rows("SELECT b.*, v.name AS vendor_name, (b.amount_cents-b.amount_paid_cents) AS balance_cents FROM jns_checks_bills b JOIN jns_checks_vendors v ON v.vendor_id=b.vendor_id $w ORDER BY b.due_date, b.bill_id");
    }
    public static function openBills(): array { return self::rows("SELECT b.*, v.name AS vendor_name, v.account_number, v.credit_limit_cents, v.default_terms_days, v.payee_type, (b.amount_cents-b.amount_paid_cents) AS balance_cents FROM jns_checks_bills b JOIN jns_checks_vendors v ON v.vendor_id=b.vendor_id WHERE b.status IN ('open','partial') ORDER BY v.payee_type, v.name, b.due_date, b.bill_id"); }
    public static function bill(int $id) { return self::one("SELECT b.*, v.name AS vendor_name FROM jns_checks_bills b JOIN jns_checks_vendors v ON v.vendor_id=b.vendor_id WHERE b.bill_id=$id"); }
    /** Returns [bill_id, error] */
    public static function addBill(array $d): array {
        global $db;
        $vid=(int)$d['vendor_id']; $inv=trim((string)$d['invoice_number']);
        if ($vid<=0 || $inv==='') return [0,'Vendor and invoice number are required.'];
        $vv=self::vendor($vid);
        if (!$vv) return [0,'Vendor not found.'];
        if ((int)($vv['active']??1)!==1) return [0,'"'.($vv['name']??'Vendor').'" was removed from the vendor list — reactivate it on the Vendors tab before entering a bill.'];
        $dup = self::one("SELECT bill_id FROM jns_checks_bills WHERE vendor_id=$vid AND invoice_number='".self::esc($inv)."'");
        if ($dup) return [0,'Duplicate bill: this vendor already has invoice '.$inv.' (bill #'.$dup['bill_id'].'). Hard stop — not entered.'];
        $amt = self::cents($d['amount']);
        if ($amt===0) return [0,'Enter a bill amount (negative for a credit memo).'];
        $billDate = self::validDate($d['bill_date']??'') ? $d['bill_date'] : self::today();
        $due = self::validDate($d['due_date']??'') ? $d['due_date'] : null;
        if (!$due) { $v=self::vendor($vid); $due=(new DateTime($billDate))->modify('+'.max(0,(int)($v['default_terms_days']??30)).' days')->format('Y-m-d'); }
        self::q("INSERT INTO jns_checks_bills (vendor_id,invoice_number,bill_date,due_date,amount_cents,status,memo,entered_by_admin_id,date_added,last_modified) VALUES ($vid,'".self::esc($inv)."','$billDate','$due',$amt,'open','".self::esc($d['memo']??'')."',".self::currentAdmin()['id'].",NOW(),NOW())");
        $id=(int)$db->Insert_ID();
        if (!empty($d['line_description']) || !empty($d['category'])) {
            self::q("INSERT INTO jns_checks_bill_lines (bill_id,description,category,amount_cents) VALUES ($id,'".self::esc($d['line_description']??'')."','".self::esc($d['category']??'')."',$amt)");
        }
        self::audit('bill_create','bill',$id,['vendor_id'=>$vid,'invoice'=>$inv,'amount_cents'=>$amt]);
        return [$id,''];
    }
    public static function attachBillFile(int $billId, array $file): string {
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) return '';
        $ext = strtolower(pathinfo($file['name']??'', PATHINFO_EXTENSION));
        if (!in_array($ext,['pdf','jpg','jpeg','png','eml','msg'],true)) return 'Bill file must be PDF, JPG, PNG, EML or MSG.';
        if (($file['size']??0) > 20*1024*1024) return 'Bill file too large (20MB max).';
        if (($e=self::privateDirError())!=='') return $e;
        $stored = bin2hex(random_bytes(16)).'.'.$ext;
        $dest = self::privateDir('bills').'/'.$stored;
        if (!move_uploaded_file($file['tmp_name'],$dest)) return 'Could not store bill file.';
        @chmod($dest,0640);
        self::q("INSERT INTO jns_checks_bill_files (bill_id,original_filename,stored_filename,mime_type,file_size,sha256,uploaded_by,uploaded_at) VALUES ($billId,'".self::esc($file['name'])."','$stored','".['pdf'=>'application/pdf','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','eml'=>'message/rfc822','msg'=>'application/vnd.ms-outlook'][$ext]."',".(int)$file['size'].",'".hash_file('sha256',$dest)."',".self::currentAdmin()['id'].",NOW())");
        self::audit('bill_file_upload','bill',$billId,['file'=>$file['name']]);
        return '';
    }
    public static function billFiles(int $billId): array { return self::rows("SELECT * FROM jns_checks_bill_files WHERE bill_id=$billId ORDER BY file_id"); }
    public static function billFile(int $fileId) { return self::one("SELECT * FROM jns_checks_bill_files WHERE file_id=$fileId"); }

    public static function refreshBill(int $billId): void {
        $r = self::one("SELECT COALESCE(SUM(a.amount_cents+a.discount_cents),0) AS paid FROM jns_checks_payment_allocations a JOIN jns_checks_payments p ON p.payment_id=a.payment_id WHERE a.bill_id=$billId AND p.status<>'void'");
        $b = self::one("SELECT amount_cents, status FROM jns_checks_bills WHERE bill_id=$billId");
        if (!$b || $b['status']==='void') return;
        $paid=(int)$r['paid']; $amt=(int)$b['amount_cents'];
        $status = ($paid>=$amt && $amt>0) || ($amt<0 && $paid<=$amt) ? 'paid' : ($paid!==0 ? 'partial' : 'open');
        // credit fully applied: allocations negative summing to amount
        if ($amt<0 && $paid===$amt) $status='paid';
        self::q("UPDATE jns_checks_bills SET amount_paid_cents=$paid, status='$status', last_modified=NOW() WHERE bill_id=$billId");
    }

    /**
     * Pay run. $items: [bill_id => ['pay'=>cents,'discount'=>cents]]
     * Returns [payment_ids, error]
     */
    public static function payRun(int $accountId, string $date, int $startCheck, array $items, string $runToken, string $method='check'): array {
        global $db;
        if (!self::canMoney()) return [[],'Your admin profile is not allowed to print/pay checks.'];
        if (!self::validDate($date)) return [[],'Enter a valid payment date (YYYY-MM-DD).'];
        $existing = self::rows("SELECT payment_id FROM jns_checks_payments WHERE run_token='".self::esc($runToken)."' AND run_token<>''");
        if ($existing) return [array_map(fn($r)=>(int)$r['payment_id'],$existing),'']; // idempotent double-submit
        // group by vendor
        $byVendor=[];
        foreach ($items as $billId=>$it) {
            $pay=(int)$it['pay']; $disc=(int)($it['discount']??0);
            if ($pay===0 && $disc===0) continue;
            $b=self::bill((int)$billId); if (!$b) return [[],'Bill #'.$billId.' not found.'];
            $bal=(int)$b['amount_cents']-(int)$b['amount_paid_cents'];
            if ($bal>0 && $pay+$disc>$bal) return [[],'Payment exceeds balance on invoice '.$b['invoice_number'].'.'];
            if ($bal<0 && $pay<$bal) return [[],'Credit applied exceeds credit on invoice '.$b['invoice_number'].'.'];
            $byVendor[(int)$b['vendor_id']][]=['bill'=>$b,'pay'=>$pay,'discount'=>$disc];
        }
        if (!$byVendor) return [[],'Select at least one bill to pay.'];
        $acct=self::account($accountId); if (!$acct) return [[],'Pick an account.'];
        if ($method==='check' && self::accountType($acct)!=='bank') return [[],'Printed checks can only come from a bank account — '.self::accountLabel($acct).' is a '.self::accountTypeLabel($acct).' account. Pick Method: PayPal/ACH/Card/Other, or choose the bank account.'];
        $checkNo=$startCheck;
        // validate check numbers free
        if ($method==='check') {
            foreach ($byVendor as $vid=>$lines) {
                $total=array_sum(array_column($lines,'pay'));
                if ($total<=0) return [[],'Check total for a vendor is zero or negative — carry the credit forward instead.'];
                $used=self::one("SELECT payment_id FROM jns_checks_payments WHERE account_id=$accountId AND check_number=$checkNo");
                if (!$used) $used=self::one("SELECT entry_id AS payment_id FROM jns_checks_register_entries WHERE account_id=$accountId AND check_number=$checkNo");
                if ($used) return [[],'Check number '.$checkNo.' was already used (never reused). Pick the next number on your stock.'];
                $checkNo++;
            }
        }
        $checkNo=$startCheck; $paymentIds=[];
        foreach ($byVendor as $vid=>$lines) {
            $total=array_sum(array_column($lines,'pay'));
            $v=self::vendor($vid);
            $memo = !empty($v['account_number']) ? 'Acct #'.$v['account_number'] : '';
            $cn = $method==='check' ? $checkNo : 'NULL';
            self::q("INSERT INTO jns_checks_payments (account_id,vendor_id,payment_date,method,check_number,amount_cents,memo,status,run_token,created_by_admin_id,date_added) VALUES ($accountId,$vid,'".self::esc($date)."','".self::esc($method)."',$cn,$total,'".self::esc($memo)."','".($method==='check'?'printed':'recorded')."','".self::esc($runToken)."',".self::currentAdmin()['id'].",NOW())");
            $pid=(int)$db->Insert_ID(); $paymentIds[]=$pid;
            foreach ($lines as $l) {
                self::q("INSERT INTO jns_checks_payment_allocations (payment_id,bill_id,amount_cents,discount_cents) VALUES ($pid,".(int)$l['bill']['bill_id'].",".$l['pay'].",".$l['discount'].")");
                self::refreshBill((int)$l['bill']['bill_id']);
            }
            self::q("INSERT INTO jns_checks_register_entries (account_id,entry_date,type,payee_or_source,memo,amount_cents,check_number,payment_id,status,created_by_admin_id,date_added) VALUES ($accountId,'".self::esc($date)."','".($method==='check'?'check':'withdrawal')."','".self::esc($v['remit_name']?:$v['name'])."','".self::esc($memo)."',".(-$total).",$cn,$pid,'uncleared',".self::currentAdmin()['id'].",NOW())");
            self::audit($method==='check'?'check_print':'payment_record','payment',$pid,['vendor_id'=>$vid,'check_number'=>$method==='check'?$checkNo:null,'amount_cents'=>$total]);
            if ($method==='check') $checkNo++;
        }
        if ($method==='check') self::q("UPDATE jns_checks_bank_accounts SET next_check_number=".max((int)$acct['next_check_number'],$checkNo)." WHERE account_id=$accountId");
        return [$paymentIds,''];
    }

    /**
     * Preview only: validate/group exactly like payRun and return pseudo-payments
     * for the PDF renderer. No payment, allocation, register, bill-status, or
     * next-check-number writes — previewing consumes nothing.
     * Returns [payments, error]
     */
    public static function previewPayments(int $accountId, string $date, array $items, string $method='check'): array {
        if (!self::canMoney()) return [[],'Your admin profile is not allowed to print/pay checks.'];
        if ($method!=='check') return [[],'Preview is for printed checks — pick Method: Check (print), or just Record the ACH/card/cash payment instead.'];
        $byVendor=[];
        foreach ($items as $billId=>$it) {
            $pay=(int)$it['pay']; $disc=(int)($it['discount']??0);
            if ($pay===0 && $disc===0) continue;
            $b=self::bill((int)$billId); if (!$b) return [[],'Bill #'.$billId.' not found.'];
            $bal=(int)$b['amount_cents']-(int)$b['amount_paid_cents'];
            if ($bal>0 && $pay+$disc>$bal) return [[],'Payment exceeds balance on invoice '.$b['invoice_number'].'.'];
            if ($bal<0 && $pay<$bal) return [[],'Credit applied exceeds credit on invoice '.$b['invoice_number'].'.'];
            $byVendor[(int)$b['vendor_id']][]=['bill'=>$b,'pay'=>$pay,'discount'=>$disc];
        }
        if (!$byVendor) return [[],'Type a Pay amount on at least one bill to preview.'];
        if (!self::account($accountId)) return [[],'Pick a bank account.'];
        $payments=[];
        foreach ($byVendor as $vid=>$lines) {
            $total=array_sum(array_column($lines,'pay'));
            if ($total<=0) return [[],'Check total for a vendor is zero or negative — carry the credit forward instead.'];
            $v=self::vendor($vid);
            $allocs=[];
            foreach ($lines as $l) $allocs[]=['invoice_number'=>$l['bill']['invoice_number'],'bill_date'=>$l['bill']['bill_date'],'bill_amount'=>(int)$l['bill']['amount_cents'],'discount_cents'=>$l['discount'],'amount_cents'=>$l['pay']];
            $payments[]=['payment_id'=>0,'account_id'=>$accountId,'vendor_id'=>$vid,'payment_date'=>$date,
                'method'=>'check','check_number'=>null,'amount_cents'=>$total,
                'memo'=>!empty($v['account_number']) ? 'Acct #'.$v['account_number'] : '',
                'vendor_name'=>$v['name'],'remit_name'=>$v['remit_name'],'address1'=>$v['address1'],'address2'=>$v['address2'],
                'city'=>$v['city'],'state'=>$v['state'],'postcode'=>$v['postcode'],'account_number'=>$v['account_number'],
                '_allocations'=>$allocs];
        }
        return [$payments,''];
    }

    public static function payment(int $id) { return self::one("SELECT p.*, v.name AS vendor_name, v.remit_name, v.address1, v.address2, v.city, v.state, v.postcode, v.account_number FROM jns_checks_payments p JOIN jns_checks_vendors v ON v.vendor_id=p.vendor_id WHERE p.payment_id=$id"); }
    public static function payments(array $ids): array { if(!$ids) return []; return self::rows("SELECT p.*, v.name AS vendor_name, v.remit_name, v.address1, v.address2, v.city, v.state, v.postcode, v.account_number FROM jns_checks_payments p JOIN jns_checks_vendors v ON v.vendor_id=p.vendor_id WHERE p.payment_id IN (".implode(',',array_map('intval',$ids)).") ORDER BY p.check_number, p.payment_id"); }
    public static function allocations(int $paymentId): array { return self::rows("SELECT a.*, b.invoice_number, b.bill_date, b.amount_cents AS bill_amount FROM jns_checks_payment_allocations a JOIN jns_checks_bills b ON b.bill_id=a.bill_id WHERE a.payment_id=$paymentId ORDER BY b.bill_date"); }

    public static function voidPayment(int $paymentId, string $reason): string {
        if (!self::canMoney()) return 'Your admin profile is not allowed to void checks.';
        if (trim($reason)==='') return 'A void reason is required.';
        $p=self::payment($paymentId); if (!$p) return 'Payment not found.';
        if ($p['status']==='void') return 'Already void.';
        $entry=self::one("SELECT * FROM jns_checks_register_entries WHERE payment_id=$paymentId ORDER BY entry_id DESC LIMIT 1");
        if ($entry && $entry['reconciliation_id']) {
            $rec=self::one("SELECT status FROM jns_checks_reconciliations WHERE reconciliation_id=".(int)$entry['reconciliation_id']);
            if ($rec && $rec['status']==='balanced') return 'This check cleared a finalized reconciliation — reopen that reconciliation first.';
        }
        if ($p['status']==='cleared') return 'This check is cleared — reopen its reconciliation first.';
        self::q("UPDATE jns_checks_payments SET status='void', void_reason='".self::esc($reason)."', voided_by=".self::currentAdmin()['id'].", voided_at=NOW() WHERE payment_id=$paymentId");
        self::q("UPDATE jns_checks_register_entries SET status='void', reconciliation_id=NULL WHERE payment_id=$paymentId");
        foreach (self::allocations($paymentId) as $a) self::refreshBill((int)$a['bill_id']);
        self::audit('check_void','payment',$paymentId,['check_number'=>$p['check_number'],'amount_cents'=>(int)$p['amount_cents'],'reason'=>$reason]);
        return '';
    }
    /** Void + reissue same allocations with next check number. Returns [new_id,error] */
    public static function reissuePayment(int $paymentId, string $reason='Reprint'): array {
        global $db;
        $p=self::payment($paymentId); if (!$p) return [0,'Payment not found.'];
        $allocs=self::allocations($paymentId);
        $err=self::voidPayment($paymentId,$reason); if ($err) return [0,$err];
        $acct=self::account((int)$p['account_id']);
        $items=[]; foreach($allocs as $a) $items[(int)$a['bill_id']]=['pay'=>(int)$a['amount_cents'],'discount'=>(int)$a['discount_cents']];
        [$ids,$err2]=self::payRun((int)$p['account_id'], self::today(), (int)$acct['next_check_number'], $items, bin2hex(random_bytes(8)), 'check');
        if ($err2 || !$ids) return [0,$err2?:'Reissue failed.'];
        self::q("UPDATE jns_checks_payments SET replaces_payment_id=$paymentId WHERE payment_id=".$ids[0]);
        self::audit('check_reprint','payment',$ids[0],['replaces'=>$paymentId]);
        return [$ids[0],''];
    }

    // Register
    public static function register(int $accountId): array {
        $acct=self::account($accountId); $bal=(int)($acct['opening_balance_cents']??0);
        $rows=self::rows("SELECT * FROM jns_checks_register_entries WHERE account_id=$accountId ORDER BY entry_date, entry_id");
        foreach ($rows as &$r) { if ($r['status']!=='void') $bal+=(int)$r['amount_cents']; $r['balance_cents']=$bal; }
        return $rows;
    }
    public static function balance(int $accountId): int {
        $acct=self::account($accountId);
        $r=self::one("SELECT COALESCE(SUM(amount_cents),0) AS s FROM jns_checks_register_entries WHERE account_id=$accountId AND status<>'void'");
        return (int)($acct['opening_balance_cents']??0)+(int)$r['s'];
    }
    public static function addRegisterEntry(int $accountId,string $date,string $type,string $payee,string $memo,int $signedCents,string $sourceRef=''): int {
        global $db;
        if (!self::validDate($date)) $date=self::today();
        self::q("INSERT INTO jns_checks_register_entries (account_id,entry_date,type,payee_or_source,memo,amount_cents,source_ref,status,created_by_admin_id,date_added) VALUES ($accountId,'".self::esc($date)."','".self::esc($type)."','".self::esc($payee)."','".self::esc($memo)."',$signedCents,'".self::esc($sourceRef)."','uncleared',".self::currentAdmin()['id'].",NOW())");
        $id=(int)$db->Insert_ID(); self::audit('register_add','register_entry',$id,['type'=>$type,'amount_cents'=>$signedCents]); return $id;
    }
    /**
     * Suggested deposits from store/POS orders, grouped by day, not yet posted.
     * PayPal-paid orders suggest into a PayPal account only; every other
     * account excludes PayPal orders. That keeps a PayPal sale from being
     * counted once as a bank deposit and again when it transfers from PayPal.
     */
    public static function depositSuggestions(int $days=14, int $accountId=0): array {
        $since=(new DateTime(self::today()))->modify('-'.$days.' days')->format('Y-m-d');
        $acct=$accountId?self::account($accountId):null;
        $isPaypal=$acct && self::accountType($acct)==='paypal';
        $paypalSql="(LOWER(COALESCE(payment_module_code,'')) LIKE 'paypal%' OR LOWER(COALESCE(payment_method,'')) LIKE '%paypal%')";
        $payFilter=$isPaypal ? $paypalSql : 'NOT '.$paypalSql;
        try {
            $rows=self::rows("SELECT DATE(date_purchased) AS d, COUNT(*) AS n, COALESCE(SUM(order_total),0) AS total FROM orders WHERE date_purchased>='$since 00:00:00' AND ".self::excludedStatusSql('orders_status')." AND $payFilter GROUP BY DATE(date_purchased) ORDER BY d DESC");
        } catch (Exception $e) { return []; }
        $out=[];
        foreach($rows as $r){
            $ref=($isPaypal?'orders-paypal-':'orders-').$r['d'];
            if (self::one("SELECT entry_id FROM jns_checks_register_entries WHERE source_ref='".self::esc($ref)."' AND status<>'void'")) continue;
            $out[]=['date'=>$r['d'],'orders'=>(int)$r['n'],'cents'=>(int)round(((float)$r['total'])*100),'ref'=>$ref];
        }
        return $out;
    }
    public static function auditLog(int $limit=100): array { return self::rows("SELECT * FROM jns_checks_audit ORDER BY audit_id DESC LIMIT ".max(1,$limit)); }
    public static function dashboard(): array {
        $open=self::one("SELECT COALESCE(SUM(amount_cents-amount_paid_cents),0) AS s, COUNT(*) AS n FROM jns_checks_bills WHERE status IN ('open','partial')");
        $week=(new DateTime(self::today()))->modify('+7 days')->format('Y-m-d');
        $due=self::one("SELECT COALESCE(SUM(amount_cents-amount_paid_cents),0) AS s FROM jns_checks_bills WHERE status IN ('open','partial') AND due_date<='$week'");
        $out=self::one("SELECT COUNT(*) AS n, COALESCE(SUM(amount_cents),0) AS s FROM jns_checks_payments WHERE method='check' AND status='printed'");
        return ['open_cents'=>(int)$open['s'],'open_n'=>(int)$open['n'],'due_week_cents'=>(int)$due['s'],'outstanding_n'=>(int)$out['n'],'outstanding_cents'=>(int)$out['s']];
    }

    public static function amountInWords(int $cents): string {
        $dollars=intdiv(abs($cents),100); $c=abs($cents)%100;
        $words=self::numberWords($dollars);
        return ucfirst($words).' and '.str_pad((string)$c,2,'0',STR_PAD_LEFT).'/100';
    }
    private static function numberWords(int $n): string {
        if ($n===0) return 'zero';
        $ones=['','one','two','three','four','five','six','seven','eight','nine','ten','eleven','twelve','thirteen','fourteen','fifteen','sixteen','seventeen','eighteen','nineteen'];
        $tens=['','','twenty','thirty','forty','fifty','sixty','seventy','eighty','ninety'];
        $scales=[[1000000000,'billion'],[1000000,'million'],[1000,'thousand'],[100,'hundred']];
        foreach($scales as [$v,$name]){ if($n>=$v){ $q=intdiv($n,$v); $r=$n%$v; return self::numberWords($q).' '.$name.($r?' '.self::numberWords($r):''); } }
        if ($n>=20){ $q=intdiv($n,10); $r=$n%10; return $tens[$q].($r?'-'.$ones[$r]:''); }
        return $ones[$n];
    }
}
