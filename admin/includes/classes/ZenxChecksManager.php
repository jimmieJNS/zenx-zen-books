<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** Zen Books (ZenxChecks) Phases 1-3 manager. Money = integer cents. MyISAM. */
class ZenxChecksManager
{
    /** Canonical time zone name, or null when unknown (F27). The plain
     *  timezone_identifiers_list() leaves out older names PHP still
     *  uses (US/Eastern, EST, GMT, Etc/GMT+5), so Settings refused the
     *  store's own zone it had filled in itself and nothing saved.
     *  ALL_WITH_BC includes them; matching ignores case (PHP accepts
     *  america/new_york). Legacy aliases map to their modern name so
     *  the saved value also constructs on a stripped tz database. */
    public static function canonicalTimezone($tz): ?string {
        $tz=trim((string)$tz); if ($tz==='') return null;
        $legacy=['us/eastern'=>'America/New_York','us/central'=>'America/Chicago','us/mountain'=>'America/Denver',
          'us/pacific'=>'America/Los_Angeles','us/alaska'=>'America/Anchorage','us/hawaii'=>'Pacific/Honolulu',
          'us/arizona'=>'America/Phoenix','us/east-indiana'=>'America/Indiana/Indianapolis',
          'us/indiana-starke'=>'America/Indiana/Knox','us/michigan'=>'America/Detroit','us/samoa'=>'Pacific/Pago_Pago',
          'us/aleutian'=>'America/Adak','canada/eastern'=>'America/Toronto','canada/central'=>'America/Winnipeg',
          'canada/mountain'=>'America/Edmonton','canada/pacific'=>'America/Vancouver','canada/atlantic'=>'America/Halifax',
          'canada/newfoundland'=>'America/St_Johns','canada/saskatchewan'=>'America/Regina','canada/yukon'=>'America/Whitehorse',
          'est5edt'=>'America/New_York','cst6cdt'=>'America/Chicago','mst7mdt'=>'America/Denver','pst8pdt'=>'America/Los_Angeles',
          'gmt0'=>'GMT','uct'=>'UTC','universal'=>'UTC','zulu'=>'UTC','greenwich'=>'GMT'];
        $lower=strtolower($tz);
        if (isset($legacy[$lower])) return $legacy[$lower];
        foreach (timezone_identifiers_list(DateTimeZone::ALL_WITH_BC) as $name)
            if (strtolower($name)===$lower) return $name;
        return null;
    }
    public static function timezone(): string {
        $tz = '';
        // Avoid a settings-table query before schema exists during install.
        try { $tz = self::tableExists('zenx_checks_settings') ? self::zbSetting('timezone','') : ''; } catch (Throwable $e) { $tz=''; }
        return self::canonicalTimezone($tz) ?? self::canonicalTimezone(date_default_timezone_get() ?: 'UTC') ?? 'UTC';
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
        $tables=['zenx_checks_bank_accounts','zenx_checks_vendors','zenx_checks_bills','zenx_checks_bill_lines','zenx_checks_bill_files','zenx_checks_payments','zenx_checks_payment_allocations','zenx_checks_register_entries','zenx_checks_reconciliations','zenx_checks_statement_files','zenx_checks_statement_lines','zenx_checks_audit','zenx_checks_settings','zenx_checks_employees','zenx_checks_employee_recurring','zenx_checks_pay_runs','zenx_checks_pay_run_items','zenx_checks_pay_run_lines','zenx_checks_labor_jobs','zenx_melio_payments','zenx_melio_vendors','zenx_time_clock_employees','zenx_time_clock_events','configuration_group','configuration','admin_pages_to_profiles','admin','orders_products_attributes','orders_products','orders_total','orders_status','orders','products'];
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
    /** Typed amount to cents, or null when it cannot be read (F23/L12).
     *  Unreadable is NOT zero: a form that saved 1.234,50 as 0.00 and
     *  reported success lost real money. Empty stays 0 (a blank optional
     *  amount). A trailing comma with 1-2 digits is a decimal comma
     *  (12,50 = 12.50, F22); other commas must be thousands separators
     *  (1,234.50). European 1.234,50, letters (12.5O) and amounts over
     *  9,999,999,999 are unreadable: every amount field must check for
     *  null and refuse, naming the field, before saving anything. */
    public static function centsOrNull($v): ?int {
        if (is_array($v)||is_object($v)) return null;
        $v=trim((string)$v); if ($v==='') return 0;
        $neg=false;
        if (preg_match('/^\(.*\)$/',$v)) { $neg=true; $v=trim(substr($v,1,-1)); }
        if (substr($v,-1)==='-') { $neg=true; $v=trim(substr($v,0,-1)); }
        // Strict number shape first (F23): a space inside a number is
        // not removed (12 50 is not 1,250.00) and a comma before three
        // digits after a zero is not a thousands separator (0,625 and
        // ,625 are unreadable, not 625.00). A real thousands space or
        // comma stays: 1 234,50 and 1,250.00 read as before.
        $v=trim(str_replace('$','',$v));
        if (!preg_match('/\d/',$v) || !preg_match('/^[+-]? *(?:\d+|[1-9]\d{0,2}(?:[ ,]\d{3})+)?(?:,\d{1,2}|\.\d*)?$/',$v)) return null;
        $v=preg_replace('/,(\d{1,2})$/','.$1',str_replace(['$',' '],'',$v));
        if (preg_match('/,(?!\d{3}(?!\d))/',$v)) return null;
        $v=str_replace(',','',$v);
        if (!is_numeric($v) || abs((float)$v)>9999999999) return null;
        $c=(int)round(((float)$v)*100);
        return $neg?-abs($c):$c;
    }
    /** centsOrNull for callers that already know the value is readable
     *  (a stored/formatted amount); unreadable still reads as 0 here, so
     *  typed form fields must use centsOrNull + amountError instead. */
    public static function cents($v): int { return self::centsOrNull($v) ?? 0; }
    /** Message naming the field when a typed amount cannot be read, '' if fine. */
    public static function amountError($v, string $label): string {
        if (self::centsOrNull($v)!==null) return '';
        $shown=is_scalar($v)?trim((string)$v):'';
        return 'The '.$label.' amount'.($shown!==''?' "'.mb_substr($shown,0,40).'"':'').' could not be read — nothing was saved. Type it like 1234.50 (a decimal comma like 12,50 also works); amounts over 9,999,999,999 are refused.';
    }
    /** Typed plain number (hours, percentages, rates), or null unreadable
     *  (F23). A decimal comma reads as in amounts (38,5 hours = 38.5);
     *  38:30 and abc are refused, never cut off at the bad character the
     *  way a plain (float) cast cut them. Empty is 0. A trailing % is ok. */
    public static function decimalOrNull($v): ?float {
        if (is_array($v)||is_object($v)) return null;
        $v=trim((string)$v); if ($v==='') return 0.0;
        if (substr($v,-1)==='%') $v=trim(substr($v,0,-1));
        // Strict number shape first (F23): hours/percentages/rates are
        // often typed with three decimals, so 8,125 must not become
        // 8125 hours and 0,625 must not become a 625% tax rate; a space
        // inside a number is not removed either (38 30 is not 3830).
        // Unclear shapes are refused; three decimals take a point.
        if (!preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+|\d*,\d{1,2})$/',$v)) return null;
        $v=preg_replace('/,(\d{1,2})$/','.$1',str_replace(' ','',$v));
        if (preg_match('/,(?!\d{3}(?!\d))/',$v)) return null;
        $v=str_replace(',','',$v);
        if (!is_numeric($v) || abs((float)$v)>9999999999) return null;
        return (float)$v;
    }
    /** Message naming the field when a typed number cannot be read, '' if fine. */
    public static function decimalError($v, string $label): string {
        if (self::decimalOrNull($v)!==null) return '';
        $shown=is_scalar($v)?trim((string)$v):'';
        return 'The '.$label.($shown!==''?' "'.mb_substr($shown,0,40).'"':'').' could not be read — nothing was saved. Type a plain number like 38.5 (a decimal comma like 38,5 also works; for three decimals use a point, like 8.125; hours-and-minutes like 38:30 does not).';
    }
    /** Typed whole number (alignment offsets, retention months), null if unreadable. Empty is 0. */
    public static function intOrNull($v): ?int {
        if (is_array($v)||is_object($v)) return null;
        $v=trim((string)$v); if ($v==='') return 0;
        if (!preg_match('/^[+-]?\d+$/',$v)) return null;
        $n=(float)$v;
        return abs($n)>2147483647 ? null : (int)$n;
    }
    public static function intError($v, string $label): string {
        if (self::intOrNull($v)!==null) return '';
        $shown=is_scalar($v)?trim((string)$v):'';
        return 'The '.$label.($shown!==''?' "'.mb_substr($shown,0,40).'"':'').' could not be read — nothing was saved. Type a whole number.';
    }
    /** Typed check number (L11): 1..2147483647 (the INT column), or null.
     *  A long bank reference typed here used to end in database error 1264. */
    public static function checkNumberOrNull($v): ?int {
        if (is_array($v)||is_object($v)) return null;
        $v=trim((string)$v);
        if (!preg_match('/^\d+$/',$v)) return null;
        $n=ltrim($v,'0'); if ($n==='') return null;
        if (strlen($n)>10 || (float)$n>2147483647) return null;
        return (int)$n;
    }
    public static function checkNumberError($v, string $label='check number'): string {
        if (self::checkNumberOrNull($v)!==null) return '';
        $shown=is_scalar($v)?trim((string)$v):'';
        return 'The '.$label.($shown!==''?' "'.mb_substr($shown,0,40).'"':'').' is not a usable check number — nothing was saved. Type the number printed on the check stock (1 to 2,147,483,647).';
    }
    /** Cut text to its column length before saving (L10): a value longer
     *  than its VARCHAR column is a database error (1406) in strict mode,
     *  never a saved entry. mb_substr so accented letters are never split. */
    public static function cut($v, int $max): string {
        if (is_array($v)||is_object($v)) return '';
        return mb_substr((string)$v,0,$max,'UTF-8');
    }
    public static function money(int $c): string { return ($c<0?'-$':'$') . number_format(abs($c)/100, 2); }
    public static function esc($s): string { global $db; if (is_array($s)||is_object($s)) $s=''; return $db->prepare_input((string)$s); }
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
        if(function_exists('imagecreatefromstring')){ $im=@imagecreatefromstring($data); if($im===false) return false; $im=null; }
        return true;
    }
    public static function validDate($d): bool { if(!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$d,$m)) return false; return checkdate((int)$m[2],(int)$m[3],(int)$m[1]); }

    public static function ensureSchema(): void
    {
        $t = [
        "CREATE TABLE IF NOT EXISTS zenx_checks_bank_accounts (account_id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, bank_name VARCHAR(100) DEFAULT '', account_type VARCHAR(20) NOT NULL DEFAULT 'bank', account_last4 VARCHAR(4) DEFAULT '', opening_balance_cents BIGINT NOT NULL DEFAULT 0, opening_date DATE NULL, next_check_number INT NOT NULL DEFAULT 1001, check_stock_format VARCHAR(30) NOT NULL DEFAULT 'voucher', align_x INT NOT NULL DEFAULT 0, align_y INT NOT NULL DEFAULT 0, active TINYINT NOT NULL DEFAULT 1, sort_order INT NOT NULL DEFAULT 0, date_added DATETIME NULL) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_vendors (vendor_id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL, remit_name VARCHAR(150) DEFAULT '', address1 VARCHAR(150) DEFAULT '', address2 VARCHAR(150) DEFAULT '', city VARCHAR(100) DEFAULT '', state VARCHAR(50) DEFAULT '', postcode VARCHAR(20) DEFAULT '', country VARCHAR(100) DEFAULT 'United States', phone VARCHAR(50) DEFAULT '', email VARCHAR(150) DEFAULT '', account_number VARCHAR(100) DEFAULT '', default_terms_days INT NOT NULL DEFAULT 30, credit_limit_cents BIGINT NOT NULL DEFAULT 0, default_category VARCHAR(100) DEFAULT '', payee_type VARCHAR(20) NOT NULL DEFAULT 'vendor', is_1099 TINYINT NOT NULL DEFAULT 0, tax_id_last4 VARCHAR(4) DEFAULT '', manufacturers_id INT NULL, notes TEXT, active TINYINT NOT NULL DEFAULT 1, date_added DATETIME NULL, last_modified DATETIME NULL, KEY idx_name (name)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_bills (bill_id INT AUTO_INCREMENT PRIMARY KEY, vendor_id INT NOT NULL, invoice_number VARCHAR(100) NOT NULL, bill_date DATE NOT NULL, due_date DATE NULL, amount_cents BIGINT NOT NULL, amount_paid_cents BIGINT NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'open', archived TINYINT NOT NULL DEFAULT 0, archived_at DATETIME NULL, memo VARCHAR(255) DEFAULT '', entered_by_admin_id INT NOT NULL DEFAULT 0, date_added DATETIME NULL, last_modified DATETIME NULL, UNIQUE KEY uq_vendor_invoice (vendor_id, invoice_number), KEY idx_status_due (status, due_date)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_bill_lines (line_id INT AUTO_INCREMENT PRIMARY KEY, bill_id INT NOT NULL, description VARCHAR(255) DEFAULT '', category VARCHAR(100) DEFAULT '', amount_cents BIGINT NOT NULL DEFAULT 0, KEY idx_bill (bill_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_bill_files (file_id INT AUTO_INCREMENT PRIMARY KEY, bill_id INT NOT NULL, original_filename VARCHAR(255) NOT NULL, stored_filename VARCHAR(255) NOT NULL, mime_type VARCHAR(100) DEFAULT '', file_size INT NOT NULL DEFAULT 0, sha256 VARCHAR(64) DEFAULT '', uploaded_by INT NOT NULL DEFAULT 0, uploaded_at DATETIME NULL, KEY idx_bill (bill_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_payments (payment_id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, vendor_id INT NOT NULL, payment_date DATE NOT NULL, method VARCHAR(20) NOT NULL DEFAULT 'check', check_number INT NULL, amount_cents BIGINT NOT NULL, memo VARCHAR(255) DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT 'printed', cleared_date DATE NULL, reconciliation_id INT NULL, void_reason VARCHAR(255) DEFAULT '', voided_by INT NULL, voided_at DATETIME NULL, replaces_payment_id INT NULL, run_token VARCHAR(64) DEFAULT '', created_by_admin_id INT NOT NULL DEFAULT 0, date_added DATETIME NULL, UNIQUE KEY uq_account_check (account_id, check_number), KEY idx_vendor (vendor_id), KEY idx_run (run_token)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_payment_allocations (allocation_id INT AUTO_INCREMENT PRIMARY KEY, payment_id INT NOT NULL, bill_id INT NOT NULL, amount_cents BIGINT NOT NULL, discount_cents BIGINT NOT NULL DEFAULT 0, KEY idx_payment (payment_id), KEY idx_bill (bill_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_register_entries (entry_id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, entry_date DATE NOT NULL, type VARCHAR(30) NOT NULL, payee_or_source VARCHAR(200) DEFAULT '', memo VARCHAR(255) DEFAULT '', amount_cents BIGINT NOT NULL, check_number INT NULL, payment_id INT NULL, source_ref VARCHAR(100) DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT 'uncleared', cleared_date DATE NULL, reconciliation_id INT NULL, created_by_admin_id INT NOT NULL DEFAULT 0, date_added DATETIME NULL, KEY idx_account_date (account_id, entry_date), KEY idx_source (source_ref)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_reconciliations (reconciliation_id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, statement_date DATE NULL, statement_ending_balance_cents BIGINT NOT NULL DEFAULT 0, beginning_balance_cents BIGINT NOT NULL DEFAULT 0, cleared_total_cents BIGINT NOT NULL DEFAULT 0, outstanding_checks_cents BIGINT NOT NULL DEFAULT 0, outstanding_deposits_cents BIGINT NOT NULL DEFAULT 0, difference_cents BIGINT NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'in_progress', statement_file_id INT NULL, started_by INT NULL, completed_by INT NULL, completed_at DATETIME NULL, notes TEXT) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_statement_files (file_id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, original_filename VARCHAR(255) DEFAULT '', stored_filename VARCHAR(255) DEFAULT '', file_type VARCHAR(10) DEFAULT '', file_size INT NOT NULL DEFAULT 0, sha256 VARCHAR(64) DEFAULT '', uploaded_by INT NULL, uploaded_at DATETIME NULL, period_start DATE NULL, period_end DATE NULL, ending_balance_cents BIGINT NULL, status VARCHAR(20) DEFAULT 'parsed') ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_statement_lines (line_id INT AUTO_INCREMENT PRIMARY KEY, file_id INT NOT NULL, line_date DATE NULL, description VARCHAR(255) DEFAULT '', check_number INT NULL, amount_cents BIGINT NOT NULL DEFAULT 0, fitid VARCHAR(100) DEFAULT '', matched_entry_id INT NULL, match_status VARCHAR(20) DEFAULT 'unmatched', match_reason VARCHAR(255) DEFAULT '', KEY idx_file (file_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_labor_jobs (job_id INT AUTO_INCREMENT PRIMARY KEY, job_name VARCHAR(200) NOT NULL, work_order VARCHAR(100) DEFAULT '', payee_name VARCHAR(150) DEFAULT '', labor_cents BIGINT NOT NULL DEFAULT 0, paid_bp INT NOT NULL DEFAULT 10000, markup_bp INT NOT NULL DEFAULT 2500, installer_cents BIGINT NOT NULL DEFAULT 0, store_cents BIGINT NOT NULL DEFAULT 0, status VARCHAR(30) NOT NULL DEFAULT 'quoted', bill_id INT NULL, notes TEXT, date_added DATETIME NULL, last_modified DATETIME NULL, KEY idx_status (status), KEY idx_wo (work_order)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_audit (audit_id INT AUTO_INCREMENT PRIMARY KEY, admin_id INT NOT NULL DEFAULT 0, admin_name VARCHAR(100) DEFAULT '', action VARCHAR(50) NOT NULL, entity_type VARCHAR(50) DEFAULT '', entity_id INT NOT NULL DEFAULT 0, detail TEXT, created_at DATETIME NULL, KEY idx_created (created_at)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($t as $sql) self::q($sql);

        // ---- Phases 2-3 schema ----
        $t2 = [
        "CREATE TABLE IF NOT EXISTS zenx_checks_settings (setting_key VARCHAR(120) PRIMARY KEY, setting_value TEXT) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_employees (employee_id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL, address1 VARCHAR(150) DEFAULT '', address2 VARCHAR(150) DEFAULT '', city VARCHAR(100) DEFAULT '', state VARCHAR(50) DEFAULT '', postcode VARCHAR(20) DEFAULT '', hire_date DATE NULL, active TINYINT NOT NULL DEFAULT 1, pay_type VARCHAR(20) NOT NULL DEFAULT 'hourly', hourly_rate_cents BIGINT NOT NULL DEFAULT 0, salary_period_cents BIGINT NOT NULL DEFAULT 0, frequency VARCHAR(20) NOT NULL DEFAULT 'weekly', overtime_multiplier_bp INT NOT NULL DEFAULT 15000, overtime_threshold_x100 INT NOT NULL DEFAULT 4000, exempt TINYINT NOT NULL DEFAULT 0, w4_filing_status VARCHAR(20) NOT NULL DEFAULT 'single', w4_dependents_cents BIGINT NOT NULL DEFAULT 0, w4_other_income_cents BIGINT NOT NULL DEFAULT 0, w4_deductions_cents BIGINT NOT NULL DEFAULT 0, w4_extra_withholding_cents BIGINT NOT NULL DEFAULT 0, ssn_last4 VARCHAR(4) DEFAULT '', time_clock_employee_id INT NULL, notes TEXT, date_added DATETIME NULL, last_modified DATETIME NULL, KEY idx_active (active)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_employee_recurring (recurring_id INT AUTO_INCREMENT PRIMARY KEY, employee_id INT NOT NULL, kind VARCHAR(20) NOT NULL, label VARCHAR(100) NOT NULL, taxable TINYINT NOT NULL DEFAULT 1, pre_tax TINYINT NOT NULL DEFAULT 0, calc_type VARCHAR(20) NOT NULL DEFAULT 'fixed', amount_cents BIGINT NOT NULL DEFAULT 0, percent_bp INT NOT NULL DEFAULT 0, cap_cents BIGINT NOT NULL DEFAULT 0, start_date DATE NULL, stop_date DATE NULL, active TINYINT NOT NULL DEFAULT 1, date_added DATETIME NULL, KEY idx_emp (employee_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_pay_runs (run_id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, period_start DATE NOT NULL, period_end DATE NOT NULL, pay_date DATE NOT NULL, frequency VARCHAR(20) NOT NULL DEFAULT 'weekly', status VARCHAR(20) NOT NULL DEFAULT 'draft', notes VARCHAR(255) DEFAULT '', created_by_admin_id INT NOT NULL DEFAULT 0, finalized_by INT NULL, finalized_at DATETIME NULL, void_reason VARCHAR(255) DEFAULT '', date_added DATETIME NULL, KEY idx_status (status)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_pay_run_items (item_id INT AUTO_INCREMENT PRIMARY KEY, run_id INT NOT NULL, employee_id INT NOT NULL, hours_regular_x100 INT NOT NULL DEFAULT 0, hours_overtime_x100 INT NOT NULL DEFAULT 0, gross_cents BIGINT NOT NULL DEFAULT 0, pre_tax_deductions_cents BIGINT NOT NULL DEFAULT 0, taxable_wages_cents BIGINT NOT NULL DEFAULT 0, federal_tax_cents BIGINT NOT NULL DEFAULT 0, state_tax_cents BIGINT NOT NULL DEFAULT 0, ss_tax_cents BIGINT NOT NULL DEFAULT 0, ss_wages_cents BIGINT NOT NULL DEFAULT 0, medicare_tax_cents BIGINT NOT NULL DEFAULT 0, medicare_wages_cents BIGINT NOT NULL DEFAULT 0, post_tax_deductions_cents BIGINT NOT NULL DEFAULT 0, net_cents BIGINT NOT NULL DEFAULT 0, employer_ss_cents BIGINT NOT NULL DEFAULT 0, employer_medicare_cents BIGINT NOT NULL DEFAULT 0, employer_futa_cents BIGINT NOT NULL DEFAULT 0, employer_suta_cents BIGINT NOT NULL DEFAULT 0, ytd_gross_cents BIGINT NOT NULL DEFAULT 0, ytd_taxable_cents BIGINT NOT NULL DEFAULT 0, ytd_federal_cents BIGINT NOT NULL DEFAULT 0, ytd_ss_wages_cents BIGINT NOT NULL DEFAULT 0, ytd_ss_tax_cents BIGINT NOT NULL DEFAULT 0, ytd_medicare_wages_cents BIGINT NOT NULL DEFAULT 0, ytd_medicare_tax_cents BIGINT NOT NULL DEFAULT 0, ytd_state_cents BIGINT NOT NULL DEFAULT 0, ytd_net_cents BIGINT NOT NULL DEFAULT 0, check_number INT NULL, register_entry_id INT NULL, status VARCHAR(20) NOT NULL DEFAULT 'draft', void_reason VARCHAR(255) DEFAULT '', date_added DATETIME NULL, UNIQUE KEY uq_run_emp (run_id, employee_id), KEY idx_emp (employee_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS zenx_checks_pay_run_lines (line_id INT AUTO_INCREMENT PRIMARY KEY, item_id INT NOT NULL, kind VARCHAR(20) NOT NULL, label VARCHAR(100) NOT NULL, amount_cents BIGINT NOT NULL DEFAULT 0, taxable TINYINT NOT NULL DEFAULT 1, pre_tax TINYINT NOT NULL DEFAULT 0, hours_x100 INT NOT NULL DEFAULT 0, rate_cents BIGINT NOT NULL DEFAULT 0, sort_order INT NOT NULL DEFAULT 0, KEY idx_item (item_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($t2 as $sql) self::q($sql);
        // additive columns on Phase 1 tables (idempotent)
        $adds = [
          ['zenx_checks_reconciliations','reopen_reason',"VARCHAR(255) DEFAULT ''"],
          ['zenx_checks_reconciliations','reopened_by',"INT NULL"],
          ['zenx_checks_reconciliations','reopened_at',"DATETIME NULL"],
          ['zenx_checks_reconciliations','created_at',"DATETIME NULL"],
          ['zenx_checks_reconciliations','updated_at',"DATETIME NULL"],
          ['zenx_checks_statement_files','notes',"TEXT"],
          ['zenx_checks_statement_files','duplicate_lines_skipped',"INT NOT NULL DEFAULT 0"],
          ['zenx_checks_statement_lines','match_score',"INT NOT NULL DEFAULT 0"],
          ['zenx_checks_statement_lines','ignore_reason',"VARCHAR(255) DEFAULT ''"],
          ['zenx_checks_statement_lines','created_entry_id',"INT NULL"],
          ['zenx_checks_statement_lines','duplicate_flag',"TINYINT NOT NULL DEFAULT 0"],
          ['zenx_checks_statement_lines','account_id',"INT NOT NULL DEFAULT 0"],
          ['zenx_checks_vendors','credit_limit_cents',"BIGINT NOT NULL DEFAULT 0"],
          ['zenx_checks_vendors','payee_type',"VARCHAR(20) NOT NULL DEFAULT 'vendor'"],
          ['zenx_checks_bills','archived',"TINYINT NOT NULL DEFAULT 0"],
          ['zenx_checks_bills','archived_at',"DATETIME NULL"],
        ];
        if (!self::columnExists('zenx_checks_bank_accounts','account_type')) self::q("ALTER TABLE zenx_checks_bank_accounts ADD COLUMN account_type VARCHAR(20) NOT NULL DEFAULT 'bank' AFTER bank_name");
        foreach ($adds as [$tbl,$col,$def]) {
            // columnExists() applies DB_PREFIX; a raw TABLE_NAME='$tbl' check
            // misses prefixed tables and re-adds existing columns (fatal).
            if (!self::columnExists($tbl,$col)) self::q("ALTER TABLE $tbl ADD COLUMN $col $def");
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
        $existingInstall = self::tableExists('zenx_checks_bank_accounts') && self::one("SELECT account_id FROM zenx_checks_bank_accounts LIMIT 1");
        $seeds['timezone'] = $existingInstall ? 'America/New_York' : (date_default_timezone_get() ?: 'UTC');
        $seeds['service_model_prefix'] = $existingInstall ? 'INST' : '';
        $seeds['labor_model_prefixes'] = 'INST';
        $seeds['labor_models'] = '';
        $seeds['labor_installer_rates'] = '';
        $seeds['excluded_order_status_ids'] = '';
        $seeds['tax_year_note'] = 'Seeded federal figures are 2025 estimates; verify for the current tax year.';
        foreach ($seeds as $k=>$v) self::q("INSERT IGNORE INTO zenx_checks_settings (setting_key, setting_value) VALUES ('".self::esc($k)."','".self::esc($v)."')");
        // Hidden configuration group: reuse ours by title, never claim a fixed id.
        $group=self::one("SELECT configuration_group_id FROM configuration_group WHERE configuration_group_title IN ('zenX Zen Books','Zen Books') ORDER BY configuration_group_id LIMIT 1");
        if (!$group) {
            self::q("INSERT INTO configuration_group (configuration_group_title, configuration_group_description, sort_order, visible) VALUES ('zenX Zen Books', 'zenX Zen Books checks and bank settings', 0, 0)");
            global $db; $groupId=(int)$db->Insert_ID();
        } else { $groupId=(int)$group['configuration_group_id']; self::q("UPDATE configuration_group SET configuration_group_title='zenX Zen Books', configuration_group_description='zenX Zen Books checks and bank settings' WHERE configuration_group_id=" . $groupId); }
        $defs = [
            ['JNS_CHECKS_ALLOWED_PROFILES','1','Admin profile ids allowed to see Dashboard/Register, download bill attachments, and print/void/reconcile (comma list)'],
            ['JNS_CHECKS_SIGNATURE_ENABLED','0','Print signature image on checks (1=yes, 0=hand-sign)'],
            ['JNS_CHECKS_SIGNATURE_FILE','','Signature image stored filename (outside web root)'],
            ['JNS_CHECKS_DEFAULT_ACCOUNT_ID','0','Default bank account id'],
            ['JNS_CHECKS_STATEMENT_RETENTION_MONTHS','24','Statement retention months (0=keep forever)'],
        ];
        foreach ($defs as $d) {
            self::q("INSERT IGNORE INTO configuration (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added) VALUES ('".self::esc($d[0])."','".$d[0]."','".self::esc($d[1])."','".self::esc($d[2])."'," . $groupId . ",0,NOW())");
        }
        if (!self::one("SELECT account_id FROM zenx_checks_bank_accounts LIMIT 1")) {
            self::q("INSERT INTO zenx_checks_bank_accounts (name,bank_name,opening_balance_cents,opening_date,next_check_number,date_added) VALUES ('Operating','',0,'".self::today()."',1001,NOW())");
        }
    }

    public static function setting(string $k, string $def=''): string {
        if (defined($k)) return (string)constant($k);
        $r = self::one("SELECT configuration_value FROM configuration WHERE configuration_key='".self::esc($k)."'");
        return $r ? (string)$r['configuration_value'] : $def;
    }
    public static function setSetting(string $k, string $v): void {
        self::q("UPDATE configuration SET configuration_value='".self::esc(self::cut($v,255))."', last_modified=NOW() WHERE configuration_key='".self::esc($k)."'");
    }
    public static function zbSetting(string $k, string $def=''): string {
        $r=self::one("SELECT setting_value FROM zenx_checks_settings WHERE setting_key='".self::esc($k)."'");
        return $r ? (string)$r['setting_value'] : $def;
    }
    public static function setZbSetting(string $k, string $v): void {
        self::q("INSERT INTO zenx_checks_settings (setting_key,setting_value) VALUES ('".self::esc(self::cut($k,120))."','".self::esc(self::cut($v,16000))."') ON DUPLICATE KEY UPDATE setting_value='".self::esc(self::cut($v,16000))."'");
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
        self::q("INSERT INTO zenx_checks_audit (admin_id,admin_name,action,entity_type,entity_id,detail,created_at) VALUES (".$a['id'].",'".self::esc(self::cut($a['name'],100))."','".self::esc(self::cut($action,50))."','".self::esc(self::cut($type,50))."',$id,'".self::esc(self::cut(json_encode($detail),16000))."',NOW())");
    }
    public static function privateBase(): string { $root = dirname(rtrim(DIR_FS_CATALOG,'/')) . '/private/'; return is_dir($root . 'jns_checks') ? $root . 'jns_checks' : $root . 'zenx_checks'; } // legacy private dir dual-read: existing financial files stay put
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
        $raw=self::tableExists('zenx_checks_settings') ? trim(self::zbSetting('excluded_order_status_ids','')) : '';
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
    public static function accounts(): array { return self::rows("SELECT * FROM zenx_checks_bank_accounts WHERE active=1 ORDER BY sort_order, account_id"); }
    public static function account(int $id) { return self::one("SELECT * FROM zenx_checks_bank_accounts WHERE account_id=$id"); }
    public static function accountType($a): string { $t=is_array($a)?(string)($a['account_type']??'bank'):(string)$a; return in_array($t,['bank','paypal','cash','card','other'],true)?$t:'bank'; }
    /** Display label for a bill-payment method (portal_card = paid by credit card on the vendor's own portal). */
    public static function paymentMethodLabel($m): string { $m=is_scalar($m)?(string)$m:''; return ['check'=>'Check','paypal'=>'PayPal','ach'=>'ACH','portal_card'=>'Credit card (vendor portal)','card'=>'Card','cash'=>'Cash','other'=>'Other'][$m] ?? ucfirst($m); }
    public static function accountTypeLabel($a): string { return ['bank'=>'Bank','paypal'=>'PayPal','cash'=>'Cash','card'=>'Credit card','other'=>'Other'][self::accountType($a)]; }
    public static function accountLabel(array $a): string { $n=trim((string)$a['name']); $b=trim((string)($a['bank_name']??'')); return $b!=='' && stripos($n,$b)===false ? $n.' — '.$b : $n; }
    /** Add an account (bank, PayPal, cash, credit card, other). Returns [account_id,error]. */
    public static function addAccount(array $d): array {
        global $db;
        if (!self::canMoney()) return [0,'Not allowed for your admin profile.'];
        $name=self::cut(trim((string)($d['name']??'')),100); if ($name==='') return [0,'Account name required.'];
        $type=self::accountType((string)($d['account_type']??'bank'));
        if (self::one("SELECT account_id FROM zenx_checks_bank_accounts WHERE active=1 AND LOWER(name)='".self::esc(strtolower($name))."' AND account_type='".self::esc($type)."'")) return [0,'An active '.$name.' account already exists — not added twice.'];
        if (($e=self::amountError($d['opening_balance']??'0','opening balance'))!=='') return [0,$e];
        $nextCheck=1001;
        if (isset($d['next_check_number']) && trim((string)$d['next_check_number'])!=='') {
            if (($e=self::checkNumberError($d['next_check_number'],'next check number'))!=='') return [0,$e];
            $nextCheck=self::checkNumberOrNull($d['next_check_number']);
        }
        $open=self::validDate($d['opening_date']??'') ? $d['opening_date'] : self::today();
        $sort=(int)(self::one("SELECT COALESCE(MAX(sort_order),0)+1 AS s FROM zenx_checks_bank_accounts")['s']??1);
        self::q("INSERT INTO zenx_checks_bank_accounts (name,bank_name,account_type,account_last4,opening_balance_cents,opening_date,next_check_number,active,sort_order,date_added) VALUES ('".self::esc($name)."','".self::esc(self::cut($d['bank_name']??'',100))."','".self::esc($type)."','".self::esc(substr(preg_replace('/\D/','',(string)($d['account_last4']??'')),-4))."',".self::cents($d['opening_balance']??'0').",'$open',$nextCheck,1,$sort,NOW())");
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
        $token=substr($token,0,80); $ref='transfer-'.$token;
        if (self::one("SELECT entry_id FROM zenx_checks_register_entries WHERE source_ref='".self::esc($ref)."'")) return [$ref,'']; // double-submit: already recorded once
        $memo=self::cut(trim($memo),255);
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
        return self::rows("SELECT v.*, COALESCE((SELECT SUM(b.amount_cents-b.amount_paid_cents) FROM zenx_checks_bills b WHERE b.vendor_id=v.vendor_id AND b.status IN ('open','partial')),0) AS open_cents, COALESCE((SELECT SUM(p.amount_cents) FROM zenx_checks_payments p WHERE p.vendor_id=v.vendor_id AND p.status<>'void' AND YEAR(p.payment_date)=$year),0) AS paid_ytd_cents, (SELECT COUNT(*) FROM zenx_checks_bills b WHERE b.vendor_id=v.vendor_id) AS bills_n, (SELECT COUNT(*) FROM zenx_checks_payments p WHERE p.vendor_id=v.vendor_id) AS payments_n FROM zenx_checks_vendors v WHERE v.active=1$w ORDER BY v.name");
    }
    public static function vendor(int $id) { return self::one("SELECT * FROM zenx_checks_vendors WHERE vendor_id=$id"); }
    public static function termsLabel($days): string { $d=(int)$days; return $d===0?'COD':'Net '.$d; }
    public static function termsDaysFromInput(array $d): int {
        $sel=(string)($d['terms_select']??'');
        if ($sel==='custom') return max(0,min(3650,(int)($d['terms_custom_days']??30)));
        if ($sel!=='' && is_numeric($sel)) return max(0,min(3650,(int)$sel));
        return max(0,min(3650,(int)($d['default_terms_days']??30)));
    }
    /** '' if the typed terms are readable; a custom-days box with abc in
     *  it used to save as COD (0 days) without a message (F23 sweep). */
    public static function termsError(array $d): string {
        if (($d['terms_select']??'')==='custom') {
            $v=$d['terms_custom_days']??'';
            if (self::intOrNull($v)===null || self::intOrNull($v)<0) return self::intError($v,'custom terms days')!==''?self::intError($v,'custom terms days'):'The custom terms days cannot be negative — nothing was saved.';
            // L13: millions of days put a bill due date past year 9999
            // and ended in database error 1292 when the bill was entered.
            if (self::intOrNull($v)>3650) return 'The custom terms days must be at most 3650 (10 years) — nothing was saved.';
        }
        return '';
    }
    public static function vendorOpenCents(int $id): int {
        $r=self::one("SELECT COALESCE(SUM(amount_cents-amount_paid_cents),0) AS open_cents FROM zenx_checks_bills WHERE vendor_id=$id AND status IN ('open','partial')");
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
        // Unreadable credit limit / terms: add nothing (the form names the
        // field first; this keeps a direct caller from saving 0.00, F23).
        if (self::centsOrNull($d['credit_limit']??($d['credit_limit_cents']??0))===null || self::termsError($d)!=='') return 0;
        self::q("INSERT INTO zenx_checks_vendors (name,remit_name,address1,address2,city,state,postcode,phone,email,account_number,default_terms_days,credit_limit_cents,default_category,payee_type,is_1099,notes,date_added,last_modified) VALUES ('".self::esc(self::cut($d['name']??'',150))."','".self::esc(self::cut($d['remit_name']??'',150))."','".self::esc(self::cut($d['address1']??'',150))."','".self::esc(self::cut($d['address2']??'',150))."','".self::esc(self::cut($d['city']??'',100))."','".self::esc(self::cut($d['state']??'',50))."','".self::esc(self::cut($d['postcode']??'',20))."','".self::esc(self::cut($d['phone']??'',50))."','".self::esc(self::cut($d['email']??'',150))."','".self::esc(self::cut($d['account_number']??'',100))."',".self::termsDaysFromInput($d).",".max(0,self::cents($d['credit_limit']??($d['credit_limit_cents']??0))).",'".self::esc(self::cut($d['default_category']??'',100))."','".self::payeeType($d)."',".(!empty($d['is_1099'])||self::payeeType($d)==='contractor'?1:0).",'".self::esc(self::cut($d['notes']??'',16000))."',NOW(),NOW())");
        $id = (int)$db->Insert_ID(); self::audit('vendor_create','vendor',$id,['name'=>$d['name'],'payee_type'=>self::payeeType($d)]); return $id;
    }
    public static function updateVendor(int $id, array $d): string {
        if ($id<=0) return 'Vendor not found.';
        if (($e=self::amountError($d['credit_limit']??'0','credit limit'))!=='') return $e;
        if (($e=self::termsError($d))!=='') return $e;
        $old=self::vendor($id);
        self::q("UPDATE zenx_checks_vendors SET name='".self::esc(self::cut($d['name']??'',150))."',remit_name='".self::esc(self::cut($d['remit_name']??'',150))."',address1='".self::esc(self::cut($d['address1']??'',150))."',address2='".self::esc(self::cut($d['address2']??'',150))."',city='".self::esc(self::cut($d['city']??'',100))."',state='".self::esc(self::cut($d['state']??'',50))."',postcode='".self::esc(self::cut($d['postcode']??'',20))."',phone='".self::esc(self::cut($d['phone']??'',50))."',email='".self::esc(self::cut($d['email']??'',150))."',account_number='".self::esc(self::cut($d['account_number']??'',100))."',default_terms_days=".self::termsDaysFromInput($d).",credit_limit_cents=".max(0,self::cents($d['credit_limit']??0)).",default_category='".self::esc(self::cut($d['default_category']??'',100))."',payee_type='".self::payeeType($d)."',is_1099=".(!empty($d['is_1099'])||self::payeeType($d)==='contractor'?1:0).",notes='".self::esc(self::cut($d['notes']??'',16000))."',last_modified=NOW() WHERE vendor_id=$id");
        // The pay-to (remit) name is who the check is made out to, and a
        // bill-entry profile may change it, so the audit log keeps the
        // old and new pay-to name and address for the owner to see.
        $addr=function($v){ return trim(implode(', ',array_filter([trim((string)($v['address1']??'')),trim((string)($v['address2']??'')),trim((string)($v['city']??'')),trim((string)($v['state']??'')),trim((string)($v['postcode']??''))]))); };
        self::audit('vendor_update','vendor',$id,['name'=>$d['name']??'','name_old'=>self::cut($old['name']??'',150),'payee_type'=>self::payeeType($d),'terms_days'=>self::termsDaysFromInput($d),'credit_limit_cents'=>max(0,self::cents($d['credit_limit']??0)),
            'remit_name_old'=>self::cut($old['remit_name']??'',150),'remit_name_new'=>self::cut($d['remit_name']??'',150),
            'address_old'=>self::cut($addr($old??[]),300),'address_new'=>self::cut($addr($d),300)]);
        return '';
    }
    /** Vendors/contractors removed from the pick lists (active=0), for cleanup/reactivation. */
    public static function inactiveVendors(): array {
        return self::rows("SELECT v.*, (SELECT COUNT(*) FROM zenx_checks_bills b WHERE b.vendor_id=v.vendor_id) AS bills_n, (SELECT COUNT(*) FROM zenx_checks_payments p WHERE p.vendor_id=v.vendor_id) AS payments_n FROM zenx_checks_vendors v WHERE v.active=0 ORDER BY v.name");
    }
    /** History guard counts for remove/deactivate: all bills, open bills, all payments. */
    public static function vendorUsage(int $id): array {
        $r=self::one("SELECT (SELECT COUNT(*) FROM zenx_checks_bills WHERE vendor_id=$id) AS bills_n, (SELECT COUNT(*) FROM zenx_checks_bills WHERE vendor_id=$id AND status IN ('open','partial')) AS open_bills_n, (SELECT COUNT(*) FROM zenx_checks_payments WHERE vendor_id=$id) AS payments_n");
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
            return ['', $label.' "'.($v['name']??'').'" still has '.$u['open_bills_n'].' open bill'.($u['open_bills_n']===1?'':'s').' ('.self::money(self::vendorOpenCents($id)).' open) — pay or void those first, then archive. Nothing was changed.'];
        }
        // Live Melio draft/sent payments block archiving too (when Melio
        // installed). Guard on the table existing first: Zen Cart admin
        // ends the request on a failed query, try/catch cannot save it,
        // and stores without the Melio plugin have no such table (F13).
        if (self::tableExists('zenx_melio_payments')) {
            $mp=self::one("SELECT COUNT(*) AS n FROM zenx_melio_payments WHERE vendor_id=$id AND status IN ('draft','approved','sent','processing')");
            if ((int)($mp['n']??0)>0) {
                return ['', $label.' "'.($v['name']??'').'" still has '.(int)$mp['n'].' live Melio payment'.((int)$mp['n']===1?'':'s').' (draft/approved/sent) — finish or cancel those first, then archive. Nothing was changed.'];
            }
        }
        if ($u['bills_n']>0 || $u['payments_n']>0) {
            self::q("UPDATE zenx_checks_vendors SET active=0, last_modified=NOW() WHERE vendor_id=$id");
            self::audit('vendor_deactivate','vendor',$id,['name'=>$v['name'],'payee_type'=>self::payeeType($v['payee_type']??'vendor'),'bills_n'=>$u['bills_n'],'payments_n'=>$u['payments_n']]);
            return [$label.' "'.($v['name']??'').'" archived (deactivated). Its '.$u['bills_n'].' bill'.($u['bills_n']===1?'':'s').' and '.$u['payments_n'].' payment'.($u['payments_n']===1?'':'s').' stay in history/reports; reactivate it any time under "Archived vendors" below.',''];
        }
        // No-history permanent delete: drop any Melio payee mapping so it
        // cannot orphan (only when Melio is installed; see F13 above).
        if (self::tableExists('zenx_melio_vendors')) {
            self::q("DELETE FROM zenx_melio_vendors WHERE vendor_id=$id");
        }
        self::q("DELETE FROM zenx_checks_vendors WHERE vendor_id=$id");
        self::audit('vendor_delete','vendor',$id,['name'=>$v['name'],'payee_type'=>self::payeeType($v['payee_type']??'vendor')]);
        return [$label.' "'.($v['name']??'').'" deleted — it had no bills or payments.',''];
    }
    /** Bring a deactivated vendor/contractor back onto the pick lists. Returns [message, error]. */
    public static function reactivateVendor(int $id): array {
        $v=self::vendor($id);
        if (!$v) return ['','Vendor not found.'];
        if ((int)($v['active']??1)===1) return [self::payeeTypeLabel($v['payee_type']??'vendor').' "'.($v['name']??'').'" is already active.',''];
        self::q("UPDATE zenx_checks_vendors SET active=1, last_modified=NOW() WHERE vendor_id=$id");
        self::audit('vendor_reactivate','vendor',$id,['name'=>$v['name'],'payee_type'=>self::payeeType($v['payee_type']??'vendor')]);
        return [self::payeeTypeLabel($v['payee_type']??'vendor').' "'.($v['name']??'').'" reactivated — back on the list.',''];
    }

    /**
     * Labor-check calculator (installer pay sheet).
     * Customer labor total already INCLUDES the store markup:
     *   installer check = labor x paid% / (1 + markup%)
     *   store keeps     = labor x paid% - installer check
     * Markup is per-site/per-job (no generic default). Markup 0 = no-markup
     * labor (whole paid labor goes to the installer). All money in cents;
     * paid/markup are basis points (10000 = 100%).
     * Returns [installer_cents, store_cents, paid_labor_cents].
     */
    public static function laborCheckCalc(int $laborCents, int $paidBp, int $markupBp): array {
        $paidBp=max(0,min(10000,$paidBp)); $markupBp=max(0,min(100000,$markupBp));
        $paidLabor=(int)round($laborCents*$paidBp/10000);
        $installer=$markupBp===0 ? $paidLabor : (int)round($paidLabor*10000/(10000+$markupBp));
        return [$installer, $paidLabor-$installer, $paidLabor];
    }

    /** Labor model prefixes for work orders (comma list, e.g. "INST,CAB-").
     *  Falls back to the service-model prefix, then INST, so existing
     *  installs keep printing the same lines until configured. */
    public static function laborModelPrefixes(): array {
        $raw=self::zbSetting('labor_model_prefixes','');
        if (trim($raw)==='') $raw=self::zbSetting('service_model_prefix','');
        if (trim($raw)==='') $raw='INST';
        return self::parseModelList($raw);
    }
    /** Exact extra labor models for work orders (comma list). */
    public static function laborExactModels(): array {
        return self::parseModelList(self::zbSetting('labor_models',''));
    }
    private static function parseModelList(string $raw): array {
        $out=[];
        foreach (explode(',', $raw) as $v) {
            $v=strtoupper(trim($v));
            if ($v!=='' && preg_match('/^[A-Z0-9][A-Z0-9._\/-]*$/', $v)) $out[]=$v;
        }
        return array_values(array_unique($out));
    }
    /** Per-model installer unit-rate overrides, "MODEL=65,OTHER=0" (dollars).
     *  A rate here wins over the markup math; 0 = no-pay service line. */
    /** Parse installer rate overrides once, for BOTH the Settings save
     *  check and the work-order use (A13-4): they used to read the same
     *  text differently, so INST-1=$65 worked but could not be saved,
     *  while INST-1=65%, INST-1=1 200 and CAB LABOR=65 saved and were
     *  then ignored. A rate is an amount ($65 and 1 200 = $1,200 read;
     *  65% does not), a model has no spaces. Returns [rates, error]. */
    public static function installerRatesParse(string $text): array {
        $out=[];
        foreach (explode(',', $text) as $pair) {
            if (trim($pair)==='') continue;
            $kv=explode('=',$pair,2);
            if (count($kv)!==2) return [[],'The installer rate overrides must be MODEL=rate pairs with a readable rate (for example CAB-LABOR=65) — nothing was saved.'];
            $model=strtoupper(trim($kv[0]));
            $cents=self::centsOrNull(trim($kv[1]));
            if (!preg_match('/^[A-Z0-9][A-Z0-9._\/-]*$/',$model) || trim($kv[1])==='' || $cents===null || $cents<0 || $cents>10000000)
                return [[],'The installer rate overrides must be MODEL=rate pairs with a readable rate from $0 to $100,000 and no spaces in the model (for example CAB-LABOR=65) — nothing was saved.'];
            $out[$model]=(float)($cents/100);
        }
        return [$out,''];
    }
    public static function laborInstallerRates(): array {
        // F28: a pair saved by an older version that cannot be read
        // (INST-2=65%, CAB LABOR=65, INST-2=) is left out on its own;
        // it must not switch off every readable rate. Settings refuses
        // such a pair on the next save, and the Labor Check tab warns
        // while one is still stored. A repeated model keeps the last
        // rate, as before.
        $rates=[]; $pairs=explode(',',self::zbSetting('labor_installer_rates',''));
        foreach ($pairs as $i=>$pair) {
            if (preg_match('/^\d{3}(?:\.\d*)?$/',trim($pairs[$i+1]??''))) continue; // 1,200 cut in two
            [$one,$err]=self::installerRatesParse($pair);
            if ($err==='') $rates=$one+$rates;
        }
        return $rates;
    }
    public static function isLaborModel(string $model): bool {
        $model=strtoupper(trim($model));
        if ($model==='') return false;
        if (in_array($model, self::laborExactModels(), true)) return true;
        foreach (self::laborModelPrefixes() as $prefix) {
            if (str_starts_with($model,$prefix)) return true;
        }
        return false;
    }
    /** SQL condition matching labor models on a products_model column. */
    public static function laborModelSql(string $column='products_model'): string {
        $parts=[];
        foreach (self::laborModelPrefixes() as $prefix)
            $parts[]=$column." LIKE '".self::esc($prefix)."%'";
        $exact=self::laborExactModels();
        if ($exact) {
            $quoted=array_map(fn($m)=>"'".self::esc($m)."'",$exact);
            $parts[]=$column.' IN ('.implode(',',$quoted).')';
        }
        return $parts ? '('.implode(' OR ',$parts).')' : '1=0';
    }

    /**
     * Work order for one store order: LABOR lines only, at installer
     * prices. Work-order number = order number (order 22830 -> WO22830).
     * Labor lines are the configured model prefixes / exact models
     * (Settings: labor_model_prefixes, labor_models). Customer labor
     * prices already include the store markup, so installer price =
     * customer price / (1 + markup%), unless a per-model installer rate
     * is configured (labor_installer_rates), which wins. Materials and
     * other trades' labor (not configured) never appear.
     * Returns [data|null, error]. Data: order, lines[], customer_cents,
     * installer_cents, store_cents, markup_bp.
     */
    public static function workOrderData(int $ordersId, int $markupBp): array {
        if ($ordersId<=0) return [null,'Enter an order number.'];
        if (!self::tableExists('orders') || !self::tableExists('orders_products')) return [null,'Orders tables not found.'];
        $o=self::one("SELECT o.orders_id,o.customers_name,o.customers_company,o.customers_telephone,o.delivery_name,o.delivery_company,o.delivery_street_address,o.delivery_suburb,o.delivery_city,o.delivery_state,o.delivery_postcode,o.date_purchased,o.orders_status,os.orders_status_name FROM orders o LEFT JOIN orders_status os ON os.orders_status_id=o.orders_status AND os.language_id=1 WHERE o.orders_id=$ordersId");
        if (!$o) return [null,'Order #'.$ordersId.' was not found.'];
        $markupBp=max(0,min(100000,$markupBp));
        $rows=self::rows("SELECT orders_products_id,products_model,products_name,products_quantity,final_price FROM orders_products WHERE orders_id=$ordersId AND ".self::laborModelSql('products_model')." ORDER BY orders_products_id");
        if (!$rows) return [null,'Order #'.$ordersId.' has no labor lines ('.implode(', ',array_merge(self::laborModelPrefixes(),self::laborExactModels())).'), so there is no work order to print.'];
        $rates=self::laborInstallerRates();
        $lines=[]; $cust=0; $inst=0;
        foreach($rows as $r){
            $qty=(float)$r['products_quantity']; $unit=(float)$r['final_price'];
            $modelKey=strtoupper(trim((string)$r['products_model']));
            $lineCust=(int)round($qty*$unit*100);
            if (array_key_exists($modelKey,$rates)) {
                $installerUnit=$rates[$modelKey];
                $lineInst=(int)round($qty*$installerUnit*100);
            } else {
                $installerUnit=($markupBp===0?$unit:$unit*10000/(10000+$markupBp));
                $lineInst=$markupBp===0 ? $lineCust : (int)round($lineCust*10000/(10000+$markupBp));
            }
            $attrs=[];
            if (self::tableExists('orders_products_attributes')) {
                foreach(self::rows("SELECT products_options,products_options_values FROM orders_products_attributes WHERE orders_products_id=".(int)$r['orders_products_id']." ORDER BY orders_products_attributes_id") as $a)
                    $attrs[]=trim($a['products_options'].': '.$a['products_options_values']);
            }
            $lines[]=['model'=>(string)$r['products_model'],'name'=>(string)$r['products_name'],'qty'=>$qty,
                'installer_unit'=>$installerUnit,
                'customer_cents'=>$lineCust,'installer_cents'=>$lineInst,'attributes'=>$attrs];
            $cust+=$lineCust; $inst+=$lineInst;
        }
        return [['order'=>$o,'lines'=>$lines,'customer_cents'=>$cust,'installer_cents'=>$inst,
            'store_cents'=>$cust-$inst,'markup_bp'=>$markupBp,'wo'=>'WO'.$ordersId],''];
    }
    /** Recent orders that contain labor lines, newest first. */
    public static function recentInstallOrders(int $limit=25): array {
        if (!self::tableExists('orders') || !self::tableExists('orders_products')) return [];
        $limit=max(1,min(100,$limit));
        return self::rows("SELECT o.orders_id,o.customers_name,o.delivery_city,o.date_purchased,COUNT(op.orders_products_id) AS inst_lines,SUM(op.products_quantity*op.final_price) AS labor_total FROM orders o JOIN orders_products op ON op.orders_id=o.orders_id AND ".self::laborModelSql('op.products_model')." GROUP BY o.orders_id,o.customers_name,o.delivery_city,o.date_purchased ORDER BY o.orders_id DESC LIMIT $limit");
    }
    /** Find an active contractor by exact name, or create one. Returns vendor_id. */
    public static function contractorByName(string $name): int {
        $name=trim($name); if ($name==='') return 0;
        $r=self::one("SELECT vendor_id FROM zenx_checks_vendors WHERE active=1 AND LOWER(name)='".self::esc(strtolower($name))."' ORDER BY vendor_id LIMIT 1");
        if ($r) return (int)$r['vendor_id'];
        return self::addVendor(['name'=>$name,'payee_type'=>'contractor','is_1099'=>1,'default_terms_days'=>0,'default_category'=>'Installation labor','notes'=>'Installer / labor payee (Labor Check calculator).']);
    }

    /** In-house job statuses (installation jobs the store's own crew runs). */
    public static function laborJobStatuses(): array {
        return [
            'quoted'=>'Quoted',
            'scheduled'=>'Scheduled',
            'in_progress'=>'In progress',
            'on_hold'=>'On hold',
            'done_awaiting_payment'=>'Done — awaiting customer payment',
            'customer_paid'=>'Customer paid',
            'labor_check_written'=>'Labor check written',
            'closed'=>'Closed',
            'cancelled'=>'Cancelled',
        ];
    }
    public static function laborJobStatusLabel($status): string {
        $all=self::laborJobStatuses(); $k=(string)$status;
        return $all[$k] ?? ucwords(str_replace('_',' ',$k));
    }
    public static function laborJobs(): array {
        if (!self::tableExists('zenx_checks_labor_jobs')) return [];
        return self::rows("SELECT j.*, b.status AS bill_status, b.amount_paid_cents AS bill_paid_cents FROM zenx_checks_labor_jobs j LEFT JOIN zenx_checks_bills b ON b.bill_id=j.bill_id ORDER BY FIELD(j.status,'in_progress','scheduled','quoted','on_hold','done_awaiting_payment','customer_paid','labor_check_written','closed','cancelled'), j.job_id DESC");
    }
    /** Create/update an in-house job row. Returns [job_id,error]. */
    public static function saveLaborJob(array $d): array {
        global $db;
        if (!self::tableExists('zenx_checks_labor_jobs')) return [0,'Labor jobs table is not installed yet — run Plugin Manager upgrade for Zen Books.'];
        $name=self::cut(trim((string)($d['job_name']??'')),200); if ($name==='') return [0,'Job name required.'];
        $status=(string)($d['status']??'quoted'); if (!isset(self::laborJobStatuses()[$status])) $status='quoted';
        $labor=(int)($d['labor_cents']??0); $paidBp=max(0,min(10000,(int)($d['paid_bp']??10000))); $markupBp=max(0,(int)($d['markup_bp']??2500));
        [$installer,$store]=self::laborCheckCalc($labor,$paidBp,$markupBp);
        $jobId=(int)($d['job_id']??0); $billId=(int)($d['bill_id']??0);
        if ($jobId>0) {
            self::q("UPDATE zenx_checks_labor_jobs SET job_name='".self::esc($name)."',work_order='".self::esc(self::cut($d['work_order']??'',100))."',payee_name='".self::esc(self::cut($d['payee_name']??'',150))."',labor_cents=$labor,paid_bp=$paidBp,markup_bp=$markupBp,installer_cents=$installer,store_cents=$store,status='".self::esc($status)."',".($billId>0?"bill_id=$billId,":'')."notes='".self::esc(self::cut($d['notes']??'',16000))."',last_modified=NOW() WHERE job_id=$jobId");
            self::audit('labor_job_update','labor_job',$jobId,['job'=>$name,'status'=>$status,'installer_cents'=>$installer]);
            return [$jobId,''];
        }
        self::q("INSERT INTO zenx_checks_labor_jobs (job_name,work_order,payee_name,labor_cents,paid_bp,markup_bp,installer_cents,store_cents,status,bill_id,notes,date_added,last_modified) VALUES ('".self::esc($name)."','".self::esc(self::cut($d['work_order']??'',100))."','".self::esc(self::cut($d['payee_name']??'',150))."',$labor,$paidBp,$markupBp,$installer,$store,'".self::esc($status)."',".($billId>0?$billId:'NULL').",'".self::esc(self::cut($d['notes']??'',16000))."',NOW(),NOW())");
        $id=(int)$db->Insert_ID();
        self::audit('labor_job_create','labor_job',$id,['job'=>$name,'status'=>$status,'installer_cents'=>$installer]);
        return [$id,''];
    }
    public static function setLaborJobStatus(int $jobId, string $status): string {
        if (!self::tableExists('zenx_checks_labor_jobs')) return 'Labor jobs table is not installed yet.';
        if (!isset(self::laborJobStatuses()[$status])) return 'Pick a job status.';
        self::q("UPDATE zenx_checks_labor_jobs SET status='".self::esc($status)."',last_modified=NOW() WHERE job_id=$jobId");
        self::audit('labor_job_status','labor_job',$jobId,['status'=>$status]);
        return '';
    }
    public static function bills(string $status=''): array {
        $w = $status ? "WHERE b.status='".self::esc($status)."'" : '';
        return self::rows("SELECT b.*, v.name AS vendor_name, (b.amount_cents-b.amount_paid_cents) AS balance_cents FROM zenx_checks_bills b JOIN zenx_checks_vendors v ON v.vendor_id=b.vendor_id $w ORDER BY b.due_date, b.bill_id");
    }
    /** Bills list filter tabs (v1.2.8): open (default) / paid / archived / all.
     *  Archived is a display flag on a PAID bill only — archiving never
     *  changes status, amounts or payments, and reports/exports still
     *  include archived bills. Returns [rows, total, counts]. Works
     *  before the Plugin Manager upgrade adds the column (archived=0). */
    public static function billsFiltered(string $filter='open', int $page=1, int $perPage=25): array {
        if (!in_array($filter,['open','paid','archived','all'],true)) $filter='open';
        $perPage=max(1,min(200,$perPage)); $page=max(1,$page);
        $has=self::columnExists('zenx_checks_bills','archived');
        $arch=$has?'b.archived':'0';
        $where=['open'=>"b.status IN ('open','partial') AND $arch=0",
                'paid'=>"b.status='paid' AND $arch=0",
                'archived'=>"$arch=1",
                'all'=>'1=1'][$filter];
        $counts=['open'=>0,'paid'=>0,'archived'=>0,'all'=>0];
        $archC=$has?'archived':'0';
        $r=self::one("SELECT SUM(status IN ('open','partial') AND $archC=0) AS n_open, SUM(status='paid' AND $archC=0) AS n_paid, SUM($archC=1) AS n_archived, COUNT(*) AS n_all FROM zenx_checks_bills");
        if ($r) { $counts=['open'=>(int)$r['n_open'],'paid'=>(int)$r['n_paid'],'archived'=>(int)$r['n_archived'],'all'=>(int)$r['n_all']]; }
        $total=$counts[$filter];
        $pages=max(1,(int)ceil($total/$perPage)); if ($page>$pages) $page=$pages;
        $off=($page-1)*$perPage;
        $order=$filter==='open' ? 'b.due_date, b.bill_id' : 'b.bill_date DESC, b.bill_id DESC';
        $rows=self::rows("SELECT b.*, v.name AS vendor_name, (b.amount_cents-b.amount_paid_cents) AS balance_cents".($has?'':', 0 AS archived, NULL AS archived_at')." FROM zenx_checks_bills b JOIN zenx_checks_vendors v ON v.vendor_id=b.vendor_id WHERE $where ORDER BY $order LIMIT $perPage OFFSET $off");
        return [$rows,$total,$counts,$page,$pages];
    }
    /** Archive/unarchive a bill. Only a paid bill can be archived, so an
     *  open balance can never be hidden. Returns error string or ''. */
    public static function archiveBill(int $billId, bool $archive): string {
        if (!self::columnExists('zenx_checks_bills','archived'))
            return 'Archiving needs the v1.2.8 database upgrade first: Admin > Plugins > Plugin Manager > zenX Zen Books > Upgrade, then try again. Nothing was changed.';
        $b=self::bill($billId);
        if (!$b) return 'Bill not found — nothing was changed.';
        if ($archive && ($b['status']??'')!=='paid')
            return 'Only a paid bill can be archived. Bill #'.$billId.' is '.($b['status']??'').' — pay it first, then archive it. Nothing was changed.';
        if ($archive && !empty($b['archived'])) return 'Bill #'.$billId.' is already archived.';
        if (!$archive && empty($b['archived'])) return 'Bill #'.$billId.' is not archived.';
        self::q("UPDATE zenx_checks_bills SET archived=".($archive?1:0).", archived_at=".($archive?'NOW()':'NULL')." WHERE bill_id=$billId");
        self::audit($archive?'bill_archive':'bill_unarchive','bill',$billId,['vendor_id'=>(int)$b['vendor_id'],'invoice'=>$b['invoice_number'],'status'=>$b['status']]);
        return '';
    }
    /** Archive every paid, not-yet-archived bill at once. Returns [count,error]. */
    public static function archiveAllPaidBills(): array {
        if (!self::columnExists('zenx_checks_bills','archived'))
            return [0,'Archiving needs the v1.2.8 database upgrade first: Admin > Plugins > Plugin Manager > zenX Zen Books > Upgrade, then try again. Nothing was changed.'];
        $r=self::one("SELECT COUNT(*) AS n FROM zenx_checks_bills WHERE status='paid' AND archived=0");
        $n=(int)($r['n']??0);
        if ($n>0) self::q("UPDATE zenx_checks_bills SET archived=1, archived_at=NOW() WHERE status='paid' AND archived=0");
        self::audit('bill_archive_all_paid','bill',0,['count'=>$n]);
        return [$n,''];
    }
    public static function openBills(): array { return self::rows("SELECT b.*, v.name AS vendor_name, v.account_number, v.credit_limit_cents, v.default_terms_days, v.payee_type, (b.amount_cents-b.amount_paid_cents) AS balance_cents FROM zenx_checks_bills b JOIN zenx_checks_vendors v ON v.vendor_id=b.vendor_id WHERE b.status IN ('open','partial') ORDER BY v.payee_type, v.name, b.due_date, b.bill_id"); }
    public static function bill(int $id) { return self::one("SELECT b.*, v.name AS vendor_name FROM zenx_checks_bills b JOIN zenx_checks_vendors v ON v.vendor_id=b.vendor_id WHERE b.bill_id=$id"); }
    /** Returns [bill_id, error] */
    public static function addBill(array $d): array {
        global $db;
        $vid=(int)($d['vendor_id']??0); $inv=self::cut(trim((string)($d['invoice_number']??'')),100);
        if ($vid<=0 || $inv==='') return [0,'Vendor and invoice number are required.'];
        $vv=self::vendor($vid);
        if (!$vv) return [0,'Vendor not found.'];
        if ((int)($vv['active']??1)!==1) return [0,'"'.($vv['name']??'Vendor').'" is archived — reactivate it on the Vendors tab before entering a bill.'];
        $dup = self::one("SELECT bill_id FROM zenx_checks_bills WHERE vendor_id=$vid AND invoice_number='".self::esc($inv)."'");
        if ($dup) return [0,'Duplicate bill: this vendor already has invoice '.$inv.' (bill #'.$dup['bill_id'].'). Hard stop — not entered.'];
        if (($e=self::amountError($d['amount']??'0','bill'))!=='') return [0,$e];
        $amt = self::cents($d['amount']??'0');
        if ($amt===0) return [0,'Enter a bill amount (negative for a credit memo).'];
        $billDate = self::validDate($d['bill_date']??'') ? $d['bill_date'] : self::today();
        $due = self::validDate($d['due_date']??'') ? $d['due_date'] : null;
        if (!$due) {
            // L13: terms saved by an older version can be extreme, and a
            // bill dated at the end of 9999 runs past the last date the
            // database holds; cap the days and fall back to the bill
            // date instead of ending in a database error.
            $v=self::vendor($vid);
            $due=(new DateTime($billDate))->modify('+'.max(0,min(3650,(int)($v['default_terms_days']??30))).' days')->format('Y-m-d');
            if (!self::validDate($due)) $due=$billDate;
        }
        self::q("INSERT INTO zenx_checks_bills (vendor_id,invoice_number,bill_date,due_date,amount_cents,status,memo,entered_by_admin_id,date_added,last_modified) VALUES ($vid,'".self::esc($inv)."','$billDate','$due',$amt,'open','".self::esc(self::cut($d['memo']??'',255))."',".self::currentAdmin()['id'].",NOW(),NOW())");
        $id=(int)$db->Insert_ID();
        if (!empty($d['line_description']) || !empty($d['category'])) {
            self::q("INSERT INTO zenx_checks_bill_lines (bill_id,description,category,amount_cents) VALUES ($id,'".self::esc(self::cut($d['line_description']??'',255))."','".self::esc(self::cut($d['category']??'',100))."',$amt)");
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
        self::q("INSERT INTO zenx_checks_bill_files (bill_id,original_filename,stored_filename,mime_type,file_size,sha256,uploaded_by,uploaded_at) VALUES ($billId,'".self::esc(self::cut($file['name']??'',255))."','$stored','".['pdf'=>'application/pdf','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','eml'=>'message/rfc822','msg'=>'application/vnd.ms-outlook'][$ext]."',".(int)$file['size'].",'".hash_file('sha256',$dest)."',".self::currentAdmin()['id'].",NOW())");
        self::audit('bill_file_upload','bill',$billId,['file'=>$file['name']]);
        return '';
    }
    public static function billFiles(int $billId): array { return self::rows("SELECT * FROM zenx_checks_bill_files WHERE bill_id=$billId ORDER BY file_id"); }
    public static function billFile(int $fileId) { return self::one("SELECT * FROM zenx_checks_bill_files WHERE file_id=$fileId"); }

    public static function refreshBill(int $billId): void {
        $r = self::one("SELECT COALESCE(SUM(a.amount_cents+a.discount_cents),0) AS paid FROM zenx_checks_payment_allocations a JOIN zenx_checks_payments p ON p.payment_id=a.payment_id WHERE a.bill_id=$billId AND p.status<>'void'");
        $b = self::one("SELECT amount_cents, status FROM zenx_checks_bills WHERE bill_id=$billId");
        if (!$b || $b['status']==='void') return;
        $paid=(int)$r['paid']; $amt=(int)$b['amount_cents'];
        $status = ($paid>=$amt && $amt>0) || ($amt<0 && $paid<=$amt) ? 'paid' : ($paid!==0 ? 'partial' : 'open');
        // credit fully applied: allocations negative summing to amount
        if ($amt<0 && $paid===$amt) $status='paid';
        $unarch=($status!=='paid' && self::columnExists('zenx_checks_bills','archived')) ? ', archived=0, archived_at=NULL' : '';
        self::q("UPDATE zenx_checks_bills SET amount_paid_cents=$paid, status='$status'$unarch, last_modified=NOW() WHERE bill_id=$billId");
    }

    /**
     * Pay run. $items: [bill_id => ['pay'=>cents,'discount'=>cents]]
     * Returns [payment_ids, error]
     */
    public static function payRun(int $accountId, string $date, int $startCheck, array $items, string $runToken, string $method='check', string $reference=''): array {
        global $db;
        if (!self::canMoney()) return [[],'Your admin profile is not allowed to print/pay checks.'];
        if (!self::validDate($date)) return [[],'Enter a valid payment date (YYYY-MM-DD).'];
        if (!in_array($method,['check','paypal','ach','portal_card','card','cash','other'],true)) return [[],'Pick a payment method.'];
        $reference=trim(mb_substr($reference,0,80));
        $existing = self::rows("SELECT payment_id FROM zenx_checks_payments WHERE run_token='".self::esc(self::cut($runToken,64))."' AND run_token<>''");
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
        if ($method==='check' && ($startCheck<1 || $startCheck>2147483647 || $startCheck+count($byVendor)-1>2147483647)) return [[],'The starting check number '.$startCheck.' is not a usable check number — nothing was saved. Type the number printed on the check stock (1 to 2,147,483,647).'];
        if ($method==='check' && self::accountType($acct)!=='bank') return [[],'Printed checks can only come from a bank account — '.self::accountLabel($acct).' is a '.self::accountTypeLabel($acct).' account. Pick Method: Credit card (vendor portal)/PayPal/ACH/Other, or choose the bank account.'];
        $checkNo=$startCheck;
        // validate check numbers free
        if ($method==='check') {
            foreach ($byVendor as $vid=>$lines) {
                $total=array_sum(array_column($lines,'pay'));
                if ($total<=0) return [[],'Check total for a vendor is zero or negative — carry the credit forward instead.'];
                $used=self::one("SELECT payment_id FROM zenx_checks_payments WHERE account_id=$accountId AND check_number=$checkNo");
                if (!$used) $used=self::one("SELECT entry_id AS payment_id FROM zenx_checks_register_entries WHERE account_id=$accountId AND check_number=$checkNo");
                if ($used) return [[],'Check number '.$checkNo.' was already used (never reused). Pick the next number on your stock.'];
                $checkNo++;
            }
        }
        $checkNo=$startCheck; $paymentIds=[];
        foreach ($byVendor as $vid=>$lines) {
            $total=array_sum(array_column($lines,'pay'));
            $v=self::vendor($vid);
            $memo = !empty($v['account_number']) ? 'Acct #'.$v['account_number'] : '';
            if ($method!=='check' && $reference!=='') $memo=trim($memo.' '.($method==='portal_card'?'Portal confirmation #':'Ref #').$reference);
            elseif ($method==='portal_card') $memo=trim($memo.' Paid by credit card on vendor portal');
            $memo=mb_substr($memo,0,255);
            $cn = $method==='check' ? $checkNo : 'NULL';
            self::q("INSERT INTO zenx_checks_payments (account_id,vendor_id,payment_date,method,check_number,amount_cents,memo,status,run_token,created_by_admin_id,date_added) VALUES ($accountId,$vid,'".self::esc($date)."','".self::esc($method)."',$cn,$total,'".self::esc($memo)."','".($method==='check'?'printed':'recorded')."','".self::esc(self::cut($runToken,64))."',".self::currentAdmin()['id'].",NOW())");
            $pid=(int)$db->Insert_ID(); $paymentIds[]=$pid;
            foreach ($lines as $l) {
                self::q("INSERT INTO zenx_checks_payment_allocations (payment_id,bill_id,amount_cents,discount_cents) VALUES ($pid,".(int)$l['bill']['bill_id'].",".$l['pay'].",".$l['discount'].")");
                self::refreshBill((int)$l['bill']['bill_id']);
            }
            self::q("INSERT INTO zenx_checks_register_entries (account_id,entry_date,type,payee_or_source,memo,amount_cents,check_number,payment_id,status,created_by_admin_id,date_added) VALUES ($accountId,'".self::esc($date)."','".($method==='check'?'check':'withdrawal')."','".self::esc(self::cut($v['remit_name']?:$v['name'],200))."','".self::esc($memo)."',".(-$total).",$cn,$pid,'uncleared',".self::currentAdmin()['id'].",NOW())");
            self::audit($method==='check'?'check_print':'payment_record','payment',$pid,['vendor_id'=>$vid,'method'=>$method,'check_number'=>$method==='check'?$checkNo:null,'amount_cents'=>$total,'reference'=>$reference]);
            if ($method==='check') $checkNo++;
        }
        if ($method==='check') self::q("UPDATE zenx_checks_bank_accounts SET next_check_number=".min(2147483647,max((int)$acct['next_check_number'],$checkNo))." WHERE account_id=$accountId");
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
        if ($method!=='check') return [[],'Preview is for printed checks — pick Method: Check (print), or just Record the portal-card/ACH/cash payment instead.'];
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

    public static function payment(int $id) { return self::one("SELECT p.*, v.name AS vendor_name, v.remit_name, v.address1, v.address2, v.city, v.state, v.postcode, v.account_number FROM zenx_checks_payments p JOIN zenx_checks_vendors v ON v.vendor_id=p.vendor_id WHERE p.payment_id=$id"); }
    public static function payments(array $ids): array { if(!$ids) return []; return self::rows("SELECT p.*, v.name AS vendor_name, v.remit_name, v.address1, v.address2, v.city, v.state, v.postcode, v.account_number FROM zenx_checks_payments p JOIN zenx_checks_vendors v ON v.vendor_id=p.vendor_id WHERE p.payment_id IN (".implode(',',array_map('intval',$ids)).") ORDER BY p.check_number, p.payment_id"); }
    public static function allocations(int $paymentId): array { return self::rows("SELECT a.*, b.invoice_number, b.bill_date, b.amount_cents AS bill_amount FROM zenx_checks_payment_allocations a JOIN zenx_checks_bills b ON b.bill_id=a.bill_id WHERE a.payment_id=$paymentId ORDER BY b.bill_date"); }

    public static function voidPayment(int $paymentId, string $reason): string {
        if (!self::canMoney()) return 'Your admin profile is not allowed to void checks.';
        if (trim($reason)==='') return 'A void reason is required.';
        $p=self::payment($paymentId); if (!$p) return 'Payment not found.';
        if ($p['status']==='void') return 'Already void.';
        $entry=self::one("SELECT * FROM zenx_checks_register_entries WHERE payment_id=$paymentId ORDER BY entry_id DESC LIMIT 1");
        if ($entry && $entry['reconciliation_id']) {
            $rec=self::one("SELECT status FROM zenx_checks_reconciliations WHERE reconciliation_id=".(int)$entry['reconciliation_id']);
            if ($rec && $rec['status']==='balanced') return 'This check cleared a finalized reconciliation — reopen that reconciliation first.';
        }
        if ($p['status']==='cleared') return 'This check is cleared — reopen its reconciliation first.';
        self::q("UPDATE zenx_checks_payments SET status='void', void_reason='".self::esc(self::cut($reason,255))."', voided_by=".self::currentAdmin()['id'].", voided_at=NOW() WHERE payment_id=$paymentId");
        self::q("UPDATE zenx_checks_register_entries SET status='void', reconciliation_id=NULL WHERE payment_id=$paymentId");
        foreach (self::allocations($paymentId) as $a) self::refreshBill((int)$a['bill_id']);
        self::audit('check_void','payment',$paymentId,['check_number'=>$p['check_number'],'amount_cents'=>(int)$p['amount_cents'],'reason'=>$reason]);
        return '';
    }
    /** Void + reissue same allocations with next check number. Returns [new_id,error] */
    public static function reissuePayment(int $paymentId, string $reason='Reprint'): array {
        global $db;
        $p=self::payment($paymentId); if (!$p) return [0,'Payment not found.'];
        if (($p['method']??'')!=='check') return [0,'Only check payments can be voided and reissued.'];
        $allocs=self::allocations($paymentId);
        if (!$allocs) return [0,'No bill allocations found to reissue.'];
        $acct=self::account((int)$p['account_id']);
        if (!$acct) return [0,'Bank account not found.'];
        // Check the next number is free BEFORE voiding, so a taken number
        // never leaves the original voided with nothing reissued.
        $next=(int)$acct['next_check_number'];
        if ($next<1 || $next>2147483647) return [0,'The next check number in Settings is not a usable check number — set it first; nothing was voided.'];
        // Register is per-account and holds vendor + payroll checks,
        // including voided numbers (never reused).
        if (self::one("SELECT payment_id FROM zenx_checks_payments WHERE account_id=".(int)$p['account_id']." AND check_number=$next")
            || self::one("SELECT entry_id FROM zenx_checks_register_entries WHERE account_id=".(int)$p['account_id']." AND check_number=$next"))
            return [0,'Next check number '.$next.' is already used. Set the next check number in Settings first; nothing was voided.'];
        $err=self::voidPayment($paymentId,$reason); if ($err) return [0,$err];
        $acct=self::account((int)$p['account_id']);
        $items=[]; foreach($allocs as $a) $items[(int)$a['bill_id']]=['pay'=>(int)$a['amount_cents'],'discount'=>(int)$a['discount_cents']];
        [$ids,$err2]=self::payRun((int)$p['account_id'], self::today(), (int)$acct['next_check_number'], $items, bin2hex(random_bytes(8)), 'check');
        if ($err2 || !$ids) return [0,$err2?:'Reissue failed.'];
        self::q("UPDATE zenx_checks_payments SET replaces_payment_id=$paymentId WHERE payment_id=".$ids[0]);
        self::audit('check_reprint','payment',$ids[0],['replaces'=>$paymentId]);
        return [$ids[0],''];
    }

    // Register
    public static function register(int $accountId): array {
        $acct=self::account($accountId); $bal=(int)($acct['opening_balance_cents']??0);
        $rows=self::rows("SELECT * FROM zenx_checks_register_entries WHERE account_id=$accountId ORDER BY entry_date, entry_id");
        foreach ($rows as &$r) { if ($r['status']!=='void') $bal+=(int)$r['amount_cents']; $r['balance_cents']=$bal; }
        return $rows;
    }
    public static function balance(int $accountId): int {
        $acct=self::account($accountId);
        $r=self::one("SELECT COALESCE(SUM(amount_cents),0) AS s FROM zenx_checks_register_entries WHERE account_id=$accountId AND status<>'void'");
        return (int)($acct['opening_balance_cents']??0)+(int)$r['s'];
    }
    /**
     * Signed cents for a hand-entered register entry, or null to refuse it.
     * Fees/withdrawals/tax/transfers-out always lower the balance, whatever
     * sign was typed. An adjustment (and 'other') keeps the sign typed, so
     * -5.00 lowers the balance by $5.00 (F18). A negative deposit/income/
     * interest/transfer-in is refused instead of silently flipped positive:
     * money coming back out is an adjustment, fee or withdrawal.
     */
    public static function registerEntryAmount(string $type, int $cents): ?int {
        if (in_array($type,['fee','withdrawal','tax_transfer','tax_payment','transfer_out'],true)) return -abs($cents);
        if ($type==='adjustment' || $type==='other') return $cents;
        return $cents<0 ? null : $cents;
    }
    public static function addRegisterEntry(int $accountId,string $date,string $type,string $payee,string $memo,int $signedCents,string $sourceRef=''): int {
        global $db;
        if (!self::validDate($date)) $date=self::today();
        // Payee column holds 200, memo 255 (L10): a long statement
        // description must be cut here, not end in database error 1406.
        $payee=mb_substr($payee,0,200,'UTF-8'); $memo=mb_substr($memo,0,255,'UTF-8');
        self::q("INSERT INTO zenx_checks_register_entries (account_id,entry_date,type,payee_or_source,memo,amount_cents,source_ref,status,created_by_admin_id,date_added) VALUES ($accountId,'".self::esc($date)."','".self::esc(self::cut($type,30))."','".self::esc($payee)."','".self::esc($memo)."',$signedCents,'".self::esc(self::cut($sourceRef,100))."','uncleared',".self::currentAdmin()['id'].",NOW())");
        $id=(int)$db->Insert_ID(); self::audit('register_add','register_entry',$id,['type'=>$type,'amount_cents'=>$signedCents]); return $id;
    }
    /**
     * Suggested deposits from store/POS orders, grouped by day, not yet posted.
     *
     * Fresh rules (v1.0.14):
     * - Nothing before the account opening date is ever suggested, so days
     *   already covered by the opening balance cannot come back.
     * - Only money that actually lands in this kind of account is suggested:
     *   PayPal orders into the (first) PayPal account, cash orders into the
     *   (first) cash account, card/Zelle/other electronic orders into the
     *   primary bank account. A second bank account (e.g. Savings) gets no
     *   sales suggestions, so the same sale is never offered twice.
     * - Check, store-credit/gift, house-credit/on-account and unknown-tender
     *   ("pay in store") orders are never auto-suggested: a check deposit is
     *   often a partial deposit, and the rest may not be money received at
     *   all. Record those by hand for the amount actually received.
     * - Cancelled/refunded/quote/on-account/in-house/awaiting-payment and
     *   held orders are excluded by status name.
     * - A day that was confirmed or marked "already handled" stays handled:
     *   only orders newer than the last handled order for that day can be
     *   suggested again, and then only those new orders, never the whole
     *   day total a second time. "Start fresh" marks every day currently
     *   shown handled without posting anything.
     */
    private static function depositBaseRef(string $type, string $date): string {
        return ($type==='paypal' ? 'orders-paypal-' : ($type==='cash' ? 'orders-cash-' : 'orders-')) . $date;
    }
    private static function depositHandled(): array {
        if (!self::tableExists('zenx_checks_settings')) return [];
        $raw = trim(self::zbSetting('deposit_suggestions_handled_json',''));
        $map = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($map)) return [];
        $out = [];
        foreach ($map as $k=>$v) if (is_string($k) && (int)$v > 0) $out[$k] = (int)$v;
        return $out;
    }
    private static function saveDepositHandled(array $map): void {
        // Keep the map bounded: refs older than 60 days can never be
        // suggested again anyway (14-day window), so drop them.
        $cutoff = (new DateTime(self::today()))->modify('-60 days')->format('Y-m-d');
        foreach (array_keys($map) as $k) {
            if (preg_match('/(\d{4}-\d{2}-\d{2})$/', $k, $m) && $m[1] < $cutoff) unset($map[$k]);
        }
        self::setZbSetting('deposit_suggestions_handled_json', json_encode($map));
    }
    /** Mark a suggested day handled up to $maxOrderId without posting. */
    public static function markDepositHandled(string $baseRef, int $maxOrderId): void {
        if ($maxOrderId <= 0 || !preg_match('/^orders-(paypal-|cash-)?\d{4}-\d{2}-\d{2}$/', $baseRef)) return;
        $map = self::depositHandled();
        if (($map[$baseRef] ?? 0) < $maxOrderId) { $map[$baseRef] = $maxOrderId; self::saveDepositHandled($map); }
    }
    /** Dismiss one suggested day ("already handled"): posts nothing. */
    public static function dismissDepositSuggestion(int $accountId, string $date): bool {
        if (!self::validDate($date)) return false;
        foreach (self::depositSuggestions(14, $accountId) as $s) {
            if ($s['date'] === $date) {
                self::markDepositHandled($s['base_ref'], (int)$s['max_id']);
                self::audit('deposit_suggestion_dismiss','bank_account',$accountId,['date'=>$date,'orders'=>$s['orders'],'cents'=>$s['cents']]);
                return true;
            }
        }
        return false;
    }
    /** Start fresh: mark every day currently suggested handled, post nothing. */
    public static function startFreshDepositSuggestions(int $accountId): int {
        $sug = self::depositSuggestions(14, $accountId);
        foreach ($sug as $s) self::markDepositHandled($s['base_ref'], (int)$s['max_id']);
        if ($sug) self::audit('deposit_suggestions_start_fresh','bank_account',$accountId,['days'=>count($sug)]);
        return count($sug);
    }
    /** The one account of each type sales suggestions may land in (0 = none). */
    private static function depositTargetAccountId(string $type): int {
        $default = (int)self::setting('JNS_CHECKS_DEFAULT_ACCOUNT_ID','0');
        if ($type === 'bank' && $default > 0) {
            $a = self::account($default);
            if ($a && (int)($a['active'] ?? 1) === 1 && self::accountType($a) === 'bank') return $default;
        }
        foreach (self::accounts() as $a) if (self::accountType($a) === $type) return (int)$a['account_id'];
        return 0;
    }
    public static function depositSuggestions(int $days=14, int $accountId=0): array {
        $acct = $accountId ? self::account($accountId) : null;
        if (!$acct) return [];
        $type = self::accountType($acct);
        if (!in_array($type, ['bank','paypal','cash'], true)) return [];
        if (self::depositTargetAccountId($type) !== $accountId) return [];
        $since = (new DateTime(self::today()))->modify('-'.max(0,$days).' days')->format('Y-m-d');
        $opening = (string)($acct['opening_date'] ?? '');
        if (self::validDate($opening) && $opening > $since) $since = $opening;
        $code = "LOWER(COALESCE(o.payment_module_code,''))";
        $meth = "LOWER(COALESCE(o.payment_method,''))";
        $paypalSql = "($code LIKE 'paypal%' OR $meth LIKE '%paypal%')";
        $cashSql = "($code LIKE '%cash%' OR $meth LIKE '%cash%')";
        // Money that is not a deposit into any account, or whose tender is
        // unknown / usually partial: never auto-suggest it.
        $neverSql = "($code LIKE '%check%' OR $meth LIKE '%check%' OR $meth LIKE '%money order%'"
            . " OR $code LIKE '%store_credit%' OR $meth='store credit'"
            . " OR $code LIKE '%gift%' OR $meth LIKE '%gift certificate%'"
            . " OR $code LIKE '%house%' OR $meth LIKE '%house credit%' OR $meth LIKE '%on account%'"
            . " OR $code LIKE '%quote%' OR $meth LIKE '%quote%'"
            . " OR $code IN ('posinstore','posinstorepayment') OR $meth IN ('pay in store','in store payment'))";
        $payFilter = $type === 'paypal' ? $paypalSql
            : ($type === 'cash' ? "($cashSql AND NOT $paypalSql)"
            : "(NOT $paypalSql AND NOT $cashSql AND NOT $neverSql)");
        // Statuses that are not money received, on top of the merchant's
        // excluded-status setting (which also drives profit/tax figures).
        $statusSql = self::excludedStatusSql('o.orders_status');
        if (self::tableExists('orders_status')) {
            $ids = [];
            foreach (self::rows("SELECT orders_status_id, orders_status_name FROM orders_status") as $r) {
                if (preg_match('/cancel|refund|quote|on account|in-house|in house|awaiting|held for review|store credit/i', (string)$r['orders_status_name']))
                    $ids[] = (int)$r['orders_status_id'];
            }
            if ($ids) $statusSql .= ' AND o.orders_status NOT IN ('.implode(',', array_unique($ids)).')';
        }
        try {
            $rows = self::rows("SELECT o.orders_id, DATE(o.date_purchased) AS d, o.order_total FROM orders o WHERE o.date_purchased>='$since 00:00:00' AND o.order_total>0 AND $statusSql AND $payFilter ORDER BY o.orders_id");
        } catch (Exception $e) { return []; }
        $handled = self::depositHandled();
        $byDay = [];
        foreach ($rows as $r) {
            $base = self::depositBaseRef($type, (string)$r['d']);
            if ((int)$r['orders_id'] <= (int)($handled[$base] ?? 0)) continue;
            if (!isset($byDay[$r['d']])) $byDay[$r['d']] = ['date'=>$r['d'],'orders'=>0,'cents'=>0,'max_id'=>0,'base_ref'=>$base];
            $byDay[$r['d']]['orders']++;
            $byDay[$r['d']]['cents'] += (int)round(((float)$r['order_total'])*100);
            $byDay[$r['d']]['max_id'] = max($byDay[$r['d']]['max_id'], (int)$r['orders_id']);
        }
        $out = [];
        foreach ($byDay as $s) {
            // Whole-day ref for a first suggestion (back-compatible with
            // deposits confirmed by older versions); a later batch for the
            // same day gets its own ref so it can post once, separately.
            $s['ref'] = isset($handled[$s['base_ref']]) ? $s['base_ref'].'-'.$s['max_id'] : $s['base_ref'];
            // A whole-day deposit confirmed by an older version (or a $0
            // marker entry) already covers that day: never offer it again.
            if (!isset($handled[$s['base_ref']]) && self::one("SELECT entry_id FROM zenx_checks_register_entries WHERE source_ref='".self::esc($s['base_ref'])."' AND status<>'void'")) continue;
            if (self::one("SELECT entry_id FROM zenx_checks_register_entries WHERE source_ref='".self::esc($s['ref'])."' AND status<>'void'")) continue;
            $out[] = $s;
        }
        usort($out, function($a,$b){ return strcmp($b['date'],$a['date']); });
        return $out;
    }
    public static function auditLog(int $limit=100): array { return self::rows("SELECT * FROM zenx_checks_audit ORDER BY audit_id DESC LIMIT ".max(1,$limit)); }
    public static function dashboard(): array {
        $open=self::one("SELECT COALESCE(SUM(amount_cents-amount_paid_cents),0) AS s, COUNT(*) AS n FROM zenx_checks_bills WHERE status IN ('open','partial')");
        $week=(new DateTime(self::today()))->modify('+7 days')->format('Y-m-d');
        $due=self::one("SELECT COALESCE(SUM(amount_cents-amount_paid_cents),0) AS s FROM zenx_checks_bills WHERE status IN ('open','partial') AND due_date<='$week'");
        $out=self::one("SELECT COUNT(*) AS n, COALESCE(SUM(amount_cents),0) AS s FROM zenx_checks_payments WHERE method='check' AND status='printed'");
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

// Legacy class alias for cross-plugin/template references (dual-read).
if (!class_exists('JnsChecksManager', false)) class_alias('ZenxChecksManager', 'JnsChecksManager');
