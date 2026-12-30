<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** Zen Books Phase 2: reconciliation, statement upload/matching, reports.
 * Money = integer cents. Nothing auto-clears silently: matches are suggestions
 * until a human confirms. Statement files live outside the web root. */
class ZenxChecksRecon
{
    private static function q($s){ return ZenxChecksManager::dbQ($s); }
    private static function rows($s){ return ZenxChecksManager::dbRows($s); }
    private static function one($s){ return ZenxChecksManager::dbOne($s); }
    private static function esc($s){ return ZenxChecksManager::esc($s); }
    const MAX_BYTES = 10485760; // 10 MB
    /**
     * Statement text as UTF-8 (L9). Many OFX/QFX files declare CHARSET:1252
     * and some bank CSVs are Windows-1252 too: accented letters saved raw
     * stop the import with a database error (PHP 8.0-8.2, strict mode) or
     * turn into question marks (PHP 8.3+). Text that is already valid UTF-8
     * is returned untouched.
     */
    private static function toUtf8($s): string
    {
        $s=(string)$s;
        return mb_check_encoding($s,'UTF-8') ? $s : mb_convert_encoding($s,'UTF-8','Windows-1252');
    }
    private static function cut($v,int $max): string { return ZenxChecksManager::cut($v,$max); }
    /** OFX name/memo text: convert this field only (one bad character in a
     *  UTF-8 file must not garble correct accents elsewhere), and decode
     *  entities the bank left in ("Smith &amp;amp; Sons" -> "Smith & Sons"). */
    private static function ofxText($s): string
    {
        $s=self::toUtf8(trim((string)$s));
        for($i=0;$i<3 && preg_match('/&(amp|lt|gt|quot|#0?39);/',$s);$i++)
            $s=html_entity_decode($s,ENT_QUOTES,'UTF-8');
        return trim($s);
    }
    /** Skip an Excel UTF-8 byte order mark at the start of a CSV (F20). */
    private static function skipBom($fh): void
    {
        if (fread($fh,3)!=="\xEF\xBB\xBF") rewind($fh);
    }
    /** CSV delimiter: comma, or semicolon for European bank files whose
     *  amounts use a decimal comma (-5,00 unquoted). Each candidate is
     *  actually parsed (quoted text, including line breaks inside
     *  quotes, handled by fgetcsv) and scored: the separator that gives
     *  a readable date on most lines wins, then the same number of
     *  columns on most lines, then a readable amount. (Date first: a
     *  comma file whose rows vary in column count with one semicolon
     *  in most descriptions was read as a semicolon file.) Counting raw
     *  separators misread a comma file with semicolons in most
     *  descriptions (ACH; ORIG; 77) and a semicolon file with commas
     *  in most descriptions (SMITH, ANN, TAMPA). */
    private static function csvDelimiter($fh): string
    {
        $pos=ftell($fh); $best=','; $bestScore=null;
        foreach ([',',';'] as $delim) {
            fseek($fh,$pos); $counts=[]; $dateRows=0; $amountRows=0; $seen=0;
            while ($seen<25 && ($r=fgetcsv($fh, 0, $delim, '"', '\\'))!==false) {
                if ($r===[null] || (count($r)===1 && trim((string)$r[0])==='')) continue;
                $seen++; $counts[]=count($r);
                $hasDate=false; $hasAmount=false;
                foreach ($r as $cell) {
                    $cell=self::toUtf8($cell??'');
                    if (!$hasDate && self::parseDate($cell)!==null) $hasDate=true;
                    if (!$hasAmount && preg_match('/\d/',$cell) && self::parseAmount($cell)!==null) $hasAmount=true;
                }
                if ($hasDate) $dateRows++;
                if ($hasAmount) $amountRows++;
            }
            $freq=array_count_values($counts); arsort($freq);
            $modal=$freq?array_key_first($freq):1; $consistent=$freq[$modal]??0;
            // A one-column parse is no separator at all: score it last.
            $score=[$dateRows,$modal>1?$consistent:0,$amountRows,$modal>1?$modal:0];
            if ($bestScore===null || $score>$bestScore) { $bestScore=$score; $best=$delim; }
        }
        fseek($fh,$pos);
        return $best;
    }

    // ---------------- Reconciliation ----------------
    public static function priorEnding(int $accountId, int $excludeReconId=0): int
    {
        $r=self::one("SELECT statement_ending_balance_cents FROM zenx_checks_reconciliations WHERE account_id=$accountId AND status='balanced' AND reconciliation_id<>$excludeReconId ORDER BY statement_date DESC, reconciliation_id DESC LIMIT 1");
        if ($r) return (int)$r['statement_ending_balance_cents'];
        $a=ZenxChecksManager::account($accountId);
        return (int)($a['opening_balance_cents']??0);
    }
    public static function inProgress(int $accountId)
    {
        return self::one("SELECT * FROM zenx_checks_reconciliations WHERE account_id=$accountId AND status IN ('in_progress','reopened') ORDER BY reconciliation_id DESC LIMIT 1");
    }
    public static function recon(int $id){ return self::one("SELECT * FROM zenx_checks_reconciliations WHERE reconciliation_id=$id"); }
    public static function reconHistory(int $accountId): array
    {
        return self::rows("SELECT r.*, f.original_filename FROM zenx_checks_reconciliations r LEFT JOIN zenx_checks_statement_files f ON f.file_id=r.statement_file_id WHERE r.account_id=$accountId ORDER BY r.statement_date DESC, r.reconciliation_id DESC");
    }
    /** Begin or resume. Returns [recon_id, error] */
    public static function beginRecon(int $accountId, string $statementDate, int $endingCents, string $notes='', $statementFileId=null): array
    {
        global $db;
        if (!ZenxChecksManager::canMoney()) return [0,'Your admin profile is not allowed to reconcile.'];
        if (!ZenxChecksManager::account($accountId)) return [0,'Pick a bank account.'];
        if (!ZenxChecksManager::validDate($statementDate)) return [0,'Enter the statement ending date.'];
        $existing=self::inProgress($accountId);
        if ($existing) return [(int)$existing['reconciliation_id'],'']; // resume
        $begin=self::priorEnding($accountId);
        $fid=$statementFileId? (int)$statementFileId : 'NULL';
        self::q("INSERT INTO zenx_checks_reconciliations (account_id,statement_date,statement_ending_balance_cents,beginning_balance_cents,status,statement_file_id,started_by,notes,created_at,updated_at) VALUES ($accountId,'".self::esc($statementDate)."',$endingCents,$begin,'in_progress',$fid,".ZenxChecksManager::currentAdmin()['id'].",'".self::esc(self::cut($notes,16000))."',NOW(),NOW())");
        $id=(int)$db->Insert_ID();
        ZenxChecksManager::audit('reconcile_start','reconciliation',$id,['account_id'=>$accountId,'statement_date'=>$statementDate,'ending_cents'=>$endingCents,'beginning_cents'=>$begin]);
        return [$id,''];
    }
    public static function updateReconHeader(int $reconId, string $statementDate, int $endingCents, string $notes=''): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        $r=self::recon($reconId); if (!$r) return 'Reconciliation not found.';
        if ($r['status']==='balanced') return 'Finalized — reopen it first to change the statement date/balance.';
        if (!ZenxChecksManager::validDate($statementDate)) return 'Enter the statement ending date.';
        self::q("UPDATE zenx_checks_reconciliations SET statement_date='".self::esc($statementDate)."', statement_ending_balance_cents=$endingCents, notes='".self::esc(self::cut($notes,16000))."', updated_at=NOW() WHERE reconciliation_id=$reconId");
        ZenxChecksManager::audit('reconcile_edit_header','reconciliation',$reconId,['statement_date'=>$statementDate,'ending_cents'=>$endingCents]);
        return '';
    }
    /** Candidate entries for ticking: uncleared (or ticked into this recon), on/before statement date. */
    public static function candidates(int $reconId): array
    {
        $r=self::recon($reconId); if (!$r) return [];
        $aid=(int)$r['account_id']; $sd=self::esc($r['statement_date']);
        return self::rows("SELECT * FROM zenx_checks_register_entries WHERE account_id=$aid AND status<>'void' AND (reconciliation_id=$reconId OR (status='uncleared' AND reconciliation_id IS NULL AND entry_date<='$sd')) ORDER BY entry_date, entry_id");
    }
    public static function tickedSum(int $reconId): int
    {
        $r=self::one("SELECT COALESCE(SUM(amount_cents),0) AS s FROM zenx_checks_register_entries WHERE reconciliation_id=$reconId AND status<>'void'");
        return (int)$r['s'];
    }
    public static function difference(int $reconId): int
    {
        $r=self::recon($reconId); if (!$r) return 0;
        return (int)$r['statement_ending_balance_cents'] - ((int)$r['beginning_balance_cents'] + self::tickedSum($reconId));
    }
    /** Save ticked entry ids (save-and-resume). */
    public static function saveTicks(int $reconId, array $entryIds): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        $r=self::recon($reconId); if (!$r) return 'Reconciliation not found.';
        if ($r['status']==='balanced') return 'Finalized — reopen it first.';
        $ids=array_map('intval',$entryIds);
        foreach (self::candidates($reconId) as $e) {
            $eid=(int)$e['entry_id'];
            if (in_array($eid,$ids,true)) {
                self::q("UPDATE zenx_checks_register_entries SET reconciliation_id=$reconId WHERE entry_id=$eid AND status<>'void'");
            } elseif ((int)($e['reconciliation_id']??0)===$reconId) {
                self::q("UPDATE zenx_checks_register_entries SET reconciliation_id=NULL WHERE entry_id=$eid");
            }
        }
        $diff=self::difference($reconId);
        self::q("UPDATE zenx_checks_reconciliations SET cleared_total_cents=".self::tickedSum($reconId).", difference_cents=$diff, updated_at=NOW() WHERE reconciliation_id=$reconId");
        ZenxChecksManager::audit('reconcile_save','reconciliation',$reconId,['ticked'=>count($ids),'difference_cents'=>$diff]);
        return '';
    }
    public static function outstanding(int $accountId): array
    {
        $rows=self::rows("SELECT *, DATEDIFF('".ZenxChecksManager::today()."', entry_date) AS age_days FROM zenx_checks_register_entries WHERE account_id=$accountId AND status='uncleared' AND reconciliation_id IS NULL ORDER BY entry_date, entry_id");
        $checks=[];$deposits=[];$other=[];
        foreach($rows as $r){
            if ((int)$r['amount_cents']>0) $deposits[]=$r;
            elseif ($r['type']==='check') $checks[]=$r;
            else $other[]=$r;
        }
        return ['checks'=>$checks,'deposits'=>$deposits,'other'=>$other,'all'=>$rows];
    }
    public static function finalizeRecon(int $reconId): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        $r=self::recon($reconId); if (!$r) return 'Reconciliation not found.';
        if ($r['status']==='balanced') return 'Already finalized.';
        $diff=self::difference($reconId);
        if ($diff!==0) return 'Difference is '.ZenxChecksManager::money($diff).' — it must be exactly $0.00 to finalize.';
        $aid=(int)$r['account_id']; $sd=self::esc($r['statement_date']);
        $out=self::outstanding($aid);
        $outChecks=0; foreach($out['checks'] as $c) $outChecks+=abs((int)$c['amount_cents']);
        $outDeps=0; foreach($out['deposits'] as $d) $outDeps+=(int)$d['amount_cents'];
        self::q("UPDATE zenx_checks_register_entries SET status='cleared', cleared_date='$sd' WHERE reconciliation_id=$reconId AND status<>'void'");
        // link vendor payments
        self::q("UPDATE zenx_checks_payments p JOIN zenx_checks_register_entries e ON e.payment_id=p.payment_id SET p.status='cleared', p.cleared_date='$sd', p.reconciliation_id=$reconId WHERE e.reconciliation_id=$reconId AND p.status<>'void'");
        self::q("UPDATE zenx_checks_reconciliations SET status='balanced', cleared_total_cents=".self::tickedSum($reconId).", outstanding_checks_cents=$outChecks, outstanding_deposits_cents=$outDeps, difference_cents=0, completed_by=".ZenxChecksManager::currentAdmin()['id'].", completed_at=NOW(), updated_at=NOW() WHERE reconciliation_id=$reconId");
        ZenxChecksManager::audit('reconcile_finalize','reconciliation',$reconId,['ending_cents'=>(int)$r['statement_ending_balance_cents'],'outstanding_checks_cents'=>$outChecks,'outstanding_deposits_cents'=>$outDeps]);
        return '';
    }
    public static function reopenRecon(int $reconId, string $reason): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        if (trim($reason)==='') return 'A reopen reason is required.';
        $r=self::recon($reconId); if (!$r) return 'Reconciliation not found.';
        if ($r['status']!=='balanced') return 'Only a finalized reconciliation can be reopened.';
        // unlock items but keep them ticked into this recon for re-finalize
        self::q("UPDATE zenx_checks_register_entries SET status='uncleared', cleared_date=NULL WHERE reconciliation_id=$reconId AND status='cleared'");
        self::q("UPDATE zenx_checks_payments SET status=IF(method='check','printed','recorded'), cleared_date=NULL, reconciliation_id=NULL WHERE reconciliation_id=$reconId AND status='cleared'");
        self::q("UPDATE zenx_checks_reconciliations SET status='reopened', reopen_reason='".self::esc(self::cut($reason,255))."', reopened_by=".ZenxChecksManager::currentAdmin()['id'].", reopened_at=NOW(), updated_at=NOW() WHERE reconciliation_id=$reconId");
        ZenxChecksManager::audit('reconcile_reopen','reconciliation',$reconId,['reason'=>$reason]);
        return '';
    }
    public static function reconClearedItems(int $reconId): array
    {
        return self::rows("SELECT * FROM zenx_checks_register_entries WHERE reconciliation_id=$reconId AND status<>'void' ORDER BY entry_date, entry_id");
    }

    // ---------------- Statement files ----------------
    public static function statementFiles(int $accountId): array
    {
        return self::rows("SELECT f.*, (SELECT COUNT(*) FROM zenx_checks_statement_lines l WHERE l.file_id=f.file_id) AS line_count FROM zenx_checks_statement_files f WHERE f.account_id=$accountId ORDER BY f.file_id DESC");
    }
    public static function statementFile(int $fileId){ return self::one("SELECT * FROM zenx_checks_statement_files WHERE file_id=$fileId"); }
    public static function statementLines(int $fileId): array
    {
        return self::rows("SELECT l.*, e.entry_date, e.type AS entry_type, e.payee_or_source, e.check_number AS entry_check_number, e.amount_cents AS entry_amount_cents, e.status AS entry_status FROM zenx_checks_statement_lines l LEFT JOIN zenx_checks_register_entries e ON e.entry_id=l.matched_entry_id WHERE l.file_id=$fileId ORDER BY l.line_date, l.line_id");
    }
    public static function csvMapping(int $accountId): ?array
    {
        $v=ZenxChecksManager::zbSetting('csv_mapping_account_'.$accountId,'');
        if ($v==='') return null;
        $m=json_decode($v,true);
        return is_array($m)?$m:null;
    }
    /**
     * Store an uploaded statement. Returns [file_id, error, needs_mapping_bool]
     * CSV with no remembered mapping is stored as pending_mapping.
     */
    public static function uploadStatement(int $accountId, array $file): array
    {
        global $db;
        if (!ZenxChecksManager::canMoney()) return [0,'Not allowed for your admin profile.',false];
        if (!ZenxChecksManager::account($accountId)) return [0,'Pick a bank account.',false];
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) return [0,'Choose a statement file to upload.',false];
        return self::ingestStatementFile($accountId,(string)($file['name']??'statement'),(string)$file['tmp_name'],true);
    }
    /** Core ingest (also used by tests with a local file). Returns [file_id,error,needs_mapping] */
    public static function ingestStatementFile(int $accountId, string $orig, string $tmpPath, bool $isUpload=false): array
    {
        global $db;
        if (!ZenxChecksManager::canMoney()) return [0,'Not allowed for your admin profile.',false];
        if (!ZenxChecksManager::account($accountId)) return [0,'Pick a bank account.',false];
        $file=['tmp_name'=>$tmpPath,'name'=>$orig,'size'=>is_file($tmpPath)?filesize($tmpPath):0];
        $ext=strtolower(pathinfo($orig,PATHINFO_EXTENSION));
        if (!in_array($ext,['csv','ofx','qfx','pdf'],true)) return [0,'Statement must be CSV, OFX, QFX or PDF.',false];
        $size=(int)($file['size']??filesize($file['tmp_name']));
        if ($size<=0 || $size>self::MAX_BYTES) return [0,'Statement file is empty or over the 10 MB cap.',false];
        $head=(string)file_get_contents($file['tmp_name'],false,null,0,8192);
        // content sniff
        if ($ext==='pdf' && strpos($head,'%PDF')!==0) return [0,'That file does not look like a PDF (content check failed).',false];
        if (($ext==='ofx'||$ext==='qfx') && stripos($head,'OFX')===false) return [0,'That file does not look like OFX/QFX (content check failed).',false];
        if ($ext==='csv' && strpos($head,"\0")!==false) return [0,'That file does not look like a CSV (content check failed).',false];
        $sha=hash_file('sha256',$file['tmp_name']);
        $dup=self::one("SELECT file_id, original_filename FROM zenx_checks_statement_files WHERE account_id=$accountId AND sha256='$sha' AND status<>'deleted'");
        if ($dup) {
            ZenxChecksManager::audit('statement_upload_duplicate','statement_file',(int)$dup['file_id'],['file'=>$orig,'sha256'=>$sha]);
            return [0,'This exact statement file was already uploaded as #'.$dup['file_id'].' ('.$dup['original_filename'].'). Duplicate blocked — nothing imported twice.',false];
        }
        if (($e=ZenxChecksManager::privateDirError())!=='') return [0,$e,false];
        $stored=bin2hex(random_bytes(16)).'.'.$ext;
        $dest=ZenxChecksManager::privateDir('statements').'/'.$stored;
        $moved=$isUpload?move_uploaded_file($file['tmp_name'],$dest):copy($file['tmp_name'],$dest);
        if (!$moved) return [0,'Could not store the statement file.',false];
        @chmod($dest,0640);
        $type=$ext==='qfx'?'ofx':$ext;
        $status=$ext==='pdf'?'stored':'pending_mapping';
        self::q("INSERT INTO zenx_checks_statement_files (account_id,original_filename,stored_filename,file_type,file_size,sha256,uploaded_by,uploaded_at,status,notes) VALUES ($accountId,'".self::esc(self::cut($orig,255))."','$stored','$type',$size,'$sha',".ZenxChecksManager::currentAdmin()['id'].",NOW(),'$status','".($ext==='pdf'?'PDF stored for records only — not parsed.':'')."')");
        $id=(int)$db->Insert_ID();
        ZenxChecksManager::audit('statement_upload','statement_file',$id,['file'=>$orig,'type'=>$type,'size'=>$size,'sha256'=>$sha]);
        if ($ext==='pdf') return [$id,'',false];
        if ($type==='ofx') { $err=self::parseOfx($id); return [$id,$err,false]; }
        // csv
        $mapping=self::csvMapping($accountId);
        if ($mapping) { $err=self::parseCsv($id,$mapping); return [$id,$err,false]; }
        return [$id,'',true];
    }
    public static function statementPath(array $f): string
    {
        return ZenxChecksManager::privateDir('statements').'/'.basename((string)$f['stored_filename']);
    }
    /** Header + sample rows for the CSV mapping screen. */
    public static function csvPreview(int $fileId): array
    {
        $f=self::statementFile($fileId); if (!$f) return [[],[]];
        $path=self::statementPath($f); if (!is_file($path)) return [[],[]];
        $fh=fopen($path,'r'); if (!$fh) return [[],[]];
        self::skipBom($fh); $delim=self::csvDelimiter($fh);
        $rows=[]; while(count($rows)<8 && ($r=fgetcsv($fh, 0, $delim, '"', '\\'))!==false) { if ($r===[null] || (count($r)===1 && trim((string)$r[0])==='')) continue; $rows[]=array_map(fn($c)=>self::toUtf8($c??''),$r); } fclose($fh);
        if (!$rows) return [[],[]];
        // A title line with no separators (Account 1234) above the
        // headings used to become the headings, so only one column
        // could be chosen. The headings are the row with the most
        // columns; sample rows are the ones after it.
        $hdrIdx=0; foreach ($rows as $i=>$r) if (count($r)>count($rows[$hdrIdx])) $hdrIdx=$i;
        return [$rows[$hdrIdx], array_slice($rows,$hdrIdx+1,5)];
    }
    private static function parseAmount($v): ?int
    {
        $s=trim((string)$v);
        if ($s==='') return null;
        $neg=false;
        if (preg_match('/^\(.*\)$/',$s)) { $neg=true; $s=trim($s,'()'); }
        if (substr($s,-1)==='-') { $neg=true; $s=substr($s,0,-1); }
        // Decimal comma (F22): a trailing comma with 1-2 digits is the
        // decimal point (-5,00 = -5.00; OFX allows this). Any other comma
        // must be a thousands separator (1,234.50). European 1.234,50 is
        // refused as unreadable rather than saved as a wrong amount.
        // Strict number shape first (F23): 12 50 is not 1,250.00 and
        // 0,625 / ,625 are not 625.00; 1 234,50 and 1,250.00 still read.
        $s=trim(str_replace('$','',$s));
        if (!preg_match('/\d/',$s) || !preg_match('/^[+-]? *(?:\d+|[1-9]\d{0,2}(?:[ ,]\d{3})+)?(?:,\d{1,2}|\.\d*)?$/',$s)) return null;
        $s=preg_replace('/,(\d{1,2})$/','.$1',str_replace(['$',' '],'',$s));
        if (preg_match('/,(?!\d{3}(?!\d))/',$s)) return null;
        $s=str_replace(',','',$s);
        if (!is_numeric($s) || abs((float)$s)>9999999999) return null; // L12: never a different amount, never a float-cast warning
        $c=(int)round(((float)$s)*100);
        return $neg?-abs($c):$c;
    }
    private static function parseDate($v): ?string
    {
        // Complete dates only, in a fixed list of formats (F21). No
        // strtotime(): it fills in what is missing, so 12/31 saved in the
        // current year, Dec 2026 as the 1st, and 120126 / Monday as
        // today or next Monday, all without a message. The weekday and
        // the time (with its time zone) come off first, so the calendar
        // date written in the file is the date saved, never shifted.
        $s=trim(preg_replace('/[\s,]+/',' ',(string)$v));
        if ($s==='') return null;
        $s=preg_replace('/^(mon|tue|wed|thu|fri|sat|sun)[a-z]*\.? /i','',$s);
        // A month and year with no day is incomplete, even though
        // createFromFormat would split 2026 into day 20, year 26.
        if (preg_match('/^[A-Za-z]{3,9}\.? \d{4}$/',$s)) return null;
        // Time off the end: HH:MM[:SS] with optional am/pm + zone, an
        // hour with am/pm (10 AM), or a T time. A bare trailing number
        // is never a time, so 31 Dec 26 keeps its two-digit year.
        $s=preg_replace('/(T\d{1,2}(:\d{2}(:\d{2}(\.\d+)?)?)?| \d{1,2}:\d{2}(:\d{2}(\.\d+)?)?| \d{1,2} ?[ap]m)( ?[ap]m)?( ?(Z|[A-Z]{3,4}|[+-]\d{2}:?\d{2}))?$/i','',$s);
        $s=trim($s);
        // F21 remainder: a month and year with no day and no space
        // (Dec2026), the same with a time behind it (Dec 2026 00:00,
        // time just stripped), and a seven-digit number (2026123)
        // used to slip through and save as a wrong date.
        if (preg_match('/^[A-Za-z]+\.?[ -]?\d{4}$|^\d{7}$/',$s)) return null;
        foreach (['Y-m-d','m/d/Y','m/d/y','m-d-Y','m-d-y','Y/m/d','d-M-Y','d-M-y','M d Y','d M Y','m.d.Y','m.d.y','Ymd',
                  'M. d Y','F d Y','d F Y','M dS Y','F dS Y','d M y','M d y','d F y','F d y','YmdHis'] as $fmt) {
            $d=DateTime::createFromFormat('!'.$fmt,$s);
            $w=DateTime::getLastErrors();
            if ($d && empty($w['warning_count']) && empty($w['error_count']) && (int)$d->format('Y')>=1970) return $d->format('Y-m-d');
        }
        return null;
    }
    /**
     * Columns can be chosen (again) until a line of the statement is
     * confirmed or has been made into a register entry, so a wrong
     * choice can be corrected without deleting the statement.
     */
    public static function columnsOpen(array $f): bool
    {
        if (($f['file_type']??'')!=='csv') return false;
        if (in_array($f['status']??'',['pending_mapping','parse_failed'],true)) return true;
        return ($f['status']??'')==='parsed'
            && !self::one("SELECT line_id FROM zenx_checks_statement_lines WHERE file_id=".(int)$f['file_id']." AND (match_status='confirmed' OR created_entry_id IS NOT NULL) LIMIT 1");
    }
    /** $mapping: date,description,amount,debit,credit,check (column indexes, -1 = none; amount OR debit+credit) */
    public static function parseCsv(int $fileId, array $mapping, bool $remember=true): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        $f=self::statementFile($fileId); if (!$f) return 'Statement file not found.';
        // Choosing columns again must never remove confirmed matches
        // (an old form in a second tab / after Back).
        if (($f['status']??'')==='deleted') return 'That statement was deleted. Upload the file again to import it.';
        if (($f['file_type']??'')!=='csv') return 'Only a CSV statement has columns to choose.';
        if (!self::columnsOpen($f))
            return 'That statement has confirmed lines or register entries made from it, so its columns were left as they are. To read the file differently, delete the statement and upload it again.';
        $path=self::statementPath($f); if (!is_file($path)) return 'Stored statement file is missing.';
        $m=[];
        foreach (['date','description','amount','debit','credit','check'] as $k) $m[$k]=isset($mapping[$k])?(int)$mapping[$k]:-1;
        if ($m['date']<0 || ($m['amount']<0 && $m['debit']<0 && $m['credit']<0)) return 'Map at least the Date column and an Amount (or Debit/Credit) column.';
        $fh=fopen($path,'r'); if (!$fh) return 'Could not open the stored CSV.';
        self::skipBom($fh); $delim=self::csvDelimiter($fh);
        $lines=[]; $errors=[]; $rowNo=0; $dataRow=0; $skippedRows=0;
        while (($r=fgetcsv($fh, 0, $delim, '"', '\\'))!==false) {
            $rowNo++;
            if ($r===[null] || (count($r)===1 && trim((string)$r[0])==='')) continue;
            $dataRow++;
            // Convert the WHOLE row (L9 remainder): accented text in the
            // date column (a "Solde precedent" closing row, or the
            // description column mapped as date by mistake) goes into the
            // saved error message, and raw Windows-1252 there ended the
            // import in database error 1366 instead of the message below.
            $r=array_map(fn($c)=>self::toUtf8($c??''),$r);
            $date=self::parseDate($r[$m['date']]??'');
            if (!$date) {
                // Header/title rows only (F20): one of the first two
                // non-empty rows AND no digits at all in the amount
                // columns. A headerless file's first transaction whose
                // date AND amount are both unreadable (31/12/2026 with
                // -1.234,50) still has digits in the amount, so it stops
                // the import with a message instead of vanishing as a
                // supposed header. Two rows may be skipped, so a title
                // line above the header row imports too.
                $noAmount=true;
                foreach (['amount','debit','credit'] as $k) if ($m[$k]>=0 && preg_match('/\d/',(string)($r[$m[$k]]??''))) $noAmount=false;
                if ($dataRow<=2 && $noAmount) {
                    // Note skipped title/undated rows (a real headings
                    // row is not counted) instead of skipping in silence.
                    $dateCell=strtolower(trim((string)($r[$m['date']]??'')));
                    $amtCell='';
                    foreach (['amount','debit','credit'] as $k) if ($m[$k]>=0) $amtCell=strtolower(trim((string)($r[$m[$k]]??'')));
                    $isHeading=in_array($dateCell,['date','transaction date','posting date','value date','trans date'],true)
                        || in_array($amtCell,['amount','debit','credit','withdrawal','deposit','money out','money in'],true);
                    if (!$isHeading) $skippedRows++;
                    continue;
                }
                $errors[]='Row '.$rowNo.': unreadable date "'.($r[$m['date']]??'').'"';
                continue;
            }
            if ($m['amount']>=0) {
                $amt=self::parseAmount($r[$m['amount']]??'');
                if ($amt===null) { $errors[]='Row '.$rowNo.': unreadable amount'; continue; }
            } else {
                $debit=$m['debit']>=0?self::parseAmount($r[$m['debit']]??''):null;
                $credit=$m['credit']>=0?self::parseAmount($r[$m['credit']]??''):null;
                // F26: an unreadable debit/credit beside 0.00 in the
                // other column used to import as 0.00 in silence. Any
                // digit-bearing entry that cannot be read stops the
                // import; placeholders with no digit (-, --, $ -, n/a)
                // in the unused column still import.
                $bad=false;
                foreach (['debit','credit'] as $k) if ($m[$k]>=0 && preg_match('/\d/',(string)($r[$m[$k]]??'')) && $$k===null) $bad=true;
                if ($bad) { $errors[]='Row '.$rowNo.': unreadable debit or credit amount'; continue; }
                if ($debit===null && $credit===null) { $errors[]='Row '.$rowNo.': no debit or credit amount'; continue; }
                // A negative credit (a reversed deposit) used to flip
                // to money in; stop with a message. A debit written
                // with a minus sign keeps the bank convention.
                if ($credit!==null && $credit<0) { $errors[]='Row '.$rowNo.': negative credit amount — check whether this is money out and fix the file'; continue; }
                $amt=abs($credit??0)-abs($debit??0);
            }
            $desc=$m['description']>=0?trim((string)($r[$m['description']]??'')):'';
            $check=null;
            if ($m['check']>=0 && preg_match('/\d+/',(string)($r[$m['check']]??''),$mm)) $check=(int)$mm[0];
            if ($check===null && preg_match('/\bcheck\s*#?\s*(\d{3,})\b/i',$desc,$mm)) $check=(int)$mm[1];
            $lines[]=['date'=>$date,'description'=>mb_substr($desc,0,255),'check'=>$check,'amount'=>$amt];
        }
        fclose($fh);
        if ($errors) {
            // Nothing imported means nothing left over either: lines
            // from an earlier parse of this file (wrong mapping) go.
            self::q("DELETE FROM zenx_checks_statement_lines WHERE file_id=$fileId");
            self::q("UPDATE zenx_checks_statement_files SET status='parse_failed', notes='".self::esc(self::cut(implode('; ',array_slice($errors,0,10)),16000))."' WHERE file_id=$fileId");
            ZenxChecksManager::audit('statement_parse_failed','statement_file',$fileId,['errors'=>array_slice($errors,0,10)]);
            return 'CSV import stopped — nothing imported. '.implode('; ',array_slice($errors,0,5));
        }
        if (!$lines) return 'No statement lines found in that CSV with this mapping.';
        self::storeLines($f,$lines,null);
        if ($skippedRows) self::q("UPDATE zenx_checks_statement_files SET notes='".self::esc($skippedRows.' row(s) skipped at the top of the file (title or undated row with no amount).')."' WHERE file_id=$fileId");
        if ($remember) ZenxChecksManager::setZbSetting('csv_mapping_account_'.(int)$f['account_id'], json_encode($m));
        self::suggestMatches($fileId);
        ZenxChecksManager::audit('statement_parse','statement_file',$fileId,['type'=>'csv','lines'=>count($lines),'skipped_rows'=>$skippedRows,'mapping'=>$m]);
        return '';
    }
    public static function parseOfx(int $fileId): string
    {
        $f=self::statementFile($fileId); if (!$f) return 'Statement file not found.';
        $path=self::statementPath($f); if (!is_file($path)) return 'Stored statement file is missing.';
        // Tags/dates/amounts are ASCII. Name/memo text is converted per
        // field below (ofxText), so one bad character in a UTF-8 file
        // cannot garble correct accented letters elsewhere in it.
        $raw=(string)file_get_contents($path);
        // account identifiers in OFX headers are deliberately never read/stored
        $ending=null; $periodEnd=null; $periodStart=null; $endingWarn='';
        if (preg_match('/<LEDGERBAL>.*?<BALAMT>([^<\r\n]+)/s',$raw,$mm)) {
            $ending=self::parseAmount(trim($mm[1]));
            if ($ending===null) $endingWarn='Statement imported, but its ending balance (BALAMT "'.mb_substr(trim($mm[1]),0,40).'") could not be read — enter the statement ending balance on the Reconcile tab.';
        }
        if (preg_match('/<LEDGERBAL>.*?<DTASOF>(\d{8})/s',$raw,$mm)) $periodEnd=self::ofxDate($mm[1]);
        if (preg_match('/<DTSTART>(\d{8})/',$raw,$mm)) $periodStart=self::ofxDate($mm[1]);
        if (preg_match('/<DTEND>(\d{8})/',$raw,$mm)) $periodEnd=self::ofxDate($mm[1]) ?: $periodEnd;
        if (!preg_match_all('/<STMTTRN>(.*?)<\/STMTTRN>/s',$raw,$blocks)) {
            // some banks omit closing tags
            if (!preg_match_all('/<STMTTRN>(.*?)(?=<STMTTRN>|<\/BANKTRANLIST>|$)/s',$raw,$blocks)) $blocks=[[],[]];
        }
        $lines=[]; $errors=[];
        foreach ($blocks[1] as $i=>$b) {
            $get=function($tag) use ($b){ return preg_match('/<'.$tag.'>([^<\r\n]+)/',$b,$mm)?trim($mm[1]):''; };
            $date=self::ofxDate(substr($get('DTPOSTED'),0,8));
            $amt=self::parseAmount($get('TRNAMT'));
            if (!$date || $amt===null) { $errors[]='Transaction '.($i+1).': unreadable date/amount'; continue; }
            $name=self::ofxText($get('NAME')); $memo=self::ofxText($get('MEMO'));
            $desc=trim($name.($memo&&$memo!==$name?' — '.$memo:''));
            if ($desc==='') $desc=self::ofxText($get('TRNTYPE'));
            $checkDigits=preg_replace('/\D/','',$get('CHECKNUM'));
            $check=($checkDigits!=='' && strlen(ltrim($checkDigits,'0'))<=10 && (float)$checkDigits<=2147483647 && (int)$checkDigits>0)?(int)$checkDigits:null; // L11: oversize reference dropped, transaction kept
            $lines[]=['date'=>$date,'description'=>mb_substr($desc,0,255),'check'=>$check,'amount'=>$amt,'fitid'=>mb_substr(self::ofxText($get('FITID')),0,100)];
        }
        if ($errors) {
            // F24: one unreadable transaction stops the whole import with
            // a message, as CSV does — never 2 of 3 imported in silence.
            // Cap the message like CSV does: a file with thousands of
            // unreadable transactions gave a 125,000-character message.
            $shown=implode('; ',array_slice($errors,0,5)).(count($errors)>5?' — and '.(count($errors)-5).' more unreadable transaction(s)':'');
            self::q("DELETE FROM zenx_checks_statement_lines WHERE file_id=$fileId");
            self::q("UPDATE zenx_checks_statement_files SET status='parse_failed', notes='".self::esc(self::cut($shown,16000))."' WHERE file_id=$fileId");
            ZenxChecksManager::audit('statement_parse_failed','statement_file',$fileId,['errors'=>array_slice($errors,0,10),'error_count'=>count($errors)]);
            return 'OFX import stopped — nothing imported. '.$shown;
        }
        if (!$lines) return 'No transactions (STMTTRN) found in that OFX/QFX file.';
        $skipped=self::storeLines($f,$lines,$ending,$periodStart,$periodEnd);
        if ($endingWarn!=='') self::q("UPDATE zenx_checks_statement_files SET notes='".self::esc(self::cut($endingWarn,16000))."' WHERE file_id=$fileId");
        self::suggestMatches($fileId);
        ZenxChecksManager::audit('statement_parse','statement_file',$fileId,['type'=>'ofx','lines'=>count($lines)-$skipped,'fitid_duplicates_skipped'=>$skipped,'ending_cents'=>$ending]);
        $notes=[];
        if ($skipped) $notes[]=$skipped.' duplicate line(s) skipped by FITID (already imported).';
        if ($endingWarn!=='') $notes[]=$endingWarn;
        return implode(' ',$notes);
    }
    private static function ofxDate(string $ymd): ?string
    {
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/',$ymd,$m)) return null;
        return checkdate((int)$m[2],(int)$m[3],(int)$m[1]) ? "$m[1]-$m[2]-$m[3]" : null;
    }
    /** Insert lines, skipping FITID duplicates for the account. Returns skipped count. */
    private static function storeLines(array $f, array $lines, $endingCents, $periodStart=null, $periodEnd=null): int
    {
        $fileId=(int)$f['file_id']; $aid=(int)$f['account_id'];
        self::q("DELETE FROM zenx_checks_statement_lines WHERE file_id=$fileId");
        $skipped=0; $seen=[];
        $dates=[];
        foreach ($lines as $l) {
            $fitid=(string)($l['fitid']??'');
            if ($fitid!=='') {
                if (isset($seen[$fitid])) { $skipped++; continue; }
                $seen[$fitid]=1;
                $dup=self::one("SELECT line_id FROM zenx_checks_statement_lines WHERE account_id=$aid AND fitid='".self::esc(self::cut($fitid,100))."' AND file_id<>$fileId");
                if ($dup) { $skipped++; continue; }
            }
            $dates[]=$l['date'];
            $check=($l['check']===null || $l['check']>2147483647 || $l['check']<1)?'NULL':(int)$l['check']; // L11: a long bank reference is dropped, not a database error
            self::q("INSERT INTO zenx_checks_statement_lines (file_id,account_id,line_date,description,check_number,amount_cents,fitid,match_status) VALUES ($fileId,$aid,'".$l['date']."','".self::esc(self::cut($l['description'],255))."',$check,".(int)$l['amount'].",'".self::esc(self::cut($fitid,100))."','unmatched')");
        }
        sort($dates);
        $ps=$periodStart ?: ($dates[0]??null); $pe=$periodEnd ?: (end($dates)?:null);
        $endSql=$endingCents===null?'NULL':(int)$endingCents;
        self::q("UPDATE zenx_checks_statement_files SET status='parsed', period_start=".($ps?"'$ps'":'NULL').", period_end=".($pe?"'$pe'":'NULL').", ending_balance_cents=$endSql, duplicate_lines_skipped=$skipped, notes='".($skipped?self::esc($skipped.' duplicate FITID line(s) skipped. '):'')."' WHERE file_id=$fileId");
        return $skipped;
    }
    public static function deleteStatement(int $fileId): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        $f=self::statementFile($fileId); if (!$f) return 'Statement file not found.';
        $path=self::statementPath($f);
        if (is_file($path)) @unlink($path);
        self::q("DELETE FROM zenx_checks_statement_lines WHERE file_id=$fileId");
        self::q("UPDATE zenx_checks_statement_files SET status='deleted', stored_filename='', notes='Deleted ".ZenxChecksManager::today()." (file + parsed lines removed; reconciliation totals kept).' WHERE file_id=$fileId");
        ZenxChecksManager::audit('statement_delete','statement_file',$fileId,['file'=>$f['original_filename']]);
        return '';
    }
    public static function purgeOldStatements(): array
    {
        if (!ZenxChecksManager::canMoney()) return [0,'Not allowed for your admin profile.'];
        $months=(int)ZenxChecksManager::zbSetting('statement_retention_months','24');
        if ($months<=0) return [0,'Retention is set to keep forever (0 months) — nothing purged.'];
        $cutoff=(new DateTime(ZenxChecksManager::today()))->modify('-'.$months.' months')->format('Y-m-d');
        $old=self::rows("SELECT file_id FROM zenx_checks_statement_files WHERE status<>'deleted' AND uploaded_at<'$cutoff 00:00:00'");
        foreach($old as $r) self::deleteStatement((int)$r['file_id']);
        ZenxChecksManager::audit('statement_purge','statement_file',0,['months'=>$months,'deleted'=>count($old)]);
        return [count($old),''];
    }

    // ---------------- Auto-match suggestions ----------------
    private static function similarity(string $a, string $b): float
    {
        $norm=function($s){ return preg_replace('/[^a-z0-9 ]/',' ',strtolower($s)); };
        $ta=array_filter(explode(' ',$norm($a)),fn($w)=>strlen($w)>2);
        $tb=array_filter(explode(' ',$norm($b)),fn($w)=>strlen($w)>2);
        if (!$ta||!$tb) return 0;
        $hit=0; foreach($ta as $w){ foreach($tb as $x){ if ($w===$x||strpos($x,$w)!==false||strpos($w,$x)!==false){$hit++;break;} } }
        return $hit/max(count($ta),1);
    }
    public static function suggestMatches(int $fileId): int
    {
        if (!ZenxChecksManager::canMoney()) return 0;
        $f=self::statementFile($fileId); if (!$f) return 0;
        $aid=(int)$f['account_id'];
        $lines=self::rows("SELECT * FROM zenx_checks_statement_lines WHERE file_id=$fileId AND match_status IN ('unmatched','suggested') ORDER BY line_id");
        // candidate register entries: uncleared, not ticked into a finalized recon,
        // not already suggested/confirmed to another line
        $taken=[];
        foreach(self::rows("SELECT matched_entry_id FROM zenx_checks_statement_lines WHERE matched_entry_id IS NOT NULL AND match_status IN ('suggested','confirmed') AND file_id<>$fileId") as $r) $taken[(int)$r['matched_entry_id']]=1;
        $entries=self::rows("SELECT * FROM zenx_checks_register_entries WHERE account_id=$aid AND status='uncleared' ORDER BY entry_date, entry_id");
        $entries=array_values(array_filter($entries,fn($e)=>!isset($taken[(int)$e['entry_id']])));
        // amount frequency for rule 3 uniqueness
        $lineAmtCount=[]; foreach($lines as $l) $lineAmtCount[(int)$l['amount_cents']]=($lineAmtCount[(int)$l['amount_cents']]??0)+1;
        $entryAmtCount=[]; foreach($entries as $e) $entryAmtCount[(int)$e['amount_cents']]=($entryAmtCount[(int)$e['amount_cents']]??0)+1;
        $used=[]; $made=0;
        // three passes by rule priority
        foreach ([1,2,3] as $rule) {
            foreach ($lines as $l) {
                $lid=(int)$l['line_id'];
                $cur=self::one("SELECT match_status FROM zenx_checks_statement_lines WHERE line_id=$lid");
                if ($cur && $cur['match_status']==='suggested') { continue; }
                $best=null;$bestScore=0;$reason='';
                foreach ($entries as $e) {
                    $eid=(int)$e['entry_id'];
                    if (isset($used[$eid])) continue;
                    if ((int)$e['amount_cents']!==(int)$l['amount_cents']) continue;
                    $dayDiff=abs((strtotime($l['line_date'])-strtotime($e['entry_date']))/86400);
                    if ($rule===1) {
                        if ($l['check_number'] && $e['check_number'] && (int)$l['check_number']===(int)$e['check_number']) { $best=$e;$bestScore=100;$reason='Check #'.$l['check_number'].' + amount match'; break; }
                    } elseif ($rule===2) {
                        if ($dayDiff<=3) {
                            $sim=self::similarity((string)$l['description'],(string)$e['payee_or_source'].' '.(string)$e['memo']);
                            if ($sim>=0.34 && $sim>$bestScore) { $best=$e;$bestScore=(int)round(60+40*$sim);$reason='Amount + date within 3 days + description similar'; }
                        }
                    } else {
                        if ($dayDiff<=45 && ($lineAmtCount[(int)$l['amount_cents']]??0)===1 && ($entryAmtCount[(int)$e['amount_cents']]??0)===1) {
                            $best=$e;$bestScore=50;$reason='Unique amount in period'; break;
                        }
                    }
                }
                if ($best) {
                    $used[(int)$best['entry_id']]=1; $made++;
                    self::q("UPDATE zenx_checks_statement_lines SET matched_entry_id=".(int)$best['entry_id'].", match_status='suggested', match_reason='".self::esc(self::cut($reason,255))."', match_score=$bestScore WHERE line_id=$lid");
                }
            }
            // refresh line statuses for next pass
            $lines=self::rows("SELECT * FROM zenx_checks_statement_lines WHERE file_id=$fileId AND match_status IN ('unmatched','suggested') ORDER BY line_id");
            foreach($lines as $l) if ($l['match_status']==='suggested' && $l['matched_entry_id']) $used[(int)$l['matched_entry_id']]=1;
        }
        return $made;
    }
    /** Confirm a suggested/manual match: ticks entry into in-progress recon (creating from statement if possible). */
    public static function confirmMatch(int $lineId, $entryId=null): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        $l=self::one("SELECT l.*, f.account_id, f.ending_balance_cents, f.period_end FROM zenx_checks_statement_lines l JOIN zenx_checks_statement_files f ON f.file_id=l.file_id WHERE l.line_id=$lineId");
        if (!$l) return 'Statement line not found.';
        $eid=$entryId? (int)$entryId : (int)($l['matched_entry_id']??0);
        if (!$eid) return 'Pick a register entry to match.';
        $e=self::one("SELECT * FROM zenx_checks_register_entries WHERE entry_id=$eid");
        if (!$e || (int)$e['account_id']!==(int)$l['account_id']) return 'Register entry not found for this account.';
        if ($e['status']==='void') return 'That register entry is void.';
        if ($e['reconciliation_id']) {
            $rec=self::recon((int)$e['reconciliation_id']);
            if ($rec && $rec['status']==='balanced') return 'That entry already cleared a finalized reconciliation.';
        }
        $recon=self::inProgress((int)$l['account_id']);
        if (!$recon) {
            $ending=$l['ending_balance_cents']!==null?(int)$l['ending_balance_cents']:0;
            $date=$l['period_end']?:$l['line_date'];
            [$rid,$err]=self::beginRecon((int)$l['account_id'],$date,$ending,$l['ending_balance_cents']!==null?'Created from statement upload':'Created from statement upload — enter the statement ending balance on the Reconcile tab',(int)$l['file_id']);
            if ($err) return $err;
            $recon=self::recon($rid);
        }
        self::q("UPDATE zenx_checks_statement_lines SET matched_entry_id=$eid, match_status='confirmed', match_reason='".self::esc($entryId?'Manual match confirmed':'Suggestion confirmed')."' WHERE line_id=$lineId");
        self::q("UPDATE zenx_checks_register_entries SET reconciliation_id=".(int)$recon['reconciliation_id']." WHERE entry_id=$eid");
        if (empty($recon['statement_file_id'])) self::q("UPDATE zenx_checks_reconciliations SET statement_file_id=".(int)$l['file_id']." WHERE reconciliation_id=".(int)$recon['reconciliation_id']);
        ZenxChecksManager::audit('statement_match_confirm','statement_line',$lineId,['entry_id'=>$eid,'recon_id'=>(int)$recon['reconciliation_id'],'amount_cents'=>(int)$l['amount_cents']]);
        return '';
    }
    public static function confirmAllMatches(int $fileId): array
    {
        $n=0;$err='';
        foreach(self::rows("SELECT line_id FROM zenx_checks_statement_lines WHERE file_id=$fileId AND match_status='suggested'") as $r){
            $e=self::confirmMatch((int)$r['line_id']);
            if ($e) $err=$e; else $n++;
        }
        ZenxChecksManager::audit('statement_match_confirm_all','statement_file',$fileId,['confirmed'=>$n]);
        return [$n,$err];
    }
    public static function rejectMatch(int $lineId): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        $l=self::one("SELECT * FROM zenx_checks_statement_lines WHERE line_id=$lineId");
        if (!$l) return 'Statement line not found.';
        self::q("UPDATE zenx_checks_statement_lines SET match_status='rejected', match_reason='".self::esc(self::cut('Suggestion rejected by '.ZenxChecksManager::currentAdmin()['name'],255))."' WHERE line_id=$lineId");
        ZenxChecksManager::audit('statement_match_reject','statement_line',$lineId,['entry_id'=>$l['matched_entry_id']]);
        return '';
    }
    public static function resetLine(int $lineId): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        self::q("UPDATE zenx_checks_statement_lines SET match_status='unmatched', matched_entry_id=NULL, match_reason='', ignore_reason='' WHERE line_id=$lineId");
        ZenxChecksManager::audit('statement_line_reset','statement_line',$lineId,[]);
        return '';
    }
    public static function ignoreLine(int $lineId, string $reason): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        if (trim($reason)==='') return 'Give a reason for ignoring this line.';
        self::q("UPDATE zenx_checks_statement_lines SET match_status='ignored', ignore_reason='".self::esc(self::cut($reason,255))."' WHERE line_id=$lineId");
        ZenxChecksManager::audit('statement_line_ignore','statement_line',$lineId,['reason'=>$reason]);
        return '';
    }
    /** Add a register entry from an unmatched statement line, then confirm it. */
    public static function addEntryFromLine(int $lineId, string $type, string $payee, string $memo): string
    {
        if (!ZenxChecksManager::canMoney()) return 'Not allowed for your admin profile.';
        $l=self::one("SELECT l.*, f.account_id FROM zenx_checks_statement_lines l JOIN zenx_checks_statement_files f ON f.file_id=l.file_id WHERE l.line_id=$lineId");
        if (!$l) return 'Statement line not found.';
        $allowed=['deposit','fee','withdrawal','interest','adjustment','check'];
        if (!in_array($type,$allowed,true)) $type=(int)$l['amount_cents']>=0?'deposit':'fee';
        $entryId=ZenxChecksManager::addRegisterEntry((int)$l['account_id'],$l['line_date'],$type,$payee!==''?$payee:$l['description'],$memo,(int)$l['amount_cents'],'statement-line-'.$lineId);
        self::q("UPDATE zenx_checks_statement_lines SET created_entry_id=$entryId WHERE line_id=$lineId");
        $err=self::confirmMatch($lineId,$entryId);
        ZenxChecksManager::audit('statement_line_add_entry','statement_line',$lineId,['entry_id'=>$entryId,'type'=>$type,'amount_cents'=>(int)$l['amount_cents']]);
        return $err;
    }
    /** Register entries not on this statement (uncleared, not suggested/confirmed here). */
    public static function registerNotOnStatement(int $fileId): array
    {
        $f=self::statementFile($fileId); if (!$f) return [];
        $aid=(int)$f['account_id'];
        return self::rows("SELECT e.*, DATEDIFF('".ZenxChecksManager::today()."', e.entry_date) AS age_days FROM zenx_checks_register_entries e WHERE e.account_id=$aid AND e.status='uncleared' AND e.entry_id NOT IN (SELECT matched_entry_id FROM zenx_checks_statement_lines WHERE file_id=$fileId AND matched_entry_id IS NOT NULL AND match_status IN ('suggested','confirmed')) ORDER BY e.entry_date, e.entry_id");
    }

    // ---------------- Reports ----------------
    public static function apAging(): array
    {
        $today=ZenxChecksManager::today();
        $rows=self::rows("SELECT v.vendor_id, v.name, b.due_date, (b.amount_cents-b.amount_paid_cents) AS bal FROM zenx_checks_bills b JOIN zenx_checks_vendors v ON v.vendor_id=b.vendor_id WHERE b.status IN ('open','partial')");
        $out=[];
        foreach($rows as $r){
            $vid=(int)$r['vendor_id'];
            if (!isset($out[$vid])) $out[$vid]=['vendor_id'=>$vid,'name'=>$r['name'],'current'=>0,'d1_30'=>0,'d31_60'=>0,'d61_90'=>0,'d90p'=>0,'total'=>0];
            $days=(int)((strtotime($today)-strtotime($r['due_date']))/86400);
            $bucket=$days<=0?'current':($days<=30?'d1_30':($days<=60?'d31_60':($days<=90?'d61_90':'d90p')));
            $out[$vid][$bucket]+=(int)$r['bal']; $out[$vid]['total']+=(int)$r['bal'];
        }
        uasort($out,fn($a,$b)=>strcmp($a['name'],$b['name']));
        return array_values($out);
    }
    public static function vendorHistory(): array
    {
        return self::rows("SELECT v.vendor_id, v.name, v.is_1099, v.payee_type, YEAR(p.payment_date) AS yr, COUNT(*) AS n, COALESCE(SUM(p.amount_cents),0) AS total_cents FROM zenx_checks_payments p JOIN zenx_checks_vendors v ON v.vendor_id=p.vendor_id WHERE p.status<>'void' GROUP BY v.vendor_id, YEAR(p.payment_date) ORDER BY yr DESC, v.name");
    }
    public static function vendorPayments(int $vendorId, int $year): array
    {
        return self::rows("SELECT * FROM zenx_checks_payments WHERE vendor_id=$vendorId AND status<>'void' AND YEAR(payment_date)=$year ORDER BY payment_date, payment_id");
    }
    public static function totals1099(int $year): array
    {
        return self::rows("SELECT v.vendor_id, v.name, v.payee_type, v.tax_id_last4, COUNT(p.payment_id) AS n, COALESCE(SUM(p.amount_cents),0) AS total_cents FROM zenx_checks_vendors v LEFT JOIN zenx_checks_payments p ON p.vendor_id=v.vendor_id AND p.status<>'void' AND YEAR(p.payment_date)=$year WHERE (v.is_1099=1 OR v.payee_type='contractor') GROUP BY v.vendor_id ORDER BY v.name");
    }
    public static function outstandingChecks(int $accountId): array
    {
        return self::rows("SELECT *, DATEDIFF('".ZenxChecksManager::today()."', entry_date) AS age_days FROM zenx_checks_register_entries WHERE account_id=$accountId AND type='check' AND status='uncleared' ORDER BY entry_date, check_number");
    }
    // ---------------- Accounting-system exports ----------------
    public static function exportFormats(): array
    {
        return [
            'quickbooks_iif' => 'QuickBooks Desktop — IIF (bills, checks, deposits)',
            'quickbooks_online_csv' => 'QuickBooks Online — CSV (bank transactions)',
            'xero_csv' => 'Xero — CSV (bank statement)',
            'sage_csv' => 'Sage Accounting — CSV (bank transactions)',
            'generic_csv' => 'Generic CSV (everything, for a spreadsheet)',
            'ofx' => 'OFX (bank statement)',
            'qfx' => 'QFX (Quicken / QuickBooks Web Connect)',
        ];
    }
    private static function expDec(int $cents): string { return number_format($cents/100,2,'.',''); }
    private static function expDateUS($d): string { $t=strtotime((string)$d); return $t?date('m/d/Y',$t):''; }
    private static function expClean($s, int $max=0): string
    {
        $s=str_replace(["\t","\r","\n"],' ',(string)$s);
        $s=str_replace(['—','–'],'-',$s);
        if (function_exists('iconv')) { $t=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$s); if ($t!==false) $s=$t; }
        $s=trim(preg_replace('/\s+/',' ',$s));
        return $max>0 ? mb_substr($s,0,$max) : $s;
    }
    // Exported names are capped at 31 characters, suffix-preserving below:
    // QuickBooks Desktop account-name limits are much shorter than the
    // 120 this used to allow (exact limit unverified against QuickBooks;
    // 31 is the conservative chart-of-accounts length). Uniqueness is
    // still computed after the cap, so same-name accounts stay distinct.
    private static function expName($s): string { return self::expClean(str_replace(':',' -',(string)$s),31); }
    /** Name shortened to $max with a stable code from its full text (F25):
     *  QuickBooks allows 41 characters for vendor/other names and 31 for
     *  account names, and a bill category is an account. Two long names
     *  that start alike must not land on the same shortened name, and the
     *  code depends only on the name itself, so it is the same in every
     *  export. $taken (lowercase keys) forces the code even when the name
     *  fits, so a category cannot take a bank/fixed account's name. */
    private static function expShort($s, int $max, array $taken=[]): string
    {
        $n=self::expClean(str_replace(':',' -',(string)$s));
        if (mb_strlen($n)<=$max && !isset($taken[strtolower($n)])) return $n;
        $end=' #'.substr(md5(strtolower($n)),0,6);
        return rtrim(mb_substr($n,0,$max-strlen($end))).$end;
    }
    /** $base + $suffix, never over the 31-character export-name limit: the
     *  base is shortened so the suffix is never cut off. */
    private static function expNameWithSuffix(string $base, string $suffix): string
    {
        return rtrim(mb_substr($base,0,max(0,31-mb_strlen($suffix)))).$suffix;
    }
    /**
     * Exported name for every account, account_id => name (F19). Two
     * accounts may share a name (a "Chase" bank account and a "Chase"
     * credit card); exported by name alone, a transfer between them
     * cancels itself out in QuickBooks. So an account whose exported name
     * is shared gets its type added ("Chase (Bank)" / "Chase (Credit
     * card)"), and one that still collides (same name, same type) gets its
     * account_id too ("Chase (Bank) #3"). Names are compared as exported
     * (after expName(), case-insensitive), inactive accounts count, and
     * the fixed export account names (Accounts Payable etc.) are reserved.
     * Computed from the whole account list every time, so an account has
     * the same exported name in every place and in every account's file.
     * An account with a name nobody else shares keeps it exactly as before.
     */
    private static function exportAccountNames(): array
    {
        $reserved=['accounts payable'=>1,'uncategorized expense'=>1,'uncategorized income'=>1,
            'payroll expenses'=>1,'bank service charges'=>1,'sales tax payable'=>1,
            'interest income'=>1,'discounts taken'=>1];
        $base=[]; $type=[]; $counts=[];
        foreach(self::rows("SELECT account_id, name, account_type FROM zenx_checks_bank_accounts ORDER BY account_id") as $a){
            $id=(int)$a['account_id'];
            $n=self::expName(trim((string)($a['name']??''))!=='' ? $a['name'] : 'Checking');
            $base[$id]=$n!=='' ? $n : 'Checking';
            $type[$id]=ZenxChecksManager::accountTypeLabel($a);
            $k=strtolower($base[$id]); $counts[$k]=($counts[$k]??0)+1;
        }
        $names=[]; $suffixed=[];
        foreach($base as $id=>$n){
            if (($counts[strtolower($n)]??0)>1 || isset($reserved[strtolower($n)])) {
                $names[$id]=self::expNameWithSuffix($n,' ('.$type[$id].')');
                $suffixed[$id]=1;
            } else $names[$id]=$n;
        }
        // Still colliding (same name + same type, or a suffixed name that
        // another account already uses literally): add the account_id,
        // which belongs to one account only. Plain unique names are left
        // alone unless they are the ones being collided with repeatedly.
        for($pass=0;$pass<20;$pass++){
            $seen=[]; $dup=[];
            foreach($names as $id=>$n){ $k=strtolower($n); if (isset($seen[$k])){ $dup[$seen[$k]]=1; $dup[$id]=1; } else $seen[$k]=$id; }
            if (!$dup) break;
            $anySuffixed=false;
            foreach(array_keys($dup) as $id) if (isset($suffixed[$id])) $anySuffixed=true;
            foreach(array_keys($dup) as $id){
                if ($anySuffixed && !isset($suffixed[$id])) continue;
                $names[$id]=self::expNameWithSuffix($names[$id],' #'.$id);
                $suffixed[$id]=1;
            }
        }
        return $names;
    }
    /** Bank entries + bills in a date range, shared by every export format. */
    private static function exportData(int $accountId, string $from, string $to, bool $includeBills=false): array
    {
        $entries=self::rows("SELECT e.*, p.method AS pay_method, p.vendor_id AS pay_vendor_id, v.name AS vendor_name, v.remit_name, v.address1 AS v_address1, v.address2 AS v_address2, v.city AS v_city, v.state AS v_state, v.postcode AS v_postcode FROM zenx_checks_register_entries e LEFT JOIN zenx_checks_payments p ON p.payment_id=e.payment_id LEFT JOIN zenx_checks_vendors v ON v.vendor_id=p.vendor_id WHERE e.account_id=$accountId AND e.entry_date>='$from' AND e.entry_date<='$to' AND e.status<>'void' ORDER BY e.entry_date, e.entry_id");
        // Bills are not tied to one account, so they are only included when
        // the store ticks the box for ONE account's file (F16) - otherwise
        // importing two accounts' files would book every bill twice.
        $bills=!$includeBills ? [] : self::rows("SELECT b.*, v.name AS vendor_name, v.remit_name, v.address1 AS v_address1, v.address2 AS v_address2, v.city AS v_city, v.state AS v_state, v.postcode AS v_postcode, v.phone AS v_phone, v.email AS v_email, v.default_terms_days, v.default_category FROM zenx_checks_bills b JOIN zenx_checks_vendors v ON v.vendor_id=b.vendor_id WHERE b.bill_date>='$from' AND b.bill_date<='$to' AND b.status<>'void' ORDER BY b.bill_date, b.bill_id");
        $allocs=[];
        $payIds=array_filter(array_map(fn($e)=>(int)($e['payment_id']??0),$entries));
        if ($payIds) {
            foreach(self::rows("SELECT a.*, b.invoice_number FROM zenx_checks_payment_allocations a JOIN zenx_checks_bills b ON b.bill_id=a.bill_id WHERE a.payment_id IN (".implode(',',$payIds).") ORDER BY a.allocation_id") as $a) $allocs[(int)$a['payment_id']][]=$a;
        }
        $lines=[];
        if ($bills) {
            $billIds=array_map(fn($b)=>(int)$b['bill_id'],$bills);
            foreach(self::rows("SELECT * FROM zenx_checks_bill_lines WHERE bill_id IN (".implode(',',$billIds).") ORDER BY line_id") as $l) $lines[(int)$l['bill_id']][]=$l;
        }
        return [$entries,$bills,$allocs,$lines];
    }
    private static function expDescription(array $e, array $allocs): string
    {
        $payee=trim((string)($e['vendor_name'] ?: $e['payee_or_source']));
        $bits=[];
        if ($payee!=='') $bits[]=$payee;
        if (!empty($e['check_number'])) $bits[]='Check #'.(int)$e['check_number'];
        elseif (!empty($e['pay_method']) && $e['pay_method']!=='check') $bits[]=ZenxChecksManager::paymentMethodLabel($e['pay_method']).' payment';
        elseif (!empty($e['type'])) $bits[]=ucfirst(str_replace('_',' ',(string)$e['type']));
        $pid=(int)($e['payment_id']??0);
        if ($pid && !empty($allocs[$pid])) $bits[]='Inv '.implode(', ',array_map(fn($a)=>$a['invoice_number'],$allocs[$pid]));
        if (trim((string)($e['memo']??''))!=='') $bits[]=trim((string)$e['memo']);
        $desc=self::expClean(implode(' - ',$bits),255);
        return $desc!=='' ? $desc : 'Zen Books transaction';
    }
    /**
     * Build an accounting-system export. Returns [filename, content, mime, error].
     * IIF is full double-entry (bank, plus bills when $includeBills is set).
     * CSV/OFX bank formats carry bank transactions only (checks/deposits/
     * fees/payroll); open bills are not bank transactions, so they ride in
     * IIF and the generic CSV instead - and only when the store asks, for
     * one account's file, so importing several accounts cannot double them.
     * A transfer between the store's own accounts is booked in IIF against
     * the other account and exported from the source (transfer_out) side
     * only; bank-statement formats keep each account's own side.
     */
    public static function accountingExport(string $format, int $accountId, string $from, string $to, bool $includeBills=false): array
    {
        if (!isset(self::exportFormats()[$format])) return ['','','','Pick an export format.'];
        if (!ZenxChecksManager::validDate($from) || !ZenxChecksManager::validDate($to)) return ['','','','Pick a valid date range.'];
        if ($from>$to) return ['','','','From date is after To date.'];
        $acct=ZenxChecksManager::account($accountId);
        if (!$acct) return ['','','','Pick a bank account.'];
        [$entries,$bills,$allocs,$lines]=self::exportData($accountId,$from,$to,$includeBills);
        // Unique exported name per account (F19), the same in every format
        // and every account's file.
        $exportNames=self::exportAccountNames();
        $bankName=$exportNames[$accountId] ?? self::expName($acct['name'] ?: 'Checking');
        $stamp=str_replace('-','',$from).'-'.str_replace('-','',$to);
        $csv=function(array $rows): string {
            $out=fopen('php://temp','r+');
            foreach($rows as $r) fputcsv($out,$r,',','"','\\');
            rewind($out); $s=stream_get_contents($out); fclose($out); return $s;
        };

        if ($format==='quickbooks_online_csv' || $format==='sage_csv') {
            // Intuit 3-column layout (Date, Description, Amount) — Sage Accounting
            // accepts the same 3 columns in the same order.
            $rows=[['Date','Description','Amount']];
            foreach($entries as $e) $rows[]=[self::expDateUS($e['entry_date']),self::expDescription($e,$allocs),self::expDec((int)$e['amount_cents'])];
            $label=$format==='sage_csv'?'sage':'quickbooks-online';
            return ['zen-books-'.$label.'-'.$stamp.'.csv',$csv($rows),'text/csv',''];
        }
        if ($format==='xero_csv') {
            $rows=[['*Date','*Amount','Payee','Description','Reference','Check number']];
            foreach($entries as $e) {
                $pid=(int)($e['payment_id']??0);
                $ref=($pid && !empty($allocs[$pid])) ? 'Inv '.implode(', ',array_map(fn($a)=>$a['invoice_number'],$allocs[$pid])) : (string)($e['source_ref']??'');
                $rows[]=[self::expDateUS($e['entry_date']),self::expDec((int)$e['amount_cents']),
                    self::expClean($e['vendor_name'] ?: $e['payee_or_source'],120),
                    self::expClean(trim((string)($e['memo']??''))!==''?$e['memo']:ucfirst(str_replace('_',' ',(string)$e['type'])),255),
                    self::expClean($ref,255),$e['check_number']??''];
            }
            return ['zen-books-xero-'.$stamp.'.csv',$csv($rows),'text/csv',''];
        }
        if ($format==='generic_csv') {
            $rows=[['Date','Type','Payee','Description','Reference','Check Number','Amount','Account','Status']];
            foreach($bills as $b) $rows[]=[$b['bill_date'],'Bill',$b['vendor_name'],
                trim((string)($b['memo']??''))!==''?$b['memo']:'Vendor bill','Invoice '.$b['invoice_number'],'',
                self::expDec(-(int)$b['amount_cents']),'Accounts Payable',$b['status']];
            foreach($entries as $e) $rows[]=[$e['entry_date'],ucfirst(str_replace('_',' ',(string)$e['type'])),
                $e['vendor_name'] ?: $e['payee_or_source'],self::expDescription($e,$allocs),
                (string)($e['source_ref']??''),$e['check_number']??'',self::expDec((int)$e['amount_cents']),$bankName,$e['status']];
            return ['zen-books-generic-'.$stamp.'.csv',$csv($rows),'text/csv',''];
        }
        if ($format==='ofx' || $format==='qfx') {
            // ENT_NOQUOTES: OFX 1.0 escapes only &, < and > - an apostrophe
            // stays an apostrophe (O'Brien, not O&#039;Brien).
            $esc=function($s){ return htmlspecialchars(self::expClean($s),ENT_NOQUOTES,'UTF-8'); };
            $balRow=self::one("SELECT COALESCE(SUM(amount_cents),0) AS s FROM zenx_checks_register_entries WHERE account_id=$accountId AND entry_date<='$to' AND status<>'void'");
            $ledger=(int)($acct['opening_balance_cents']??0)+(int)($balRow['s']??0);
            $acctId='ZENBOOKS'.$accountId.(!empty($acct['account_last4'])?'-'.$acct['account_last4']:'');
            $o="OFXHEADER:100\r\nDATA:OFXSGML\r\nVERSION:102\r\nSECURITY:NONE\r\nENCODING:USASCII\r\nCHARSET:1252\r\nCOMPRESSION:NONE\r\nOLDFILEUID:NONE\r\nNEWFILEUID:NONE\r\n\r\n<OFX>\r\n";
            $o.="<SIGNONMSGSRSV1>\r\n<SONRS>\r\n<STATUS>\r\n<CODE>0\r\n<SEVERITY>INFO\r\n</STATUS>\r\n";
            $o.='<DTSERVER>'.date('YmdHis')."\r\n<LANGUAGE>ENG\r\n<FI>\r\n<ORG>Zen Books\r\n<FID>3000\r\n</FI>\r\n";
            if ($format==='qfx') $o.="<INTU.BID>3000\r\n";
            $isCard=ZenxChecksManager::accountType($acct)==='card';
            if ($isCard) {
                // Credit-card statement form (F16): no BANKID / ACCTTYPE.
                $o.="</SONRS>\r\n</SIGNONMSGSRSV1>\r\n<CREDITCARDMSGSRSV1>\r\n<CCSTMTTRNRS>\r\n<TRNUID>1\r\n<STATUS>\r\n<CODE>0\r\n<SEVERITY>INFO\r\n</STATUS>\r\n<CCSTMTRS>\r\n<CURDEF>USD\r\n";
                $o.="<CCACCTFROM>\r\n<ACCTID>".$esc($acctId)."\r\n</CCACCTFROM>\r\n";
            } else {
                $o.="</SONRS>\r\n</SIGNONMSGSRSV1>\r\n<BANKMSGSRSV1>\r\n<STMTTRNRS>\r\n<TRNUID>1\r\n<STATUS>\r\n<CODE>0\r\n<SEVERITY>INFO\r\n</STATUS>\r\n<STMTRS>\r\n<CURDEF>USD\r\n";
                $o.="<BANKACCTFROM>\r\n<BANKID>000000000\r\n<ACCTID>".$esc($acctId)."\r\n<ACCTTYPE>CHECKING\r\n</BANKACCTFROM>\r\n";
            }
            $o.='<BANKTRANLIST>'."\r\n".'<DTSTART>'.str_replace('-','',$from)."\r\n".'<DTEND>'.str_replace('-','',$to)."\r\n";
            foreach($entries as $e){
                $amt=(int)$e['amount_cents'];
                $type=!empty($e['check_number'])?'CHECK':($e['type']==='fee'?'FEE':($e['type']==='interest'?'INT':($amt>=0?'CREDIT':'DEBIT')));
                $o.="<STMTTRN>\r\n<TRNTYPE>".$type."\r\n";
                $o.='<DTPOSTED>'.str_replace('-','',(string)$e['entry_date'])."\r\n";
                $o.='<TRNAMT>'.self::expDec($amt)."\r\n";
                $o.='<FITID>zenbooks-entry-'.(int)$e['entry_id']."\r\n";
                if (!empty($e['check_number'])) $o.='<CHECKNUM>'.(int)$e['check_number']."\r\n";
                $o.='<NAME>'.$esc(mb_substr(self::expClean($e['vendor_name'] ?: $e['payee_or_source']),0,32))."\r\n";
                $o.='<MEMO>'.$esc(mb_substr(self::expDescription($e,$allocs),0,255))."\r\n";
                $o.="</STMTTRN>\r\n";
            }
            $o.="</BANKTRANLIST>\r\n<LEDGERBAL>\r\n<BALAMT>".self::expDec($ledger)."\r\n<DTASOF>".str_replace('-','',$to)."\r\n</LEDGERBAL>\r\n";
            $o.=$isCard ? "</CCSTMTRS>\r\n</CCSTMTTRNRS>\r\n</CREDITCARDMSGSRSV1>\r\n</OFX>\r\n"
                        : "</STMTRS>\r\n</STMTTRNRS>\r\n</BANKMSGSRSV1>\r\n</OFX>\r\n";
            return ['zen-books-'.$stamp.'.'.$format,$o,'application/x-ofx',''];
        }

        // ---- QuickBooks Desktop IIF: bills + bank, balanced double-entry ----
        $iifType=function($a): string { return ZenxChecksManager::accountType($a)==='card' ? 'CCARD' : 'BANK'; };
        // Paired transfer entries share a source_ref ('transfer-...'): find
        // the other account so a transfer books against it, never as
        // Uncategorized expense/income (F16).
        $transferOther=[];
        $trefs=[];
        foreach($entries as $e) if (in_array($e['type'],['transfer_out','transfer_in'],true) && strpos((string)($e['source_ref']??''),'transfer-')===0) $trefs[(string)$e['source_ref']]=1;
        if ($trefs) {
            $in=implode(',',array_map(fn($r)=>"'".ZenxChecksManager::esc($r)."'",array_keys($trefs)));
            foreach(self::rows("SELECT e.source_ref, a.account_id AS acct_id, a.name AS acct_name, a.account_type FROM zenx_checks_register_entries e JOIN zenx_checks_bank_accounts a ON a.account_id=e.account_id WHERE e.source_ref IN ($in) AND e.account_id<>$accountId AND e.status<>'void'") as $p) $transferOther[(string)$p['source_ref']]=$p;
        }
        $accounts=[$bankName=>$iifType($acct),'Accounts Payable'=>'AP','Uncategorized Expense'=>'EXP',
            'Uncategorized Income'=>'INC','Payroll Expenses'=>'EXP','Bank Service Charges'=>'EXP',
            'Sales Tax Payable'=>'OCLIAB','Interest Income'=>'INC','Discounts Taken'=>'INC'];
        // Category names must not collide with a bank account or a fixed
        // non-expense account (a category called Chase beside a Chase
        // bank account); fixed expense names may merge on purpose.
        $taken=array_change_key_case(array_flip($exportNames)+['Accounts Payable'=>1,'Uncategorized Income'=>1,'Sales Tax Payable'=>1,'Interest Income'=>1,'Discounts Taken'=>1]);
        $billAccount=function(array $b) use ($lines,$taken): string {
            foreach(($lines[(int)$b['bill_id']]??[]) as $l) if (trim((string)($l['category']??''))!=='') return self::expShort($l['category'],31,$taken);
            if (trim((string)($b['default_category']??''))!=='') return self::expShort($b['default_category'],31,$taken);
            return 'Uncategorized Expense';
        };
        foreach($bills as $b){ $a=$billAccount($b); if (!isset($accounts[$a])) $accounts[$a]='EXP'; }
        foreach($transferOther as $p){ $a=$exportNames[(int)$p['acct_id']] ?? self::expName($p['acct_name']); if (!isset($accounts[$a])) $accounts[$a]=$iifType($p); }
        $vendors=[];
        foreach($bills as $b) $vendors[(int)$b['vendor_id']]=$b;
        foreach($entries as $e) if (!empty($e['pay_vendor_id'])) $vendors[(int)$e['pay_vendor_id']]=$e;

        $L=[];
        $L[]="!ACCNT\tNAME\tACCNTTYPE\tDESC";
        foreach($accounts as $name=>$type) $L[]="ACCNT\t".$name."\t".$type."\t".($name===$bankName?self::expClean($acct['bank_name']??''):'Zen Books export');
        $L[]="!VEND\tNAME\tADDR1\tADDR2\tADDR3\tPHONE1\tEMAIL\tTERMS";
        foreach($vendors as $v){
            $addr3=trim(($v['v_city']??'').', '.($v['v_state']??'').' '.($v['v_postcode']??''),', ');
            $terms=isset($v['default_terms_days'])?ZenxChecksManager::termsLabel($v['default_terms_days']):'';
            $L[]="VEND\t".self::expShort($v['vendor_name'],41)."\t".self::expClean($v['v_address1']??'')."\t".self::expClean($v['v_address2']??'')."\t".self::expClean($addr3)."\t".self::expClean($v['v_phone']??'')."\t".self::expClean($v['v_email']??'')."\t".$terms;
        }
        $L[]="!TRNS\tTRNSID\tTRNSTYPE\tDATE\tACCNT\tNAME\tAMOUNT\tDOCNUM\tMEMO\tCLEAR\tDUEDATE\tPAYMETH\tADDR1\tADDR2\tADDR3";
        $L[]="!SPL\tSPLID\tTRNSTYPE\tDATE\tACCNT\tNAME\tAMOUNT\tDOCNUM\tMEMO\tCLEAR";
        $L[]="!ENDTRNS";
        $tid=0;
        $trns=function(string $type,string $date,string $accnt,string $name,int $amt,string $doc,string $memo,string $clear='N',string $due='',string $paymeth='',array $addr=['','','']) use (&$L,&$tid){
            $tid++;
            $L[]="TRNS\t".$tid."\t".$type."\t".self::expDateUS($date)."\t".$accnt."\t".self::expShort($name,41)."\t".self::expDec($amt)."\t".self::expClean($doc,30)."\t".self::expClean($memo,255)."\t".$clear."\t".($due?self::expDateUS($due):'')."\t".self::expClean($paymeth,20)."\t".self::expClean($addr[0])."\t".self::expClean($addr[1])."\t".self::expClean($addr[2]);
            return $tid;
        };
        $spl=function(int $id,string $type,string $date,string $accnt,string $name,int $amt,string $doc,string $memo,string $clear='N') use (&$L){
            $L[]="SPL\t".$id."\t".$type."\t".self::expDateUS($date)."\t".$accnt."\t".self::expShort($name,41)."\t".self::expDec($amt)."\t".self::expClean($doc,30)."\t".self::expClean($memo,255)."\t".$clear;
        };
        // Bills: AP credit, expense debit. Credit memos (negative) flip naturally.
        foreach($bills as $b){
            $amt=(int)$b['amount_cents'];
            $memo=trim((string)($b['memo']??''))!==''?$b['memo']:($amt<0?'Vendor credit memo':'Vendor bill');
            $addr=[$b['v_address1']??'',$b['v_address2']??'',trim(($b['v_city']??'').', '.($b['v_state']??'').' '.($b['v_postcode']??''),', ')];
            $id=$trns('BILL',$b['bill_date'],'Accounts Payable',$b['vendor_name'],-$amt,(string)$b['invoice_number'],$memo,'N',(string)($b['due_date']??''),'',$addr);
            $spl($id,'BILL',$b['bill_date'],$billAccount($b),$b['vendor_name'],$amt,(string)$b['invoice_number'],$memo);
            $L[]="ENDTRNS";
        }
        // Bank movements from the register.
        foreach($entries as $e){
            $amt=(int)$e['amount_cents'];
            $clear=($e['status']??'')==='cleared'?'Y':'N';
            $doc=!empty($e['check_number'])?(string)(int)$e['check_number']:'';
            $pid=(int)($e['payment_id']??0);
            if ($pid && !empty($e['vendor_name'])) {
                // Vendor payment: BILLPMT against Accounts Payable (bills above
                // already booked the expense — no double-count).
                $invs=!empty($allocs[$pid])?implode(', ',array_map(fn($a)=>$a['invoice_number'],$allocs[$pid])):'';
                $discount=0; if (!empty($allocs[$pid])) foreach($allocs[$pid] as $a) $discount+=(int)$a['discount_cents'];
                $paymeth=['check'=>'Check','ach'=>'ACH','paypal'=>'PayPal','portal_card'=>'Portal card','card'=>'Card','cash'=>'Cash','other'=>'Other'][$e['pay_method']??'']??'Other';
                $memo=self::expDescription($e,$allocs);
                $addr=[$e['v_address1']??'',$e['v_address2']??'',trim(($e['v_city']??'').', '.($e['v_state']??'').' '.($e['v_postcode']??''),', ')];
                $id=$trns('BILLPMT',$e['entry_date'],$bankName,$e['vendor_name'],$amt,$doc,$memo,$clear,'',$paymeth,$addr);
                $spl($id,'BILLPMT',$e['entry_date'],'Accounts Payable',$e['vendor_name'],-$amt+$discount,$invs,$memo,$clear);
                if ($discount!==0) $spl($id,'BILLPMT',$e['entry_date'],'Discounts Taken',$e['vendor_name'],-$discount,$invs,'Discount taken',$clear);
                $L[]="ENDTRNS";
                continue;
            }
            if (in_array($e['type'],['transfer_out','transfer_in'],true) && isset($transferOther[(string)($e['source_ref']??'')])) {
                // Own-account transfer: exported from the source account's
                // file only, split against the other account. Skipping the
                // transfer_in side keeps importing both files from doubling
                // it, and it is never expense or income.
                if ($e['type']==='transfer_in') continue;
                $otherName=$exportNames[(int)$transferOther[(string)$e['source_ref']]['acct_id']] ?? self::expName($transferOther[(string)$e['source_ref']]['acct_name']);
                $id=$trns('TRANSFER',$e['entry_date'],$bankName,$otherName,$amt,$doc,self::expDescription($e,$allocs),$clear);
                $spl($id,'TRANSFER',$e['entry_date'],$otherName,$otherName,-$amt,$doc,self::expDescription($e,$allocs),$clear);
                $L[]="ENDTRNS";
                continue;
            }
            $isPayroll=strpos((string)($e['source_ref']??''),'payroll-item-')===0;
            if ($amt>=0) {
                $split=$e['type']==='interest'?'Interest Income':'Uncategorized Income';
                $id=$trns('DEPOSIT',$e['entry_date'],$bankName,(string)$e['payee_or_source'],$amt,$doc,self::expDescription($e,$allocs),$clear);
                $spl($id,'DEPOSIT',$e['entry_date'],$split,(string)$e['payee_or_source'],-$amt,$doc,self::expDescription($e,$allocs),$clear);
            } else {
                $split=$isPayroll?'Payroll Expenses':($e['type']==='fee'?'Bank Service Charges':
                    (in_array($e['type'],['tax_transfer','tax_payment'],true)?'Sales Tax Payable':'Uncategorized Expense'));
                $id=$trns('CHECK',$e['entry_date'],$bankName,(string)$e['payee_or_source'],$amt,$doc,self::expDescription($e,$allocs),$clear);
                $spl($id,'CHECK',$e['entry_date'],$split,(string)$e['payee_or_source'],-$amt,$doc,self::expDescription($e,$allocs),$clear);
            }
            $L[]="ENDTRNS";
        }
        return ['zen-books-quickbooks-'.$stamp.'.iif',implode("\r\n",$L)."\r\n",'application/octet-stream',''];
    }

    /** CSV rows [header, rows...] for a report key. Amounts as decimal dollars. */
    public static function csvData(string $report, array $params): array
    {
        $d=function($c){ return number_format(((int)$c)/100,2,'.',''); };
        $year=(int)($params['year']??date('Y'));
        $accountId=(int)($params['account_id']??0);
        switch($report){
            case 'register':
                $rows=[['Date','Type','Check #','Payee/Source','Memo','Amount','Balance','Status','Cleared date']];
                foreach(ZenxChecksManager::register($accountId) as $r) $rows[]=[$r['entry_date'],$r['type'],$r['check_number']??'',$r['payee_or_source'],$r['memo'],$d($r['amount_cents']),$d($r['balance_cents']),$r['status'],$r['cleared_date']??''];
                return ['zen-books-register.csv',$rows];
            case 'ap_aging':
                $rows=[['Vendor','Current','1-30','31-60','61-90','90+','Total']];
                foreach(self::apAging() as $r) $rows[]=[$r['name'],$d($r['current']),$d($r['d1_30']),$d($r['d31_60']),$d($r['d61_90']),$d($r['d90p']),$d($r['total'])];
                return ['zen-books-ap-aging.csv',$rows];
            case 'vendor_payments':
                $rows=[['Vendor','Year','Payments','Total paid']];
                foreach(self::vendorHistory() as $r) if ((int)$r['yr']===$year) $rows[]=[$r['name'],ZenxChecksManager::payeeTypeLabel($r['payee_type']??'vendor'),$r['yr'],$r['n'],$d($r['total_cents'])];
                return ['zen-books-vendor-payments-'.$year.'.csv',$rows];
            case '1099':
                $rows=[['Vendor','Tax ID last 4','Year','Payments','Total paid','Meets $600 threshold']];
                foreach(self::totals1099($year) as $r) $rows[]=[$r['name'],ZenxChecksManager::payeeTypeLabel($r['payee_type']??'vendor'),$r['tax_id_last4'],$year,$r['n'],$d($r['total_cents']),(int)$r['total_cents']>=60000?'YES':'no'];
                return ['zen-books-1099-'.$year.'.csv',$rows];
            case 'audit':
                $rows=[['When','Who','Action','Item type','Item id','Detail']];
                foreach(self::rows("SELECT * FROM zenx_checks_audit ORDER BY audit_id") as $r) $rows[]=[$r['created_at'],$r['admin_name'],$r['action'],$r['entity_type'],$r['entity_id'],$r['detail']];
                return ['zen-books-audit.csv',$rows];
        }
        return ['zen-books.csv',[['Unknown report']]];
    }

    // ---------------- Dashboard: bank + store profit ----------------
    public static function bankSummary(int $accountId): array
    {
        $acct=ZenxChecksManager::account($accountId);
        $opening=(int)($acct['opening_balance_cents']??0);
        $cleared=self::one("SELECT COALESCE(SUM(amount_cents),0) s FROM zenx_checks_register_entries WHERE account_id=$accountId AND status='cleared'");
        $outChecks=self::one("SELECT COALESCE(SUM(-amount_cents),0) s, COUNT(*) n FROM zenx_checks_register_entries WHERE account_id=$accountId AND status='uncleared' AND type='check' AND amount_cents<0");
        $deps=self::one("SELECT COALESCE(SUM(amount_cents),0) s FROM zenx_checks_register_entries WHERE account_id=$accountId AND status='uncleared' AND amount_cents>0");
        $otherOut=self::one("SELECT COALESCE(SUM(-amount_cents),0) s FROM zenx_checks_register_entries WHERE account_id=$accountId AND status='uncleared' AND type<>'check' AND amount_cents<0");
        $clearedBal=$opening+(int)$cleared['s'];
        $available=$clearedBal-(int)$outChecks['s']-(int)$otherOut['s']+(int)$deps['s'];
        return ['opening_cents'=>$opening,'cleared_balance_cents'=>$clearedBal,
            'outstanding_checks_cents'=>(int)$outChecks['s'],'outstanding_checks_n'=>(int)$outChecks['n'],
            'deposits_in_transit_cents'=>(int)$deps['s'],'other_uncleared_out_cents'=>(int)$otherOut['s'],
            'available_cents'=>$available,'register_balance_cents'=>ZenxChecksManager::balance($accountId)];
    }
    /**
     * Store profit, transparent components. Labor profit is SEPARATE;
     * service labor cannot be reliably split from products/materials in orders
     * (service lines identified by the optional configured model prefix), so it is shown as a memo line
     * and NOT guessed out of store profit.
     * Revenue = SUM(order_total - order_tax), excl. cancelled/refunded/quote orders.
     * Product cost uses optional products.products_cost when that column exists; otherwise cost is unknown/$0 and flagged.
     */
    public static function storeProfit(string $period): array
    {
        $today=ZenxChecksManager::today();
        if ($period==='last_month') {
            $start=(new DateTime($today))->modify('first day of last month')->format('Y-m-d');
            $end=(new DateTime($today))->modify('first day of this month')->format('Y-m-d');
            $label='Last month ('.date('F Y',strtotime($start)).')';
        } elseif ($period==='ytd') {
            $start=substr($today,0,4).'-01-01';
            $end=(new DateTime($today))->modify('+1 day')->format('Y-m-d');
            $label='Year to date ('.substr($today,0,4).')';
        } else {
            $period='month';
            $start=(new DateTime($today))->modify('first day of this month')->format('Y-m-d');
            $end=(new DateTime($today))->modify('first day of next month')->format('Y-m-d');
            $label='This month ('.date('F Y',strtotime($start)).')';
        }
        $w=ZenxChecksManager::excludedStatusSql('o.orders_status')." AND o.date_purchased>='$start 00:00:00' AND o.date_purchased<'$end 00:00:00'";
        $c=function($v){ return (int)round(((float)$v)*100); };
        try {
            $o=self::one("SELECT COUNT(*) n, COALESCE(SUM(o.order_total-o.order_tax),0) revenue, COALESCE(SUM(o.order_tax),0) tax FROM orders o WHERE $w");
            $sub=self::one("SELECT COALESCE(SUM(ot.value),0) s FROM orders_total ot JOIN orders o ON o.orders_id=ot.orders_id WHERE $w AND ot.class='ot_subtotal'");
            $ship=self::one("SELECT COALESCE(SUM(ot.value),0) s FROM orders_total ot JOIN orders o ON o.orders_id=ot.orders_id WHERE $w AND ot.class='ot_shipping'");
            if (ZenxChecksManager::columnExists('products','products_cost')) {
                $lines=self::one("SELECT COUNT(*) n, COALESCE(SUM(CASE WHEN p.products_cost>0 THEN 1 ELSE 0 END),0) n_cost, COALESCE(SUM(op.final_price*op.products_quantity),0) line_rev, COALESCE(SUM(CASE WHEN p.products_cost>0 THEN op.final_price*op.products_quantity ELSE 0 END),0) line_rev_cost, COALESCE(SUM(op.products_quantity*COALESCE(p.products_cost,0)),0) cost FROM orders_products op JOIN orders o ON o.orders_id=op.orders_id LEFT JOIN products p ON p.products_id=op.products_id WHERE $w");
            } else {
                $lines=self::one("SELECT COUNT(*) n, 0 n_cost, COALESCE(SUM(op.final_price*op.products_quantity),0) line_rev, 0 line_rev_cost, 0 cost FROM orders_products op JOIN orders o ON o.orders_id=op.orders_id WHERE $w");
            }
            $servicePrefix=trim(ZenxChecksManager::zbSetting('service_model_prefix',''));
            $inst=$servicePrefix!=='' ? self::one("SELECT COALESCE(SUM(op.final_price*op.products_quantity),0) rev, COUNT(*) n FROM orders_products op JOIN orders o ON o.orders_id=op.orders_id WHERE $w AND op.products_model LIKE '".ZenxChecksManager::esc($servicePrefix)."%'") : ['rev'=>0,'n'=>0];
        } catch (Exception $e) {
            return ['period'=>$period,'label'=>$label,'start'=>$start,'end'=>$end,'error'=>'Orders tables not readable.'];
        }
        $bills=self::one("SELECT COALESCE(SUM(amount_cents),0) s, COUNT(*) n FROM zenx_checks_payments WHERE status<>'void' AND payment_date>='$start' AND payment_date<'$end'");
        $pay=self::one("SELECT COALESCE(SUM(i.gross_cents+i.employer_ss_cents+i.employer_medicare_cents+i.employer_futa_cents+i.employer_suta_cents),0) s, COALESCE(SUM(i.gross_cents),0) gross, COUNT(DISTINCT r.run_id) runs FROM zenx_checks_pay_run_items i JOIN zenx_checks_pay_runs r ON r.run_id=i.run_id WHERE i.status='finalized' AND r.status='finalized' AND r.pay_date>='$start' AND r.pay_date<'$end'");
        $revenue=$c($o['revenue']); $productCost=$c($lines['cost']);
        $gross=$revenue-$productCost;
        $billsPaid=(int)$bills['s']; $payrollCost=(int)$pay['s'];
        return ['period'=>$period,'label'=>$label,'start'=>$start,'end'=>$end,
            'orders_n'=>(int)$o['n'],'revenue_cents'=>$revenue,'tax_excluded_cents'=>$c($o['tax']),
            'subtotal_cents'=>$c($sub['s']),'shipping_cents'=>$c($ship['s']),
            'other_fees_cents'=>$revenue-$c($sub['s'])-$c($ship['s']),
            'product_cost_cents'=>$productCost,'gross_cents'=>$gross,
            'lines_n'=>(int)$lines['n'],'lines_with_cost_n'=>(int)$lines['n_cost'],
            'line_revenue_cents'=>$c($lines['line_rev']),'line_revenue_with_cost_cents'=>$c($lines['line_rev_cost']),
            'inst_model_revenue_cents'=>$c($inst['rev']),'inst_model_lines_n'=>(int)$inst['n'],
            'bills_paid_cents'=>$billsPaid,'bills_paid_n'=>(int)$bills['n'],
            'payroll_cost_cents'=>$payrollCost,'payroll_gross_cents'=>(int)$pay['gross'],'payroll_runs_n'=>(int)$pay['runs'],
            'net_store_profit_cents'=>$gross-$billsPaid-$payrollCost];
    }

    public static function taxReserve(): array
    {
        $today=ZenxChecksManager::today();
        $d=new DateTime($today);
        $weekStart=(clone $d)->modify('monday this week')->format('Y-m-d');
        $weekEnd=(clone $d)->modify('monday next week')->format('Y-m-d');
        $lastWeekStart=(clone $d)->modify('monday last week')->format('Y-m-d');
        $monthStart=(clone $d)->modify('first day of this month')->format('Y-m-d');
        $monthEnd=(clone $d)->modify('first day of next month')->format('Y-m-d');
        $c=function($v){ return (int)round(((float)$v)*100); };
        $collected=function($start,$end) use ($c){
            try { $r=self::one("SELECT COUNT(*) n, COALESCE(SUM(o.order_tax),0) tax FROM orders o WHERE ".ZenxChecksManager::excludedStatusSql('o.orders_status')." AND o.date_purchased>='$start 00:00:00' AND o.date_purchased<'$end 00:00:00'");
            return ['cents'=>$c($r['tax']),'orders_n'=>(int)$r['n']]; } catch(Exception $e){ return ['cents'=>0,'orders_n'=>0]; }
        };
        $recorded=function($start,$end){
            $r=self::one("SELECT COALESCE(SUM(-amount_cents),0) s, COUNT(*) n FROM zenx_checks_register_entries WHERE type IN ('tax_transfer','tax_payment') AND status<>'void' AND entry_date>='$start' AND entry_date<'$end'");
            return ['cents'=>(int)$r['s'],'n'=>(int)$r['n']];
        };
        $week=$collected($weekStart,$weekEnd); $lastWeek=$collected($lastWeekStart,$weekStart); $month=$collected($monthStart,$monthEnd);
        $weekRec=$recorded($weekStart,$weekEnd); $monthRec=$recorded($monthStart,$monthEnd);
        return ['week_start'=>$weekStart,'week_end'=>$weekEnd,'last_week_start'=>$lastWeekStart,'month_start'=>$monthStart,
            'week_cents'=>$week['cents'],'week_orders_n'=>$week['orders_n'],
            'last_week_cents'=>$lastWeek['cents'],'last_week_orders_n'=>$lastWeek['orders_n'],
            'month_cents'=>$month['cents'],'month_orders_n'=>$month['orders_n'],
            'week_recorded_cents'=>$weekRec['cents'],'week_recorded_n'=>$weekRec['n'],
            'month_recorded_cents'=>$monthRec['cents'],'month_recorded_n'=>$monthRec['n'],
            'to_transfer_cents'=>max(0,$month['cents']-$monthRec['cents'])];
    }
}

// Legacy class alias for cross-plugin/template references (dual-read).
if (!class_exists('JnsChecksRecon', false)) class_alias('ZenxChecksRecon', 'JnsChecksRecon');
