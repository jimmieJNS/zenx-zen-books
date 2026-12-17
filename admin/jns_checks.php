<?php
/** Zen Books — bills, checks, register, reconciliation, reports, payroll. Admin only. */
require 'includes/application_top.php';
global $db, $messageStack;
require_once dirname(__DIR__) . '/admin/includes/classes/JnsChecksManager.php';
require_once dirname(__DIR__) . '/admin/includes/classes/JnsChecksPdf.php';
require_once dirname(__DIR__) . '/admin/includes/classes/JnsChecksRecon.php';
require_once dirname(__DIR__) . '/admin/includes/classes/JnsChecksPayroll.php';
// Schema is created by Plugin Manager install/upgrade only.

function zb_e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function zb_token(){ global $messageStack;
    if (!isset($_POST['securityToken']) || !hash_equals((string)($_SESSION['securityToken']??''),(string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch. Please try again.','error');
        zen_redirect(zen_href_link(FILENAME_JNS_CHECKS));
    } }
function zb_url($view,$extra=''){ return zen_href_link(FILENAME_JNS_CHECKS,'view='.$view.($extra?'&'.$extra:'')); }
/** Preview opens in a new tab: show errors THERE, plainly, instead of
 * redirecting that tab to a duplicate page that looks like nothing happened. */
function zb_preview_error($err){
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html><head><meta charset="utf-8"><title>Zen Books — preview</title></head>'
        .'<body style="font-family:sans-serif;padding:32px;max-width:640px;margin:auto">'
        .'<h1>No preview yet</h1><p style="font-size:18px">'.zb_e($err).'</p>'
        .'<p>Nothing was recorded and no check number was used. Close this tab, fix it on the Pay Bills / Payroll tab, and hit Preview again.</p>'
        .'<p><button onclick="window.close()" style="font-size:16px;padding:8px 18px">Close this tab</button></p>'
        .'</body></html>';
    exit;
}
$view = (string)($_GET['view'] ?? 'dashboard');
$tokenField = zen_draw_hidden_field('securityToken', $_SESSION['securityToken'] ?? '');

// PDF / file downloads (GET, permission-checked)
if (in_array($view,['check_pdf','align_pdf','bill_file','statement_file','csv','payroll_pdf','export'],true)) {
    if (!JnsChecksManager::canMoney() && $view!=='bill_file') { echo 'Not allowed for your admin profile.'; exit; }
    if ($view==='align_pdf') {
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="zen-books-alignment.pdf"');
        echo JnsChecksPdf::alignmentTest((int)($_GET['account_id']??0), $_GET['style']??null); exit;
    }
    if ($view==='statement_file') {
        $f=JnsChecksRecon::statementFile((int)($_GET['file_id']??0));
        $path=$f?JnsChecksRecon::statementPath($f):'';
        if (!$f || $f['status']==='deleted' || !is_file($path)) { echo 'Statement file not found.'; exit; }
        JnsChecksManager::audit('statement_download','statement_file',(int)$f['file_id'],['file'=>$f['original_filename']]);
        $mime=['csv'=>'text/csv','ofx'=>'application/x-ofx','pdf'=>'application/pdf'][$f['file_type']]??'application/octet-stream';
        header('Content-Type: '.$mime);
        header('Content-Disposition: attachment; filename="'.basename($f['original_filename']).'"');
        readfile($path); exit;
    }
    if ($view==='export') {
        $format=(string)($_GET['format']??'quickbooks_iif');
        $from=(string)($_GET['from']??''); $to=(string)($_GET['to']??'');
        [$fname,$content,$mime,$err]=JnsChecksRecon::accountingExport($format,(int)($_GET['account_id']??0),$from,$to);
        if ($err) { echo zb_e($err); exit; }
        JnsChecksManager::audit('accounting_export','report',0,['format'=>$format,'account_id'=>(int)($_GET['account_id']??0),'from'=>$from,'to'=>$to]);
        header('Content-Type: '.$mime); header('Content-Disposition: attachment; filename="'.$fname.'"');
        echo $content; exit;
    }
    if ($view==='csv') {
        $report=(string)($_GET['report']??'');
        $params=['year'=>(int)($_GET['year']??date('Y')),'account_id'=>(int)($_GET['account_id']??0)];
        [$fname,$rows]=in_array($report,['payroll_register','w2'],true)
            ? JnsChecksPayroll::csvData($report,$params)
            : JnsChecksRecon::csvData($report,$params);
        JnsChecksManager::audit('csv_export','report',0,['report'=>$report,'year'=>$params['year']]);
        header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename="'.$fname.'"');
        $out=fopen('php://output','w');
        foreach($rows as $r) fputcsv($out,$r,',','"','\\');
        fclose($out); exit;
    }
    if ($view==='payroll_pdf') {
        $runId=(int)($_GET['run_id']??0);
        $items=array_values(array_filter(JnsChecksPayroll::runItems($runId),fn($i)=>$i['status']==='finalized'));
        if (isset($_GET['item_id'])) $items=array_values(array_filter($items,fn($i)=>(int)$i['item_id']===(int)$_GET['item_id']));
        foreach($items as $i) JnsChecksManager::audit('payroll_check_pdf','pay_run_item',(int)$i['item_id'],['check_number'=>$i['check_number'],'style'=>JnsChecksPdf::validStyle($_GET['style']??null),'signature'=>JnsChecksManager::setting('JNS_CHECKS_SIGNATURE_ENABLED','0')]);
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="zen-books-payroll-checks.pdf"');
        echo JnsChecksPdf::renderPayroll($items, $_GET['style']??null); exit;
    }
    if ($view==='bill_file') {
        $f=JnsChecksManager::billFile((int)($_GET['file_id']??0));
        $path=$f?JnsChecksManager::privateDir('bills').'/'.basename($f['stored_filename']):'';
        if (!$f || !is_file($path)) { echo 'File not found.'; exit; }
        JnsChecksManager::audit('bill_file_download','bill',(int)$f['bill_id'],['file'=>$f['original_filename']]);
        $ext=strtolower(pathinfo($f['original_filename'],PATHINFO_EXTENSION));
        $mime=['pdf'=>'application/pdf','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','eml'=>'message/rfc822','msg'=>'application/vnd.ms-outlook'][$ext]??'application/octet-stream';
        header('Content-Type: '.$mime);
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: '.(in_array($ext,['eml','msg'],true)?'attachment':'inline').'; filename="'.str_replace(['"',"
","
"],'',basename($f['original_filename'])).'"');
        readfile($path); exit;
    }
    $ids=array_filter(array_map('intval',explode(',',(string)($_GET['ids']??''))));
    $payments=array_values(array_filter(JnsChecksManager::payments($ids),fn($p)=>$p['method']==='check' && $p['status']!=='void'));
    if (!$payments) { echo 'No printable check found — voided checks cannot be reprinted. Void & reissue from the Register instead.'; exit; }
    foreach($payments as $p) JnsChecksManager::audit('check_pdf','payment',(int)$p['payment_id'],['check_number'=>$p['check_number'],'signature'=>JnsChecksManager::setting('JNS_CHECKS_SIGNATURE_ENABLED','0')]);
    header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="zen-books-checks.pdf"');
    echo JnsChecksPdf::render($payments, $_GET['style']??null); exit;
}

if ($_SERVER['REQUEST_METHOD']==='POST') {
    zb_token();
    $action=(string)($_POST['zb_action']??'');
    $msg=''; $err='';
    if ($action==='pay_preview') {
        $items=[];
        foreach ((array)($_POST['pay']??[]) as $billId=>$amt) {
            if (trim((string)$amt)==='') continue;
            $items[(int)$billId]=['pay'=>JnsChecksManager::cents($amt),'discount'=>JnsChecksManager::cents($_POST['discount'][$billId]??'0')];
        }
        $pdate=JnsChecksManager::validDate($_POST['payment_date']??'') ? (string)$_POST['payment_date'] : JnsChecksManager::today();
        [$payments,$err]=JnsChecksManager::previewPayments((int)$_POST['account_id'],$pdate,$items,(string)($_POST['method']??'check'));
        if ($err) zb_preview_error($err);
        JnsChecksManager::audit('check_preview','payment',0,['vendors'=>array_map(fn($p)=>['vendor_id'=>(int)$p['vendor_id'],'amount_cents'=>(int)$p['amount_cents']],$payments),'style'=>JnsChecksPdf::validStyle($_POST['check_style']??null)]);
        $pdf=JnsChecksPdf::render($payments, $_POST['check_style']??null, true);
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="zen-books-check-preview.pdf"'); header('Content-Length: '.strlen($pdf));
        echo $pdf; exit;
    } elseif ($action==='run_preview') {
        [$items,$err]=JnsChecksPayroll::previewItems((int)$_POST['run_id']);
        if ($err) zb_preview_error($err);
        JnsChecksManager::audit('payroll_check_preview','pay_run',(int)$_POST['run_id'],['items'=>count($items),'style'=>JnsChecksPdf::validStyle($_POST['check_style']??null)]);
        $pdf=JnsChecksPdf::renderPayroll($items, $_POST['check_style']??null, true);
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="zen-books-payroll-preview.pdf"'); header('Content-Length: '.strlen($pdf));
        echo $pdf; exit;
    } elseif ($action==='add_vendor') {
        $pt=JnsChecksManager::payeeType($_POST);
        if (trim((string)($_POST['name']??''))==='') $err=JnsChecksManager::payeeTypeLabel($pt).' name required.';
        else { JnsChecksManager::addVendor($_POST); $msg=JnsChecksManager::payeeTypeLabel($pt).' added.'; }
        $view=(($_POST['return_view']??'')==='payroll')?'payroll':'vendors';
    } elseif ($action==='edit_vendor') {
        if (trim((string)($_POST['name']??''))==='') $err='Name required.';
        else { JnsChecksManager::updateVendor((int)$_POST['vendor_id'],$_POST); $msg=JnsChecksManager::payeeTypeLabel($_POST).' saved.'; }
        $view='vendors';
    } elseif ($action==='remove_vendor') {
        [$msg,$err]=JnsChecksManager::removeVendor((int)$_POST['vendor_id']);
        $view='vendors';
    } elseif ($action==='reactivate_vendor') {
        [$msg,$err]=JnsChecksManager::reactivateVendor((int)$_POST['vendor_id']);
        $view='vendors';
    } elseif ($action==='add_bill') {
        [$billId,$err]=JnsChecksManager::addBill($_POST);
        if (!$err && !empty($_FILES['bill_file']['name'])) $err=JnsChecksManager::attachBillFile($billId,$_FILES['bill_file']);
        if (!$err) { $msg='Bill entered.'; $vv=JnsChecksManager::vendor((int)$_POST['vendor_id']); $warn=$vv?JnsChecksManager::creditWarning($vv):''; if ($warn) $msg.=' WARNING: '.$warn; }
        $view='bills';
    } elseif ($action==='pay_run') {
        $items=[];
        foreach ((array)($_POST['pay']??[]) as $billId=>$amt) {
            if (trim((string)$amt)==='') continue;
            $items[(int)$billId]=['pay'=>JnsChecksManager::cents($amt),'discount'=>JnsChecksManager::cents($_POST['discount'][$billId]??'0')];
        }
        $method=(string)($_POST['method']??'check');
        [$ids,$err]=JnsChecksManager::payRun((int)$_POST['account_id'],(string)($_POST['payment_date']?:JnsChecksManager::today()),(int)($_POST['start_check']??0),$items,(string)($_POST['run_token']??bin2hex(random_bytes(8))),$method);
        if (!$err) {
            $messageStack->add_session($method==='check'?'Checks recorded. Print the PDF at 100% / Actual size, then confirm below.':'Payment recorded.','success');
            zen_redirect(zb_url('printed','ids='.implode(',',$ids).'&style='.urlencode(JnsChecksPdf::validStyle($_POST['check_style']??null))));
        }
        $view='pay';
    } elseif ($action==='void_payment') {
        $err=JnsChecksManager::voidPayment((int)$_POST['payment_id'],(string)($_POST['reason']??''));
        if (!$err) $msg='Check voided — number burned, bills reopened.';
        $view='register';
    } elseif ($action==='reissue_payment') {
        [$newId,$err]=JnsChecksManager::reissuePayment((int)$_POST['payment_id'],(string)($_POST['reason']??'Reprint'));
        if (!$err) { $messageStack->add_session('Reissued with a new check number.','success'); zen_redirect(zb_url('printed','ids='.$newId)); }
        $view='register';
    } elseif ($action==='register_add') {
        if (!JnsChecksManager::canMoney()) { $err='Not allowed for your admin profile.'; $view='register'; }
        else { $type=(string)$_POST['type']; $amt=JnsChecksManager::cents($_POST['amount']);
        if (in_array($type,['fee','withdrawal','tax_transfer','tax_payment','transfer_out'],true)) $amt=-abs($amt); else $amt=abs($amt);
        JnsChecksManager::addRegisterEntry((int)$_POST['account_id'],(string)($_POST['entry_date']?:JnsChecksManager::today()),$type,(string)($_POST['payee']??''),(string)($_POST['memo']??''),$amt);
        $msg='Register entry added.'; $view='register'; }
    } elseif ($action==='account_transfer') {
        [$ref,$err]=JnsChecksManager::transfer((int)($_POST['from_account_id']??0),(int)($_POST['to_account_id']??0),(string)($_POST['entry_date']?:JnsChecksManager::today()),JnsChecksManager::cents($_POST['amount']??'0'),(string)($_POST['memo']??''),(string)($_POST['transfer_token']??''));
        if (!$err) $msg='Transfer recorded in both registers (out of one, into the other — not new income).';
        $_POST['account_id']=(int)($_POST['to_account_id']??0); $view='register';
    } elseif ($action==='add_account') {
        [$newAcctId,$err]=JnsChecksManager::addAccount($_POST);
        if (!$err) { $msg='Account added. Set its opening balance/date to today\'s real balance so past money is not counted twice.'; $_POST['account_id']=$newAcctId; }
        $view='settings';
    } elseif ($action==='confirm_deposit') {
        if (!JnsChecksManager::canMoney()) $err='Not allowed for your admin profile.';
        elseif (JnsChecksManager::dbOne("SELECT entry_id FROM jns_checks_register_entries WHERE source_ref='".JnsChecksManager::esc((string)$_POST['ref'])."' AND status<>'void'")) $err='That suggested deposit was already posted — not posted twice.';
        else JnsChecksManager::addRegisterEntry((int)$_POST['account_id'],(string)$_POST['entry_date'],'deposit','Store/POS sales','Suggested deposit confirmed',JnsChecksManager::cents($_POST['amount']),(string)$_POST['ref']);
        if (!$err) $msg='Deposit posted to register.'; $view='register';
    } elseif ($action==='recon_begin') {
        [$rid,$err]=JnsChecksRecon::beginRecon((int)$_POST['account_id'],(string)($_POST['statement_date']??''),JnsChecksManager::cents($_POST['ending_balance']??'0'),(string)($_POST['notes']??''));
        if (!$err) $msg='Reconciliation started/resumed. Tick what cleared — difference must hit $0.00.';
        $view='reconcile';
    } elseif ($action==='recon_header') {
        $err=JnsChecksRecon::updateReconHeader((int)$_POST['recon_id'],(string)($_POST['statement_date']??''),JnsChecksManager::cents($_POST['ending_balance']??'0'),(string)($_POST['notes']??''));
        if (!$err) $msg='Statement date/balance saved.';
        $view='reconcile';
    } elseif ($action==='recon_save') {
        $err=JnsChecksRecon::saveTicks((int)$_POST['recon_id'],(array)($_POST['tick']??[]));
        if (!$err) $msg='Saved. You can leave and resume this reconciliation any time.';
        $view='reconcile';
    } elseif ($action==='recon_finalize') {
        $err=JnsChecksRecon::saveTicks((int)$_POST['recon_id'],(array)($_POST['tick']??[]));
        if (!$err) $err=JnsChecksRecon::finalizeRecon((int)$_POST['recon_id']);
        if (!$err) $msg='Balanced! Reconciliation finalized and cleared items locked.';
        $view='reconcile';
    } elseif ($action==='recon_reopen') {
        $err=JnsChecksRecon::reopenRecon((int)$_POST['recon_id'],(string)($_POST['reason']??''));
        if (!$err) $msg='Reconciliation reopened (audited). Items are unlocked but still ticked.';
        $view='reconcile';
    } elseif ($action==='statement_upload') {
        [$fid,$err,$needsMap]=JnsChecksRecon::uploadStatement((int)$_POST['account_id'],$_FILES['statement_file']??[]);
        if ($fid && !$err) $msg=$needsMap?'Statement stored — now tell Zen Books which columns are which.':'Statement uploaded and parsed. Review the match suggestions.';
        elseif ($fid && $err) { $msg='Statement stored.'; }
        if ($fid) { if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
            zen_redirect(zb_url('statement','file_id='.$fid.'&account_id='.(int)$_POST['account_id'])); }
        $view='reconcile';
    } elseif ($action==='statement_map') {
        $fid=(int)$_POST['file_id'];
        $err=JnsChecksRecon::parseCsv($fid,(array)($_POST['map']??[]));
        if (!$err) $msg='Statement parsed and mapping remembered for this account. Review matches below.';
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('statement','file_id='.$fid.'&account_id='.(int)($_POST['account_id']??0)));
    } elseif ($action==='statement_delete') {
        $err=JnsChecksRecon::deleteStatement((int)$_POST['file_id']);
        if (!$err) $msg='Statement file and its parsed lines deleted (audited).';
        $view='reconcile';
    } elseif ($action==='statement_purge') {
        [$n,$err]=JnsChecksRecon::purgeOldStatements();
        if (!$err) $msg=$n.' old statement(s) purged per retention setting.';
        $view='reconcile';
    } elseif ($action==='statement_rematch') {
        if (!JnsChecksManager::canMoney()) { $messageStack->add_session('Not allowed for your admin profile.','error'); zen_redirect(zb_url('statement','file_id='.(int)$_POST['file_id'].'&account_id='.(int)($_POST['account_id']??0))); }
        $n=JnsChecksRecon::suggestMatches((int)$_POST['file_id']);
        $msg=$n.' match suggestion(s). Nothing clears until you confirm.';
        if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('statement','file_id='.(int)$_POST['file_id'].'&account_id='.(int)($_POST['account_id']??0)));
    } elseif (in_array($action,['match_confirm','match_confirm_all','match_reject','match_reset','match_ignore','match_add_entry','match_manual'],true)) {
        $fid=(int)($_POST['file_id']??0); $lid=(int)($_POST['line_id']??0);
        if ($action==='match_confirm') $err=JnsChecksRecon::confirmMatch($lid);
        elseif ($action==='match_manual') $err=JnsChecksRecon::confirmMatch($lid,(int)($_POST['entry_id']??0));
        elseif ($action==='match_confirm_all') { [$n,$err]=JnsChecksRecon::confirmAllMatches($fid); if (!$err) $msg=$n.' match(es) confirmed and ticked in the reconciliation.'; }
        elseif ($action==='match_reject') $err=JnsChecksRecon::rejectMatch($lid);
        elseif ($action==='match_reset') { $err=JnsChecksRecon::resetLine($lid); if (!$err) JnsChecksRecon::suggestMatches($fid); }
        elseif ($action==='match_ignore') $err=JnsChecksRecon::ignoreLine($lid,(string)($_POST['reason']??''));
        elseif ($action==='match_add_entry') $err=JnsChecksRecon::addEntryFromLine($lid,(string)($_POST['entry_type']??''),(string)($_POST['payee']??''),(string)($_POST['memo']??''));
        if (!$err && !$msg) $msg='Done — see the Reconcile tab for the live difference.';
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('statement','file_id='.$fid.'&account_id='.(int)($_POST['account_id']??0)));
    } elseif ($action==='employee_save') {
        [$eid,$err]=JnsChecksPayroll::saveEmployee($_POST);
        if (!$err) $msg='Employee saved.';
        $view='payroll';
    } elseif ($action==='recurring_add') {
        $err=JnsChecksPayroll::addRecurring($_POST);
        if (!$err) $msg='Recurring earning/deduction added.';
        $view='payroll';
    } elseif ($action==='recurring_toggle') {
        $err=JnsChecksPayroll::toggleRecurring((int)$_POST['recurring_id'],!empty($_POST['active']));
        if (!$err) $msg='Updated.';
        $view='payroll';
    } elseif ($action==='run_create') {
        [$rid,$err]=JnsChecksPayroll::createRun((int)$_POST['account_id'],(string)($_POST['period_start']??''),(string)($_POST['period_end']??''),(string)($_POST['pay_date']??''),(string)($_POST['frequency']??'weekly'));
        if (!$err) { $messageStack->add_session('Pay run created. Add employees and hours.','success');
            zen_redirect(zb_url('payroll_run','run_id='.$rid)); }
        $view='payroll';
    } elseif ($action==='run_add_item') {
        $opts=['hours_regular'=>$_POST['hours_regular']??0,'hours_overtime'=>$_POST['hours_overtime']??0,
          'import_hours'=>!empty($_POST['import_hours']),
          'bonus_cents'=>JnsChecksManager::cents($_POST['bonus']??'0'),
          'commission_cents'=>JnsChecksManager::cents($_POST['commission']??'0'),
          'other_cents'=>JnsChecksManager::cents($_POST['other_amount']??'0'),
          'other_label'=>$_POST['other_label']??'Other earnings','other_taxable'=>!empty($_POST['other_taxable']),
          'extra_deduction_cents'=>JnsChecksManager::cents($_POST['extra_deduction']??'0'),
          'extra_deduction_label'=>$_POST['extra_deduction_label']??'Other deduction',
          'extra_deduction_pre_tax'=>!empty($_POST['extra_deduction_pre_tax'])];
        [$iid,$err,$flags]=JnsChecksPayroll::addItem((int)$_POST['run_id'],(int)$_POST['employee_id'],$opts);
        if (!$err) $msg='Employee added and calculated.'.($flags?' Hours flags: '.implode(' ',$flags):'');
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('payroll_run','run_id='.(int)$_POST['run_id']));
    } elseif ($action==='run_remove_item') {
        $err=JnsChecksPayroll::removeItem((int)$_POST['item_id']);
        if (!$err) $msg='Removed from run.';
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('payroll_run','run_id='.(int)$_POST['run_id']));
    } elseif ($action==='run_finalize') {
        [$ids,$err]=JnsChecksPayroll::finalizeRun((int)$_POST['run_id'],(int)($_POST['start_check']??0));
        if (!$err) $msg='Payroll finalized — checks recorded in the register. Print the PDF at 100% / Actual size.';
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('payroll_run','run_id='.(int)$_POST['run_id'].'&style='.urlencode(JnsChecksPdf::validStyle($_POST['check_style']??null))));
    } elseif ($action==='payroll_void') {
        $err=JnsChecksPayroll::voidPayrollCheck((int)$_POST['item_id'],(string)($_POST['reason']??''));
        if (!$err) $msg='Payroll check voided — number burned. Reissue when ready.';
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('payroll_run','run_id='.(int)$_POST['run_id']));
    } elseif ($action==='payroll_reissue') {
        [$cn,$err]=JnsChecksPayroll::reissuePayrollCheck((int)$_POST['item_id']);
        if (!$err) $msg='Reissued as check #'.$cn.'.';
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('payroll_run','run_id='.(int)$_POST['run_id']));
    } elseif ($action==='save_settings') {
        if (!JnsChecksManager::canMoney()) $err='Not allowed for your admin profile.';
        else {
            $allowedProfiles=array_values(array_unique(array_filter(array_map('intval',explode(',',preg_replace('/[^0-9,]/','',(string)$_POST['allowed_profiles']))))));
            if (!in_array(1,$allowedProfiles,true)) array_unshift($allowedProfiles,1);
            JnsChecksManager::setSetting('JNS_CHECKS_ALLOWED_PROFILES',implode(',',$allowedProfiles));
            $tz=(string)($_POST['timezone']??''); if (in_array($tz,timezone_identifiers_list(),true)) JnsChecksManager::setZbSetting('timezone',$tz);
            JnsChecksManager::setZbSetting('service_model_prefix',substr(trim((string)($_POST['service_model_prefix']??'')),0,32));
            JnsChecksManager::setZbSetting('excluded_order_status_ids',preg_replace('/[^0-9,]/','',(string)($_POST['excluded_order_status_ids']??'')));
            JnsChecksManager::setSetting('JNS_CHECKS_SIGNATURE_ENABLED',!empty($_POST['signature_enabled'])?'1':'0');
            if (!empty($_FILES['signature_file']['name'])) {
                $ext=strtolower(pathinfo($_FILES['signature_file']['name'],PATHINFO_EXTENSION));
                $tmp=(string)($_FILES['signature_file']['tmp_name']??'');
                $info=($tmp!=='' && is_uploaded_file($tmp)) ? @getimagesize($tmp) : false;
                $typeOk=$info!==false && (($ext==='png' && $info[2]===IMAGETYPE_PNG) || (in_array($ext,['jpg','jpeg'],true) && $info[2]===IMAGETYPE_JPEG)) && JnsChecksManager::validSignatureImage($tmp);
                if (($perr=JnsChecksManager::privateDirError())!=='') $err=$perr;
                elseif (!in_array($ext,['png','jpg','jpeg'],true)) $err='Signature must be PNG or JPG.';
                elseif (!$typeOk) $err='That signature image is damaged or is not really a PNG/JPG — it was not saved. Upload a good image.';
                else {
                    $stored=bin2hex(random_bytes(12)).'.'.$ext;
                    $oldSig=JnsChecksManager::setting('JNS_CHECKS_SIGNATURE_FILE','');
                    if (move_uploaded_file($tmp,JnsChecksManager::privateDir('signature').'/'.$stored)) {
                        JnsChecksManager::setSetting('JNS_CHECKS_SIGNATURE_FILE',$stored);
                        if ($oldSig && basename($oldSig)!==$stored) @unlink(JnsChecksManager::privateDir('signature').'/'.basename($oldSig));
                    } else $err='Signature image could not be saved.';
                }
            }
            // account alignment / next check / opening
            $aid=(int)$_POST['account_id'];
            JnsChecksManager::dbQ("UPDATE jns_checks_bank_accounts SET name='".JnsChecksManager::esc(trim((string)($_POST['account_name']??''))?:'Operating')."', bank_name='".JnsChecksManager::esc($_POST['bank_name']??'')."', account_type='".JnsChecksManager::esc(JnsChecksManager::accountType((string)($_POST['account_type']??'bank')))."', opening_date='".(JnsChecksManager::validDate($_POST['opening_date']??'')?$_POST['opening_date']:JnsChecksManager::today())."', align_x=".(int)$_POST['align_x'].", align_y=".(int)$_POST['align_y'].", next_check_number=".max(1,(int)$_POST['next_check_number']).", opening_balance_cents=".JnsChecksManager::cents($_POST['opening_balance']).", account_last4='".JnsChecksManager::esc(substr(preg_replace('/\D/','',(string)$_POST['account_last4']),-4))."' WHERE account_id=$aid");
            // check style + per-style alignment + retention + tax settings
            JnsChecksManager::setZbSetting('check_style',JnsChecksPdf::validStyle($_POST['check_style']??null));
            foreach(array_keys(JnsChecksPdf::styles()) as $st){
                if (isset($_POST['align'][$st]['x'])) JnsChecksManager::setZbSetting('align_'.$st.'_x',(string)(int)$_POST['align'][$st]['x']);
                if (isset($_POST['align'][$st]['y'])) JnsChecksManager::setZbSetting('align_'.$st.'_y',(string)(int)$_POST['align'][$st]['y']);
            }
            if (isset($_POST['retention_months'])) {
                JnsChecksManager::setZbSetting('statement_retention_months',(string)max(0,(int)$_POST['retention_months']));
                JnsChecksManager::setSetting('JNS_CHECKS_STATEMENT_RETENTION_MONTHS',(string)max(0,(int)$_POST['retention_months']));
            }
            foreach(['tax_ss_rate_bp','tax_medicare_rate_bp','tax_medicare_additional_rate_bp','tax_futa_rate_bp','tax_suta_rate_bp','tax_state_rate_bp'] as $k){
                if (isset($_POST[$k]) && $_POST[$k]!=='') JnsChecksManager::setZbSetting($k,(string)(int)round(((float)$_POST[$k])*100));
            }
            foreach(['tax_ss_wage_base_cents','tax_medicare_additional_threshold_cents','tax_futa_wage_base_cents','tax_suta_wage_base_cents','tax_std_deduction_single_cents','tax_std_deduction_married_cents','tax_std_deduction_head_cents'] as $k){
                if (isset($_POST[$k]) && $_POST[$k]!=='') JnsChecksManager::setZbSetting($k,(string)JnsChecksManager::cents($_POST[$k]));
            }
            if (!empty($_POST['tax_federal_brackets_json'])) {
                $bj=json_decode(html_entity_decode(html_entity_decode((string)$_POST['tax_federal_brackets_json'],ENT_QUOTES,'UTF-8'),ENT_QUOTES,'UTF-8'),true);
                if (is_array($bj)) JnsChecksManager::setZbSetting('tax_federal_brackets_json',json_encode($bj));
                else $err='Federal brackets JSON was not valid — brackets unchanged.';
            }
            JnsChecksManager::audit('settings_change','settings',0,['signature'=>!empty($_POST['signature_enabled'])?1:0,'check_style'=>JnsChecksPdf::validStyle($_POST['check_style']??null)]);
            if (!$err) $msg='Settings saved.';
        }
        $view='settings';
    }
    if ($err) $messageStack->add_session($err,'error');
    if ($msg) $messageStack->add_session($msg,'success');
    zen_redirect(zb_url($view, isset($_POST['account_id'])?'account_id='.(int)$_POST['account_id']:''));
}

$accounts=JnsChecksManager::accounts();
$accountId=(int)($_GET['account_id']??($accounts[0]['account_id']??0));
$tabs=['dashboard'=>'Dashboard','bills'=>'Bills','pay'=>'Pay Bills','vendors'=>'Vendors','register'=>'Register','reconcile'=>'Reconcile','reports'=>'Reports','payroll'=>'Payroll','settings'=>'Settings','audit'=>'Audit Log'];
$tabOn=in_array($view,['statement'],true)?'reconcile':(in_array($view,['payroll_run'],true)?'payroll':$view);
?>
<!doctype html><html <?php echo HTML_PARAMS; ?>><head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>.zb-wrap{padding:16px;max-width:1150px}.zb-tabs a{display:inline-block;padding:8px 14px;margin:0 4px 10px 0;background:#17365d;color:#fff;border-radius:999px;text-decoration:none}.zb-tabs a.on{background:#c0392b}.zb-card{border:1px solid #ccc;border-radius:10px;padding:14px;margin:10px 0;background:#fff}.zb-wrap table{width:100%;border-collapse:collapse}.zb-wrap th,.zb-wrap td{padding:7px;border-bottom:1px solid #e5e5e5;text-align:left}.zb-wrap .r{text-align:right}.zb-big{font-size:26px;font-weight:700}.void td{text-decoration:line-through;color:#888}</style>
</head><body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="zb-wrap">
<h1>Zen Books</h1>
<div class="zb-tabs"><?php foreach($tabs as $k=>$label): ?><a class="<?php echo $tabOn===$k?'on':''; ?>" href="<?php echo zb_url($k); ?>"><?php echo $label; ?></a><?php endforeach; ?></div>
<?php if (!JnsChecksManager::canMoney()): ?><div class="zb-card"><strong>Note:</strong> your admin profile can view/enter bills but not print, void, or change settings.</div><?php endif; ?>

<?php if ($view==='dashboard'): $d=JnsChecksManager::dashboard(); $period=in_array($_GET['period']??'',['month','last_month','ytd'],true)?$_GET['period']:'month'; $sp=JnsChecksRecon::storeProfit($period); ?>
<div class="zb-card"><div class="zb-big"><?php echo JnsChecksManager::money($d['open_cents']); ?> owed to vendors</div>
<?php echo $d['open_n']; ?> open bills · <?php echo JnsChecksManager::money($d['due_week_cents']); ?> due within 7 days ·
<?php echo $d['outstanding_n']; ?> outstanding vendor checks (<?php echo JnsChecksManager::money($d['outstanding_cents']); ?>)</div>
<div style="display:flex;gap:14px;flex-wrap:wrap;align-items:flex-start">
<div style="flex:1;min-width:320px">
<?php foreach($accounts as $a): $bs=JnsChecksRecon::bankSummary((int)$a['account_id']); ?>
<div class="zb-card"><h3><?php echo zb_e(JnsChecksManager::accountTypeLabel($a)); ?> — <?php echo zb_e(JnsChecksManager::accountLabel($a)); ?><?php echo $a['account_last4']?' …'.zb_e($a['account_last4']):''; ?></h3>
<table>
<tr><td>Cleared balance (opening + cleared)</td><td class="r"><?php echo JnsChecksManager::money($bs['cleared_balance_cents']); ?></td></tr>
<tr><td>Less outstanding checks (<?php echo $bs['outstanding_checks_n']; ?>)</td><td class="r">−<?php echo JnsChecksManager::money($bs['outstanding_checks_cents']); ?></td></tr>
<?php if ($bs['other_uncleared_out_cents']): ?><tr><td>Less other uncleared withdrawals/fees</td><td class="r">−<?php echo JnsChecksManager::money($bs['other_uncleared_out_cents']); ?></td></tr><?php endif; ?>
<tr><td>Plus deposits in transit</td><td class="r">+<?php echo JnsChecksManager::money($bs['deposits_in_transit_cents']); ?></td></tr>
<tr><td><strong>Available to spend (= register balance)</strong></td><td class="r"><span class="zb-big"><?php echo JnsChecksManager::money($bs['available_cents']); ?></span></td></tr>
</table>
<small><?php if (JnsChecksManager::accountType($a)==='bank'): ?>Next check #<?php echo (int)$a['next_check_number']; ?> · <?php endif; ?><a href="<?php echo zb_url('register','account_id='.(int)$a['account_id']); ?>">Register</a> ·
<a href="<?php echo zb_url('reconcile','account_id='.(int)$a['account_id']); ?>">Reconcile</a></small></div>
<?php endforeach; ?>
<?php if (count($accounts)>1): ?><div class="zb-card"><h3>All accounts total</h3><div class="zb-big"><?php echo JnsChecksManager::money(JnsChecksManager::totalBalance()); ?></div><small>Transfers between accounts net to $0 in this total.</small></div><?php endif; ?>
</div>
<div style="flex:1;min-width:320px">
<div class="zb-card"><h3>Store profit — <?php echo zb_e($sp['label']); ?></h3>
<p><?php foreach(['month'=>'This month','last_month'=>'Last month','ytd'=>'Year to date'] as $pk=>$pl): ?>
<a href="<?php echo zb_url('dashboard','period='.$pk); ?>"<?php echo $period===$pk?' style="font-weight:bold"':''; ?>><?php echo $pl; ?></a> · <?php endforeach; ?></p>
<?php if (!empty($sp['error'])): ?><p><?php echo zb_e($sp['error']); ?></p><?php else: ?>
<table>
<tr><td>Store sales revenue, excl. tax (<?php echo $sp['orders_n']; ?> orders; tax <?php echo JnsChecksManager::money($sp['tax_excluded_cents']); ?> excluded)</td><td class="r"><?php echo JnsChecksManager::money($sp['revenue_cents']); ?></td></tr>
<tr><td><small>&nbsp;&nbsp;of which: merchandise subtotal <?php echo JnsChecksManager::money($sp['subtotal_cents']); ?> · shipping billed <?php echo JnsChecksManager::money($sp['shipping_cents']); ?> · other fees/coupons net <?php echo JnsChecksManager::money($sp['other_fees_cents']); ?></small></td><td></td></tr>
<tr><td>Less product cost (qty × current product cost)</td><td class="r">−<?php echo JnsChecksManager::money($sp['product_cost_cents']); ?></td></tr>
<tr><td><strong>Gross</strong></td><td class="r"><strong><?php echo JnsChecksManager::money($sp['gross_cents']); ?></strong></td></tr>
<tr><td>Less vendor bills/expenses paid in Zen Books (<?php echo $sp['bills_paid_n']; ?> payments)</td><td class="r">−<?php echo JnsChecksManager::money($sp['bills_paid_cents']); ?></td></tr>
<tr><td>Less payroll cost, finalized runs (<?php echo $sp['payroll_runs_n']; ?> runs, gross + employer taxes)</td><td class="r">−<?php echo JnsChecksManager::money($sp['payroll_cost_cents']); ?></td></tr>
<tr><td><strong>Net store profit</strong></td><td class="r"><span class="zb-big"><?php echo JnsChecksManager::money($sp['net_store_profit_cents']); ?></span></td></tr>
</table>
<p><small><strong>Labor is separate:</strong> service labor profit goes to the people who did the work (the business keeps only its markup) and is
<strong>never</strong> combined into store profit. Orders do not reliably split labor from materials
(service lines matching the optional configured model prefix this period: <?php echo $sp['inst_model_lines_n']; ?> lines, <?php echo JnsChecksManager::money($sp['inst_model_revenue_cents']); ?>,
which mixes service labor with other charges), so no labor amount is guessed out above — if service jobs were billed
through orders this period, treat net store profit as including that billing until your accountant splits it.</small></p>
<p><small>Cost coverage: <?php echo $sp['lines_with_cost_n']; ?> of <?php echo $sp['lines_n']; ?> order lines have a product cost
(orders store no cost, so today's cost is used). Lines without cost count as $0 cost, which flatters profit.
Bills paid can include inventory already counted in product cost, which understates profit — read the components, not just the bottom line.
Cancelled/refunded/quote orders excluded. Read-only: nothing in orders is changed.</small></p>
<?php endif; ?>
</div>
</div>
<div style="flex:1;min-width:320px">
<?php $tr=JnsChecksRecon::taxReserve(); ?>
<div class="zb-card"><h3>Tax reserve — set aside, do not spend</h3>
<table>
<tr><td>Sales tax collected this week (Mon <?php echo zb_e($tr['week_start']); ?>, <?php echo $tr['week_orders_n']; ?> orders)</td><td class="r"><?php echo JnsChecksManager::money($tr['week_cents']); ?></td></tr>
<tr><td>Sales tax collected last week (<?php echo $tr['last_week_orders_n']; ?> orders)</td><td class="r"><?php echo JnsChecksManager::money($tr['last_week_cents']); ?></td></tr>
<tr><td>Sales tax collected this month (<?php echo $tr['month_orders_n']; ?> orders)</td><td class="r"><?php echo JnsChecksManager::money($tr['month_cents']); ?></td></tr>
<tr><td>Less tax transfers/payments recorded this month (<?php echo $tr['month_recorded_n']; ?>)</td><td class="r">−<?php echo JnsChecksManager::money($tr['month_recorded_cents']); ?></td></tr>
<tr><td><strong>Amount to set aside / transfer now</strong></td><td class="r"><span class="zb-big"><?php echo JnsChecksManager::money($tr['to_transfer_cents']); ?></span></td></tr>
</table>
<p><small>At the end of the week, transfer the tax money over so it is not spent, then record it on the
<a href="<?php echo zb_url('register'); ?>">Register</a> as <strong>Tax transfer</strong> (set aside) or <strong>Tax payment</strong> (paid to the state).
Recording it lowers the amount above. Cancelled/refunded/quote orders excluded.</small></p>
</div>
</div>
</div>

<?php $due=JnsChecksManager::dueTracker(); if($due): ?>
<div class="zb-card"><h3>Due-date tracker — soonest first</h3>
<table><tr><th>Vendor</th><th>Invoice</th><th>Terms</th><th>Due</th><th>Days left</th><th class="r">Balance</th></tr>
<?php foreach(array_slice($due,0,15) as $b): $dl=$b['days_left']; ?>
<tr<?php echo $dl!==null && $dl<0?' style="background:#ffe9e9"':($dl!==null && $dl<=7?' style="background:#fff4d6"':''); ?>>
<td><?php echo zb_e($b['vendor_name']); ?></td><td><?php echo zb_e($b['invoice_number']); ?></td>
<td><?php echo JnsChecksManager::termsLabel($b['default_terms_days']??30); ?></td><td><?php echo zb_e($b['due_date']); ?></td>
<td><strong><?php echo zb_e($b['due_label']); ?></strong></td>
<td class="r"><?php echo JnsChecksManager::money((int)$b['balance_cents']); ?></td></tr><?php endforeach; ?>
</table><small>Red = overdue, yellow = due within 7 days. Due date is set from vendor terms when the bill is entered (Net 90 = 90 days).</small></div>
<?php endif; ?>

<?php elseif ($view==='vendors'): ?>
<?php
function zb_terms_select($cur=30){ $cur=(int)$cur; $opts=[0=>'COD',15=>'Net 15',30=>'Net 30',60=>'Net 60',90=>'Net 90'];
  $h='<select name="terms_select">';
  foreach($opts as $v=>$l) $h.='<option value="'.$v.'"'.($cur===$v?' selected':'').'>'.$l.'</option>';
  $h.='<option value="custom"'.(!isset($opts[$cur])?' selected':'').'>Custom…</option></select> ';
  $h.='<input name="terms_custom_days" size="4" value="'.(!isset($opts[$cur])?$cur:'').'" placeholder="days">';
  return $h; }
?>
<div class="zb-card"><h2>Add vendor or contractor</h2><p><small><strong>Vendor</strong> = materials/supplies company. <strong>Contractor</strong> = person/crew doing work for your business — paid through Bills / Pay Bills and tracked for 1099, not W-2 payroll.</small></p>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="add_vendor">
<p>Type <select name="payee_type"><option value="vendor">Vendor</option><option value="contractor">Contractor (services)</option></select> Name* <input name="name" required size="35"> Remit/payee name <input name="remit_name" size="35"> Our account # with vendor <input name="account_number"></p>
<p>Address <input name="address1" size="40"> City <input name="city"> State <input name="state" size="4"> ZIP <input name="postcode" size="10"></p>
<p>Phone <input name="phone"> Email <input name="email"> Terms <?php echo zb_terms_select(30); ?> Credit limit $ <input name="credit_limit" size="10" placeholder="0 = none set"> Category <input name="default_category">
<label><input type="checkbox" name="is_1099" value="1"> 1099 vendor</label></p>
<button type="submit">Add Vendor / Contractor</button></form></div>
<div class="zb-card"><p><small>Cleaning up the list: <strong>Remove</strong> takes a vendor/contractor off every pick list. One with bill/payment history is deactivated (history and 1099 totals kept, can be reactivated below); one with no history is deleted. A vendor with open bills cannot be removed until those bills are paid or voided.</small></p>
<table><tr><th>Name</th><th>Type</th><th>Account #</th><th>Terms</th><th class="r">Credit limit</th><th class="r">Open balance</th><th class="r">Credit left</th><th></th></tr>
<?php foreach(JnsChecksManager::vendors() as $v): $lim=(int)($v['credit_limit_cents']??0); $open=(int)$v['open_cents']; $warn=JnsChecksManager::creditWarning($v,$open); ?>
<tr<?php echo $lim>0 && $open>$lim?' style="background:#ffe9e9"':''; ?>><td><?php echo zb_e($v['name']); ?><?php echo $warn?'<br><small><strong>'.zb_e($warn).'</strong></small>':''; ?></td><td><?php echo JnsChecksManager::payeeTypeLabel($v['payee_type']??'vendor'); ?><?php echo !empty($v['is_1099'])?' (1099)':''; ?></td><td><?php echo zb_e($v['account_number']); ?></td><td><?php echo JnsChecksManager::termsLabel($v['default_terms_days']); ?></td>
<td class="r"><?php echo $lim>0?JnsChecksManager::money($lim):'—'; ?></td><td class="r"><?php echo JnsChecksManager::money($open); ?></td>
<td class="r"><?php echo $lim>0?JnsChecksManager::money($lim-$open):'—'; ?></td>
<td><details><summary>Edit</summary>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="edit_vendor"><input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>">
<p>Type <select name="payee_type"><option value="vendor" <?php echo JnsChecksManager::payeeType($v['payee_type']??'vendor')==='vendor'?'selected':''; ?>>Vendor</option><option value="contractor" <?php echo JnsChecksManager::payeeType($v['payee_type']??'vendor')==='contractor'?'selected':''; ?>>Contractor (services)</option></select> Name* <input name="name" required size="30" value="<?php echo zb_e($v['name']); ?>"> Remit name <input name="remit_name" size="30" value="<?php echo zb_e($v['remit_name']); ?>"> Account # <input name="account_number" value="<?php echo zb_e($v['account_number']); ?>"></p>
<p>Address <input name="address1" size="35" value="<?php echo zb_e($v['address1']); ?>"> City <input name="city" value="<?php echo zb_e($v['city']); ?>"> State <input name="state" size="4" value="<?php echo zb_e($v['state']); ?>"> ZIP <input name="postcode" size="10" value="<?php echo zb_e($v['postcode']); ?>"></p>
<p>Phone <input name="phone" value="<?php echo zb_e($v['phone']); ?>"> Email <input name="email" value="<?php echo zb_e($v['email']); ?>">
Terms <?php echo zb_terms_select($v['default_terms_days']); ?> Credit limit $ <input name="credit_limit" size="10" value="<?php echo $lim>0?number_format($lim/100,2,'.',''):''; ?>" placeholder="0 = none set">
Category <input name="default_category" value="<?php echo zb_e($v['default_category']); ?>">
<label><input type="checkbox" name="is_1099" value="1" <?php echo !empty($v['is_1099'])?'checked':''; ?>> 1099</label></p>
<button type="submit">Save</button></form></details>
<?php $zbHist=((int)($v['bills_n']??0)+(int)($v['payments_n']??0))>0; $zbConfirm=$open!==0
  ? 'Remove '.($v['name']??'').'? It still has an open balance of '.JnsChecksManager::money($open).' — removal will be blocked until those bills are paid or voided.'
  : ($zbHist
    ? 'Remove '.($v['name']??'').' from the list? It has bill/payment history, so it will be deactivated (hidden from pick lists) and its history kept. You can reactivate it below.'
    : 'Delete '.($v['name']??'').'? It has no bills or payments, so it will be deleted permanently.'); ?>
<form method="post" style="display:inline" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode($zbConfirm),ENT_QUOTES,'UTF-8'); ?>)"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="remove_vendor"><input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>"><button type="submit" title="Remove from the vendor list"><?php echo $zbHist?'Remove':'Delete'; ?></button></form>
</td></tr><?php endforeach; ?>
</table>
<?php $zbInactive=JnsChecksManager::inactiveVendors(); if ($zbInactive): ?>
<h3>Removed vendors (<?php echo count($zbInactive); ?>)</h3>
<p><small>These are off every pick list. History, reports and 1099 totals still include them. Reactivate to use one again<?php echo ' — or Delete permanently if it has no bills or payments'; ?>.</small></p>
<table><tr><th>Name</th><th>Type</th><th class="r">Bills</th><th class="r">Payments</th><th></th></tr>
<?php foreach($zbInactive as $v): $zbHist=((int)$v['bills_n']+(int)$v['payments_n'])>0; ?>
<tr><td><?php echo zb_e($v['name']); ?></td><td><?php echo JnsChecksManager::payeeTypeLabel($v['payee_type']??'vendor'); ?><?php echo !empty($v['is_1099'])?' (1099)':''; ?></td><td class="r"><?php echo (int)$v['bills_n']; ?></td><td class="r"><?php echo (int)$v['payments_n']; ?></td>
<td><form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="reactivate_vendor"><input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>"><button type="submit">Reactivate</button></form>
<?php if (!$zbHist): ?><form method="post" style="display:inline" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode('Delete '.($v['name']??'').' permanently? It has no bills or payments.'),ENT_QUOTES,'UTF-8'); ?>)"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="remove_vendor"><input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>"><button type="submit">Delete permanently</button></form><?php endif; ?>
</td></tr><?php endforeach; ?>
</table>
<?php endif; ?>
</div>

<?php elseif ($view==='bills'): ?>
<div class="zb-card"><h2>Enter a bill</h2>
<form method="post" enctype="multipart/form-data"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="add_bill">
<p>Payee <select name="vendor_id" required><option value="">— pick —</option>
<optgroup label="Vendors"><?php foreach(JnsChecksManager::vendors('vendor') as $v): ?><option value="<?php echo (int)$v['vendor_id']; ?>" <?php echo (int)($_GET['vendor_id']??0)===(int)$v['vendor_id']?'selected':''; ?>><?php echo zb_e($v['name']); ?></option><?php endforeach; ?></optgroup>
<optgroup label="Contractors (services)"><?php foreach(JnsChecksManager::vendors('contractor') as $v): ?><option value="<?php echo (int)$v['vendor_id']; ?>" <?php echo (int)($_GET['vendor_id']??0)===(int)$v['vendor_id']?'selected':''; ?>><?php echo zb_e($v['name']); ?></option><?php endforeach; ?></optgroup></select>
Invoice #* <input name="invoice_number" required> Amount $ <input name="amount" required placeholder="0.00"> <small>(negative = credit memo)</small></p>
<p>Bill date <input type="date" name="bill_date" value="<?php echo JnsChecksManager::today(); ?>"> Due date <input type="date" name="due_date"> <small>(blank = vendor terms)</small>
Memo <input name="memo" size="30"> Category <input name="category" placeholder="Materials / Freight / Rent"></p>
<p>Attach bill PDF/photo/email <input type="file" name="bill_file" accept=".pdf,.jpg,.jpeg,.png,.eml,.msg"></p>
<button type="submit">Enter Bill</button></form></div>
<div class="zb-card"><table><tr><th>Payee</th><th>Invoice</th><th>Due</th><th>Days left</th><th>Status</th><th class="r">Amount</th><th class="r">Balance</th><th>File</th></tr>
<?php foreach(JnsChecksManager::bills() as $b): ?><tr><td><?php echo zb_e($b['vendor_name']); ?></td><td><?php echo zb_e($b['invoice_number']); ?></td><td><?php echo zb_e($b['due_date']); ?></td><td><?php echo in_array($b['status'],['open','partial'],true)?'<strong>'.zb_e(JnsChecksManager::dueLabel($b['due_date'])).'</strong>':''; ?></td><td><?php echo zb_e($b['status']); ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$b['amount_cents']); ?></td><td class="r"><?php echo JnsChecksManager::money((int)$b['balance_cents']); ?></td>
<td><?php foreach(JnsChecksManager::billFiles((int)$b['bill_id']) as $f): ?><a target="_blank" href="<?php echo zb_url('bill_file','file_id='.(int)$f['file_id']); ?>"><?php echo zb_e($f['original_filename']); ?></a> <?php endforeach; ?></td></tr><?php endforeach; ?>
</table></div>

<?php elseif ($view==='pay'): $open=JnsChecksManager::openBills(); $runToken=bin2hex(random_bytes(8)); ?>
<div class="zb-card"><h2>Pay bills — one check per vendor</h2>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="run_token" value="<?php echo $runToken; ?>">
<p>Pay from account <select name="account_id"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>"><?php echo zb_e(JnsChecksManager::accountLabel($a).' ('.JnsChecksManager::accountTypeLabel($a).')'); ?></option><?php endforeach; ?></select>
Check date <input type="date" name="payment_date" value="<?php echo JnsChecksManager::today(); ?>">
Starting check # <input name="start_check" value="<?php echo (int)($accounts[0]['next_check_number']??1001); ?>" size="8">
Check style <select name="check_style"><?php foreach(JnsChecksPdf::styles() as $sk=>$sl): ?><option value="<?php echo $sk; ?>" <?php echo JnsChecksPdf::defaultStyle()===$sk?'selected':''; ?>><?php echo zb_e($sl); ?></option><?php endforeach; ?></select>
Method <select name="method" id="zb-method"><option value="check">Check (print)</option><option value="paypal">PayPal</option><option value="ach">ACH</option><option value="card">Card</option><option value="cash">Cash</option><option value="other">Other</option></select></p>
<?php $seenV=[]; foreach($open as $b){ $vid=(int)$b['vendor_id']; if(isset($seenV[$vid])) continue; $seenV[$vid]=1; $warn=JnsChecksManager::creditWarning(['vendor_id'=>$vid,'name'=>$b['vendor_name'],'credit_limit_cents'=>$b['credit_limit_cents']??0]); if($warn) echo '<p style="background:#ffe9e9;padding:8px"><strong>'.zb_e($warn).'</strong></p>'; } ?>
<table><tr><th>Vendor</th><th>Invoice</th><th>Due</th><th class="r">Balance</th><th>Pay in full</th><th>Pay $</th><th>Discount $</th></tr>
<?php foreach($open as $b): ?><tr><td><?php echo zb_e($b['vendor_name']); ?></td><td><?php echo zb_e($b['invoice_number']); ?></td><td><?php echo zb_e($b['due_date']); ?><br><small><strong><?php echo zb_e(JnsChecksManager::dueLabel($b['due_date'])); ?></strong></small></td>
<td class="r"><?php echo JnsChecksManager::money((int)$b['balance_cents']); ?></td>
<td><label><input type="checkbox" class="zb-pay-full" data-target="zb-pay-<?php echo (int)$b['bill_id']; ?>" data-amount="<?php echo number_format(((int)$b['balance_cents'])/100,2,'.',''); ?>" onchange="zbToggleFull(this)"> Pay in full</label></td>
<td><input class="zb-pay-amt" id="zb-pay-<?php echo (int)$b['bill_id']; ?>" name="pay[<?php echo (int)$b['bill_id']; ?>]" size="10" placeholder="0.00"></td>
<td><input name="discount[<?php echo (int)$b['bill_id']; ?>]" size="8" placeholder="0.00"></td></tr><?php endforeach; ?>
</table>
<p><small>Tick <strong>Pay in full</strong> next to a bill (or type a Pay $ amount). Leave Pay blank to skip a bill. Pay less than the balance for a partial payment. Credits (negative balance) reduce the vendor's check.</small></p>
<script>
function zbToggleFull(cb){var i=document.getElementById(cb.dataset.target);if(i){i.value=cb.checked?cb.dataset.amount:'';}}
function zbRequirePay(){var ok=false;document.querySelectorAll('.zb-pay-amt').forEach(function(i){if(parseFloat(i.value)!==0&&!isNaN(parseFloat(i.value)))ok=true;});
if(!ok){alert('Tick "Pay in full" next to a bill — or type a Pay $ amount — first.\n\nNothing was recorded.');return false;}return true;}
function zbRequirePreview(){if(!zbRequirePay())return false;var m=document.getElementById('zb-method');
if(m&&m.value!=='check'){alert('Preview is for printed checks — pick Method: Check (print) first, or just Record the ACH/card/cash payment instead.');return false;}return true;}
</script>
<button type="submit" name="zb_action" value="pay_preview" formtarget="_blank" onclick="return zbRequirePreview()">Preview check (no record)</button> <button type="submit" name="zb_action" value="pay_run" onclick="return zbRequirePay()">Record &amp; Print Checks</button> <small>Tick Pay in full first, then Preview opens a watermarked PDF in a new tab — no check number used, nothing recorded, bills stay open. Record &amp; Print is the real thing.</small></form></div>

<?php elseif ($view==='printed'): $ids=array_filter(array_map('intval',explode(',',(string)($_GET['ids']??'')))); ?>
<div class="zb-card"><h2>Checks recorded</h2>
<?php foreach(JnsChecksManager::payments($ids) as $p): ?><p>Check #<?php echo zb_e($p['check_number']); ?> — <?php echo zb_e($p['remit_name']?:$p['vendor_name']); ?> — <strong><?php echo JnsChecksManager::money((int)$p['amount_cents']); ?></strong> (<?php echo zb_e($p['status']); ?>)</p><?php endforeach; ?>
<form method="get" target="_blank" style="display:inline"><input type="hidden" name="cmd" value="jns_checks"><input type="hidden" name="view" value="check_pdf"><input type="hidden" name="ids" value="<?php echo implode(',',$ids); ?>">
Check style <select name="style"><?php foreach(JnsChecksPdf::styles() as $sk=>$sl): ?><option value="<?php echo $sk; ?>" <?php echo JnsChecksPdf::validStyle($_GET['style']??null)===$sk?'selected':''; ?>><?php echo zb_e($sl); ?></option><?php endforeach; ?></select>
<button><strong>Open check PDF</strong></button></form> — load voucher stock, print at <strong>100% / Actual size</strong> (never Fit to page).</p>
<p>Did they print OK? <strong>Printer jam / PDF lost but the check stock is still good?</strong> Open the check PDF again above — same check numbers, nothing new recorded. <strong>Check stock ruined (misprint on the check itself)?</strong> Do not reprint that number: go to the Register and use <strong>Void &amp; reissue (new #)</strong> — the bad number stays burned and a new number is issued.</p>
<p><a href="<?php echo zb_url('register'); ?>">Go to Register</a></p></div>

<?php elseif ($view==='register'): ?>
<div class="zb-card"><form method="get"><input type="hidden" name="cmd" value="jns_checks"><input type="hidden" name="view" value="register">
<label>Account <select name="account_id" onchange="this.form.submit()"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>" <?php echo $accountId===(int)$a['account_id']?'selected':''; ?>><?php echo zb_e(JnsChecksManager::accountLabel($a).' ('.JnsChecksManager::accountTypeLabel($a).')'); ?> — <?php echo JnsChecksManager::money(JnsChecksManager::balance((int)$a['account_id'])); ?></option><?php endforeach; ?></select></label>
<button>Show account</button> Balance: <strong><?php echo JnsChecksManager::money(JnsChecksManager::balance($accountId)); ?></strong>
<?php if (count($accounts)>1): ?> · All accounts: <strong><?php echo JnsChecksManager::money(JnsChecksManager::totalBalance()); ?></strong><?php endif; ?>
<br><small>Pick an account above and its register shows right away. Transfers between accounts net to $0 — they are not new income.</small></form></div>

<?php if (count($accounts)>1 && JnsChecksManager::canMoney()): ?>
<div class="zb-card"><h3>Transfer between accounts</h3>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="account_transfer">
<input type="hidden" name="transfer_token" value="<?php echo bin2hex(random_bytes(8)); ?>">
Date <input type="date" name="entry_date" value="<?php echo JnsChecksManager::today(); ?>">
From <select name="from_account_id"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>" <?php echo JnsChecksManager::accountType($a)==='paypal'?'selected':''; ?>><?php echo zb_e(JnsChecksManager::accountLabel($a)); ?> — <?php echo JnsChecksManager::money(JnsChecksManager::balance((int)$a['account_id'])); ?></option><?php endforeach; ?></select>
To <select name="to_account_id"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>" <?php echo $accountId===(int)$a['account_id'] && JnsChecksManager::accountType($a)!=='paypal'?'selected':''; ?>><?php echo zb_e(JnsChecksManager::accountLabel($a)); ?> — <?php echo JnsChecksManager::money(JnsChecksManager::balance((int)$a['account_id'])); ?></option><?php endforeach; ?></select>
Amount $ <input name="amount" required size="10"> Memo <input name="memo" placeholder="PayPal weekly transfer">
<button>Record transfer</button></form>
<small>Use this when PayPal money moves to the bank: it comes out of PayPal and into the bank in one step. Do not also add it as a bank deposit, or it counts twice.</small></div>
<?php endif; ?>

<?php $sug=JnsChecksManager::depositSuggestions(14,$accountId); if($sug): ?>
<div class="zb-card"><h3>Suggested deposits from store/POS sales — confirm before posting</h3>
<table><tr><th>Date</th><th>Orders</th><th class="r">Sales total</th><th>Deposit $</th><th></th></tr>
<?php foreach($sug as $s): ?><tr><td><?php echo zb_e($s['date']); ?></td><td><?php echo $s['orders']; ?></td><td class="r"><?php echo JnsChecksManager::money($s['cents']); ?></td>
<td><form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="confirm_deposit">
<input type="hidden" name="account_id" value="<?php echo $accountId; ?>"><input type="hidden" name="entry_date" value="<?php echo zb_e($s['date']); ?>"><input type="hidden" name="ref" value="<?php echo zb_e($s['ref']); ?>">
<input name="amount" value="<?php echo number_format($s['cents']/100,2,'.',''); ?>" size="10"> <button>Confirm deposit</button></form></td><td></td></tr><?php endforeach; ?>
</table><small>Adjust the amount to the actual deposit (card/PayPal fees, cash float) before confirming. PayPal-paid orders only suggest into the PayPal account, and bank suggestions exclude PayPal orders, so the same sale is not counted twice. Nothing posts until you confirm.</small></div><?php endif; ?>

<div class="zb-card"><h3>Add deposit / fee / withdrawal / tax</h3>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="register_add"><input type="hidden" name="account_id" value="<?php echo $accountId; ?>">
Date <input type="date" name="entry_date" value="<?php echo JnsChecksManager::today(); ?>">
Type <select name="type"><option value="deposit">Deposit</option><option value="fee">Bank fee</option><option value="withdrawal">Withdrawal / debit</option><option value="interest">Interest</option><option value="adjustment">Adjustment</option><option value="tax_transfer">Tax transfer (set aside)</option><option value="tax_payment">Tax payment</option></select>
Payee/source <input name="payee"> Amount $ <input name="amount" required size="10"> Memo <input name="memo">
<button>Add</button></form></div>

<div class="zb-card"><table><tr><th>Date</th><th>Type / Check #</th><th>Payee</th><th>Memo</th><th class="r">Amount</th><th class="r">Balance</th><th>Status</th><th></th></tr>
<?php foreach(JnsChecksManager::register($accountId) as $r): ?>
<tr class="<?php echo $r['status']==='void'?'void':''; ?>"><td><?php echo zb_e($r['entry_date']); ?></td>
<td><?php echo zb_e($r['type']); ?><?php echo $r['check_number']?' #'.(int)$r['check_number']:''; ?></td>
<td><?php echo zb_e($r['payee_or_source']); ?></td><td><?php echo zb_e($r['memo']); ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$r['amount_cents']); ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$r['balance_cents']); ?></td><td><?php echo zb_e($r['status']); ?></td>
<td><?php if($r['payment_id'] && $r['check_number'] && $r['status']!=='void' && JnsChecksManager::canMoney()): ?><a target="_blank" href="<?php echo zb_url('check_pdf','ids='.(int)$r['payment_id']); ?>" title="Same check number — for a printer jam or lost PDF when the check stock is still good">Reprint PDF (same #)</a> <?php endif; ?>
<?php if($r['payment_id'] && $r['status']!=='void' && JnsChecksManager::canMoney()): ?>
<form method="post" style="display:inline" onsubmit="return confirm('Void this check? Bills reopen, number stays burned.');"><?php echo $tokenField; ?>
<input type="hidden" name="zb_action" value="void_payment"><input type="hidden" name="payment_id" value="<?php echo (int)$r['payment_id']; ?>">
<input name="reason" placeholder="void reason" required size="12"><button>Void</button></form>
<?php if($r['check_number']): ?><form method="post" style="display:inline" onsubmit="return confirm('Void this number and reissue with a NEW check number? Use this when the check stock itself was ruined. If the stock is still good, cancel and use Reprint PDF (same #).');"><?php echo $tokenField; ?>
<input type="hidden" name="zb_action" value="reissue_payment"><input type="hidden" name="payment_id" value="<?php echo (int)$r['payment_id']; ?>">
<input type="hidden" name="reason" value="Misprint — void & reissue"><button>Void &amp; reissue (new #)</button></form><?php endif; ?>
<?php endif; ?></td></tr><?php endforeach; ?>
</table></div>

<?php elseif ($view==='reconcile'): ?>
<?php if (!JnsChecksManager::canMoney()): ?><div class="zb-card">Reconciliation is restricted to allowed admin profiles.</div>
<?php else: $recon=JnsChecksRecon::inProgress($accountId); $out=JnsChecksRecon::outstanding($accountId); ?>
<div class="zb-card"><form method="get"><input type="hidden" name="cmd" value="jns_checks"><input type="hidden" name="view" value="reconcile">
<label>Account <select name="account_id" onchange="this.form.submit()"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>" <?php echo $accountId===(int)$a['account_id']?'selected':''; ?>><?php echo zb_e(JnsChecksManager::accountLabel($a).' ('.JnsChecksManager::accountTypeLabel($a).')'); ?> — <?php echo JnsChecksManager::money(JnsChecksManager::balance((int)$a['account_id'])); ?></option><?php endforeach; ?></select></label>
<button>Show account</button> Balance: <strong><?php echo JnsChecksManager::money(JnsChecksManager::balance($accountId)); ?></strong></form></div>

<?php if (!$recon): ?>
<div class="zb-card"><h2>Begin reconciliation</h2>
<p>Beginning balance (last balanced statement, or opening balance): <strong><?php echo JnsChecksManager::money(JnsChecksRecon::priorEnding($accountId)); ?></strong></p>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="recon_begin"><input type="hidden" name="account_id" value="<?php echo $accountId; ?>">
<p>Statement ending date <input type="date" name="statement_date" required value="<?php echo JnsChecksManager::today(); ?>">
Statement ending balance $ <input name="ending_balance" required placeholder="0.00">
Notes <input name="notes" size="30"> <button>Begin</button></p>
<small>Or upload the statement below first — OFX/QFX carries the ending balance for you.</small></form></div>
<?php else: $cands=JnsChecksRecon::candidates((int)$recon['reconciliation_id']); $diff=JnsChecksRecon::difference((int)$recon['reconciliation_id']); ?>
<div class="zb-card"><h2>Reconciliation in progress<?php echo $recon['status']==='reopened'?' (reopened)':''; ?></h2>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="recon_header"><input type="hidden" name="account_id" value="<?php echo $accountId; ?>"><input type="hidden" name="recon_id" value="<?php echo (int)$recon['reconciliation_id']; ?>">
Statement date <input type="date" name="statement_date" value="<?php echo zb_e($recon['statement_date']); ?>">
Ending balance $ <input name="ending_balance" value="<?php echo number_format(((int)$recon['statement_ending_balance_cents'])/100,2,'.',''); ?>">
Notes <input name="notes" value="<?php echo zb_e($recon['notes']); ?>" size="25"> <button>Save header</button></form>
<p>Beginning balance <strong><?php echo JnsChecksManager::money((int)$recon['beginning_balance_cents']); ?></strong> ·
Statement ending <strong><?php echo JnsChecksManager::money((int)$recon['statement_ending_balance_cents']); ?></strong> ·
Difference <span class="zb-big" id="zb-diff"><?php echo JnsChecksManager::money($diff); ?></span>
<small>(must be exactly $0.00 to finalize)</small></p>
<?php if ($recon['reopen_reason']): ?><p><small>Reopen reason: <?php echo zb_e($recon['reopen_reason']); ?></small></p><?php endif; ?>
<form method="post" id="zb-recon-form"><?php echo $tokenField; ?><input type="hidden" name="account_id" value="<?php echo $accountId; ?>"><input type="hidden" name="recon_id" value="<?php echo (int)$recon['reconciliation_id']; ?>">
<table><tr><th>Cleared?</th><th>Date</th><th>Type / Check #</th><th>Payee</th><th>Memo</th><th class="r">Amount</th></tr>
<?php foreach($cands as $e): $ticked=(int)($e['reconciliation_id']??0)===(int)$recon['reconciliation_id']; ?>
<tr><td><input type="checkbox" class="zb-tick" name="tick[]" value="<?php echo (int)$e['entry_id']; ?>" data-amt="<?php echo (int)$e['amount_cents']; ?>" <?php echo $ticked?'checked':''; ?>></td>
<td><?php echo zb_e($e['entry_date']); ?></td><td><?php echo zb_e($e['type']); ?><?php echo $e['check_number']?' #'.(int)$e['check_number']:''; ?></td>
<td><?php echo zb_e($e['payee_or_source']); ?></td><td><?php echo zb_e($e['memo']); ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$e['amount_cents']); ?></td></tr><?php endforeach; ?>
<?php if (!$cands): ?><tr><td colspan="6">No uncleared register entries on or before the statement date.</td></tr><?php endif; ?>
</table>
<p><button name="zb_action" value="recon_save">Save &amp; resume later</button>
<button name="zb_action" value="recon_finalize" id="zb-finalize" <?php echo $diff!==0?'disabled':''; ?> onclick="return confirm('Finalize? Cleared items lock.');">Finalize (difference $0.00)</button></p>
<small>Difference not zero? Common causes: a bank fee or interest not in the register (add it on the Register tab or from the statement review), an amount typed wrong, a duplicate entry, or a deposit/check that cleared next month (leave it unticked — it stays outstanding).</small>
</form>
<script>
(function(){var begin=<?php echo (int)$recon['beginning_balance_cents']; ?>,ending=<?php echo (int)$recon['statement_ending_balance_cents']; ?>;
function fmt(c){var s=c<0?'-$':'$';c=Math.abs(c);return s+(c/100).toFixed(2);}
function upd(){var sum=0;document.querySelectorAll('.zb-tick:checked').forEach(function(b){sum+=parseInt(b.dataset.amt,10);});
var d=ending-(begin+sum);document.getElementById('zb-diff').textContent=fmt(d);
document.getElementById('zb-finalize').disabled=(d!==0);}
document.querySelectorAll('.zb-tick').forEach(function(b){b.addEventListener('change',upd);});upd();})();
</script></div>
<?php endif; ?>

<div class="zb-card"><h3>Upload bank statement (CSV / OFX / QFX / PDF)</h3>
<form method="post" enctype="multipart/form-data"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="statement_upload"><input type="hidden" name="account_id" value="<?php echo $accountId; ?>">
<input type="file" name="statement_file" accept=".csv,.ofx,.qfx,.pdf" required> <button>Upload statement</button>
<small>Download from your bank's online banking (the same kind of file you would upload to QuickBooks). CSV asks which columns are which the first time, then remembers. PDF is stored for records only, not parsed. Files are stored in a private folder outside the web root when the host layout allows it; Zen Books refuses uploads if that folder would be web-accessible. Downloads are audited.</small></form>
<table><tr><th>#</th><th>File</th><th>Type</th><th>Period</th><th class="r">Ending</th><th>Lines</th><th>Status</th><th></th></tr>
<?php foreach(JnsChecksRecon::statementFiles($accountId) as $f): ?>
<tr><td><?php echo (int)$f['file_id']; ?></td><td><?php echo zb_e($f['original_filename']); ?><br><small><?php echo zb_e($f['notes']); ?></small></td>
<td><?php echo zb_e(strtoupper($f['file_type'])); ?><?php echo $f['file_type']==='pdf'?' (stored only)':''; ?></td>
<td><?php echo zb_e(trim(($f['period_start']??'').' to '.($f['period_end']??''))); ?></td>
<td class="r"><?php echo $f['ending_balance_cents']!==null?JnsChecksManager::money((int)$f['ending_balance_cents']):'—'; ?></td>
<td><?php echo (int)$f['line_count']; ?></td><td><?php echo zb_e($f['status']); ?></td>
<td><?php if ($f['status']!=='deleted'): ?>
<a href="<?php echo zb_url('statement','file_id='.(int)$f['file_id'].'&account_id='.$accountId); ?>">Review</a> ·
<a href="<?php echo zb_url('statement_file','file_id='.(int)$f['file_id']); ?>">Download</a>
<form method="post" style="display:inline" onsubmit="return confirm('Delete this statement file and its parsed lines?');"><?php echo $tokenField; ?>
<input type="hidden" name="zb_action" value="statement_delete"><input type="hidden" name="account_id" value="<?php echo $accountId; ?>"><input type="hidden" name="file_id" value="<?php echo (int)$f['file_id']; ?>">
<button>Delete</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</table>
<form method="post" onsubmit="return confirm('Purge statements older than the retention setting?');"><?php echo $tokenField; ?>
<input type="hidden" name="zb_action" value="statement_purge"><input type="hidden" name="account_id" value="<?php echo $accountId; ?>">
<button>Purge statements past retention (<?php echo (int)JnsChecksManager::zbSetting('statement_retention_months','24'); ?> months)</button></form></div>

<div class="zb-card"><h3>Outstanding (not cleared yet)</h3>
<p><strong>Outstanding checks</strong></p>
<table><tr><th>Date</th><th>Check #</th><th>Payee</th><th>Age</th><th class="r">Amount</th></tr>
<?php foreach($out['checks'] as $e): ?><tr<?php echo (int)$e['age_days']>60?' style="background:#ffe9e9"':''; ?>><td><?php echo zb_e($e['entry_date']); ?></td><td><?php echo (int)$e['check_number']; ?></td><td><?php echo zb_e($e['payee_or_source']); ?></td><td><?php echo (int)$e['age_days']; ?>d<?php echo (int)$e['age_days']>60?' — over 60 days':''; ?></td><td class="r"><?php echo JnsChecksManager::money(abs((int)$e['amount_cents'])); ?></td></tr><?php endforeach; ?>
<?php if (!$out['checks']): ?><tr><td colspan="5">None.</td></tr><?php endif; ?></table>
<p><strong>Deposits in transit / other uncleared</strong></p>
<table><tr><th>Date</th><th>Type</th><th>Source</th><th>Age</th><th class="r">Amount</th></tr>
<?php foreach(array_merge($out['deposits'],$out['other']) as $e): ?><tr><td><?php echo zb_e($e['entry_date']); ?></td><td><?php echo zb_e($e['type']); ?></td><td><?php echo zb_e($e['payee_or_source']); ?></td><td><?php echo (int)$e['age_days']; ?>d</td><td class="r"><?php echo JnsChecksManager::money((int)$e['amount_cents']); ?></td></tr><?php endforeach; ?>
<?php if (!$out['deposits'] && !$out['other']): ?><tr><td colspan="5">None.</td></tr><?php endif; ?></table></div>

<div class="zb-card"><h3>Reconciliation history</h3>
<table><tr><th>Statement date</th><th class="r">Ending</th><th class="r">Beginning</th><th class="r">Outstanding checks</th><th class="r">Outstanding deposits</th><th>Status</th><th>Statement file</th><th></th></tr>
<?php foreach(JnsChecksRecon::reconHistory($accountId) as $r): ?>
<tr><td><?php echo zb_e($r['statement_date']); ?></td><td class="r"><?php echo JnsChecksManager::money((int)$r['statement_ending_balance_cents']); ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$r['beginning_balance_cents']); ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$r['outstanding_checks_cents']); ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$r['outstanding_deposits_cents']); ?></td>
<td><?php echo zb_e($r['status']); ?><?php echo $r['completed_at']?'<br><small>'.zb_e($r['completed_at']).'</small>':''; ?></td>
<td><?php echo zb_e($r['original_filename']??''); ?></td>
<td><a href="<?php echo zb_url('reconcile','account_id='.$accountId.'&recon_id='.(int)$r['reconciliation_id']); ?>">Detail</a>
<?php if ($r['status']==='balanced'): ?><form method="post" style="display:inline" onsubmit="return confirm('Reopen this finalized reconciliation? This is audited.');"><?php echo $tokenField; ?>
<input type="hidden" name="zb_action" value="recon_reopen"><input type="hidden" name="account_id" value="<?php echo $accountId; ?>"><input type="hidden" name="recon_id" value="<?php echo (int)$r['reconciliation_id']; ?>">
<input name="reason" placeholder="reopen reason" required size="14"><button>Reopen</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</table>
<?php if (!empty($_GET['recon_id'])): $dr=JnsChecksRecon::recon((int)$_GET['recon_id']); if ($dr): ?>
<h4>Detail — statement <?php echo zb_e($dr['statement_date']); ?> (<?php echo zb_e($dr['status']); ?>)</h4>
<table><tr><th>Date</th><th>Type / Check #</th><th>Payee</th><th class="r">Amount</th><th>Status</th></tr>
<?php foreach(JnsChecksRecon::reconClearedItems((int)$dr['reconciliation_id']) as $e): ?>
<tr><td><?php echo zb_e($e['entry_date']); ?></td><td><?php echo zb_e($e['type']); ?><?php echo $e['check_number']?' #'.(int)$e['check_number']:''; ?></td><td><?php echo zb_e($e['payee_or_source']); ?></td><td class="r"><?php echo JnsChecksManager::money((int)$e['amount_cents']); ?></td><td><?php echo zb_e($e['status']); ?></td></tr><?php endforeach; ?>
</table><?php endif; endif; ?>
</div>
<?php endif; ?>

<?php elseif ($view==='statement'): $fid=(int)($_GET['file_id']??0); $f=JnsChecksRecon::statementFile($fid); ?>
<?php if (!JnsChecksManager::canMoney()): ?><div class="zb-card">Statement review is restricted to allowed admin profiles.</div>
<?php elseif (!$f): ?><div class="zb-card">Statement file not found.</div>
<?php else: $lines=JnsChecksRecon::statementLines($fid); ?>
<div class="zb-card"><h2>Statement #<?php echo $fid; ?> — <?php echo zb_e($f['original_filename']); ?></h2>
<p><?php echo zb_e(strtoupper($f['file_type'])); ?> · status <?php echo zb_e($f['status']); ?>
<?php echo $f['period_start']?' · '.zb_e($f['period_start']).' to '.zb_e($f['period_end']):''; ?>
<?php echo $f['ending_balance_cents']!==null?' · ending '.JnsChecksManager::money((int)$f['ending_balance_cents']):''; ?>
<?php echo $f['notes']?'<br><small>'.zb_e($f['notes']).'</small>':''; ?></p>
<p><a href="<?php echo zb_url('reconcile','account_id='.(int)$f['account_id']); ?>">Back to Reconcile</a>
<?php if ($f['status']!=='deleted'): ?> · <a href="<?php echo zb_url('statement_file','file_id='.$fid); ?>">Download original</a><?php endif; ?></p>
<?php if ($f['file_type']==='pdf'): ?><p><strong>PDF stored for records only — not parsed.</strong> Use the bank's CSV or OFX/QFX download for matching.</p><?php endif; ?>
<?php if ($f['status']==='pending_mapping' || $f['status']==='parse_failed'): [$hdr,$sample]=JnsChecksRecon::csvPreview($fid); $saved=JnsChecksRecon::csvMapping((int)$f['account_id'])?:[]; ?>
<h3>Which column is which?</h3>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="statement_map">
<input type="hidden" name="file_id" value="<?php echo $fid; ?>"><input type="hidden" name="account_id" value="<?php echo (int)$f['account_id']; ?>">
<table><tr><th>Zen Books field</th><th>CSV column</th></tr>
<?php foreach(['date'=>'Date *','description'=>'Description','amount'=>'Amount (signed) — OR use Debit/Credit','debit'=>'Debit (money out)','credit'=>'Credit (money in)','check'=>'Check #'] as $k=>$label): ?>
<tr><td><?php echo $label; ?></td><td><select name="map[<?php echo $k; ?>]"><option value="-1">— none —</option>
<?php foreach($hdr as $i=>$h): ?><option value="<?php echo $i; ?>" <?php echo isset($saved[$k])&&(int)$saved[$k]===$i?'selected':''; ?>><?php echo zb_e(($i+1).': '.$h); ?></option><?php endforeach; ?>
</select></td></tr><?php endforeach; ?></table>
<p><small>Sample rows: <?php foreach($sample as $s) echo zb_e(implode(' | ',$s)).'<br>'; ?></small></p>
<button>Parse with this mapping (remembered for this account)</button></form>
<?php endif; ?>
<?php if ($lines): ?>
<form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="statement_rematch">
<input type="hidden" name="file_id" value="<?php echo $fid; ?>"><input type="hidden" name="account_id" value="<?php echo (int)$f['account_id']; ?>">
<button>Re-run match suggestions</button></form>
<form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="match_confirm_all">
<input type="hidden" name="file_id" value="<?php echo $fid; ?>"><input type="hidden" name="account_id" value="<?php echo (int)$f['account_id']; ?>">
<button>Confirm all suggested matches</button></form>
<small>Nothing clears silently — confirming ticks items in the in-progress reconciliation (created from this statement if needed).</small>
<?php endif; ?>
</div>

<?php $suggested=array_filter($lines,fn($l)=>$l['match_status']==='suggested'); $confirmed=array_filter($lines,fn($l)=>$l['match_status']==='confirmed');
$unmatched=array_filter($lines,fn($l)=>in_array($l['match_status'],['unmatched','rejected','ignored'],true)); ?>
<div class="zb-card"><h3>Matched — suggestions to confirm (<?php echo count($suggested); ?>)</h3>
<table><tr><th>Statement line</th><th class="r">Amount</th><th>Register entry</th><th>Why</th><th></th></tr>
<?php foreach($suggested as $l): ?><tr>
<td><?php echo zb_e($l['line_date'].' — '.$l['description']); ?><?php echo $l['check_number']?' (check #'.(int)$l['check_number'].')':''; ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$l['amount_cents']); ?></td>
<td><?php echo zb_e($l['entry_date'].' — '.$l['payee_or_source']); ?><?php echo $l['entry_check_number']?' #'.(int)$l['entry_check_number']:''; ?></td>
<td><small><?php echo zb_e($l['match_reason']); ?></small></td>
<td><form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="match_confirm">
<input type="hidden" name="file_id" value="<?php echo $fid; ?>"><input type="hidden" name="account_id" value="<?php echo (int)$f['account_id']; ?>"><input type="hidden" name="line_id" value="<?php echo (int)$l['line_id']; ?>">
<button>Confirm</button></form>
<form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="match_reject">
<input type="hidden" name="file_id" value="<?php echo $fid; ?>"><input type="hidden" name="account_id" value="<?php echo (int)$f['account_id']; ?>"><input type="hidden" name="line_id" value="<?php echo (int)$l['line_id']; ?>">
<button>Reject</button></form></td></tr><?php endforeach; ?>
<?php if (!$suggested): ?><tr><td colspan="5">No pending suggestions.</td></tr><?php endif; ?></table>
<?php if ($confirmed): ?><p><strong>Confirmed (<?php echo count($confirmed); ?>):</strong>
<?php foreach($confirmed as $l) echo zb_e($l['line_date'].' '.$l['description'].' '.JnsChecksManager::money((int)$l['amount_cents'])).'; '; ?></p><?php endif; ?>
</div>

<div class="zb-card"><h3>On statement, not in register (<?php echo count($unmatched); ?>)</h3>
<?php $manualOpts=JnsChecksRecon::registerNotOnStatement($fid); ?>
<table><tr><th>Statement line</th><th class="r">Amount</th><th>Status</th><th>Add to register / match manually / ignore</th></tr>
<?php foreach($unmatched as $l): ?><tr>
<td><?php echo zb_e($l['line_date'].' — '.$l['description']); ?><?php echo $l['check_number']?' (check #'.(int)$l['check_number'].')':''; ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$l['amount_cents']); ?></td>
<td><?php echo zb_e($l['match_status']); ?><?php echo $l['ignore_reason']?'<br><small>'.zb_e($l['ignore_reason']).'</small>':''; ?></td>
<td>
<form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="match_add_entry">
<input type="hidden" name="file_id" value="<?php echo $fid; ?>"><input type="hidden" name="account_id" value="<?php echo (int)$f['account_id']; ?>"><input type="hidden" name="line_id" value="<?php echo (int)$l['line_id']; ?>">
<select name="entry_type">
<?php foreach(['fee'=>'Bank fee','interest'=>'Interest','deposit'=>'Deposit','withdrawal'=>'Withdrawal','adjustment'=>'Adjustment'] as $tv=>$tl): ?>
<option value="<?php echo $tv; ?>" <?php echo ((int)$l['amount_cents']<0&&$tv==='fee')||((int)$l['amount_cents']>=0&&$tv==='deposit')?'selected':''; ?>><?php echo $tl; ?></option><?php endforeach; ?></select>
<input name="payee" value="<?php echo zb_e($l['description']); ?>" size="18"><button>Add entry &amp; confirm</button></form><br>
<form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="match_manual">
<input type="hidden" name="file_id" value="<?php echo $fid; ?>"><input type="hidden" name="account_id" value="<?php echo (int)$f['account_id']; ?>"><input type="hidden" name="line_id" value="<?php echo (int)$l['line_id']; ?>">
<select name="entry_id"><option value="">— manual match to —</option>
<?php foreach($manualOpts as $e): ?><option value="<?php echo (int)$e['entry_id']; ?>"><?php echo zb_e($e['entry_date'].' '.$e['payee_or_source'].' '.JnsChecksManager::money((int)$e['amount_cents'])); ?></option><?php endforeach; ?></select>
<button>Match</button></form>
<form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="match_ignore">
<input type="hidden" name="file_id" value="<?php echo $fid; ?>"><input type="hidden" name="account_id" value="<?php echo (int)$f['account_id']; ?>"><input type="hidden" name="line_id" value="<?php echo (int)$l['line_id']; ?>">
<input name="reason" placeholder="ignore reason" required size="12"><button>Ignore</button></form>
<?php if ($l['match_status']!=='unmatched'): ?><form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="match_reset">
<input type="hidden" name="file_id" value="<?php echo $fid; ?>"><input type="hidden" name="account_id" value="<?php echo (int)$f['account_id']; ?>"><input type="hidden" name="line_id" value="<?php echo (int)$l['line_id']; ?>">
<button>Reset</button></form><?php endif; ?>
</td></tr><?php endforeach; ?>
<?php if (!$unmatched): ?><tr><td colspan="4">Everything on the statement is accounted for.</td></tr><?php endif; ?></table></div>

<div class="zb-card"><h3>In register, not on statement — outstanding (<?php echo count($manualOpts); ?>)</h3>
<table><tr><th>Date</th><th>Type / Check #</th><th>Payee</th><th>Age</th><th class="r">Amount</th></tr>
<?php foreach($manualOpts as $e): ?><tr<?php echo (int)$e['age_days']>60?' style="background:#ffe9e9"':''; ?>>
<td><?php echo zb_e($e['entry_date']); ?></td><td><?php echo zb_e($e['type']); ?><?php echo $e['check_number']?' #'.(int)$e['check_number']:''; ?></td>
<td><?php echo zb_e($e['payee_or_source']); ?></td><td><?php echo (int)$e['age_days']; ?>d<?php echo (int)$e['age_days']>60?' — over 60 days':''; ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$e['amount_cents']); ?></td></tr><?php endforeach; ?>
<?php if (!$manualOpts): ?><tr><td colspan="5">None — register and statement agree.</td></tr><?php endif; ?></table>
<small>These carry forward to next month. Old ones (over 60 days, highlighted) are worth a phone call.</small></div>
<?php endif; ?>

<?php elseif ($view==='reports'): $year=(int)($_GET['year']??date('Y')); ?>
<?php if (!JnsChecksManager::canMoney()): ?><div class="zb-card">Reports are restricted to allowed admin profiles.</div>
<?php else: ?>
<div class="zb-card"><h2>Reports — CSVs for your accountant</h2>
<form method="get"><input type="hidden" name="cmd" value="jns_checks"><input type="hidden" name="view" value="reports">
Year <input name="year" value="<?php echo $year; ?>" size="6"> Account
<select name="account_id"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>" <?php echo $accountId===(int)$a['account_id']?'selected':''; ?>><?php echo zb_e($a['name']); ?></option><?php endforeach; ?></select>
<button>Show</button></form>
<p>
<a href="<?php echo zb_url('csv','report=register&account_id='.$accountId); ?>">Register CSV</a> ·
<a href="<?php echo zb_url('csv','report=ap_aging'); ?>">AP aging CSV</a> ·
<a href="<?php echo zb_url('csv','report=vendor_payments&year='.$year); ?>">Vendor payments CSV</a> ·
<a href="<?php echo zb_url('csv','report=1099&year='.$year); ?>">1099 totals CSV</a> ·
<a href="<?php echo zb_url('csv','report=audit'); ?>">Audit CSV</a> ·
<a href="<?php echo zb_url('csv','report=payroll_register&year='.$year); ?>">Payroll register CSV</a> ·
<a href="<?php echo zb_url('csv','report=w2&year='.$year); ?>">W-2 data CSV</a>
<br><small>CSV downloads are profile-gated and audit-logged.</small></p></div>

<div class="zb-card"><h3>Export for your accountant</h3>
<form method="get" target="_blank"><input type="hidden" name="cmd" value="jns_checks"><input type="hidden" name="view" value="export">
<p>Format <select name="format"><?php foreach(JnsChecksRecon::exportFormats() as $fk=>$fl): ?><option value="<?php echo $fk; ?>"><?php echo zb_e($fl); ?></option><?php endforeach; ?></select>
Account <select name="account_id"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>" <?php echo $accountId===(int)$a['account_id']?'selected':''; ?>><?php echo zb_e($a['name']); ?></option><?php endforeach; ?></select>
From <input type="date" name="from" value="<?php echo $year; ?>-01-01">
To <input type="date" name="to" value="<?php echo $year===(int)date('Y')?JnsChecksManager::today():$year.'-12-31'; ?>">
<button><strong>Download export</strong></button></p>
<p><small>QuickBooks IIF carries bills + checks + deposits (double-entry, for QuickBooks Desktop:
File &gt; Utilities &gt; Import &gt; IIF Files). QuickBooks Online / Xero / Sage CSV and OFX/QFX carry
bank transactions only (checks, deposits, fees, payroll) — open bills are not bank transactions.
Generic CSV carries everything for a spreadsheet. Import each date range <strong>once</strong> —
re-importing the same file duplicates transactions. Back up the accounting file first, and if the
accountant's bank/expense account names differ, they can rename accounts after import or find/replace
the account name in the IIF text file before importing. Downloads are audit-logged.</small></p></form></div>

<div class="zb-card"><h3>AP aging (by due date, as of <?php echo JnsChecksManager::today(); ?>)</h3>
<table><tr><th>Vendor</th><th class="r">Current</th><th class="r">1–30</th><th class="r">31–60</th><th class="r">61–90</th><th class="r">90+</th><th class="r">Total</th></tr>
<?php $tot=['current'=>0,'d1_30'=>0,'d31_60'=>0,'d61_90'=>0,'d90p'=>0,'total'=>0];
foreach(JnsChecksRecon::apAging() as $r): foreach($tot as $k=>$v) $tot[$k]+=$r[$k]; ?>
<tr><td><?php echo zb_e($r['name']); ?></td><?php foreach(['current','d1_30','d31_60','d61_90','d90p','total'] as $k): ?><td class="r"><?php echo JnsChecksManager::money($r[$k]); ?></td><?php endforeach; ?></tr>
<?php endforeach; ?>
<tr><th>Total</th><?php foreach($tot as $v): ?><th class="r"><?php echo JnsChecksManager::money($v); ?></th><?php endforeach; ?></tr></table></div>

<div class="zb-card"><h3>Vendor &amp; contractor payment history</h3>
<table><tr><th>Payee</th><th>Type</th><th>Year</th><th>Payments</th><th class="r">Total paid</th><th></th></tr>
<?php foreach(JnsChecksRecon::vendorHistory() as $r): ?>
<tr><td><?php echo zb_e($r['name']); ?><?php echo $r['is_1099']?' (1099)':''; ?></td><td><?php echo JnsChecksManager::payeeTypeLabel($r['payee_type']??'vendor'); ?></td><td><?php echo (int)$r['yr']; ?></td><td><?php echo (int)$r['n']; ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$r['total_cents']); ?></td>
<td><a href="<?php echo zb_url('reports','year='.(int)$r['yr'].'&account_id='.$accountId.'&vendor_id='.(int)$r['vendor_id']); ?>">Drill down</a></td></tr><?php endforeach; ?>
</table>
<?php if (!empty($_GET['vendor_id'])): $vp=JnsChecksRecon::vendorPayments((int)$_GET['vendor_id'],$year); ?>
<h4>Payments <?php echo $year; ?></h4>
<table><tr><th>Date</th><th>Method / Check #</th><th class="r">Amount</th><th>Status</th></tr>
<?php foreach($vp as $r): ?><tr><td><?php echo zb_e($r['payment_date']); ?></td><td><?php echo zb_e($r['method']); ?><?php echo $r['check_number']?' #'.(int)$r['check_number']:''; ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$r['amount_cents']); ?></td><td><?php echo zb_e($r['status']); ?></td></tr><?php endforeach; ?></table>
<?php endif; ?></div>

<div class="zb-card"><h3>1099 totals — <?php echo $year; ?></h3>
<p><small>Contractors (services), plus vendors flagged 1099. The $600 threshold is the usual IRS reporting line for services — Your accountant makes the final call on who gets a 1099.</small></p>
<table><tr><th>Payee</th><th>Type</th><th>Tax ID last 4</th><th>Payments</th><th class="r">Total paid</th><th>$600+</th></tr>
<?php foreach(JnsChecksRecon::totals1099($year) as $r): ?>
<tr><td><?php echo zb_e($r['name']); ?></td><td><?php echo JnsChecksManager::payeeTypeLabel($r['payee_type']??'vendor'); ?></td><td><?php echo zb_e($r['tax_id_last4']); ?></td><td><?php echo (int)$r['n']; ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$r['total_cents']); ?></td><td><?php echo (int)$r['total_cents']>=60000?'YES':'no'; ?></td></tr><?php endforeach; ?>
</table></div>

<div class="zb-card"><h3>Outstanding checks</h3>
<table><tr><th>Date</th><th>Check #</th><th>Payee</th><th>Age</th><th class="r">Amount</th></tr>
<?php foreach(JnsChecksRecon::outstandingChecks($accountId) as $e): ?>
<tr<?php echo (int)$e['age_days']>60?' style="background:#ffe9e9"':''; ?>><td><?php echo zb_e($e['entry_date']); ?></td><td><?php echo (int)$e['check_number']; ?></td>
<td><?php echo zb_e($e['payee_or_source']); ?></td><td><?php echo (int)$e['age_days']; ?>d</td><td class="r"><?php echo JnsChecksManager::money(abs((int)$e['amount_cents'])); ?></td></tr><?php endforeach; ?>
</table></div>

<div class="zb-card"><h3>Reconciliation history</h3>
<table><tr><th>Statement date</th><th class="r">Ending</th><th>Status</th><th>Completed</th></tr>
<?php foreach(JnsChecksRecon::reconHistory($accountId) as $r): ?>
<tr><td><?php echo zb_e($r['statement_date']); ?></td><td class="r"><?php echo JnsChecksManager::money((int)$r['statement_ending_balance_cents']); ?></td>
<td><?php echo zb_e($r['status']); ?></td><td><?php echo zb_e($r['completed_at']??''); ?></td></tr><?php endforeach; ?>
</table></div>
<?php endif; ?>

<?php elseif ($view==='payroll'): ?>
<?php if (!JnsChecksManager::canMoney()): ?><div class="zb-card">Payroll is restricted to allowed admin profiles — pay rates are sensitive.</div>
<?php else: $editEmp=!empty($_GET['employee_id'])?JnsChecksPayroll::employee((int)$_GET['employee_id']):null; $tcEmps=JnsChecksPayroll::timeClockEmployees(); ?>
<div class="zb-card"><h2>Payroll — proper W-2, employees in their own names</h2>
<p><small><strong>Federal withholding is an ESTIMATE</strong> (configurable percentage-method brackets in Settings).
Verify the tax settings with your accountant / IRS Pub 15-T before paying anyone for real. State withholding defaults to 0% — set your state's rate in Settings.
Only SSN last-4 is stored here — full SSNs stay with your accountant.</small></p></div>

<div class="zb-card"><h3>Employees</h3>
<table><tr><th>Name</th><th>Pay</th><th>Frequency</th><th>W-4</th><th>SSN</th><th>Active</th><th></th></tr>
<?php foreach(JnsChecksPayroll::employees() as $e): ?>
<tr><td><?php echo zb_e($e['name']); ?></td>
<td><?php echo $e['pay_type']==='salary'?JnsChecksManager::money((int)$e['salary_period_cents']).' / period':JnsChecksManager::money((int)$e['hourly_rate_cents']).' / hr'; ?><?php echo $e['exempt']?' (exempt)':''; ?></td>
<td><?php echo zb_e($e['frequency']); ?></td><td><?php echo zb_e($e['w4_filing_status']); ?></td>
<td><?php echo $e['ssn_last4']?'…'.zb_e($e['ssn_last4']):''; ?></td><td><?php echo $e['active']?'yes':'no'; ?></td>
<td><a href="<?php echo zb_url('payroll','employee_id='.(int)$e['employee_id']); ?>">Edit / recurring</a></td></tr><?php endforeach; ?>
</table></div>

<?php foreach([['vendor','Vendors','Materials / supplies companies. Paid through Bills / Pay Bills — not payroll checks.'],['contractor','Contractors (services)','People / crews paid when the job is done. Paid through Bills / Pay Bills and tracked for 1099 — no W-2 withholding, not on a pay run.']] as [$ptype,$ptitle,$pdesc]): $plist=JnsChecksManager::vendors($ptype); $popen=0; $ppaid=0; foreach($plist as $pv){ $popen+=(int)$pv['open_cents']; $ppaid+=(int)($pv['paid_ytd_cents']??0); } ?>
<div class="zb-card"><h3><?php echo $ptitle; ?></h3>
<p><small><?php echo $pdesc; ?> <?php echo count($plist); ?> on file · open <?php echo JnsChecksManager::money($popen); ?> · paid <?php echo date('Y'); ?> <?php echo JnsChecksManager::money($ppaid); ?>.</small></p>
<form method="get" style="display:inline"><input type="hidden" name="cmd" value="jns_checks"><input type="hidden" name="view" value="bills">
<label><?php echo $ptype==='contractor'?'Contractor':'Vendor'; ?> <select name="vendor_id" required><option value="">— pick —</option>
<?php foreach($plist as $pv): ?><option value="<?php echo (int)$pv['vendor_id']; ?>"><?php echo zb_e($pv['name']); ?><?php echo (int)$pv['open_cents']!==0?' — open '.JnsChecksManager::money((int)$pv['open_cents']):''; ?></option><?php endforeach; ?></select></label>
<button>Enter bill / job pay</button></form>
<form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="add_vendor">
<input type="hidden" name="payee_type" value="<?php echo $ptype; ?>"><input type="hidden" name="return_view" value="payroll">
<?php if ($ptype==='contractor'): ?><input type="hidden" name="is_1099" value="1"><input type="hidden" name="terms_select" value="0"><input type="hidden" name="default_category" value="Contract labor"><?php endif; ?>
<input name="name" required size="24" placeholder="New <?php echo $ptype==='contractor'?'contractor':'vendor'; ?> name">
<button>Add <?php echo $ptype==='contractor'?'contractor':'vendor'; ?></button></form>
<?php $pshow=array_values(array_filter($plist,function($pv){ return (int)$pv['open_cents']!==0 || (int)($pv['paid_ytd_cents']??0)!==0; })); ?>
<?php if ($pshow): ?><table><tr><th>Name</th><th class="r">Open</th><th class="r">Paid <?php echo date('Y'); ?></th><th></th></tr>
<?php foreach($pshow as $pv): ?><tr><td><?php echo zb_e($pv['name']); ?><?php echo !empty($pv['is_1099'])?' (1099)':''; ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$pv['open_cents']); ?></td><td class="r"><?php echo JnsChecksManager::money((int)($pv['paid_ytd_cents']??0)); ?></td>
<td><a href="<?php echo zb_url('bills','vendor_id='.(int)$pv['vendor_id']); ?>">Enter bill</a> · <a href="<?php echo zb_url('pay'); ?>">Pay Bills</a> · <a href="<?php echo zb_url('vendors'); ?>">Edit / reclassify</a></td></tr><?php endforeach; ?></table>
<?php elseif (!$plist): ?><p><small>None yet — add the first one above. Existing vendors can be reclassified as contractors on the Vendors tab (Edit → Type).</small></p><?php endif; ?>
</div>
<?php endforeach; ?>

<div class="zb-card"><h3><?php echo $editEmp?'Edit employee':'Add employee'; ?></h3>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="employee_save">
<input type="hidden" name="employee_id" value="<?php echo (int)($editEmp['employee_id']??0); ?>">
<p>Name* <input name="name" required value="<?php echo zb_e($editEmp['name']??''); ?>" size="30">
Hire date <input type="date" name="hire_date" value="<?php echo zb_e($editEmp['hire_date']??''); ?>">
<label><input type="checkbox" name="active" value="1" <?php echo !$editEmp||$editEmp['active']?'checked':''; ?>> Active</label>
SSN last 4 <input name="ssn_last4" value="<?php echo zb_e($editEmp['ssn_last4']??''); ?>" size="5" maxlength="4"></p>
<p>Address <input name="address1" value="<?php echo zb_e($editEmp['address1']??''); ?>" size="30">
City <input name="city" value="<?php echo zb_e($editEmp['city']??''); ?>"> State <input name="state" value="<?php echo zb_e($editEmp['state']??''); ?>" size="4">
ZIP <input name="postcode" value="<?php echo zb_e($editEmp['postcode']??''); ?>" size="10"></p>
<p>Pay type <select name="pay_type"><option value="hourly" <?php echo ($editEmp['pay_type']??'')==='hourly'?'selected':''; ?>>Hourly</option>
<option value="salary" <?php echo ($editEmp['pay_type']??'')==='salary'?'selected':''; ?>>Salary</option></select>
Hourly rate $ <input name="hourly_rate" value="<?php echo $editEmp?number_format(((int)$editEmp['hourly_rate_cents'])/100,2,'.',''):''; ?>" size="8">
Salary per period $ <input name="salary_period" value="<?php echo $editEmp?number_format(((int)$editEmp['salary_period_cents'])/100,2,'.',''):''; ?>" size="10">
Frequency <select name="frequency"><?php foreach(['weekly','biweekly','semimonthly','monthly'] as $fr): ?>
<option value="<?php echo $fr; ?>" <?php echo ($editEmp['frequency']??'weekly')===$fr?'selected':''; ?>><?php echo $fr; ?></option><?php endforeach; ?></select></p>
<p>Overtime <input name="overtime_multiplier" value="<?php echo $editEmp?number_format(((int)$editEmp['overtime_multiplier_bp'])/10000,2):'1.50'; ?>" size="5">× over
<input name="overtime_threshold" value="<?php echo $editEmp?number_format(((int)$editEmp['overtime_threshold_x100'])/100,2):'40'; ?>" size="5"> hrs/week
<label><input type="checkbox" name="exempt" value="1" <?php echo !empty($editEmp['exempt'])?'checked':''; ?>> Exempt (no overtime)</label>
Time Clock link <select name="time_clock_employee_id"><option value="">— none —</option>
<?php foreach($tcEmps as $tc): ?><option value="<?php echo (int)$tc['employee_id']; ?>" <?php echo (int)($editEmp['time_clock_employee_id']??0)===(int)$tc['employee_id']?'selected':''; ?>><?php echo zb_e($tc['name']); ?></option><?php endforeach; ?></select></p>
<p>W-4 filing status <select name="w4_filing_status"><?php foreach(['single'=>'Single','married'=>'Married filing jointly','head'=>'Head of household'] as $k=>$l): ?>
<option value="<?php echo $k; ?>" <?php echo ($editEmp['w4_filing_status']??'single')===$k?'selected':''; ?>><?php echo $l; ?></option><?php endforeach; ?></select>
Dependents amount $ <input name="w4_dependents" value="<?php echo $editEmp?number_format(((int)$editEmp['w4_dependents_cents'])/100,2,'.',''):'0.00'; ?>" size="8">
Other income $ <input name="w4_other_income" value="<?php echo $editEmp?number_format(((int)$editEmp['w4_other_income_cents'])/100,2,'.',''):'0.00'; ?>" size="8">
Deductions $ <input name="w4_deductions" value="<?php echo $editEmp?number_format(((int)$editEmp['w4_deductions_cents'])/100,2,'.',''):'0.00'; ?>" size="8">
Extra withholding / check $ <input name="w4_extra_withholding" value="<?php echo $editEmp?number_format(((int)$editEmp['w4_extra_withholding_cents'])/100,2,'.',''):'0.00'; ?>" size="8"></p>
<button>Save employee</button></form></div>

<?php if ($editEmp): ?>
<div class="zb-card"><h3>Recurring earnings &amp; deductions — <?php echo zb_e($editEmp['name']); ?></h3>
<table><tr><th>Kind</th><th>Label</th><th>Amount</th><th>Tax</th><th>Active</th><th></th></tr>
<?php foreach(JnsChecksPayroll::recurring((int)$editEmp['employee_id']) as $r): ?>
<tr><td><?php echo zb_e($r['kind']); ?></td><td><?php echo zb_e($r['label']); ?></td>
<td><?php echo $r['calc_type']==='percent'?number_format(((int)$r['percent_bp'])/100,2).'% of gross':JnsChecksManager::money((int)$r['amount_cents']); ?><?php echo (int)$r['cap_cents']>0?' (cap '.JnsChecksManager::money((int)$r['cap_cents']).')':''; ?></td>
<td><?php echo $r['kind']==='earning'?($r['taxable']?'taxable':'not taxable'):($r['pre_tax']?'pre-tax':'post-tax'); ?></td>
<td><?php echo $r['active']?'yes':'no'; ?></td>
<td><form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="recurring_toggle">
<input type="hidden" name="recurring_id" value="<?php echo (int)$r['recurring_id']; ?>"><input type="hidden" name="active" value="<?php echo $r['active']?0:1; ?>">
<button><?php echo $r['active']?'Deactivate':'Activate'; ?></button></form></td></tr><?php endforeach; ?>
</table>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="recurring_add">
<input type="hidden" name="employee_id" value="<?php echo (int)$editEmp['employee_id']; ?>">
<select name="kind"><option value="earning">Earning</option><option value="deduction">Deduction</option></select>
Label <input name="label" required placeholder="Commission / Health insurance">
<select name="calc_type"><option value="fixed">Fixed $</option><option value="percent">% of gross</option></select>
Amount $ <input name="amount" size="8"> Percent <input name="percent" size="5"> Cap $ <input name="cap" size="8">
<label><input type="checkbox" name="taxable" value="1" checked> Taxable earning</label>
<label><input type="checkbox" name="pre_tax" value="1"> Pre-tax deduction</label>
Start <input type="date" name="start_date"> Stop <input type="date" name="stop_date">
<button>Add recurring</button></form></div>
<?php endif; ?>

<div class="zb-card"><h3>Pay runs</h3>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="run_create">
Account <select name="account_id"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>"><?php echo zb_e(JnsChecksManager::accountLabel($a).' ('.JnsChecksManager::accountTypeLabel($a).')'); ?></option><?php endforeach; ?></select>
Period start <input type="date" name="period_start" required> Period end <input type="date" name="period_end" required>
Pay date <input type="date" name="pay_date" required value="<?php echo JnsChecksManager::today(); ?>">
Frequency <select name="frequency"><?php foreach(['weekly','biweekly','semimonthly','monthly'] as $fr): ?><option value="<?php echo $fr; ?>"><?php echo $fr; ?></option><?php endforeach; ?></select>
<button>Create pay run</button></form>
<table><tr><th>Pay date</th><th>Period</th><th>Status</th><th>Employees</th><th class="r">Gross</th><th class="r">Net</th><th></th></tr>
<?php foreach(JnsChecksPayroll::runs() as $r): ?>
<tr><td><?php echo zb_e($r['pay_date']); ?></td><td><?php echo zb_e($r['period_start'].' to '.$r['period_end']); ?></td>
<td><?php echo zb_e($r['status']); ?></td><td><?php echo (int)$r['items']; ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$r['gross_cents']); ?></td><td class="r"><?php echo JnsChecksManager::money((int)$r['net_cents']); ?></td>
<td><a href="<?php echo zb_url('payroll_run','run_id='.(int)$r['run_id']); ?>">Open</a></td></tr><?php endforeach; ?>
</table></div>

<div class="zb-card"><h3>Year-to-date by employee — <?php echo date('Y'); ?></h3>
<table><tr><th>Employee</th><th class="r">Gross</th><th class="r">Taxable</th><th class="r">Federal</th><th class="r">SS</th><th class="r">Medicare</th><th class="r">Net</th></tr>
<?php foreach(JnsChecksPayroll::ytdByEmployee((int)date('Y')) as $r): ?>
<tr><td><?php echo zb_e($r['name']); ?></td><td class="r"><?php echo JnsChecksManager::money((int)$r['gross']); ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$r['taxable']); ?></td><td class="r"><?php echo JnsChecksManager::money((int)$r['fed']); ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$r['ss_tax']); ?></td><td class="r"><?php echo JnsChecksManager::money((int)$r['med_tax']); ?></td>
<td class="r"><?php echo JnsChecksManager::money((int)$r['net']); ?></td></tr><?php endforeach; ?>
</table>
<p><a href="<?php echo zb_url('csv','report=payroll_register&year='.date('Y')); ?>">Payroll register CSV</a> ·
<a href="<?php echo zb_url('csv','report=w2&year='.date('Y')); ?>">W-2 data CSV for your accountant</a></p></div>
<?php endif; ?>

<?php elseif ($view==='payroll_run'): $runId=(int)($_GET['run_id']??0); $run=JnsChecksPayroll::run($runId); ?>
<?php if (!JnsChecksManager::canMoney()): ?><div class="zb-card">Payroll is restricted to allowed admin profiles.</div>
<?php elseif (!$run): ?><div class="zb-card">Pay run not found. <a href="<?php echo zb_url('payroll'); ?>">Back to Payroll</a></div>
<?php else: $items=JnsChecksPayroll::runItems($runId); $tot=JnsChecksPayroll::runTotals($runId); $acct=JnsChecksManager::account((int)$run['account_id']); ?>
<div class="zb-card"><h2>Pay run — <?php echo zb_e($run['period_start'].' to '.$run['period_end']); ?>, pay date <?php echo zb_e($run['pay_date']); ?> (<?php echo zb_e($run['status']); ?>)</h2>
<p><a href="<?php echo zb_url('payroll'); ?>">Back to Payroll</a> · Federal withholding is an <strong>estimate</strong> — verify with your accountant / IRS Pub 15-T.</p>
<table><tr><th>Employee</th><th>Hours reg/OT</th><th>Earnings &amp; deductions</th><th class="r">Gross</th><th class="r">Taxes (fed/state/SS/med)</th><th class="r">Net</th><th>Check</th><th></th></tr>
<?php foreach($items as $i): ?>
<tr><td><strong><?php echo zb_e($i['employee_name']); ?></strong><br><small><?php echo zb_e($i['status']); ?><?php echo $i['void_reason']?' — '.zb_e($i['void_reason']):''; ?></small></td>
<td><?php echo number_format(((int)$i['hours_regular_x100'])/100,2); ?> / <?php echo number_format(((int)$i['hours_overtime_x100'])/100,2); ?></td>
<td><small><?php foreach(JnsChecksPayroll::itemLines((int)$i['item_id']) as $l): ?>
<?php echo zb_e($l['label']); ?> <?php echo $l['kind']==='deduction'?'−':''; ?><?php echo JnsChecksManager::money((int)$l['amount_cents']); ?><br><?php endforeach; ?></small></td>
<td class="r"><?php echo JnsChecksManager::money((int)$i['gross_cents']); ?></td>
<td class="r"><small><?php echo JnsChecksManager::money((int)$i['federal_tax_cents']).' / '.JnsChecksManager::money((int)$i['state_tax_cents']).' / '.JnsChecksManager::money((int)$i['ss_tax_cents']).' / '.JnsChecksManager::money((int)$i['medicare_tax_cents']); ?></small></td>
<td class="r"><strong><?php echo JnsChecksManager::money((int)$i['net_cents']); ?></strong><br><small>YTD net <?php echo JnsChecksManager::money((int)$i['ytd_net_cents']); ?></small></td>
<td><?php echo $i['check_number']?'#'.(int)$i['check_number']:''; ?></td>
<td>
<?php if ($run['status']==='draft'): ?><form method="post" style="display:inline"><?php echo $tokenField; ?>
<input type="hidden" name="zb_action" value="run_remove_item"><input type="hidden" name="run_id" value="<?php echo $runId; ?>"><input type="hidden" name="item_id" value="<?php echo (int)$i['item_id']; ?>">
<button type="submit">Remove</button></form><?php endif; ?>
<?php if ($i['status']==='finalized'): ?><a target="_blank" href="<?php echo zb_url('payroll_pdf','run_id='.$runId.'&item_id='.(int)$i['item_id']); ?>" title="Same check number — printer jam or lost PDF, stock still good">Reprint PDF (same #)</a> <form method="post" style="display:inline" onsubmit="return confirm('Void this payroll check? Number stays burned.');"><?php echo $tokenField; ?>
<input type="hidden" name="zb_action" value="payroll_void"><input type="hidden" name="run_id" value="<?php echo $runId; ?>"><input type="hidden" name="item_id" value="<?php echo (int)$i['item_id']; ?>">
<input name="reason" placeholder="void reason" required size="11"><button>Void</button></form><?php endif; ?>
<?php if ($i['status']==='void'): ?><form method="post" style="display:inline"><?php echo $tokenField; ?>
<input type="hidden" name="zb_action" value="payroll_reissue"><input type="hidden" name="run_id" value="<?php echo $runId; ?>"><input type="hidden" name="item_id" value="<?php echo (int)$i['item_id']; ?>">
<button>Reissue (next #)</button></form><?php endif; ?>
</td></tr><?php endforeach; ?>
<?php if (!$items): ?><tr><td colspan="8">No employees yet — add them below.</td></tr><?php endif; ?>
</table>
<p>Totals: gross <strong><?php echo JnsChecksManager::money($tot['gross']); ?></strong> · net <strong><?php echo JnsChecksManager::money($tot['net']); ?></strong> ·
pre-tax deductions <?php echo JnsChecksManager::money($tot['pre_tax']); ?> · post-tax <?php echo JnsChecksManager::money($tot['post_tax']); ?></p>
<p><strong>Tax liability summary (owed):</strong> federal <?php echo JnsChecksManager::money($tot['fed']); ?> ·
state <?php echo JnsChecksManager::money($tot['state_tax']); ?> ·
Social Security employee <?php echo JnsChecksManager::money($tot['ss']); ?> + employer <?php echo JnsChecksManager::money($tot['emp_ss']); ?> ·
Medicare employee <?php echo JnsChecksManager::money($tot['med']); ?> + employer <?php echo JnsChecksManager::money($tot['emp_med']); ?> ·
FUTA <?php echo JnsChecksManager::money($tot['futa']); ?> · SUTA <?php echo JnsChecksManager::money($tot['suta']); ?> ·
<strong>total <?php echo JnsChecksManager::money($tot['tax_liability_cents']); ?></strong></p></div>

<?php if ($run['status']==='draft'): ?>
<div class="zb-card"><h3>Add employee to this run</h3>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="run_add_item"><input type="hidden" name="run_id" value="<?php echo $runId; ?>">
<p>Employee <select name="employee_id" required><option value="">— pick —</option>
<?php foreach(JnsChecksPayroll::employees(true) as $e): ?><option value="<?php echo (int)$e['employee_id']; ?>"><?php echo zb_e($e['name'].' ('.$e['pay_type'].', '.$e['frequency'].')'); ?></option><?php endforeach; ?></select>
Regular hours <input name="hours_regular" size="6" placeholder="40"> Overtime hours <input name="hours_overtime" size="6" placeholder="0">
<label><input type="checkbox" name="import_hours" value="1"> Import hours from Time Clock instead</label></p>
<p>Bonus $ <input name="bonus" size="8"> Commission $ <input name="commission" size="8">
Other earning <input name="other_label" size="14" placeholder="label"> $ <input name="other_amount" size="8">
<label><input type="checkbox" name="other_taxable" value="1" checked> taxable</label></p>
<p>One-time deduction <input name="extra_deduction_label" size="14" placeholder="label"> $ <input name="extra_deduction" size="8">
<label><input type="checkbox" name="extra_deduction_pre_tax" value="1"> pre-tax</label></p>
<button>Add &amp; calculate</button>
<small>Open/missed Time Clock punches are flagged, never guessed — fix the punch or type hours manually.</small></form></div>

<div class="zb-card"><h3>Finalize &amp; print payroll checks</h3>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="run_id" value="<?php echo $runId; ?>">
Starting check # <input name="start_check" value="<?php echo (int)($acct['next_check_number']??1001); ?>" size="8">
Check style <select name="check_style"><?php foreach(JnsChecksPdf::styles() as $sk=>$sl): ?>
<option value="<?php echo $sk; ?>" <?php echo JnsChecksPdf::defaultStyle()===$sk?'selected':''; ?>><?php echo zb_e($sl); ?></option><?php endforeach; ?></select>
<button type="submit" name="zb_action" value="run_preview" formtarget="_blank">Preview checks (no record)</button>
<button type="submit" name="zb_action" value="run_finalize" onclick="return confirm('Finalize payroll? Checks are recorded in the register with these numbers.');">Finalize payroll</button>
<small>Preview opens a watermarked PDF first — no check number used, run stays draft, nothing in the register. Review totals above, then Finalize issues sequential check numbers into the register.</small></form></div>
<?php else: ?>
<div class="zb-card"><h3>Print payroll checks + pay stubs</h3>
<form method="get" target="_blank"><input type="hidden" name="cmd" value="jns_checks"><input type="hidden" name="view" value="payroll_pdf">
<input type="hidden" name="run_id" value="<?php echo $runId; ?>">
Check style <select name="style"><?php foreach(JnsChecksPdf::styles() as $sk=>$sl): ?>
<option value="<?php echo $sk; ?>" <?php echo JnsChecksPdf::validStyle($_GET['style']??null)===$sk?'selected':''; ?>><?php echo zb_e($sl); ?></option><?php endforeach; ?></select>
<button>Open payroll check PDF</button> <small>Print at 100% / Actual size. Voucher styles carry the pay stub; 3-per-page/wallet add stub summary pages after the checks.</small></form></div>
<?php endif; ?>
<?php endif; ?>

<?php elseif ($view==='settings'): $a=JnsChecksManager::account($accountId)?:$accounts[0]; ?>
<div class="zb-card"><h2>Accounts</h2>
<form method="get"><input type="hidden" name="cmd" value="jns_checks"><input type="hidden" name="view" value="settings">
<label>Account <select name="account_id" onchange="this.form.submit()"><?php foreach($accounts as $aa): ?><option value="<?php echo (int)$aa['account_id']; ?>" <?php echo (int)$a['account_id']===(int)$aa['account_id']?'selected':''; ?>><?php echo zb_e(JnsChecksManager::accountLabel($aa).' ('.JnsChecksManager::accountTypeLabel($aa).')'); ?> — <?php echo JnsChecksManager::money(JnsChecksManager::balance((int)$aa['account_id'])); ?></option><?php endforeach; ?></select></label>
<button>Show account</button></form>
<form method="post" style="margin-top:10px"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="add_account">
<strong>Add account:</strong> Name <input name="name" placeholder="PayPal" required size="14">
Institution <input name="bank_name" placeholder="PayPal" size="14">
Type <select name="account_type"><option value="paypal">PayPal</option><option value="bank">Bank</option><option value="cash">Cash</option><option value="other">Other</option></select>
Opening balance $ <input name="opening_balance" value="0.00" size="9">
Opening date <input type="date" name="opening_date" value="<?php echo JnsChecksManager::today(); ?>">
<button>Add account</button><br><small>Opening balance = what is really in that account on the opening date. Money already recorded in another account (for example past PayPal transfers already deposited to the bank) must not be put in again.</small></form></div>
<div class="zb-card"><h2>Settings</h2>
<form method="post" enctype="multipart/form-data"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="save_settings">
<input type="hidden" name="account_id" value="<?php echo (int)$a['account_id']; ?>">
<p>Allowed admin profile ids (print/void/reconcile) <input name="allowed_profiles" value="<?php echo zb_e(JnsChecksManager::setting('JNS_CHECKS_ALLOWED_PROFILES','1')); ?>"> <small>1 = Superuser (always allowed, cannot be locked out)</small></p>
<p>Time zone <input name="timezone" value="<?php echo zb_e(JnsChecksManager::timezone()); ?>" size="28"> <small>IANA name, e.g. America/New_York</small></p>
<p>Service model prefix <input name="service_model_prefix" value="<?php echo zb_e(JnsChecksManager::zbSetting('service_model_prefix','')); ?>" size="12"> <small>optional; blank = no service-line memo split</small>
Excluded order status ids <input name="excluded_order_status_ids" value="<?php echo zb_e(JnsChecksManager::zbSetting('excluded_order_status_ids','')); ?>" size="16"> <small>blank = auto-detect cancelled/refunded/quote by status name</small></p>
<p><label><input type="checkbox" name="signature_enabled" value="1" <?php echo JnsChecksManager::setting('JNS_CHECKS_SIGNATURE_ENABLED','0')==='1'?'checked':''; ?>> Print signature image on checks</label>
Signature image <input type="file" name="signature_file" accept=".png,.jpg,.jpeg"> <small>Off = hand-sign (default)</small></p>
<p>Account name <input name="account_name" value="<?php echo zb_e($a['name']); ?>" size="16">
Institution <input name="bank_name" value="<?php echo zb_e($a['bank_name']); ?>" size="16">
Type <select name="account_type"><?php foreach(['bank'=>'Bank','paypal'=>'PayPal','cash'=>'Cash','other'=>'Other'] as $tk=>$tl): ?><option value="<?php echo $tk; ?>" <?php echo JnsChecksManager::accountType($a)===$tk?'selected':''; ?>><?php echo $tl; ?></option><?php endforeach; ?></select>
Last 4 <input name="account_last4" value="<?php echo zb_e($a['account_last4']); ?>" size="5"></p>
<p>Opening balance $ <input name="opening_balance" value="<?php echo number_format(((int)$a['opening_balance_cents'])/100,2,'.',''); ?>" size="10">
Opening date <input type="date" name="opening_date" value="<?php echo zb_e($a['opening_date']?:JnsChecksManager::today()); ?>">
Next check # <input name="next_check_number" value="<?php echo (int)$a['next_check_number']; ?>" size="8"> <small>(bank accounts only)</small></p>
<p>Print alignment offsets (hundredths of an inch): X <input name="align_x" value="<?php echo (int)$a['align_x']; ?>" size="5"> Y <input name="align_y" value="<?php echo (int)$a['align_y']; ?>" size="5">
<a target="_blank" href="<?php echo zb_url('align_pdf','account_id='.(int)$a['account_id']); ?>">Print alignment test</a></p>
<h3>Check style</h3>
<p>Default check style <select name="check_style"><?php foreach(JnsChecksPdf::styles() as $sk=>$sl): ?>
<option value="<?php echo $sk; ?>" <?php echo JnsChecksPdf::defaultStyle()===$sk?'selected':''; ?>><?php echo zb_e($sl); ?></option><?php endforeach; ?></select>
<small>You can also pick the style at print time on Pay Bills and Payroll. Default is voucher check-on-top.</small></p>
<table><tr><th>Style</th><th>Align X</th><th>Align Y</th><th>Alignment test</th></tr>
<?php foreach(JnsChecksPdf::styles() as $sk=>$sl): [$aox,$aoy]=JnsChecksPdf::offsets($sk,$a); ?>
<tr><td><?php echo zb_e($sl); ?></td>
<td><input name="align[<?php echo $sk; ?>][x]" value="<?php echo (int)round($aox*100); ?>" size="5"></td>
<td><input name="align[<?php echo $sk; ?>][y]" value="<?php echo (int)round($aoy*100); ?>" size="5"></td>
<td><a target="_blank" href="<?php echo zb_url('align_pdf','account_id='.(int)$a['account_id'].'&style='.$sk); ?>">Print test</a></td></tr><?php endforeach; ?>
</table>
<p><small>Alignment offsets are per style, in hundredths of an inch. Print the test on plain paper at 100%, hold it over blank stock, nudge until boxes line up.</small></p>
<h3>Statements</h3>
<p>Keep uploaded statements <input name="retention_months" value="<?php echo (int)JnsChecksManager::zbSetting('statement_retention_months','24'); ?>" size="4"> months
<small>(0 = keep forever; purge from the Reconcile tab)</small></p>
<h3>Payroll tax settings — ESTIMATES, verify with your accountant / IRS Pub 15-T</h3>
<?php $pct=function($k,$def){ return number_format(JnsChecksPayroll::taxSetting($k,$def)/100,2); };
$dol=function($k,$def){ return number_format(JnsChecksPayroll::taxSetting($k,$def)/100,2,'.',''); }; ?>
<p>Social Security <input name="tax_ss_rate_bp" value="<?php echo $pct('tax_ss_rate_bp',620); ?>" size="6">% on first $
<input name="tax_ss_wage_base_cents" value="<?php echo $dol('tax_ss_wage_base_cents',17610000); ?>" size="10"> ·
Medicare <input name="tax_medicare_rate_bp" value="<?php echo $pct('tax_medicare_rate_bp',145); ?>" size="6">% ·
Additional Medicare <input name="tax_medicare_additional_rate_bp" value="<?php echo $pct('tax_medicare_additional_rate_bp',90); ?>" size="6">% over $
<input name="tax_medicare_additional_threshold_cents" value="<?php echo $dol('tax_medicare_additional_threshold_cents',20000000); ?>" size="10"></p>
<p>FUTA (employer) <input name="tax_futa_rate_bp" value="<?php echo $pct('tax_futa_rate_bp',60); ?>" size="6">% on first $
<input name="tax_futa_wage_base_cents" value="<?php echo $dol('tax_futa_wage_base_cents',700000); ?>" size="10"> ·
SUTA (employer) <input name="tax_suta_rate_bp" value="<?php echo $pct('tax_suta_rate_bp',270); ?>" size="6">% on first $
<input name="tax_suta_wage_base_cents" value="<?php echo $dol('tax_suta_wage_base_cents',700000); ?>" size="10"> ·
State withholding <input name="tax_state_rate_bp" value="<?php echo $pct('tax_state_rate_bp',0); ?>" size="6">% <small>(set for your state; 0 if none)</small></p>
<p>Standard deduction built into federal estimate: single $ <input name="tax_std_deduction_single_cents" value="<?php echo $dol('tax_std_deduction_single_cents',1500000); ?>" size="10">
married $ <input name="tax_std_deduction_married_cents" value="<?php echo $dol('tax_std_deduction_married_cents',3000000); ?>" size="10">
head $ <input name="tax_std_deduction_head_cents" value="<?php echo $dol('tax_std_deduction_head_cents',2250000); ?>" size="10"></p>
<p>Federal brackets JSON <small>(per filing status: [annual cap in cents or null, rate in basis points])</small><br>
<textarea name="tax_federal_brackets_json" rows="4" cols="95"><?php echo zb_e(JnsChecksManager::zbSetting('tax_federal_brackets_json','{}')); ?></textarea></p>
<button>Save Settings</button></form>
<p><small>Never enter a full bank account or routing number here — checks use pre-printed MICR stock.</small></p></div>

<?php elseif ($view==='audit'): ?>
<div class="zb-card"><table><tr><th>When</th><th>Who</th><th>Action</th><th>Item</th><th>Detail</th></tr>
<?php foreach(JnsChecksManager::auditLog() as $r): ?><tr><td><?php echo zb_e($r['created_at']); ?></td><td><?php echo zb_e($r['admin_name']); ?></td><td><?php echo zb_e($r['action']); ?></td><td><?php echo zb_e($r['entity_type'].' #'.$r['entity_id']); ?></td><td><small><?php echo zb_e($r['detail']); ?></small></td></tr><?php endforeach; ?>
</table></div>
<?php endif; ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body></html>
