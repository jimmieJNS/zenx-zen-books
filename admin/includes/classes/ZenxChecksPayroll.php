<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** Zen Books Phase 3: proper W-2 payroll. Employees paid in their own names.
 * Money = integer cents. Federal withholding is a configurable percentage-method
 * ESTIMATE (seeded defaults) — verify with your accountant / IRS Pub 15-T before real use.
 * Only SSN last-4 is stored, never a full SSN. */
class ZenxChecksPayroll
{
    private static function q($s){ return ZenxChecksManager::dbQ($s); }
    private static function rows($s){ return ZenxChecksManager::dbRows($s); }
    private static function one($s){ return ZenxChecksManager::dbOne($s); }
    private static function esc($s){ return ZenxChecksManager::esc($s); }
    private static function cut($v,int $max): string { return ZenxChecksManager::cut($v,$max); } // L10 column lengths
    public static function periodsPerYear(string $freq): int
    {
        return ['weekly'=>52,'biweekly'=>26,'semimonthly'=>24,'monthly'=>12][$freq] ?? 52;
    }
    public static function taxSetting(string $k, int $def=0): int
    {
        $v=ZenxChecksManager::zbSetting($k,'');
        return $v==='' ? $def : (int)$v;
    }

    // ---------------- Employees ----------------
    public static function employees(bool $activeOnly=false): array
    {
        return self::rows("SELECT * FROM zenx_checks_employees ".($activeOnly?"WHERE active=1":'')." ORDER BY active DESC, name");
    }
    public static function employee(int $id){ return self::one("SELECT * FROM zenx_checks_employees WHERE employee_id=$id"); }
    public static function saveEmployee(array $d): array
    {
        global $db;
        if (!ZenxChecksManager::canMoney()) return [0,'Payroll is restricted to allowed admin profiles (pay rates are sensitive).'];
        $name=self::cut(trim((string)($d['name']??'')),150);
        if ($name==='') return [0,'Employee name is required (payroll is in the employee\'s own name).'];
        $freq=in_array($d['frequency']??'',['weekly','biweekly','semimonthly','monthly'],true)?$d['frequency']:'weekly';
        $payType=($d['pay_type']??'')==='salary'?'salary':'hourly';
        $filing=in_array($d['w4_filing_status']??'',['single','married','head'],true)?$d['w4_filing_status']:'single';
        // Every typed amount/number checked before saving (F23): an
        // unreadable salary used to save as 0.00, 1,5 overtime as 1.0.
        foreach(['hourly_rate'=>'hourly rate','salary_period'=>'salary','w4_dependents'=>'W-4 dependents amount','w4_other_income'=>'W-4 other income','w4_deductions'=>'W-4 deductions','w4_extra_withholding'=>'W-4 extra withholding'] as $k=>$label){
            if (($e=ZenxChecksManager::amountError($d[$k]??'0',$label))!=='') return [0,$e];
            if (ZenxChecksManager::cents($d[$k]??'0')<0) return [0,'The '.$label.' amount cannot be negative — nothing was saved.'];
        }
        // L13: an hourly rate in the billions with thousands of hours
        // ended the pay run in database error 1264. Generous caps here
        // (and on hours/percent below) refuse it at the form instead.
        if (ZenxChecksManager::cents($d['hourly_rate']??'0')>10000000) return [0,'The hourly rate must be at most $100,000 — nothing was saved.'];
        if (ZenxChecksManager::cents($d['salary_period']??'0')>1000000000) return [0,'The salary per period must be at most $10,000,000 — nothing was saved.'];
        if (($e=ZenxChecksManager::decimalError($d['overtime_multiplier']??'1.5','overtime multiplier'))!=='') return [0,$e];
        if (($e=ZenxChecksManager::decimalError($d['overtime_threshold']??'40','overtime threshold (hours per week)'))!=='') return [0,$e];
        $mult=ZenxChecksManager::decimalOrNull($d['overtime_multiplier']??'1.5');
        $thresh=ZenxChecksManager::decimalOrNull($d['overtime_threshold']??'40');
        if ($mult!==0.0 && ($mult<1 || $mult>10)) return [0,'The overtime multiplier must be between 1 and 10 (for example 1.5) — nothing was saved.'];
        if ($thresh!==0.0 && ($thresh<=0 || $thresh>168)) return [0,'The overtime threshold must be over 0 and at most 168 hours (the hours in a week) — nothing was saved.'];
        $multBp=(int)round(($mult===0.0?1.5:$mult)*10000);
        $threshX100=(int)round(($thresh===0.0?40:$thresh)*100);
        $hire=ZenxChecksManager::validDate($d['hire_date']??'')?"'".self::esc($d['hire_date'])."'":'NULL';
        $tcId=!empty($d['time_clock_employee_id'])?(int)$d['time_clock_employee_id']:'NULL';
        $vals="name='".self::esc($name)."', address1='".self::esc(self::cut($d['address1']??'',150))."', address2='".self::esc(self::cut($d['address2']??'',150))."', city='".self::esc(self::cut($d['city']??'',100))."', state='".self::esc(self::cut($d['state']??'',50))."', postcode='".self::esc(self::cut($d['postcode']??'',20))."', hire_date=$hire, active=".(!empty($d['active'])?1:0).", pay_type='$payType', hourly_rate_cents=".ZenxChecksManager::cents($d['hourly_rate']??'0').", salary_period_cents=".ZenxChecksManager::cents($d['salary_period']??'0').", frequency='$freq', overtime_multiplier_bp=$multBp, overtime_threshold_x100=$threshX100, exempt=".(!empty($d['exempt'])?1:0).", w4_filing_status='$filing', w4_dependents_cents=".ZenxChecksManager::cents($d['w4_dependents']??'0').", w4_other_income_cents=".ZenxChecksManager::cents($d['w4_other_income']??'0').", w4_deductions_cents=".ZenxChecksManager::cents($d['w4_deductions']??'0').", w4_extra_withholding_cents=".ZenxChecksManager::cents($d['w4_extra_withholding']??'0').", ssn_last4='".self::esc(substr(preg_replace('/\D/','',(string)($d['ssn_last4']??'')),-4))."', time_clock_employee_id=$tcId, notes='".self::esc(self::cut($d['notes']??'',16000))."', last_modified=NOW()";
        $id=(int)($d['employee_id']??0);
        if ($id) {
            self::q("UPDATE zenx_checks_employees SET $vals WHERE employee_id=$id");
            ZenxChecksManager::audit('payroll_employee_edit','employee',$id,['name'=>$name]);
            return [$id,''];
        }
        self::q("INSERT INTO zenx_checks_employees SET $vals, date_added=NOW()");
        $id=(int)$db->Insert_ID();
        ZenxChecksManager::audit('payroll_employee_create','employee',$id,['name'=>$name,'pay_type'=>$payType,'frequency'=>$freq]);
        return [$id,''];
    }
    public static function recurring(int $employeeId): array
    {
        return self::rows("SELECT * FROM zenx_checks_employee_recurring WHERE employee_id=$employeeId ORDER BY kind, recurring_id");
    }
    public static function addRecurring(array $d): string
    {
        global $db;
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        $empId=(int)($d['employee_id']??0);
        if (!self::employee($empId)) return 'Pick an employee.';
        $kind=($d['kind']??'')==='deduction'?'deduction':'earning';
        $label=self::cut(trim((string)($d['label']??'')),100);
        if ($label==='') return 'Label is required (e.g. Commission, Health insurance).';
        $calc=($d['calc_type']??'')==='percent'?'percent':'fixed';
        if (($e=ZenxChecksManager::amountError($d['amount']??'0','recurring amount'))!=='') return $e;
        if (($e=ZenxChecksManager::amountError($d['cap']??'0','recurring cap'))!=='') return $e;
        if (ZenxChecksManager::cents($d['amount']??'0')<0 || ZenxChecksManager::cents($d['cap']??'0')<0) return 'The recurring amount and cap cannot be negative — nothing was saved.';
        if (($e=ZenxChecksManager::decimalError($d['percent']??'0','recurring percent'))!=='') return $e;
        $pct=ZenxChecksManager::decimalOrNull($d['percent']??'0');
        if ($pct<0 || $pct>1000) return 'The recurring percent must be between 0 and 1000 — nothing was saved.';
        $start=ZenxChecksManager::validDate($d['start_date']??'')?"'".self::esc($d['start_date'])."'":'NULL';
        $stop=ZenxChecksManager::validDate($d['stop_date']??'')?"'".self::esc($d['stop_date'])."'":'NULL';
        self::q("INSERT INTO zenx_checks_employee_recurring (employee_id,kind,label,taxable,pre_tax,calc_type,amount_cents,percent_bp,cap_cents,start_date,stop_date,active,date_added) VALUES ($empId,'$kind','".self::esc(self::cut($label,100))."',".(!empty($d['taxable'])?1:0).",".(!empty($d['pre_tax'])?1:0).",'$calc',".ZenxChecksManager::cents($d['amount']??'0').",".(int)round($pct*100).",".ZenxChecksManager::cents($d['cap']??'0').",$start,$stop,1,NOW())");
        $id=(int)$db->Insert_ID();
        ZenxChecksManager::audit('payroll_recurring_add','employee',$empId,['recurring_id'=>$id,'kind'=>$kind,'label'=>$label]);
        return '';
    }
    public static function toggleRecurring(int $recurringId, bool $active): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        self::q("UPDATE zenx_checks_employee_recurring SET active=".($active?1:0)." WHERE recurring_id=$recurringId");
        ZenxChecksManager::audit('payroll_recurring_toggle','recurring',$recurringId,['active'=>$active?1:0]);
        return '';
    }

    // ---------------- Time Clock hours import ----------------
    public static function timeClockEmployees(): array
    {
        if (!ZenxChecksManager::tableExists('zenx_time_clock_employees')) return [];
        return self::rows("SELECT employee_id, name, active FROM zenx_time_clock_employees ORDER BY name");
    }
    /**
     * Hours from Time Clock for a period. Returns
     * [regular_x100, overtime_x100, flags[]] — open punches are flagged, never guessed.
     * OT split weekly (Mon-Sun) over the employee threshold.
     */
    public static function importHours(array $employee, string $periodStart, string $periodEnd): array
    {
        $tcId=(int)($employee['time_clock_employee_id']??0);
        if (!$tcId) return [0,0,['No Time Clock employee linked — enter hours manually.']];
        if (!ZenxChecksManager::tableExists('zenx_time_clock_events')) return [0,0,['Optional Time Clock tables are not installed — enter hours manually.']];
        $events=self::rows("SELECT action, event_at FROM zenx_time_clock_events WHERE employee_id=$tcId AND event_at>='$periodStart 00:00:00' AND event_at<='$periodEnd 23:59:59' ORDER BY event_at, event_id");
        $flags=[]; $open=null; $byWeek=[];
        foreach($events as $ev){
            if ($ev['action']==='in') {
                if ($open) $flags[]='Two clock-ins without a clock-out (first '.$open.') — that span was NOT counted.';
                $open=$ev['event_at'];
            } else {
                if (!$open) { $flags[]='Clock-out '.$ev['event_at'].' with no clock-in — not counted.'; continue; }
                $secs=strtotime($ev['event_at'])-strtotime($open);
                if ($secs<=0 || $secs>24*3600) { $flags[]='Suspicious span '.$open.' to '.$ev['event_at'].' — not counted, fix in Time Clock.'; $open=null; continue; }
                $week=date('o-\WW',strtotime($open)); // ISO week of clock-in
                $byWeek[$week]=($byWeek[$week]??0)+$secs;
                $open=null;
            }
        }
        if ($open) $flags[]='Open punch: clocked in '.$open.' with no clock-out — NOT counted. Fix the punch or override hours manually.';
        $threshX100=(int)$employee['overtime_threshold_x100'];
        $reg=0;$ot=0;
        foreach($byWeek as $secs){
            $hoursX100=(int)round($secs/36); // seconds -> hundredths of an hour
            if (!empty($employee['exempt'])) { $reg+=$hoursX100; }
            else { $reg+=min($hoursX100,$threshX100); $ot+=max(0,$hoursX100-$threshX100); }
        }
        return [$reg,$ot,$flags];
    }

    // ---------------- Tax calculation ----------------
    /** Percentage-method federal withholding estimate for one period. */
    public static function federalWithholding(array $employee, int $taxablePeriodCents): int
    {
        $periods=self::periodsPerYear($employee['frequency']);
        $annual=$taxablePeriodCents*$periods
            + (int)$employee['w4_other_income_cents']
            - (int)$employee['w4_deductions_cents'];
        $status=$employee['w4_filing_status'];
        $std=self::taxSetting('tax_std_deduction_'.$status.'_cents',1500000);
        $taxableAnnual=max(0,$annual-$std);
        $brackets=json_decode(ZenxChecksManager::zbSetting('tax_federal_brackets_json','{}'),true);
        $table=$brackets[$status] ?? $brackets['single'] ?? [];
        $tax=0; $prev=0;
        foreach($table as $row){
            $cap=$row[0]; $rateBp=(int)$row[1];
            $top=$cap===null?$taxableAnnual:min($taxableAnnual,(int)$cap);
            if ($top>$prev) $tax+=(int)round(($top-$prev)*$rateBp/10000);
            if ($cap===null || $taxableAnnual<=(int)$cap) break;
            $prev=(int)$cap;
        }
        $tax=max(0,$tax-(int)$employee['w4_dependents_cents']);
        $perPeriod=(int)round($tax/$periods);
        return max(0,$perPeriod+(int)$employee['w4_extra_withholding_cents']);
    }
    private static function ytdPrior(int $employeeId, string $payDate, int $excludeItemId=0): array
    {
        $year=(int)substr($payDate,0,4);
        $r=self::one("SELECT COALESCE(SUM(i.gross_cents),0) gross, COALESCE(SUM(i.taxable_wages_cents),0) taxable, COALESCE(SUM(i.federal_tax_cents),0) fed, COALESCE(SUM(i.ss_wages_cents),0) ss_wages, COALESCE(SUM(i.ss_tax_cents),0) ss_tax, COALESCE(SUM(i.medicare_wages_cents),0) med_wages, COALESCE(SUM(i.medicare_tax_cents),0) med_tax, COALESCE(SUM(i.state_tax_cents),0) state_tax, COALESCE(SUM(i.net_cents),0) net FROM zenx_checks_pay_run_items i JOIN zenx_checks_pay_runs r ON r.run_id=i.run_id WHERE i.employee_id=$employeeId AND i.status='finalized' AND r.status='finalized' AND YEAR(r.pay_date)=$year AND i.item_id<>$excludeItemId");
        return array_map('intval',$r?:[]);
    }
    /**
     * Calculate one item from its lines. Lines: earnings (taxable flag),
     * deductions (pre_tax flag). Updates item totals + YTD snapshots.
     */
    public static function calculateItem(int $itemId): void
    {
        $item=self::one("SELECT i.*, r.pay_date, r.frequency AS run_frequency FROM zenx_checks_pay_run_items i JOIN zenx_checks_pay_runs r ON r.run_id=i.run_id WHERE i.item_id=$itemId");
        if (!$item) return;
        $emp=self::employee((int)$item['employee_id']);
        $lines=self::rows("SELECT * FROM zenx_checks_pay_run_lines WHERE item_id=$itemId");
        $gross=0;$taxableEarnings=0;$preTax=0;$postTax=0;
        foreach($lines as $l){
            if ($l['kind']==='earning'){ $gross+=(int)$l['amount_cents']; if ($l['taxable']) $taxableEarnings+=(int)$l['amount_cents']; }
            elseif ($l['kind']==='deduction'){ if ($l['pre_tax']) $preTax+=(int)$l['amount_cents']; else $postTax+=(int)$l['amount_cents']; }
        }
        $taxable=max(0,$taxableEarnings-$preTax);
        $prior=self::ytdPrior((int)$item['employee_id'],$item['pay_date'],$itemId);
        // federal (estimate) + state (configurable flat %, default 0)
        $fed=self::federalWithholding($emp,$taxable);
        $state=(int)round($taxable*self::taxSetting('tax_state_rate_bp',0)/10000);
        // Social Security with wage base
        $ssBase=self::taxSetting('tax_ss_wage_base_cents',17610000);
        $ssWages=max(0,min($taxable,$ssBase-($prior['ss_wages']??0)));
        $ssRate=self::taxSetting('tax_ss_rate_bp',620);
        $ssTax=(int)round($ssWages*$ssRate/10000);
        // Medicare + additional over threshold (YTD wages basis)
        $medRate=self::taxSetting('tax_medicare_rate_bp',145);
        $addRate=self::taxSetting('tax_medicare_additional_rate_bp',90);
        $addThresh=self::taxSetting('tax_medicare_additional_threshold_cents',20000000);
        $medWages=$taxable;
        $overBefore=max(0,($prior['med_wages']??0)-$addThresh);
        $overAfter=max(0,($prior['med_wages']??0)+$medWages-$addThresh);
        $addWages=max(0,$overAfter-$overBefore);
        $medTax=(int)round($medWages*$medRate/10000)+(int)round($addWages*$addRate/10000);
        // employer liabilities
        $empSs=(int)round($ssWages*$ssRate/10000);
        $empMed=(int)round($medWages*$medRate/10000);
        $futaBase=self::taxSetting('tax_futa_wage_base_cents',700000);
        $sutaBase=self::taxSetting('tax_suta_wage_base_cents',700000);
        $futaWages=max(0,min($taxable,$futaBase-($prior['taxable']??0)));
        $sutaWages=max(0,min($taxable,$sutaBase-($prior['taxable']??0)));
        $futa=(int)round($futaWages*self::taxSetting('tax_futa_rate_bp',60)/10000);
        $suta=(int)round($sutaWages*self::taxSetting('tax_suta_rate_bp',270)/10000);
        $net=$gross-$preTax-$postTax-$fed-$state-$ssTax-$medTax;
        self::q("UPDATE zenx_checks_pay_run_items SET gross_cents=$gross, pre_tax_deductions_cents=$preTax, taxable_wages_cents=$taxable, federal_tax_cents=$fed, state_tax_cents=$state, ss_tax_cents=$ssTax, ss_wages_cents=$ssWages, medicare_tax_cents=$medTax, medicare_wages_cents=$medWages, post_tax_deductions_cents=$postTax, net_cents=$net, employer_ss_cents=$empSs, employer_medicare_cents=$empMed, employer_futa_cents=$futa, employer_suta_cents=$suta, ytd_gross_cents=".($prior['gross']+$gross).", ytd_taxable_cents=".($prior['taxable']+$taxable).", ytd_federal_cents=".($prior['fed']+$fed).", ytd_ss_wages_cents=".($prior['ss_wages']+$ssWages).", ytd_ss_tax_cents=".($prior['ss_tax']+$ssTax).", ytd_medicare_wages_cents=".($prior['med_wages']+$medWages).", ytd_medicare_tax_cents=".($prior['med_tax']+$medTax).", ytd_state_cents=".($prior['state_tax']+$state).", ytd_net_cents=".($prior['net']+$net)." WHERE item_id=$itemId");
    }

    // ---------------- Pay runs ----------------
    public static function runs(): array
    {
        return self::rows("SELECT r.*, COUNT(i.item_id) AS items, COALESCE(SUM(CASE WHEN i.status<>'void' THEN i.net_cents ELSE 0 END),0) AS net_cents, COALESCE(SUM(CASE WHEN i.status<>'void' THEN i.gross_cents ELSE 0 END),0) AS gross_cents FROM zenx_checks_pay_runs r LEFT JOIN zenx_checks_pay_run_items i ON i.run_id=r.run_id GROUP BY r.run_id ORDER BY r.pay_date DESC, r.run_id DESC");
    }
    public static function run(int $id){ return self::one("SELECT * FROM zenx_checks_pay_runs WHERE run_id=$id"); }
    public static function runItems(int $runId): array
    {
        return self::rows("SELECT i.*, e.name AS employee_name, e.pay_type, e.frequency AS emp_frequency FROM zenx_checks_pay_run_items i JOIN zenx_checks_employees e ON e.employee_id=i.employee_id WHERE i.run_id=$runId ORDER BY e.name");
    }
    public static function item(int $id){ return self::one("SELECT i.*, e.name AS employee_name FROM zenx_checks_pay_run_items i JOIN zenx_checks_employees e ON e.employee_id=i.employee_id WHERE i.item_id=$id"); }
    public static function itemLines(int $itemId): array
    {
        return self::rows("SELECT * FROM zenx_checks_pay_run_lines WHERE item_id=$itemId ORDER BY sort_order, line_id");
    }
    public static function createRun(int $accountId, string $start, string $end, string $payDate, string $frequency): array
    {
        global $db;
        if (!ZenxChecksManager::canMoney()) return [0,'Not allowed for your admin profile.'];
        if (!ZenxChecksManager::account($accountId)) return [0,'Pick a bank account.'];
        foreach([$start,$end,$payDate] as $d) if (!ZenxChecksManager::validDate($d)) return [0,'Enter period start, period end and pay date.'];
        if ($end<$start) return [0,'Period end is before period start.'];
        if (!in_array($frequency,['weekly','biweekly','semimonthly','monthly'],true)) $frequency='weekly';
        self::q("INSERT INTO zenx_checks_pay_runs (account_id,period_start,period_end,pay_date,frequency,status,created_by_admin_id,date_added) VALUES ($accountId,'$start','$end','$payDate','".self::esc($frequency)."','draft',".ZenxChecksManager::currentAdmin()['id'].",NOW())");
        $id=(int)$db->Insert_ID();
        ZenxChecksManager::audit('payroll_run_create','pay_run',$id,['period'=>"$start to $end",'pay_date'=>$payDate]);
        return [$id,''];
    }
    /**
     * Add employee to a draft run with defaults + hours.
     * $opts: hours_regular, hours_overtime (decimal), import_hours bool,
     *        bonus, commission, other_label, other_amount (cents strings via UI)
     * Returns [item_id, error, flags[]]
     */
    public static function addItem(int $runId, int $employeeId, array $opts=[]): array
    {
        global $db;
        if (!ZenxChecksManager::canMoney()) return [0,'Not allowed for your admin profile.',[]];
        $run=self::run($runId); if (!$run) return [0,'Pay run not found.',[]];
        if ($run['status']!=='draft') return [0,'This run is '.$run['status'].' — items can only change on a draft run.',[]];
        $emp=self::employee($employeeId); if (!$emp) return [0,'Employee not found.',[]];
        if (self::one("SELECT item_id FROM zenx_checks_pay_run_items WHERE run_id=$runId AND employee_id=$employeeId")) return [0,$emp['name'].' is already on this run.',[]];
        $flags=[];
        if (empty($opts['import_hours'])) {
            if (($e=ZenxChecksManager::decimalError($opts['hours_regular']??'0','regular hours'))!=='') return [0,$e,[]];
            if (($e=ZenxChecksManager::decimalError($opts['hours_overtime']??'0','overtime hours'))!=='') return [0,$e,[]];
        }
        $regH=ZenxChecksManager::decimalOrNull($opts['hours_regular']??'0') ?? 0.0;
        $otH=ZenxChecksManager::decimalOrNull($opts['hours_overtime']??'0') ?? 0.0;
        if ($regH<0 || $otH<0 || $regH>744 || $otH>744) return [0,'Hours must be between 0 and 744 (the hours in a 31-day month) — nothing was saved.',[]];
        $regX100=(int)round($regH*100);
        $otX100=(int)round($otH*100);
        if (!empty($opts['import_hours'])) {
            [$regX100,$otX100,$flags]=self::importHours($emp,$run['period_start'],$run['period_end']);
            if ($regX100>74400 || $otX100>74400) return [0,'Imported hours are over 744 — fix the Time Clock punches or enter hours manually. Nothing was saved.',[]];
        }
        // L13 defense for values saved before the form caps: refuse a
        // pay item whose totals cannot fit, instead of a database error.
        if ((int)$emp['hourly_rate_cents']>10000000 || (int)$emp['salary_period_cents']>1000000000)
            return [0,'This employee\'s pay rate is over the limit ($100,000 an hour / $10,000,000 a period) — fix the employee first. Nothing was saved.',[]];
        foreach(self::recurring($employeeId) as $r)
            if ($r['active'] && $r['calc_type']==='percent' && (int)$r['percent_bp']>100000)
                return [0,'A recurring percent for this employee is over 1000% — fix it first. Nothing was saved.',[]];
        self::q("INSERT INTO zenx_checks_pay_run_items (run_id,employee_id,hours_regular_x100,hours_overtime_x100,status,date_added) VALUES ($runId,$employeeId,$regX100,$otX100,'draft',NOW())");
        $itemId=(int)$db->Insert_ID();
        $sort=0;
        $addLine=function($kind,$label,$cents,$taxable=1,$preTax=0,$hoursX100=0,$rateCents=0) use ($itemId,&$sort){
            $sort++;
            self::q("INSERT INTO zenx_checks_pay_run_lines (item_id,kind,label,amount_cents,taxable,pre_tax,hours_x100,rate_cents,sort_order) VALUES ($itemId,'$kind','".self::esc(self::cut($label,100))."',$cents,".($taxable?1:0).",".($preTax?1:0).",$hoursX100,$rateCents,$sort)");
        };
        // base earnings
        if ($emp['pay_type']==='salary') {
            $addLine('earning','Salary',(int)$emp['salary_period_cents'],1,0,$regX100,0);
            if ($otX100>0 && empty($emp['exempt'])) {
                $annual=(int)$emp['salary_period_cents']*self::periodsPerYear($emp['frequency']);
                $hourlyEquiv=(int)round($annual/52/max(1,(int)$emp['overtime_threshold_x100'])*100);
                $otRate=(int)round($hourlyEquiv*(int)$emp['overtime_multiplier_bp']/10000);
                $addLine('earning','Overtime',(int)round($otRate*$otX100/100),1,0,$otX100,$otRate);
            }
        } else {
            $rate=(int)$emp['hourly_rate_cents'];
            $addLine('earning','Regular',(int)round($rate*$regX100/100),1,0,$regX100,$rate);
            if ($otX100>0) {
                $otRate=(int)round($rate*(int)$emp['overtime_multiplier_bp']/10000);
                $addLine('earning','Overtime',(int)round($otRate*$otX100/100),1,0,$otX100,$otRate);
            }
        }
        // recurring earnings/deductions active in period
        $grossSoFar=0;
        foreach(self::itemLines($itemId) as $l) if ($l['kind']==='earning') $grossSoFar+=(int)$l['amount_cents'];
        foreach(self::recurring($employeeId) as $r){
            if (!$r['active']) continue;
            if ($r['start_date'] && $r['start_date']>$run['period_end']) continue;
            if ($r['stop_date'] && $r['stop_date']<$run['period_start']) continue;
            $amt=$r['calc_type']==='percent' ? (int)round($grossSoFar*(int)$r['percent_bp']/10000) : (int)$r['amount_cents'];
            if ((int)$r['cap_cents']>0) $amt=min($amt,(int)$r['cap_cents']);
            if ($amt===0) continue;
            $addLine($r['kind'],$r['label'],$amt,(int)$r['taxable'],(int)$r['pre_tax']);
            if ($r['kind']==='earning') $grossSoFar+=$amt;
        }
        // per-run overrides
        if (!empty($opts['bonus_cents'])) $addLine('earning','Bonus',(int)$opts['bonus_cents'],1,0);
        if (!empty($opts['commission_cents'])) $addLine('earning','Commission',(int)$opts['commission_cents'],1,0);
        if (!empty($opts['other_cents'])) $addLine('earning',(string)($opts['other_label']?:'Other earnings'),(int)$opts['other_cents'],!empty($opts['other_taxable'])?1:0,0);
        if (!empty($opts['extra_deduction_cents'])) $addLine('deduction',(string)($opts['extra_deduction_label']?:'Other deduction'),(int)$opts['extra_deduction_cents'],0,!empty($opts['extra_deduction_pre_tax'])?1:0);
        self::calculateItem($itemId);
        ZenxChecksManager::audit('payroll_item_add','pay_run_item',$itemId,['run_id'=>$runId,'employee_id'=>$employeeId,'hours_regular_x100'=>$regX100,'hours_overtime_x100'=>$otX100,'flags'=>$flags]);
        return [$itemId,'',$flags];
    }
    public static function removeItem(int $itemId): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        $item=self::item($itemId); if (!$item) return 'Item not found.';
        $run=self::run((int)$item['run_id']);
        if ($run['status']!=='draft') return 'Only draft-run items can be removed.';
        self::q("DELETE FROM zenx_checks_pay_run_lines WHERE item_id=$itemId");
        self::q("DELETE FROM zenx_checks_pay_run_items WHERE item_id=$itemId");
        ZenxChecksManager::audit('payroll_item_remove','pay_run_item',$itemId,['run_id'=>(int)$item['run_id']]);
        return '';
    }
    public static function runTotals(int $runId): array
    {
        $r=self::one("SELECT COALESCE(SUM(gross_cents),0) gross, COALESCE(SUM(net_cents),0) net, COALESCE(SUM(federal_tax_cents),0) fed, COALESCE(SUM(state_tax_cents),0) state_tax, COALESCE(SUM(ss_tax_cents),0) ss, COALESCE(SUM(medicare_tax_cents),0) med, COALESCE(SUM(employer_ss_cents),0) emp_ss, COALESCE(SUM(employer_medicare_cents),0) emp_med, COALESCE(SUM(employer_futa_cents),0) futa, COALESCE(SUM(employer_suta_cents),0) suta, COALESCE(SUM(pre_tax_deductions_cents),0) pre_tax, COALESCE(SUM(post_tax_deductions_cents),0) post_tax FROM zenx_checks_pay_run_items WHERE run_id=$runId AND status<>'void'");
        $t=array_map('intval',$r?:[]);
        $t['tax_liability_cents']=($t['fed']??0)+($t['state_tax']??0)+($t['ss']??0)+($t['med']??0)+($t['emp_ss']??0)+($t['emp_med']??0)+($t['futa']??0)+($t['suta']??0);
        return $t;
    }
    /**
     * Preview only: draft-run items for a watermarked PDF. No finalize, no
     * register entry, no check number consumed.
     * Returns [items, error]
     */
    public static function previewItems(int $runId): array
    {
        if (!ZenxChecksManager::canMoney()) return [[],'Not allowed for your admin profile.'];
        $run=self::run($runId); if (!$run) return [[],'Pay run not found.'];
        if ($run['status']!=='draft') return [[],'This run is already '.$run['status'].' — open the payroll check PDF instead of previewing.'];
        $items=array_values(array_filter(self::runItems($runId),fn($i)=>$i['status']!=='void'));
        if (!$items) return [[],'Add at least one employee before previewing.'];
        foreach($items as $i){
            if ((int)$i['net_cents']<=0) return [[],'Net pay for '.$i['employee_name'].' is not positive — fix the item before previewing.'];
        }
        return [$items,''];
    }
    /**
     * Finalize: issue payroll checks into the register with sequential numbers.
     * Returns [item_ids, error]
     */
    public static function finalizeRun(int $runId, int $startCheck=0): array
    {
        global $db;
        if (!ZenxChecksManager::canMoney()) return [[],'Not allowed for your admin profile.'];
        $run=self::run($runId); if (!$run) return [[],'Pay run not found.'];
        if ($run['status']!=='draft') return [[],'This run is already '.$run['status'].'.'];
        $items=self::runItems($runId);
        $items=array_values(array_filter($items,fn($i)=>$i['status']!=='void'));
        if (!$items) return [[],'Add at least one employee before finalizing.'];
        foreach($items as $i){ self::calculateItem((int)$i['item_id']); }
        $items=self::runItems($runId);
        $acct=ZenxChecksManager::account((int)$run['account_id']);
        $checkNo=$startCheck>0?$startCheck:(int)$acct['next_check_number'];
        if ($checkNo<1 || $checkNo>2147483647 || $checkNo+count($items)-1>2147483647) return [[],'The starting check number '.$checkNo.' is not a usable check number — nothing was saved. Type the number printed on the check stock (1 to 2,147,483,647).'];
        // validate numbers free in payments + register
        $n=$checkNo;
        foreach($items as $i){
            if ((int)$i['net_cents']<=0) return [[],'Net pay for '.$i['employee_name'].' is not positive — fix the item before finalizing.'];
            if (self::one("SELECT payment_id FROM zenx_checks_payments WHERE account_id=".(int)$run['account_id']." AND check_number=$n")
             || self::one("SELECT entry_id FROM zenx_checks_register_entries WHERE account_id=".(int)$run['account_id']." AND check_number=$n"))
                return [[],'Check number '.$n.' was already used (never reused).'];
            $n++;
        }
        $ids=[];
        foreach($items as $i){
            $memo='Payroll '.$run['period_start'].' to '.$run['period_end'];
            self::q("INSERT INTO zenx_checks_register_entries (account_id,entry_date,type,payee_or_source,memo,amount_cents,check_number,payment_id,source_ref,status,created_by_admin_id,date_added) VALUES (".(int)$run['account_id'].",'".$run['pay_date']."','check','".self::esc(self::cut($i['employee_name'],200))."','".self::esc(self::cut($memo,255))."',".(-(int)$i['net_cents']).",$checkNo,NULL,'payroll-item-".(int)$i['item_id']."','uncleared',".ZenxChecksManager::currentAdmin()['id'].",NOW())");
            $entryId=(int)$db->Insert_ID();
            self::q("UPDATE zenx_checks_pay_run_items SET status='finalized', check_number=$checkNo, register_entry_id=$entryId WHERE item_id=".(int)$i['item_id']);
            ZenxChecksManager::audit('payroll_check_issue','pay_run_item',(int)$i['item_id'],['check_number'=>$checkNo,'net_cents'=>(int)$i['net_cents'],'employee'=>$i['employee_name']]);
            $ids[]=(int)$i['item_id']; $checkNo++;
        }
        self::q("UPDATE zenx_checks_bank_accounts SET next_check_number=".min(2147483647,max((int)$acct['next_check_number'],$checkNo))." WHERE account_id=".(int)$run['account_id']);
        self::q("UPDATE zenx_checks_pay_runs SET status='finalized', finalized_by=".ZenxChecksManager::currentAdmin()['id'].", finalized_at=NOW() WHERE run_id=$runId");
        ZenxChecksManager::audit('payroll_run_finalize','pay_run',$runId,['items'=>count($ids),'totals'=>self::runTotals($runId)]);
        return [$ids,''];
    }
    /** Void one payroll check; reopens the item for reissue. */
    public static function voidPayrollCheck(int $itemId, string $reason): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        if (trim($reason)==='') return 'A void reason is required.';
        $item=self::item($itemId); if (!$item) return 'Payroll item not found.';
        if ($item['status']!=='finalized') return 'Only a finalized payroll check can be voided.';
        if ($item['register_entry_id']) {
            $e=self::one("SELECT * FROM zenx_checks_register_entries WHERE entry_id=".(int)$item['register_entry_id']);
            if ($e && $e['reconciliation_id']) {
                $rec=ZenxChecksRecon::recon((int)$e['reconciliation_id']);
                if ($rec && $rec['status']==='balanced') return 'This payroll check cleared a finalized reconciliation — reopen that reconciliation first.';
            }
            self::q("UPDATE zenx_checks_register_entries SET status='void', reconciliation_id=NULL WHERE entry_id=".(int)$item['register_entry_id']);
        }
        self::q("UPDATE zenx_checks_pay_run_items SET status='void', void_reason='".self::esc(self::cut($reason,255))."' WHERE item_id=$itemId");
        ZenxChecksManager::audit('payroll_check_void','pay_run_item',$itemId,['check_number'=>$item['check_number'],'reason'=>$reason]);
        return '';
    }
    /** Reissue a voided payroll item with the next check number. Returns [new_check,error] */
    public static function reissuePayrollCheck(int $itemId): array
    {
        global $db;
        if (!ZenxChecksManager::canMoney()) return [0,'Not allowed for your admin profile.'];
        $item=self::item($itemId); if (!$item) return [0,'Payroll item not found.'];
        if ($item['status']!=='void') return [0,'Void the payroll check first, then reissue.'];
        $run=self::run((int)$item['run_id']);
        $acct=ZenxChecksManager::account((int)$run['account_id']);
        $checkNo=(int)$acct['next_check_number'];
        if ($checkNo<1 || $checkNo>2147483647) return [0,'The next check number in Settings is not a usable check number — set it first; nothing was reissued.'];
        while ($checkNo<=2147483647 && (self::one("SELECT payment_id FROM zenx_checks_payments WHERE account_id=".(int)$run['account_id']." AND check_number=$checkNo")
            || self::one("SELECT entry_id FROM zenx_checks_register_entries WHERE account_id=".(int)$run['account_id']." AND check_number=$checkNo"))) $checkNo++;
        if ($checkNo>2147483647) return [0,'No usable check number is left — set the next check number in Settings first; nothing was reissued.'];
        $memo='Payroll '.$run['period_start'].' to '.$run['period_end'].' (reissue)';
        self::q("INSERT INTO zenx_checks_register_entries (account_id,entry_date,type,payee_or_source,memo,amount_cents,check_number,payment_id,source_ref,status,created_by_admin_id,date_added) VALUES (".(int)$run['account_id'].",'".ZenxChecksManager::today()."','check','".self::esc(self::cut($item['employee_name'],200))."','".self::esc(self::cut($memo,255))."',".(-(int)$item['net_cents']).",$checkNo,NULL,'payroll-item-$itemId','uncleared',".ZenxChecksManager::currentAdmin()['id'].",NOW())");
        $entryId=(int)$db->Insert_ID();
        self::q("UPDATE zenx_checks_pay_run_items SET status='finalized', check_number=$checkNo, register_entry_id=$entryId, void_reason='' WHERE item_id=$itemId");
        self::q("UPDATE zenx_checks_bank_accounts SET next_check_number=".min(2147483647,$checkNo+1)." WHERE account_id=".(int)$run['account_id']);
        ZenxChecksManager::audit('payroll_check_reissue','pay_run_item',$itemId,['check_number'=>$checkNo]);
        return [$checkNo,''];
    }
    public static function ytdByEmployee(int $year): array
    {
        return self::rows("SELECT e.employee_id, e.name, COALESCE(SUM(i.gross_cents),0) gross, COALESCE(SUM(i.taxable_wages_cents),0) taxable, COALESCE(SUM(i.federal_tax_cents),0) fed, COALESCE(SUM(i.ss_wages_cents),0) ss_wages, COALESCE(SUM(i.ss_tax_cents),0) ss_tax, COALESCE(SUM(i.medicare_wages_cents),0) med_wages, COALESCE(SUM(i.medicare_tax_cents),0) med_tax, COALESCE(SUM(i.state_tax_cents),0) state_tax, COALESCE(SUM(i.net_cents),0) net FROM zenx_checks_employees e LEFT JOIN zenx_checks_pay_run_items i ON i.employee_id=e.employee_id AND i.status='finalized' LEFT JOIN zenx_checks_pay_runs r ON r.run_id=i.run_id AND r.status='finalized' AND YEAR(r.pay_date)=$year GROUP BY e.employee_id ORDER BY e.name");
    }
    public static function csvData(string $report, array $params): array
    {
        $d=function($c){ return number_format(((int)$c)/100,2,'.',''); };
        $year=(int)($params['year']??date('Y'));
        if ($report==='payroll_register') {
            $rows=[['Pay date','Period start','Period end','Employee','Check #','Gross','Pre-tax deductions','Taxable wages','Federal (estimate)','State','Social Security','Medicare','Post-tax deductions','Net']];
            $items=self::rows("SELECT r.pay_date,r.period_start,r.period_end,e.name,i.* FROM zenx_checks_pay_run_items i JOIN zenx_checks_pay_runs r ON r.run_id=i.run_id JOIN zenx_checks_employees e ON e.employee_id=i.employee_id WHERE i.status='finalized' AND r.status='finalized' AND YEAR(r.pay_date)=$year ORDER BY r.pay_date,e.name");
            foreach($items as $i) $rows[]=[$i['pay_date'],$i['period_start'],$i['period_end'],$i['name'],$i['check_number'],$d($i['gross_cents']),$d($i['pre_tax_deductions_cents']),$d($i['taxable_wages_cents']),$d($i['federal_tax_cents']),$d($i['state_tax_cents']),$d($i['ss_tax_cents']),$d($i['medicare_tax_cents']),$d($i['post_tax_deductions_cents']),$d($i['net_cents'])];
            return ['zen-books-payroll-register-'.$year.'.csv',$rows];
        }
        if ($report==='w2') {
            $rows=[['Employee','SSN last 4','Year','Box 1 Wages','Box 2 Federal withheld','Box 3 SS wages','Box 4 SS tax','Box 5 Medicare wages','Box 6 Medicare tax','Box 16 State wages','Box 17 State tax','Note']];
            $emps=self::rows("SELECT e.*, COALESCE(SUM(i.taxable_wages_cents),0) taxable, COALESCE(SUM(i.federal_tax_cents),0) fed, COALESCE(SUM(i.ss_wages_cents),0) ss_wages, COALESCE(SUM(i.ss_tax_cents),0) ss_tax, COALESCE(SUM(i.medicare_wages_cents),0) med_wages, COALESCE(SUM(i.medicare_tax_cents),0) med_tax, COALESCE(SUM(i.state_tax_cents),0) state_tax FROM zenx_checks_employees e LEFT JOIN zenx_checks_pay_run_items i ON i.employee_id=e.employee_id AND i.status='finalized' LEFT JOIN zenx_checks_pay_runs r ON r.run_id=i.run_id AND r.status='finalized' AND YEAR(r.pay_date)=$year GROUP BY e.employee_id ORDER BY e.name");
            foreach($emps as $e) $rows[]=[$e['name'],$e['ssn_last4'],$year,$d($e['taxable']),$d($e['fed']),$d($e['ss_wages']),$d($e['ss_tax']),$d($e['med_wages']),$d($e['med_tax']),$d($e['taxable']),$d($e['state_tax']),'For your accountant to prepare W-2s — verify before filing'];
            return ['zen-books-w2-data-'.$year.'.csv',$rows];
        }
        return ['zen-books.csv',[['Unknown report']]];
    }
}

// Legacy class alias for cross-plugin/template references (dual-read).
if (!class_exists('JnsChecksPayroll', false)) class_alias('ZenxChecksPayroll', 'JnsChecksPayroll');
