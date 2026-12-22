<?php
/** Zen Books — bills, checks, register, reconciliation, reports, payroll. Admin only. */
require 'includes/application_top.php';
global $db, $messageStack;
require_once dirname(__DIR__) . '/admin/includes/classes/ZenxChecksManager.php';
require_once dirname(__DIR__) . '/admin/includes/classes/ZenxChecksPdf.php';
require_once dirname(__DIR__) . '/admin/includes/classes/ZenxChecksRecon.php';
require_once dirname(__DIR__) . '/admin/includes/classes/ZenxChecksPayroll.php';
// Schema is created by Plugin Manager install/upgrade only.

function zb_e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function zb_token(){ global $messageStack;
    if (!isset($_POST['securityToken']) || !hash_equals((string)($_SESSION['securityToken']??''),(string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch. Please try again.','error');
        zen_redirect(zen_href_link(FILENAME_ZENX_CHECKS));
    } }
function zb_url($view,$extra=''){ return zen_href_link(FILENAME_ZENX_CHECKS,'view='.$view.($extra?'&'.$extra:'')); }
/** Site-specific labor tools: OFF by default in the generic package.
 * Enabled per-site only via zenx_checks_settings labor_check_enabled=1. */
function zb_labor_enabled(){ return ZenxChecksManager::zbSetting('labor_check_enabled','0')==='1'; }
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
if ($view==='labor') $view='dashboard'; // Work Orders tab removed; WO PDF is reached from the order page only
$tokenField = zen_draw_hidden_field('securityToken', $_SESSION['securityToken'] ?? '');

// PDF / file downloads (GET, permission-checked)
if (in_array($view,['work_order_pdf','check_pdf','align_pdf','bill_file','statement_file','csv','payroll_pdf','export'],true)) {
    if (!ZenxChecksManager::canMoney() && $view!=='bill_file') { echo 'Not allowed for your admin profile.'; exit; }
    if ($view==='work_order_pdf') {
        if (!zb_labor_enabled()) { echo 'Work orders are not enabled on this site.'; exit; }
        $oid=(int)($_GET['orders_id']??0);
        [$woData,$woErr]=ZenxChecksManager::workOrderData($oid,(int)ZenxChecksManager::zbSetting('labor_markup_bp','0'));
        if ($woErr) zb_preview_error($woErr);
        ZenxChecksManager::audit('work_order_pdf','order',$oid,['wo'=>$woData['wo'],'installer_cents'=>$woData['installer_cents'],'lines'=>count($woData['lines'])]);
        $pdf=ZenxChecksPdf::renderWorkOrder($woData,ZenxChecksManager::zbSetting('labor_payee_name',''));
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="'.$woData['wo'].'.pdf"');
        header('Content-Length: '.strlen($pdf)); echo $pdf; exit;
    }
    if ($view==='align_pdf') {
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="zen-books-alignment.pdf"');
        echo ZenxChecksPdf::alignmentTest((int)($_GET['account_id']??0), $_GET['style']??null); exit;
    }
    if ($view==='statement_file') {
        $f=ZenxChecksRecon::statementFile((int)($_GET['file_id']??0));
        $path=$f?ZenxChecksRecon::statementPath($f):'';
        if (!$f || $f['status']==='deleted' || !is_file($path)) { echo 'Statement file not found.'; exit; }
        ZenxChecksManager::audit('statement_download','statement_file',(int)$f['file_id'],['file'=>$f['original_filename']]);
        $mime=['csv'=>'text/csv','ofx'=>'application/x-ofx','pdf'=>'application/pdf'][$f['file_type']]??'application/octet-stream';
        header('Content-Type: '.$mime);
        header('Content-Disposition: attachment; filename="'.basename($f['original_filename']).'"');
        readfile($path); exit;
    }
    if ($view==='export') {
        $format=(string)($_GET['format']??'quickbooks_iif');
        $from=(string)($_GET['from']??''); $to=(string)($_GET['to']??'');
        [$fname,$content,$mime,$err]=ZenxChecksRecon::accountingExport($format,(int)($_GET['account_id']??0),$from,$to);
        if ($err) { echo zb_e($err); exit; }
        ZenxChecksManager::audit('accounting_export','report',0,['format'=>$format,'account_id'=>(int)($_GET['account_id']??0),'from'=>$from,'to'=>$to]);
        header('Content-Type: '.$mime); header('Content-Disposition: attachment; filename="'.$fname.'"');
        echo $content; exit;
    }
    if ($view==='csv') {
        $report=(string)($_GET['report']??'');
        $params=['year'=>(int)($_GET['year']??date('Y')),'account_id'=>(int)($_GET['account_id']??0)];
        [$fname,$rows]=in_array($report,['payroll_register','w2'],true)
            ? ZenxChecksPayroll::csvData($report,$params)
            : ZenxChecksRecon::csvData($report,$params);
        ZenxChecksManager::audit('csv_export','report',0,['report'=>$report,'year'=>$params['year']]);
        header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename="'.$fname.'"');
        $out=fopen('php://output','w');
        foreach($rows as $r) fputcsv($out,$r,',','"','\\');
        fclose($out); exit;
    }
    if ($view==='payroll_pdf') {
        $runId=(int)($_GET['run_id']??0);
        $items=array_values(array_filter(ZenxChecksPayroll::runItems($runId),fn($i)=>$i['status']==='finalized'));
        if (isset($_GET['item_id'])) $items=array_values(array_filter($items,fn($i)=>(int)$i['item_id']===(int)$_GET['item_id']));
        foreach($items as $i) ZenxChecksManager::audit('payroll_check_pdf','pay_run_item',(int)$i['item_id'],['check_number'=>$i['check_number'],'style'=>ZenxChecksPdf::validStyle($_GET['style']??null),'signature'=>ZenxChecksManager::setting('JNS_CHECKS_SIGNATURE_ENABLED','0')]);
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="zen-books-payroll-checks.pdf"');
        echo ZenxChecksPdf::renderPayroll($items, $_GET['style']??null); exit;
    }
    if ($view==='bill_file') {
        $f=ZenxChecksManager::billFile((int)($_GET['file_id']??0));
        $path=$f?ZenxChecksManager::privateDir('bills').'/'.basename($f['stored_filename']):'';
        if (!$f || !is_file($path)) { echo 'File not found.'; exit; }
        ZenxChecksManager::audit('bill_file_download','bill',(int)$f['bill_id'],['file'=>$f['original_filename']]);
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
    $payments=array_values(array_filter(ZenxChecksManager::payments($ids),fn($p)=>$p['method']==='check' && $p['status']!=='void'));
    if (!$payments) { echo 'No printable check found — voided checks cannot be reprinted. Void & reissue from the Register instead.'; exit; }
    foreach($payments as $p) ZenxChecksManager::audit('check_pdf','payment',(int)$p['payment_id'],['check_number'=>$p['check_number'],'signature'=>ZenxChecksManager::setting('JNS_CHECKS_SIGNATURE_ENABLED','0')]);
    header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="zen-books-checks.pdf"');
    echo ZenxChecksPdf::render($payments, $_GET['style']??null); exit;
}

if ($_SERVER['REQUEST_METHOD']==='POST') {
    zb_token();
    $action=(string)($_POST['zb_action']??'');
    if (strpos($action,'labor_')===0 && !zb_labor_enabled()) { $messageStack->add_session('Labor tools are not enabled on this site.','error'); zen_redirect(zb_url('dashboard')); }
    $msg=''; $err='';
    if ($action==='pay_preview') {
        $items=[];
        foreach ((array)($_POST['pay']??[]) as $billId=>$amt) {
            if (trim((string)$amt)==='') continue;
            $items[(int)$billId]=['pay'=>ZenxChecksManager::cents($amt),'discount'=>ZenxChecksManager::cents($_POST['discount'][$billId]??'0')];
        }
        $pdate=ZenxChecksManager::validDate($_POST['payment_date']??'') ? (string)($_POST['payment_date']??'') : ZenxChecksManager::today();
        [$payments,$err]=ZenxChecksManager::previewPayments((int)($_POST['account_id']??''),$pdate,$items,(string)($_POST['method']??'check'));
        if ($err) zb_preview_error($err);
        ZenxChecksManager::audit('check_preview','payment',0,['vendors'=>array_map(fn($p)=>['vendor_id'=>(int)$p['vendor_id'],'amount_cents'=>(int)$p['amount_cents']],$payments),'style'=>ZenxChecksPdf::validStyle($_POST['check_style']??null)]);
        $pdf=ZenxChecksPdf::render($payments, $_POST['check_style']??null, true);
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="zen-books-check-preview.pdf"'); header('Content-Length: '.strlen($pdf));
        echo $pdf; exit;
    } elseif ($action==='run_preview') {
        [$items,$err]=ZenxChecksPayroll::previewItems((int)($_POST['run_id']??''));
        if ($err) zb_preview_error($err);
        ZenxChecksManager::audit('payroll_check_preview','pay_run',(int)($_POST['run_id']??''),['items'=>count($items),'style'=>ZenxChecksPdf::validStyle($_POST['check_style']??null)]);
        $pdf=ZenxChecksPdf::renderPayroll($items, $_POST['check_style']??null, true);
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="zen-books-payroll-preview.pdf"'); header('Content-Length: '.strlen($pdf));
        echo $pdf; exit;
    } elseif ($action==='add_vendor') {
        $pt=ZenxChecksManager::payeeType($_POST);
        if (trim((string)($_POST['name']??''))==='') $err=ZenxChecksManager::payeeTypeLabel($pt).' name required.';
        else { ZenxChecksManager::addVendor($_POST); $msg=ZenxChecksManager::payeeTypeLabel($pt).' added.'; }
        $view=(($_POST['return_view']??'')==='payroll')?'payroll':'vendors';
    } elseif ($action==='edit_vendor') {
        if (trim((string)($_POST['name']??''))==='') $err='Name required.';
        else { ZenxChecksManager::updateVendor((int)($_POST['vendor_id']??''),$_POST); $msg=ZenxChecksManager::payeeTypeLabel($_POST).' saved.'; }
        $view='vendors';
    } elseif ($action==='remove_vendor') {
        [$msg,$err]=ZenxChecksManager::removeVendor((int)($_POST['vendor_id']??''));
        $view='vendors';
    } elseif ($action==='reactivate_vendor') {
        [$msg,$err]=ZenxChecksManager::reactivateVendor((int)($_POST['vendor_id']??''));
        $view='vendors';
    } elseif ($action==='add_bill') {
        [$billId,$err]=ZenxChecksManager::addBill($_POST);
        if (!$err && !empty($_FILES['bill_file']['name'])) $err=ZenxChecksManager::attachBillFile($billId,$_FILES['bill_file']);
        if (!$err) { $msg='Bill entered.'; $vv=ZenxChecksManager::vendor((int)($_POST['vendor_id']??'')); $warn=$vv?ZenxChecksManager::creditWarning($vv):''; if ($warn) $msg.=' WARNING: '.$warn; }
        $view='bills';
    } elseif ($action==='pay_run') {
        $items=[];
        foreach ((array)($_POST['pay']??[]) as $billId=>$amt) {
            if (trim((string)$amt)==='') continue;
            $items[(int)$billId]=['pay'=>ZenxChecksManager::cents($amt),'discount'=>ZenxChecksManager::cents($_POST['discount'][$billId]??'0')];
        }
        $method=(string)($_POST['method']??'check');
        [$ids,$err]=ZenxChecksManager::payRun((int)($_POST['account_id']??''),(string)(($_POST['payment_date']??'')?:ZenxChecksManager::today()),(int)($_POST['start_check']??0),$items,(string)($_POST['run_token']??bin2hex(random_bytes(8))),$method);
        if (!$err) {
            $messageStack->add_session($method==='check'?'Checks recorded. Print the PDF at 100% / Actual size, then confirm below.':'Payment recorded.','success');
            zen_redirect(zb_url('printed','ids='.implode(',',$ids).'&style='.urlencode(ZenxChecksPdf::validStyle($_POST['check_style']??null))));
        }
        $view='pay';
    } elseif ($action==='void_payment') {
        $err=ZenxChecksManager::voidPayment((int)($_POST['payment_id']??''),(string)($_POST['reason']??''));
        if (!$err) $msg='Check voided — number burned, bills reopened.';
        $view='register';
    } elseif ($action==='reissue_payment') {
        [$newId,$err]=ZenxChecksManager::reissuePayment((int)($_POST['payment_id']??''),(string)($_POST['reason']??'Reprint'));
        if (!$err) { $messageStack->add_session('Reissued with a new check number.','success'); zen_redirect(zb_url('printed','ids='.$newId)); }
        $view='register';
    } elseif ($action==='register_add') {
        if (!ZenxChecksManager::canMoney()) { $err='Not allowed for your admin profile.'; $view='register'; }
        else { $type=(string)($_POST['type']??''); $amt=ZenxChecksManager::cents(($_POST['amount']??'')); $acctId=(int)($_POST['account_id']??0);
        $types=['deposit','income','interest','fee','withdrawal','tax_transfer','tax_payment','transfer_out','transfer_in','adjustment','other'];
        if (!in_array($type,$types,true)) $err='Pick an entry type.';
        elseif ($amt===0) $err='Enter an amount.';
        elseif (!ZenxChecksManager::account($acctId)) $err='Pick a bank account.';
        else { if (in_array($type,['fee','withdrawal','tax_transfer','tax_payment','transfer_out'],true)) $amt=-abs($amt); else $amt=abs($amt);
        ZenxChecksManager::addRegisterEntry($acctId,(string)(($_POST['entry_date']??'')?:ZenxChecksManager::today()),$type,(string)($_POST['payee']??''),(string)($_POST['memo']??''),$amt);
        $msg='Register entry added.'; } $view='register'; }
    } elseif ($action==='account_transfer') {
        [$ref,$err]=ZenxChecksManager::transfer((int)($_POST['from_account_id']??0),(int)($_POST['to_account_id']??0),(string)(($_POST['entry_date']??'')?:ZenxChecksManager::today()),ZenxChecksManager::cents($_POST['amount']??'0'),(string)($_POST['memo']??''),(string)($_POST['transfer_token']??''));
        if (!$err) $msg='Transfer recorded in both registers (out of one, into the other — not new income).';
        $_POST['account_id']=(int)($_POST['to_account_id']??0); $view='register';
    } elseif ($action==='add_account') {
        [$newAcctId,$err]=ZenxChecksManager::addAccount($_POST);
        if (!$err) { $msg='Account added. Set its opening balance/date to today\'s real balance so past money is not counted twice.'; $_POST['account_id']=$newAcctId; }
        $view='settings';
    } elseif ($action==='confirm_deposit') {
        if (!ZenxChecksManager::canMoney()) $err='Not allowed for your admin profile.';
        elseif ((int)($_POST['account_id']??0)<=0 || !ZenxChecksManager::account((int)($_POST['account_id']??0)) || ZenxChecksManager::cents($_POST['amount']??'')<=0 || trim((string)($_POST['ref']??''))==='') $err='Missing deposit account, amount or reference — nothing posted.';
        elseif (ZenxChecksManager::dbOne("SELECT entry_id FROM zenx_checks_register_entries WHERE source_ref='".ZenxChecksManager::esc((string)($_POST['ref']??''))."' AND status<>'void'")) $err='That suggested deposit was already posted — not posted twice.';
        else { ZenxChecksManager::addRegisterEntry((int)($_POST['account_id']??''),(string)($_POST['entry_date']??''),'deposit','Store/POS sales','Suggested deposit confirmed',ZenxChecksManager::cents(($_POST['amount']??'')),(string)($_POST['ref']??''));
        ZenxChecksManager::markDepositHandled((string)($_POST['base_ref']??''),(int)($_POST['max_id']??0)); }
        if (!$err) $msg='Deposit posted to register.'; $view='register';
    } elseif ($action==='dismiss_deposit') {
        if (!ZenxChecksManager::canMoney()) $err='Not allowed for your admin profile.';
        elseif (!ZenxChecksManager::dismissDepositSuggestion((int)($_POST['account_id']??0),(string)($_POST['entry_date']??''))) $err='That suggested deposit is no longer showing — nothing changed.';
        else $msg='Marked already handled — nothing posted. That day will not be suggested again.';
        $view='register';
    } elseif ($action==='deposits_start_fresh') {
        if (!ZenxChecksManager::canMoney()) $err='Not allowed for your admin profile.';
        else { $n=ZenxChecksManager::startFreshDepositSuggestions((int)($_POST['account_id']??0));
        $msg=$n ? 'Started fresh: '.$n.' suggested day(s) marked already handled, nothing posted. Only new sales will be suggested from here.' : 'Already fresh — no suggested deposits showing.'; }
        $view='register';
    } elseif ($action==='recon_begin') {
        [$rid,$err]=ZenxChecksRecon::beginRecon((int)($_POST['account_id']??''),(string)($_POST['statement_date']??''),ZenxChecksManager::cents($_POST['ending_balance']??'0'),(string)($_POST['notes']??''));
        if (!$err) $msg='Reconciliation started/resumed. Tick what cleared — difference must hit $0.00.';
        $view='reconcile';
    } elseif ($action==='recon_header') {
        $err=ZenxChecksRecon::updateReconHeader((int)($_POST['recon_id']??''),(string)($_POST['statement_date']??''),ZenxChecksManager::cents($_POST['ending_balance']??'0'),(string)($_POST['notes']??''));
        if (!$err) $msg='Statement date/balance saved.';
        $view='reconcile';
    } elseif ($action==='recon_save') {
        $err=ZenxChecksRecon::saveTicks((int)($_POST['recon_id']??''),(array)($_POST['tick']??[]));
        if (!$err) $msg='Saved. You can leave and resume this reconciliation any time.';
        $view='reconcile';
    } elseif ($action==='recon_finalize') {
        $err=ZenxChecksRecon::saveTicks((int)($_POST['recon_id']??''),(array)($_POST['tick']??[]));
        if (!$err) $err=ZenxChecksRecon::finalizeRecon((int)($_POST['recon_id']??''));
        if (!$err) $msg='Balanced! Reconciliation finalized and cleared items locked.';
        $view='reconcile';
    } elseif ($action==='recon_reopen') {
        $err=ZenxChecksRecon::reopenRecon((int)($_POST['recon_id']??''),(string)($_POST['reason']??''));
        if (!$err) $msg='Reconciliation reopened (audited). Items are unlocked but still ticked.';
        $view='reconcile';
    } elseif ($action==='statement_upload') {
        [$fid,$err,$needsMap]=ZenxChecksRecon::uploadStatement((int)($_POST['account_id']??''),$_FILES['statement_file']??[]);
        if ($fid && !$err) $msg=$needsMap?'Statement stored — now tell Zen Books which columns are which.':'Statement uploaded and parsed. Review the match suggestions.';
        elseif ($fid && $err) { $msg='Statement stored.'; }
        if ($fid) { if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
            zen_redirect(zb_url('statement','file_id='.$fid.'&account_id='.(int)($_POST['account_id']??''))); }
        $view='reconcile';
    } elseif ($action==='statement_map') {
        $fid=(int)($_POST['file_id']??'');
        $err=ZenxChecksRecon::parseCsv($fid,(array)($_POST['map']??[]));
        if (!$err) $msg='Statement parsed and mapping remembered for this account. Review matches below.';
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('statement','file_id='.$fid.'&account_id='.(int)($_POST['account_id']??0)));
    } elseif ($action==='statement_delete') {
        $err=ZenxChecksRecon::deleteStatement((int)($_POST['file_id']??''));
        if (!$err) $msg='Statement file and its parsed lines deleted (audited).';
        $view='reconcile';
    } elseif ($action==='statement_purge') {
        [$n,$err]=ZenxChecksRecon::purgeOldStatements();
        if (!$err) $msg=$n.' old statement(s) purged per retention setting.';
        $view='reconcile';
    } elseif ($action==='statement_rematch') {
        if (!ZenxChecksManager::canMoney()) { $messageStack->add_session('Not allowed for your admin profile.','error'); zen_redirect(zb_url('statement','file_id='.(int)($_POST['file_id']??'').'&account_id='.(int)($_POST['account_id']??0))); }
        $n=ZenxChecksRecon::suggestMatches((int)($_POST['file_id']??''));
        $msg=$n.' match suggestion(s). Nothing clears until you confirm.';
        if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('statement','file_id='.(int)($_POST['file_id']??'').'&account_id='.(int)($_POST['account_id']??0)));
    } elseif (in_array($action,['match_confirm','match_confirm_all','match_reject','match_reset','match_ignore','match_add_entry','match_manual'],true)) {
        $fid=(int)($_POST['file_id']??0); $lid=(int)($_POST['line_id']??0);
        if ($action==='match_confirm') $err=ZenxChecksRecon::confirmMatch($lid);
        elseif ($action==='match_manual') $err=ZenxChecksRecon::confirmMatch($lid,(int)($_POST['entry_id']??0));
        elseif ($action==='match_confirm_all') { [$n,$err]=ZenxChecksRecon::confirmAllMatches($fid); if (!$err) $msg=$n.' match(es) confirmed and ticked in the reconciliation.'; }
        elseif ($action==='match_reject') $err=ZenxChecksRecon::rejectMatch($lid);
        elseif ($action==='match_reset') { $err=ZenxChecksRecon::resetLine($lid); if (!$err) ZenxChecksRecon::suggestMatches($fid); }
        elseif ($action==='match_ignore') $err=ZenxChecksRecon::ignoreLine($lid,(string)($_POST['reason']??''));
        elseif ($action==='match_add_entry') $err=ZenxChecksRecon::addEntryFromLine($lid,(string)($_POST['entry_type']??''),(string)($_POST['payee']??''),(string)($_POST['memo']??''));
        if (!$err && !$msg) $msg='Done — see the Reconcile tab for the live difference.';
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('statement','file_id='.$fid.'&account_id='.(int)($_POST['account_id']??0)));
    } elseif ($action==='employee_save') {
        [$eid,$err]=ZenxChecksPayroll::saveEmployee($_POST);
        if (!$err) $msg='Employee saved.';
        $view='payroll';
    } elseif ($action==='recurring_add') {
        $err=ZenxChecksPayroll::addRecurring($_POST);
        if (!$err) $msg='Recurring earning/deduction added.';
        $view='payroll';
    } elseif ($action==='recurring_toggle') {
        $rid=(int)($_POST['recurring_id']??0); $err=$rid>0?ZenxChecksPayroll::toggleRecurring($rid,!empty($_POST['active'])):'Missing recurring item.';
        if (!$err) $msg='Updated.';
        $view='payroll';
    } elseif ($action==='run_create') {
        [$rid,$err]=ZenxChecksPayroll::createRun((int)($_POST['account_id']??''),(string)($_POST['period_start']??''),(string)($_POST['period_end']??''),(string)($_POST['pay_date']??''),(string)($_POST['frequency']??'weekly'));
        if (!$err) { $messageStack->add_session('Pay run created. Add employees and hours.','success');
            zen_redirect(zb_url('payroll_run','run_id='.$rid)); }
        $view='payroll';
    } elseif ($action==='run_add_item') {
        $opts=['hours_regular'=>$_POST['hours_regular']??0,'hours_overtime'=>$_POST['hours_overtime']??0,
          'import_hours'=>!empty($_POST['import_hours']),
          'bonus_cents'=>ZenxChecksManager::cents($_POST['bonus']??'0'),
          'commission_cents'=>ZenxChecksManager::cents($_POST['commission']??'0'),
          'other_cents'=>ZenxChecksManager::cents($_POST['other_amount']??'0'),
          'other_label'=>$_POST['other_label']??'Other earnings','other_taxable'=>!empty($_POST['other_taxable']),
          'extra_deduction_cents'=>ZenxChecksManager::cents($_POST['extra_deduction']??'0'),
          'extra_deduction_label'=>$_POST['extra_deduction_label']??'Other deduction',
          'extra_deduction_pre_tax'=>!empty($_POST['extra_deduction_pre_tax'])];
        [$iid,$err,$flags]=ZenxChecksPayroll::addItem((int)($_POST['run_id']??''),(int)($_POST['employee_id']??''),$opts);
        if (!$err) $msg='Employee added and calculated.'.($flags?' Hours flags: '.implode(' ',$flags):'');
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('payroll_run','run_id='.(int)($_POST['run_id']??'')));
    } elseif ($action==='run_remove_item') {
        $err=ZenxChecksPayroll::removeItem((int)($_POST['item_id']??''));
        if (!$err) $msg='Removed from run.';
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('payroll_run','run_id='.(int)($_POST['run_id']??'')));
    } elseif ($action==='run_finalize') {
        [$ids,$err]=ZenxChecksPayroll::finalizeRun((int)($_POST['run_id']??''),(int)($_POST['start_check']??0));
        if (!$err) $msg='Payroll finalized — checks recorded in the register. Print the PDF at 100% / Actual size.';
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('payroll_run','run_id='.(int)($_POST['run_id']??'').'&style='.urlencode(ZenxChecksPdf::validStyle($_POST['check_style']??null))));
    } elseif ($action==='payroll_void') {
        $err=ZenxChecksPayroll::voidPayrollCheck((int)($_POST['item_id']??''),(string)($_POST['reason']??''));
        if (!$err) $msg='Payroll check voided — number burned. Reissue when ready.';
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('payroll_run','run_id='.(int)($_POST['run_id']??'')));
    } elseif ($action==='payroll_reissue') {
        [$cn,$err]=ZenxChecksPayroll::reissuePayrollCheck((int)($_POST['item_id']??''));
        if (!$err) $msg='Reissued as check #'.$cn.'.';
        if ($err) $messageStack->add_session($err,'error'); if ($msg) $messageStack->add_session($msg,'success');
        zen_redirect(zb_url('payroll_run','run_id='.(int)($_POST['run_id']??'')));
    } elseif ($action==='labor_job_save') {
        [$jobId,$err]=ZenxChecksManager::saveLaborJob([
            'job_id'=>(int)($_POST['job_id']??0),'job_name'=>$_POST['job_name']??'','work_order'=>$_POST['job_wo']??'',
            'payee_name'=>$_POST['job_payee']??'','labor_cents'=>ZenxChecksManager::cents($_POST['job_labor']??'0'),
            'paid_bp'=>(int)round(((float)($_POST['job_paid_pct']??100))*100),
            'markup_bp'=>!empty($_POST['job_no_markup'])?0:(int)round(((float)($_POST['job_markup_pct']??25))*100),
            'status'=>$_POST['job_status']??'quoted','notes'=>$_POST['job_notes']??'']);
        if (!$err) $msg='In-house job saved.';
        $view='labor';
    } elseif ($action==='labor_job_status') {
        $err=ZenxChecksManager::setLaborJobStatus((int)($_POST['job_id']??0),(string)($_POST['job_status']??''));
        if (!$err) $msg='Job status updated.';
        $view='labor';
    } elseif ($action==='labor_bill') {
        // Labor Check calculator -> contractor bill, then Pay Bills to write the check.
        $payee=trim((string)($_POST['labor_payee']??''));
        $job=trim((string)($_POST['labor_job']??''));
        $wo=trim((string)($_POST['labor_wo']??''));
        $laborCents=ZenxChecksManager::cents($_POST['labor_total']??'0');
        $paidBp=(int)round(((float)($_POST['labor_paid_pct']??100))*100);
        $markupBp=!empty($_POST['labor_no_markup']) ? 0 : (int)round(((float)($_POST['labor_markup_pct']??25))*100);
        [$installerCents,$storeCents,$paidLaborCents]=ZenxChecksManager::laborCheckCalc($laborCents,$paidBp,$markupBp);
        if ($payee==='') $err='Enter who the labor check is written to.';
        elseif ($laborCents<=0) $err='Enter the customer labor total for the job.';
        elseif ($installerCents<=0) $err='Installer amount came out $0 — check the labor total and % paid.';
        else {
            $vid=ZenxChecksManager::contractorByName($payee);
            $inv=($wo!==''?$wo:'LABOR').'-LABOR-'.date('Ymd');
            if (!empty($_POST['labor_invoice'])) $inv=trim((string)$_POST['labor_invoice']);
            $memo='Labor check'.($job!==''?' — '.$job:'').($wo!==''?' ('.$wo.')':'')
                .': customer labor '.ZenxChecksManager::money($laborCents)
                .', '.rtrim(rtrim(number_format($paidBp/100,2),'0'),'.').'% paid = '.ZenxChecksManager::money($paidLaborCents)
                .($markupBp>0 ? ', less store '.rtrim(rtrim(number_format($markupBp/100,2),'0'),'.').'% markup (store keeps '.ZenxChecksManager::money($storeCents).')' : ', no store markup')
                .'. Installer check '.ZenxChecksManager::money($installerCents).'.';
            [$billId,$err]=ZenxChecksManager::addBill(['vendor_id'=>$vid,'invoice_number'=>$inv,'bill_date'=>ZenxChecksManager::today(),'due_date'=>ZenxChecksManager::today(),'amount'=>number_format($installerCents/100,2,'.',''),'memo'=>$memo,'line_description'=>$memo,'category'=>'Installation labor']);
            if (!$err) {
                ZenxChecksManager::setZbSetting('labor_payee_name',$payee);
                ZenxChecksManager::setZbSetting('labor_markup_bp',(string)$markupBp);
                ZenxChecksManager::saveLaborJob(['job_name'=>$job!==''?$job:'Labor job','work_order'=>$wo,'payee_name'=>$payee,'labor_cents'=>$laborCents,'paid_bp'=>$paidBp,'markup_bp'=>$markupBp,'status'=>in_array(($_POST['labor_job_status']??''),array_keys(ZenxChecksManager::laborJobStatuses()),true)?$_POST['labor_job_status']:'customer_paid','bill_id'=>$billId,'notes'=>$memo]);
                ZenxChecksManager::audit('labor_check_bill','bill',$billId,['payee'=>$payee,'job'=>$job,'wo'=>$wo,'labor_cents'=>$laborCents,'paid_bp'=>$paidBp,'markup_bp'=>$markupBp,'installer_cents'=>$installerCents,'store_cents'=>$storeCents]);
                $messageStack->add_session('Labor bill entered: '.ZenxChecksManager::money($installerCents).' to '.$payee.' (store keeps '.ZenxChecksManager::money($storeCents).'). Tick Pay in full below, Preview, then Record & Print the check.','success');
                zen_redirect(zb_url('pay'));
            }
        }
        $view='labor';
    } elseif ($action==='save_settings') {
        if (!ZenxChecksManager::canMoney()) $err='Not allowed for your admin profile.';
        else {
            $allowedProfiles=array_values(array_unique(array_filter(array_map('intval',explode(',',preg_replace('/[^0-9,]/','',(string)($_POST['allowed_profiles']??'')))))));
            if (!in_array(1,$allowedProfiles,true)) array_unshift($allowedProfiles,1);
            ZenxChecksManager::setSetting('JNS_CHECKS_ALLOWED_PROFILES',implode(',',$allowedProfiles));
            $tz=(string)($_POST['timezone']??''); if (in_array($tz,timezone_identifiers_list(),true)) ZenxChecksManager::setZbSetting('timezone',$tz);
            ZenxChecksManager::setZbSetting('service_model_prefix',substr(trim((string)($_POST['service_model_prefix']??'')),0,32));
            ZenxChecksManager::setZbSetting('excluded_order_status_ids',preg_replace('/[^0-9,]/','',(string)($_POST['excluded_order_status_ids']??'')));
            ZenxChecksManager::setSetting('JNS_CHECKS_SIGNATURE_ENABLED',!empty($_POST['signature_enabled'])?'1':'0');
            if (!empty($_FILES['signature_file']['name'])) {
                $ext=strtolower(pathinfo($_FILES['signature_file']['name'],PATHINFO_EXTENSION));
                $tmp=(string)($_FILES['signature_file']['tmp_name']??'');
                $info=($tmp!=='' && is_uploaded_file($tmp)) ? @getimagesize($tmp) : false;
                $typeOk=$info!==false && (($ext==='png' && $info[2]===IMAGETYPE_PNG) || (in_array($ext,['jpg','jpeg'],true) && $info[2]===IMAGETYPE_JPEG)) && ZenxChecksManager::validSignatureImage($tmp);
                if (($perr=ZenxChecksManager::privateDirError())!=='') $err=$perr;
                elseif (!in_array($ext,['png','jpg','jpeg'],true)) $err='Signature must be PNG or JPG.';
                elseif (!$typeOk) $err='That signature image is damaged or is not really a PNG/JPG — it was not saved. Upload a good image.';
                else {
                    $stored=bin2hex(random_bytes(12)).'.'.$ext;
                    $oldSig=ZenxChecksManager::setting('JNS_CHECKS_SIGNATURE_FILE','');
                    if (move_uploaded_file($tmp,ZenxChecksManager::privateDir('signature').'/'.$stored)) {
                        ZenxChecksManager::setSetting('JNS_CHECKS_SIGNATURE_FILE',$stored);
                        if ($oldSig && basename($oldSig)!==$stored) @unlink(ZenxChecksManager::privateDir('signature').'/'.basename($oldSig));
                    } else $err='Signature image could not be saved.';
                }
            }
            // account alignment / next check / opening
            $aid=(int)($_POST['account_id']??'');
            ZenxChecksManager::dbQ("UPDATE zenx_checks_bank_accounts SET name='".ZenxChecksManager::esc(trim((string)($_POST['account_name']??''))?:'Operating')."', bank_name='".ZenxChecksManager::esc($_POST['bank_name']??'')."', account_type='".ZenxChecksManager::esc(ZenxChecksManager::accountType((string)($_POST['account_type']??'bank')))."', opening_date='".(ZenxChecksManager::validDate($_POST['opening_date']??'')?($_POST['opening_date']??''):ZenxChecksManager::today())."', align_x=".(int)($_POST['align_x']??'').", align_y=".(int)($_POST['align_y']??'').", next_check_number=".max(1,(int)($_POST['next_check_number']??'')).", opening_balance_cents=".ZenxChecksManager::cents(($_POST['opening_balance']??'')).", account_last4='".ZenxChecksManager::esc(substr(preg_replace('/\D/','',(string)($_POST['account_last4']??'')),-4))."' WHERE account_id=$aid");
            // check style + per-style alignment + retention + tax settings
            ZenxChecksManager::setZbSetting('check_style',ZenxChecksPdf::validStyle($_POST['check_style']??null));
            foreach(array_keys(ZenxChecksPdf::styles()) as $st){
                if (isset($_POST['align'][$st]['x'])) ZenxChecksManager::setZbSetting('align_'.$st.'_x',(string)(int)$_POST['align'][$st]['x']);
                if (isset($_POST['align'][$st]['y'])) ZenxChecksManager::setZbSetting('align_'.$st.'_y',(string)(int)$_POST['align'][$st]['y']);
            }
            if (isset($_POST['align_amount_x'])) ZenxChecksManager::setZbSetting('align_amount_x',(string)(int)$_POST['align_amount_x']);
            if (isset($_POST['align_amount_y'])) ZenxChecksManager::setZbSetting('align_amount_y',(string)(int)$_POST['align_amount_y']);
            if (isset($_POST['retention_months'])) {
                ZenxChecksManager::setZbSetting('statement_retention_months',(string)max(0,(int)($_POST['retention_months']??'')));
                ZenxChecksManager::setSetting('JNS_CHECKS_STATEMENT_RETENTION_MONTHS',(string)max(0,(int)($_POST['retention_months']??'')));
            }
            foreach(['tax_ss_rate_bp','tax_medicare_rate_bp','tax_medicare_additional_rate_bp','tax_futa_rate_bp','tax_suta_rate_bp','tax_state_rate_bp'] as $k){
                if (isset($_POST[$k]) && $_POST[$k]!=='') ZenxChecksManager::setZbSetting($k,(string)(int)round(((float)$_POST[$k])*100));
            }
            foreach(['tax_ss_wage_base_cents','tax_medicare_additional_threshold_cents','tax_futa_wage_base_cents','tax_suta_wage_base_cents','tax_std_deduction_single_cents','tax_std_deduction_married_cents','tax_std_deduction_head_cents'] as $k){
                if (isset($_POST[$k]) && $_POST[$k]!=='') ZenxChecksManager::setZbSetting($k,(string)ZenxChecksManager::cents($_POST[$k]));
            }
            if (!empty($_POST['tax_federal_brackets_json'])) {
                $bj=json_decode(html_entity_decode(html_entity_decode((string)($_POST['tax_federal_brackets_json']??''),ENT_QUOTES,'UTF-8'),ENT_QUOTES,'UTF-8'),true);
                if (is_array($bj)) ZenxChecksManager::setZbSetting('tax_federal_brackets_json',json_encode($bj));
                else $err='Federal brackets JSON was not valid — brackets unchanged.';
            }
            ZenxChecksManager::audit('settings_change','settings',0,['signature'=>!empty($_POST['signature_enabled'])?1:0,'check_style'=>ZenxChecksPdf::validStyle($_POST['check_style']??null)]);
            if (!$err) $msg='Settings saved.';
        }
        $view='settings';
    }
    if ($err) $messageStack->add_session($err,'error');
    if ($msg) $messageStack->add_session($msg,'success');
    zen_redirect(zb_url($view, isset($_POST['account_id'])?'account_id='.(int)$_POST['account_id']:''));
}

$accounts=ZenxChecksManager::accounts();
$accountId=(int)($_GET['account_id']??($accounts[0]['account_id']??0));
$tabs=['dashboard'=>'Dashboard','bills'=>'Bills','pay'=>'Pay Bills','vendors'=>'Vendors','register'=>'Register','reconcile'=>'Reconcile','reports'=>'Reports','payroll'=>'Payroll','settings'=>'Settings','audit'=>'Audit Log'];
$tabOn=in_array($view,['statement'],true)?'reconcile':(in_array($view,['payroll_run'],true)?'payroll':$view);
?>
<!doctype html><html <?php echo HTML_PARAMS; ?>><head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zb-wrap{padding:16px 18px 90px;max-width:1280px;color:#1c2733}
body.zenx-admin-skin.zenx-dark .zb-wrap{color:#e2e8f0}
.zb-wrap h1{margin:4px 0 8px}
body.zenx-admin-skin.zenx-dark .zb-wrap h1{color:#fff}
.zb-sub{opacity:.78;margin:0 0 10px;max-width:980px}
.zb-tabs{display:flex;flex-wrap:wrap;gap:8px;margin:14px 0;position:sticky;top:0;z-index:30;padding:10px 0;background:#f4f6f9}
body.zenx-admin-skin.zenx-dark .zb-tabs{background:#161b22}
.zb-tabs a{padding:11px 24px;font-size:16px;font-weight:700;border-radius:999px;border:2px solid #2b6cb0;color:#2b6cb0;background:#fff;text-decoration:none}
.zb-tabs a:hover{background:#e8f1fa;color:#1d4e79;text-decoration:none}
.zb-tabs a.on{background:#2b6cb0;color:#fff}
body.zenx-admin-skin.zenx-dark .zb-tabs a{background:#1e242e;color:#8fc1f0;border-color:#8fc1f0}
body.zenx-admin-skin.zenx-dark .zb-tabs a:hover{background:#27313f;color:#bcd9f7}
body.zenx-admin-skin.zenx-dark .zb-tabs a.on{background:#2b6cb0;color:#fff;border-color:#2b6cb0}
.zb-card{background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:16px 18px;margin:14px 0;color:#1c2733;box-shadow:0 1px 4px rgba(0,0,0,.06);overflow-x:auto}
body.zenx-admin-skin.zenx-dark .zb-card{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zb-card h2,.zb-card h3{margin-top:0}
body.zenx-admin-skin.zenx-dark .zb-card h2,body.zenx-admin-skin.zenx-dark .zb-card h3,body.zenx-admin-skin.zenx-dark .zb-card h4{color:#fff}
.zb-card-info{background:#f4f8ff}
body.zenx-admin-skin.zenx-dark .zb-card-info{background:#22314a}
.zb-card.zb-collapsed>*:not(h2):not(h3):not(.zb-collapse-btn){display:none!important}
.zb-collapse-btn{float:right;border-radius:999px;border:1px solid #2b6cb0;background:transparent;color:#2b6cb0;font-weight:700;padding:3px 12px;cursor:pointer}
body.zenx-admin-skin.zenx-dark .zb-collapse-btn{color:#8fc1f0;border-color:#8fc1f0}
.zb-chips{display:flex;gap:10px;flex-wrap:wrap;margin:10px 0}
.zb-chip{background:#eef3f8;border:1px solid #cfdce9;border-radius:999px;padding:7px 16px;font-weight:700;color:#1b3a5c}
body.zenx-admin-skin.zenx-dark .zb-chip{background:#27313f;border-color:#3d4a5a;color:#cfe2f5}
.zb-badge{display:inline-block;padding:3px 10px;border-radius:999px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;white-space:nowrap}
body.zenx-admin-skin.zenx-dark .zb-badge{background:#31435a;color:#d6e7f8}
.zb-badge.zb-good{background:#dff2e2;color:#14532d}
.zb-badge.zb-bad{background:#fbe0e0;color:#7f1d1d}
.zb-badge.zb-warn{background:#fdf0d3;color:#713f12}
body.zenx-admin-skin.zenx-dark .zb-badge.zb-good{background:#1d4028;color:#b7e4c7}
body.zenx-admin-skin.zenx-dark .zb-badge.zb-bad{background:#4a2222;color:#f3c2c2}
body.zenx-admin-skin.zenx-dark .zb-badge.zb-warn{background:#4a3a17;color:#f5dfae}
.zb-toolbar{position:sticky;top:64px;z-index:20;display:flex;gap:12px;flex-wrap:wrap;align-items:end;background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:14px 16px;margin:14px 0;color:#1c2733}
body.zenx-admin-skin.zenx-dark .zb-toolbar{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zb-toolbar label{display:block;font-weight:700;margin:0 0 4px}
.zb-toolbar .zb-grow{flex:1 1 280px}
.zb-help{opacity:.75;font-size:13px;margin-top:3px}
.zb-wrap input,.zb-wrap select,.zb-wrap textarea{border-radius:8px;padding:6px 9px;max-width:100%}
body.zenx-admin-skin.zenx-dark .zb-wrap input,body.zenx-admin-skin.zenx-dark .zb-wrap select,body.zenx-admin-skin.zenx-dark .zb-wrap textarea{background:#232b36;color:#dde3ea;border:1px solid #3a4452}
body.zenx-admin-skin.zenx-dark .zb-wrap input[type="checkbox"]{accent-color:#2b6cb0}
.zb-wrap button{border-radius:999px;padding:7px 16px;font-weight:700;cursor:pointer}
body.zenx-admin-skin.zenx-dark .zb-wrap button{background:#27313f;color:#e2e8f0;border:1px solid #3d4a5a}
.zb-wrap table{width:100%;border-collapse:collapse}
.zb-wrap th,.zb-wrap td{padding:8px 10px;border-bottom:1px solid #e6edf4;text-align:left;vertical-align:top}
body.zenx-admin-skin.zenx-dark .zb-wrap th,body.zenx-admin-skin.zenx-dark .zb-wrap td{border-bottom-color:#333c48}
.zb-wrap .r{text-align:right}
.zb-big{font-size:26px;font-weight:700}
.void td{text-decoration:line-through;opacity:.6}
tr.zb-row-bad>td{background:#ffe9e9!important;color:#6b1111!important}
tr.zb-row-warn>td{background:#fff4d6!important;color:#6b4a00!important}
body.zenx-admin-skin.zenx-dark tr.zb-row-bad>td{background:#4a2222!important;color:#f3c2c2!important}
body.zenx-admin-skin.zenx-dark tr.zb-row-warn>td{background:#4a3a17!important;color:#f5dfae!important}
.zb-warn-box{background:#ffe9e9;padding:8px;border-radius:8px}
body.zenx-admin-skin.zenx-dark .zb-warn-box{background:#4a2222;color:#f3c2c2}
.zb-field{display:inline-grid;grid-template-columns:minmax(120px,auto) auto;gap:4px 12px;align-items:center;margin:0 18px 12px 0;vertical-align:top}
.zb-field>span{font-weight:700}
.zb-field small{grid-column:2;font-weight:400;opacity:.75}
.zb-section{border:1px solid #dbe3ec;border-radius:12px;margin:14px 0;background:#fff;overflow:hidden;color:#1c2733}
body.zenx-admin-skin.zenx-dark .zb-section{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zb-section>summary{cursor:pointer;font-size:17px;font-weight:700;padding:15px 18px;list-style:none}
.zb-section>summary::-webkit-details-marker{display:none}
.zb-section>summary:before{content:"\25B8 ";color:#2b6cb0}
.zb-section[open]>summary:before{content:"\25BE "}
.zb-rows{padding:2px 18px 14px}
.zb-row{display:grid;grid-template-columns:minmax(220px,1fr) minmax(240px,1.2fr);gap:18px;padding:13px 0;border-top:1px solid #e6edf4;align-items:start}
body.zenx-admin-skin.zenx-dark .zb-row{border-top-color:#333c48}
.zb-row label{font-weight:700;display:block;margin:0}
.zb-savebar{position:fixed;bottom:14px;left:50%;transform:translateX(-50%);width:min(1100px,94vw);z-index:60;display:none;gap:14px;align-items:center;flex-wrap:wrap;background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:13px 16px;margin-top:16px;box-shadow:0 -2px 10px rgba(0,0,0,.12);color:#1c2733}
.zb-savebar.on{display:flex}
.zb-savebar-inline{position:sticky;bottom:0;left:auto;transform:none;width:auto;z-index:25}
body.zenx-admin-skin.zenx-dark .zb-savebar{background:#232b36;border-color:#39434f;color:#e2e8f0}
.zb-unsaved{font-weight:700;color:#92400e;background:#fef3c7;border-radius:999px;padding:5px 13px}
body.zenx-admin-skin.zenx-dark .zb-unsaved{color:#fde68a;background:#4a3a17}
@media(max-width:760px){.zb-wrap{padding:14px 12px 90px}.zb-row{grid-template-columns:1fr;gap:6px}.zb-toolbar{top:0}.zb-tabs a{padding:9px 17px;font-size:15px}.zb-field{grid-template-columns:1fr}.zb-field small{grid-column:1}}
</style>
</head><body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="zb-wrap">
<h1>zenX Zen Books</h1>
<div class="zb-tabs"><?php foreach($tabs as $k=>$label): ?><a class="<?php echo $tabOn===$k?'on':''; ?>" href="<?php echo zb_url($k); ?>"><?php echo $label; ?></a><?php endforeach; ?></div>
<?php $zbHelp=[
 'dashboard'=>'Bank available balance and store profit side by side — labor profit stays separate and is never combined into store profit. Check the due-date tracker and tax reserve before spending.',
 'bills'=>'Enter each vendor/contractor invoice once (same vendor + invoice # twice is blocked). Attach the bill PDF/photo/email if you have it. Credit memo = negative amount.',
 'pay'=>'Tick Pay in full per bill (or type a partial Pay $; blank = skip). Preview is watermarked, uses no check number and records nothing. Record & Print is the real thing — one check per vendor.',
 'vendors'=>'Vendor = materials/supplies. Contractor = person/crew doing work, paid through Bills / Pay Bills and 1099-tracked, never W-2 payroll. Remove hides a payee from pick lists; history is kept.',
 'register'=>'Every check, deposit, fee and transfer with running balance. Void needs a reason and reopens the bills. Confirm suggested deposits only after adjusting to the real bank deposit.',
 'reconcile'=>'Upload the bank statement, review match suggestions (nothing auto-clears), tick cleared items — the difference must be $0.00 to finalize. Save and resume any time.',
 'reports'=>'AP aging, vendor history, 1099 totals, outstanding checks and accounting exports (CSV / QuickBooks / Xero / Sage / OFX) for your accountant. Downloads are audit-logged.',
 'payroll'=>'Proper W-2 payroll in employees\' own names (SSN last-4 only). Federal withholding is an ESTIMATE — verify tax settings with your accountant / IRS Pub 15-T. Preview checks before finalizing.',
 'payroll_run'=>'Review gross-to-net and tax liability, preview the checks (watermarked, no check number used), then finalize to issue payroll checks with pay stubs into the register.',
 'statement'=>'Review statement match suggestions bucket by bucket — confirm, reject, add or ignore. Nothing is ever auto-cleared.',
 'settings'=>'Bank accounts, opening balance/date, next check number, check style and alignment, statement retention and payroll tax settings. Never enter a full bank account or routing number — checks use pre-printed MICR stock.',
 'audit'=>'Append-only log of money actions: who did what, when. Downloads and settings changes are recorded here too.',
]; $zbHelpText=$zbHelp[$view]??$zbHelp[$tabOn]??''; ?>
<div class="zb-card"><h2><?php echo zb_e($tabs[$tabOn]??'Zen Books'); ?></h2>
<?php if ($zbHelpText!==''): ?><p class="zb-sub"><?php echo zb_e($zbHelpText); ?></p><?php endif; ?>
<div class="zb-chips"><span class="zb-chip"><?php echo zb_e($tabs[$tabOn]??$view); ?></span><span class="zb-chip"><?php echo count($accounts); ?> account<?php echo count($accounts)===1?'':'s'; ?></span><span class="zb-chip"><?php echo ZenxChecksManager::canMoney()?'Money access: print / void / settings':'View + enter bills only'; ?></span><span class="zb-chip">v1.0.16</span></div></div>
<div class="zb-toolbar"><div class="zb-grow"><label for="zbSearch">Search this page</label>
<input type="search" id="zbSearch" placeholder="Vendor, invoice, amount, setting&hellip;" style="width:100%"></div>
<button type="button" id="zbExpand">Expand all</button>
<button type="button" id="zbCollapse">Collapse all</button>
<span class="zb-help" id="zbNoMatch" style="display:none">Nothing on this page matches that search.</span></div>
<div class="zb-savebar" id="zbSaveBar"><span class="zb-unsaved">Unsaved changes</span>
<button type="button" id="zbStickySave">Save</button>
<span class="zb-help">You have unsaved changes on this form — save before leaving this page, or they are lost. Nothing is recorded until you save.</span></div>
<?php if (ZenxChecksManager::zbSetting('legacy_tables_unrecovered','')!==''): ?><div class="zb-card" style="border-color:#c0392b"><strong>Warning:</strong> older Zen Books tables (jns_checks_*) still hold books, and the current tables also hold real entries, so the installer changed nothing rather than mix them. Back up, then ask for help merging before entering more money; the old tables are untouched.</div><?php endif; ?>
<?php if (!ZenxChecksManager::canMoney()): ?><div class="zb-card"><strong>Note:</strong> your admin profile can view/enter bills but not print, void, or change settings.</div><?php endif; ?>

<?php if ($view==='dashboard'): $d=ZenxChecksManager::dashboard(); $period=in_array($_GET['period']??'',['month','last_month','ytd'],true)?$_GET['period']:'month'; $sp=ZenxChecksRecon::storeProfit($period); ?>
<div class="zb-card"><div class="zb-big"><?php echo ZenxChecksManager::money($d['open_cents']); ?> owed to vendors</div>
<?php echo $d['open_n']; ?> open bills · <?php echo ZenxChecksManager::money($d['due_week_cents']); ?> due within 7 days ·
<?php echo $d['outstanding_n']; ?> outstanding vendor checks (<?php echo ZenxChecksManager::money($d['outstanding_cents']); ?>)</div>
<div style="display:flex;gap:14px;flex-wrap:wrap;align-items:flex-start">
<div style="flex:1;min-width:320px">
<?php foreach($accounts as $a): $bs=ZenxChecksRecon::bankSummary((int)$a['account_id']); ?>
<div class="zb-card"><h3><?php echo zb_e(ZenxChecksManager::accountTypeLabel($a)); ?> — <?php echo zb_e(ZenxChecksManager::accountLabel($a)); ?><?php echo $a['account_last4']?' …'.zb_e($a['account_last4']):''; ?></h3>
<table>
<tr><td>Cleared balance (opening + cleared)</td><td class="r"><?php echo ZenxChecksManager::money($bs['cleared_balance_cents']); ?></td></tr>
<tr><td>Less outstanding checks (<?php echo $bs['outstanding_checks_n']; ?>)</td><td class="r">−<?php echo ZenxChecksManager::money($bs['outstanding_checks_cents']); ?></td></tr>
<?php if ($bs['other_uncleared_out_cents']): ?><tr><td>Less other uncleared withdrawals/fees</td><td class="r">−<?php echo ZenxChecksManager::money($bs['other_uncleared_out_cents']); ?></td></tr><?php endif; ?>
<tr><td>Plus deposits in transit</td><td class="r">+<?php echo ZenxChecksManager::money($bs['deposits_in_transit_cents']); ?></td></tr>
<tr><td><strong>Available to spend (= register balance)</strong></td><td class="r"><span class="zb-big"><?php echo ZenxChecksManager::money($bs['available_cents']); ?></span></td></tr>
</table>
<small><?php if (ZenxChecksManager::accountType($a)==='bank'): ?>Next check #<?php echo (int)$a['next_check_number']; ?> · <?php endif; ?><a href="<?php echo zb_url('register','account_id='.(int)$a['account_id']); ?>">Register</a> ·
<a href="<?php echo zb_url('reconcile','account_id='.(int)$a['account_id']); ?>">Reconcile</a></small></div>
<?php endforeach; ?>
<?php if (count($accounts)>1): ?><div class="zb-card"><h3>All accounts total</h3><div class="zb-big"><?php echo ZenxChecksManager::money(ZenxChecksManager::totalBalance()); ?></div><small>Transfers between accounts net to $0 in this total.</small></div><?php endif; ?>
</div>
<div style="flex:1;min-width:320px">
<div class="zb-card"><h3>Store profit — <?php echo zb_e($sp['label']); ?></h3>
<p><?php foreach(['month'=>'This month','last_month'=>'Last month','ytd'=>'Year to date'] as $pk=>$pl): ?>
<a href="<?php echo zb_url('dashboard','period='.$pk); ?>"<?php echo $period===$pk?' style="font-weight:bold"':''; ?>><?php echo $pl; ?></a> · <?php endforeach; ?></p>
<?php if (!empty($sp['error'])): ?><p><?php echo zb_e($sp['error']); ?></p><?php else: ?>
<table>
<tr><td>Store sales revenue, excl. tax (<?php echo $sp['orders_n']; ?> orders; tax <?php echo ZenxChecksManager::money($sp['tax_excluded_cents']); ?> excluded)</td><td class="r"><?php echo ZenxChecksManager::money($sp['revenue_cents']); ?></td></tr>
<tr><td><small>&nbsp;&nbsp;of which: merchandise subtotal <?php echo ZenxChecksManager::money($sp['subtotal_cents']); ?> · shipping billed <?php echo ZenxChecksManager::money($sp['shipping_cents']); ?> · other fees/coupons net <?php echo ZenxChecksManager::money($sp['other_fees_cents']); ?></small></td><td></td></tr>
<tr><td>Less product cost (qty × current product cost)</td><td class="r">−<?php echo ZenxChecksManager::money($sp['product_cost_cents']); ?></td></tr>
<tr><td><strong>Gross</strong></td><td class="r"><strong><?php echo ZenxChecksManager::money($sp['gross_cents']); ?></strong></td></tr>
<tr><td>Less vendor bills/expenses paid in Zen Books (<?php echo $sp['bills_paid_n']; ?> payments)</td><td class="r">−<?php echo ZenxChecksManager::money($sp['bills_paid_cents']); ?></td></tr>
<tr><td>Less payroll cost, finalized runs (<?php echo $sp['payroll_runs_n']; ?> runs, gross + employer taxes)</td><td class="r">−<?php echo ZenxChecksManager::money($sp['payroll_cost_cents']); ?></td></tr>
<tr><td><strong>Net store profit</strong></td><td class="r"><span class="zb-big"><?php echo ZenxChecksManager::money($sp['net_store_profit_cents']); ?></span></td></tr>
</table>
<p><small><strong>Labor is separate:</strong> service labor profit goes to the people who did the work (the business keeps only its markup) and is
<strong>never</strong> combined into store profit. Orders do not reliably split labor from materials
(service lines matching the optional configured model prefix this period: <?php echo $sp['inst_model_lines_n']; ?> lines, <?php echo ZenxChecksManager::money($sp['inst_model_revenue_cents']); ?>,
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
<?php $tr=ZenxChecksRecon::taxReserve(); ?>
<div class="zb-card"><h3>Tax reserve — set aside, do not spend</h3>
<table>
<tr><td>Sales tax collected this week (Mon <?php echo zb_e($tr['week_start']); ?>, <?php echo $tr['week_orders_n']; ?> orders)</td><td class="r"><?php echo ZenxChecksManager::money($tr['week_cents']); ?></td></tr>
<tr><td>Sales tax collected last week (<?php echo $tr['last_week_orders_n']; ?> orders)</td><td class="r"><?php echo ZenxChecksManager::money($tr['last_week_cents']); ?></td></tr>
<tr><td>Sales tax collected this month (<?php echo $tr['month_orders_n']; ?> orders)</td><td class="r"><?php echo ZenxChecksManager::money($tr['month_cents']); ?></td></tr>
<tr><td>Less tax transfers/payments recorded this month (<?php echo $tr['month_recorded_n']; ?>)</td><td class="r">−<?php echo ZenxChecksManager::money($tr['month_recorded_cents']); ?></td></tr>
<tr><td><strong>Amount to set aside / transfer now</strong></td><td class="r"><span class="zb-big"><?php echo ZenxChecksManager::money($tr['to_transfer_cents']); ?></span></td></tr>
</table>
<p><small>At the end of the week, transfer the tax money over so it is not spent, then record it on the
<a href="<?php echo zb_url('register'); ?>">Register</a> as <strong>Tax transfer</strong> (set aside) or <strong>Tax payment</strong> (paid to the state).
Recording it lowers the amount above. Cancelled/refunded/quote orders excluded.</small></p>
</div>
</div>
</div>

<?php $due=ZenxChecksManager::dueTracker(); if($due): ?>
<div class="zb-card"><h3>Due-date tracker — soonest first</h3>
<table><tr><th>Vendor</th><th>Invoice</th><th>Terms</th><th>Due</th><th>Days left</th><th class="r">Balance</th></tr>
<?php foreach(array_slice($due,0,15) as $b): $dl=$b['days_left']; ?>
<tr<?php echo $dl!==null && $dl<0?' class="zb-row-bad"':($dl!==null && $dl<=7?' class="zb-row-warn"':''); ?>>
<td><?php echo zb_e($b['vendor_name']); ?></td><td><?php echo zb_e($b['invoice_number']); ?></td>
<td><?php echo ZenxChecksManager::termsLabel($b['default_terms_days']??30); ?></td><td><?php echo zb_e($b['due_date']); ?></td>
<td><strong><?php echo zb_e($b['due_label']); ?></strong></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$b['balance_cents']); ?></td></tr><?php endforeach; ?>
</table><small>Red = overdue, yellow = due within 7 days. Due date is set from vendor terms when the bill is entered (Net 90 = 90 days).</small></div>
<?php endif; ?>

<?php elseif ($view==='labor' && zb_labor_enabled()):
$zbLaborPayee=ZenxChecksManager::zbSetting('labor_payee_name','');
$zbLaborMarkupBp=(int)ZenxChecksManager::zbSetting('labor_markup_bp','0');
$zbLaborMarkupPct=rtrim(rtrim(number_format($zbLaborMarkupBp/100,2),'0'),'.');
?>
<div class="zb-card"><h2>Work Order</h2>
<p><small>One button: enter the order number and it spits out the work order — <strong>installation lines only, at installer prices</strong> (customer labor price with the store markup taken back out). The work-order number is the order number: order 22830 prints as <strong>WO22830</strong>. No materials, no customer prices on it.</small></p>
<form method="get" target="_blank"><?php if(!empty($_GET['cmd'])): ?><input type="hidden" name="cmd" value="<?php echo zb_e($_GET['cmd']); ?>"><?php endif; ?><input type="hidden" name="view" value="work_order_pdf">
<label><strong>Order #</strong> <input name="orders_id" size="12" inputmode="numeric" placeholder="22830" required></label>
<button type="submit" style="font-size:16px;padding:10px 20px">Print Work Order (PDF)</button></form>
<?php $zbWoOrders=ZenxChecksManager::recentInstallOrders(25); if ($zbWoOrders): ?>
<h3>Recent installation orders</h3>
<table><tr><th>Work order</th><th>Customer</th><th>City</th><th>Date</th><th class="r">Install lines</th><th></th></tr>
<?php foreach($zbWoOrders as $r): ?>
<tr><td><strong>WO<?php echo (int)$r['orders_id']; ?></strong></td><td><?php echo zb_e($r['customers_name']); ?></td><td><?php echo zb_e($r['delivery_city']); ?></td><td><?php echo zb_e(substr((string)$r['date_purchased'],0,10)); ?></td><td class="r"><?php echo (int)$r['inst_lines']; ?></td>
<td><a href="<?php echo zb_url('work_order_pdf','orders_id='.(int)$r['orders_id']); ?>" target="_blank"><button type="button">Work Order PDF</button></a></td></tr>
<?php endforeach; ?></table>
<?php endif; ?>
</div>
<details><summary><strong>Labor check calculator / create labor bill</strong> (only when you need the check figured by hand)</summary>
<div class="zb-card"><h2>Labor Check calculator</h2>
<p><small>Figures the installer check for a job. The customer labor total already includes the store markup, so:<br>
<strong>Installer check = customer labor × % paid ÷ (1 + markup %)</strong> &nbsp;·&nbsp; the store keeps the rest of the paid labor.<br>
Example: labor $2,000.00, 50% paid, 25% markup → $2,000.00 × 50% ÷ 1.25 = <strong>$800.00</strong> to the installer, store keeps $200.00.</small></p>
<form method="post" id="zb-labor-form"><?php echo $tokenField; ?>
<table>
<tr><td style="width:260px"><label for="zb-labor-payee"><strong>Check written to</strong></label></td>
<td><input id="zb-labor-payee" name="labor_payee" size="42" value="<?php echo zb_e($_GET['payee']??$zbLaborPayee); ?>" placeholder="Installer or crew name"></td></tr>
<tr><td><label for="zb-labor-job"><strong>Job / customer</strong></label></td>
<td><input id="zb-labor-job" name="labor_job" size="42" value="<?php echo zb_e($_GET['job']??''); ?>" placeholder="Customer — job description"></td></tr>
<tr><td><label for="zb-labor-wo"><strong>Work order / order #</strong></label></td>
<td><input id="zb-labor-wo" name="labor_wo" size="24" value="<?php echo zb_e($_GET['wo']??''); ?>" placeholder="e.g. WO1234"></td></tr>
<tr><td><label for="zb-labor-total"><strong>Customer labor total $</strong><br><small>All labor lines on the ticket, with markup</small></label></td>
<td><input id="zb-labor-total" name="labor_total" size="16" inputmode="decimal" value="<?php echo zb_e($_GET['labor']??''); ?>" placeholder="2000.00"></td></tr>
<tr><td><label for="zb-labor-jobtotal"><strong>Job total $</strong> <small>(optional)</small></label></td>
<td><input id="zb-labor-jobtotal" size="16" inputmode="decimal" value="<?php echo zb_e($_GET['job_total']??''); ?>" placeholder="4000.00">
<label for="zb-labor-received"><strong>Received $</strong></label>
<input id="zb-labor-received" size="16" inputmode="decimal" value="<?php echo zb_e($_GET['received']??''); ?>" placeholder="2000.00">
<small>Fill both and % paid figures itself.</small></td></tr>
<tr><td><label for="zb-labor-paid"><strong>% of job paid</strong></label></td>
<td><input id="zb-labor-paid" name="labor_paid_pct" size="10" inputmode="decimal" value="<?php echo zb_e($_GET['paid']??'100'); ?>"> %
<small>50 for a half deposit, 100 when paid in full.</small></td></tr>
<tr><td><label for="zb-labor-markup"><strong>Store markup %</strong></label></td>
<td><input id="zb-labor-markup" name="labor_markup_pct" size="10" inputmode="decimal" value="<?php echo zb_e($zbLaborMarkupPct); ?>"> %
<label><input type="checkbox" id="zb-labor-nomarkup" name="labor_no_markup" value="1"> No store markup on this labor</label></td></tr>
</table>
<div class="zb-card zb-card-info">
<div>Paid labor: <strong id="zb-labor-paidlabor">$0.00</strong></div>
<div class="zb-big">Write the check for: <span id="zb-labor-check">$0.00</span></div>
<div>Store keeps: <strong id="zb-labor-store">$0.00</strong></div>
</div>
<p><label for="zb-labor-jobstatus"><strong>Job status</strong></label>
<select id="zb-labor-jobstatus" name="labor_job_status"><?php foreach(ZenxChecksManager::laborJobStatuses() as $k=>$label): ?><option value="<?php echo $k; ?>" <?php echo $k==='customer_paid'?'selected':''; ?>><?php echo $label; ?></option><?php endforeach; ?></select>
<small>Saved with the job below when you create the bill.</small></p>
<button type="submit" name="zb_action" value="labor_bill" style="font-size:16px;padding:10px 20px" onclick="return confirm('Create the labor bill and go to Pay Bills to write this check?')">Create bill &amp; go to Pay Bills</button>
<small>Creates one bill to the payee above (contractor, 1099-tracked) for the installer amount, with the math in the memo. Nothing is paid or printed until you tick Pay in full on Pay Bills, Preview, then Record &amp; Print. Running it twice with the same work order on the same day is blocked as a duplicate.</small>
</form>
<script>
(function(){
function n(id){var v=parseFloat((document.getElementById(id).value||'').replace(/[$,]/g,''));return isNaN(v)?0:v;}
function money(v){return '$'+v.toFixed(2);}
function calc(){
  var jt=n('zb-labor-jobtotal'), rec=n('zb-labor-received');
  if(jt>0 && rec>0){ document.getElementById('zb-labor-paid').value=Math.round(rec/jt*10000)/100; }
  var labor=n('zb-labor-total'), paid=n('zb-labor-paid')/100;
  var markup=document.getElementById('zb-labor-nomarkup').checked?0:n('zb-labor-markup')/100;
  var paidLabor=labor*paid, check=markup===0?paidLabor:paidLabor/(1+markup);
  document.getElementById('zb-labor-paidlabor').textContent=money(paidLabor);
  document.getElementById('zb-labor-check').textContent=money(check);
  document.getElementById('zb-labor-store').textContent=money(paidLabor-check);
}
['zb-labor-total','zb-labor-jobtotal','zb-labor-received','zb-labor-paid','zb-labor-markup','zb-labor-nomarkup'].forEach(function(id){
  document.getElementById(id).addEventListener('input',calc);
  document.getElementById(id).addEventListener('change',calc);
});
calc();
})();
</script>
</div></details>

<div class="zb-card"><h2>In-house jobs</h2>
<p><small>Installation jobs your own crew runs. Track each one from quoted to closed; the labor-check math rides along.</small></p>
<?php $zbJobs=ZenxChecksManager::laborJobs(); if ($zbJobs): ?>
<table><tr><th>Job</th><th>WO / order</th><th>Payee</th><th class="r">Labor</th><th class="r">% paid</th><th class="r">Check</th><th class="r">Store keeps</th><th>Status</th><th></th></tr>
<?php foreach($zbJobs as $j): ?>
<tr><td><?php echo zb_e($j['job_name']); ?></td><td><?php echo zb_e($j['work_order']); ?></td><td><?php echo zb_e($j['payee_name']); ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$j['labor_cents']); ?></td>
<td class="r"><?php echo rtrim(rtrim(number_format(((int)$j['paid_bp'])/100,2),'0'),'.'); ?>%</td>
<td class="r"><strong><?php echo ZenxChecksManager::money((int)$j['installer_cents']); ?></strong><?php echo !empty($j['bill_id'])?'<br><small>bill #'.(int)$j['bill_id'].' '.zb_e($j['bill_status']??'').'</small>':''; ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$j['store_cents']); ?></td>
<td><form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="labor_job_status"><input type="hidden" name="job_id" value="<?php echo (int)$j['job_id']; ?>">
<select name="job_status" onchange="this.form.submit()"><?php foreach(ZenxChecksManager::laborJobStatuses() as $k=>$label): ?><option value="<?php echo $k; ?>" <?php echo $j['status']===$k?'selected':''; ?>><?php echo $label; ?></option><?php endforeach; ?></select></form></td>
<td><a href="<?php echo zb_url('labor','job='.urlencode($j['job_name']).'&wo='.urlencode($j['work_order']).'&payee='.urlencode($j['payee_name']).'&labor='.number_format(((int)$j['labor_cents'])/100,2,'.','').'&paid='.(((int)$j['paid_bp'])/100)); ?>">Calculator</a></td></tr>
<?php endforeach; ?></table>
<?php else: ?><p><small>No in-house jobs yet — add one below, or create a labor bill above and it lands here.</small></p><?php endif; ?>
<h3>Add in-house job</h3>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="labor_job_save">
<table>
<tr><td style="width:260px"><label><strong>Job / customer</strong></label></td><td><input name="job_name" size="42" required></td></tr>
<tr><td><label><strong>Work order / order #</strong></label></td><td><input name="job_wo" size="24"></td></tr>
<tr><td><label><strong>Check written to</strong></label></td><td><input name="job_payee" size="42" value="<?php echo zb_e($zbLaborPayee); ?>"></td></tr>
<tr><td><label><strong>Customer labor total $</strong></label></td><td><input name="job_labor" size="16" inputmode="decimal"></td></tr>
<tr><td><label><strong>% of job paid</strong></label></td><td><input name="job_paid_pct" size="10" inputmode="decimal" value="0"> %</td></tr>
<tr><td><label><strong>Store markup %</strong></label></td><td><input name="job_markup_pct" size="10" inputmode="decimal" value="<?php echo zb_e($zbLaborMarkupPct); ?>"> %
<label><input type="checkbox" name="job_no_markup" value="1"> No store markup</label></td></tr>
<tr><td><label><strong>Status</strong></label></td><td><select name="job_status"><?php foreach(ZenxChecksManager::laborJobStatuses() as $k=>$label): ?><option value="<?php echo $k; ?>"><?php echo $label; ?></option><?php endforeach; ?></select></td></tr>
<tr><td><label><strong>Notes</strong></label></td><td><input name="job_notes" size="60"></td></tr>
</table>
<button type="submit">Add job</button></form>
</div>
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
<?php foreach(ZenxChecksManager::vendors() as $v): $lim=(int)($v['credit_limit_cents']??0); $open=(int)$v['open_cents']; $warn=ZenxChecksManager::creditWarning($v,$open); ?>
<tr<?php echo $lim>0 && $open>$lim?' class="zb-row-bad"':''; ?>><td><?php echo zb_e($v['name']); ?><?php echo $warn?'<br><small><strong>'.zb_e($warn).'</strong></small>':''; ?></td><td><?php echo ZenxChecksManager::payeeTypeLabel($v['payee_type']??'vendor'); ?><?php echo !empty($v['is_1099'])?' (1099)':''; ?></td><td><?php echo zb_e($v['account_number']); ?></td><td><?php echo ZenxChecksManager::termsLabel($v['default_terms_days']); ?></td>
<td class="r"><?php echo $lim>0?ZenxChecksManager::money($lim):'—'; ?></td><td class="r"><?php echo ZenxChecksManager::money($open); ?></td>
<td class="r"><?php echo $lim>0?ZenxChecksManager::money($lim-$open):'—'; ?></td>
<td><details><summary>Edit</summary>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="edit_vendor"><input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>">
<p>Type <select name="payee_type"><option value="vendor" <?php echo ZenxChecksManager::payeeType($v['payee_type']??'vendor')==='vendor'?'selected':''; ?>>Vendor</option><option value="contractor" <?php echo ZenxChecksManager::payeeType($v['payee_type']??'vendor')==='contractor'?'selected':''; ?>>Contractor (services)</option></select> Name* <input name="name" required size="30" value="<?php echo zb_e($v['name']); ?>"> Remit name <input name="remit_name" size="30" value="<?php echo zb_e($v['remit_name']); ?>"> Account # <input name="account_number" value="<?php echo zb_e($v['account_number']); ?>"></p>
<p>Address <input name="address1" size="35" value="<?php echo zb_e($v['address1']); ?>"> City <input name="city" value="<?php echo zb_e($v['city']); ?>"> State <input name="state" size="4" value="<?php echo zb_e($v['state']); ?>"> ZIP <input name="postcode" size="10" value="<?php echo zb_e($v['postcode']); ?>"></p>
<p>Phone <input name="phone" value="<?php echo zb_e($v['phone']); ?>"> Email <input name="email" value="<?php echo zb_e($v['email']); ?>">
Terms <?php echo zb_terms_select($v['default_terms_days']); ?> Credit limit $ <input name="credit_limit" size="10" value="<?php echo $lim>0?number_format($lim/100,2,'.',''):''; ?>" placeholder="0 = none set">
Category <input name="default_category" value="<?php echo zb_e($v['default_category']); ?>">
<label><input type="checkbox" name="is_1099" value="1" <?php echo !empty($v['is_1099'])?'checked':''; ?>> 1099</label></p>
<button type="submit">Save</button></form></details>
<?php $zbHist=((int)($v['bills_n']??0)+(int)($v['payments_n']??0))>0; $zbConfirm=$open!==0
  ? 'Remove '.($v['name']??'').'? It still has an open balance of '.ZenxChecksManager::money($open).' — removal will be blocked until those bills are paid or voided.'
  : ($zbHist
    ? 'Remove '.($v['name']??'').' from the list? It has bill/payment history, so it will be deactivated (hidden from pick lists) and its history kept. You can reactivate it below.'
    : 'Delete '.($v['name']??'').'? It has no bills or payments, so it will be deleted permanently.'); ?>
<form method="post" style="display:inline" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode($zbConfirm),ENT_QUOTES,'UTF-8'); ?>)"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="remove_vendor"><input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>"><button type="submit" title="Remove from the vendor list"><?php echo $zbHist?'Remove':'Delete'; ?></button></form>
</td></tr><?php endforeach; ?>
</table>
<?php $zbInactive=ZenxChecksManager::inactiveVendors(); if ($zbInactive): ?>
<h3>Removed vendors (<?php echo count($zbInactive); ?>)</h3>
<p><small>These are off every pick list. History, reports and 1099 totals still include them. Reactivate to use one again<?php echo ' — or Delete permanently if it has no bills or payments'; ?>.</small></p>
<table><tr><th>Name</th><th>Type</th><th class="r">Bills</th><th class="r">Payments</th><th></th></tr>
<?php foreach($zbInactive as $v): $zbHist=((int)$v['bills_n']+(int)$v['payments_n'])>0; ?>
<tr><td><?php echo zb_e($v['name']); ?></td><td><?php echo ZenxChecksManager::payeeTypeLabel($v['payee_type']??'vendor'); ?><?php echo !empty($v['is_1099'])?' (1099)':''; ?></td><td class="r"><?php echo (int)$v['bills_n']; ?></td><td class="r"><?php echo (int)$v['payments_n']; ?></td>
<td><form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="reactivate_vendor"><input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>"><button type="submit">Reactivate</button></form>
<?php if (!$zbHist): ?><form method="post" style="display:inline" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode('Delete '.($v['name']??'').' permanently? It has no bills or payments.'),ENT_QUOTES,'UTF-8'); ?>)"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="remove_vendor"><input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>"><button type="submit">Delete permanently</button></form><?php endif; ?>
</td></tr><?php endforeach; ?>
</table>
<?php endif; ?>
</div>

<?php elseif ($view==='bills'): ?>
<div class="zb-card"><h2>Enter a bill</h2>
<form method="post" enctype="multipart/form-data"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="add_bill">
<p><label class="zb-field"><span>Payee</span><select name="vendor_id" required><option value="">— pick —</option>
<optgroup label="Vendors"><?php foreach(ZenxChecksManager::vendors('vendor') as $v): ?><option value="<?php echo (int)$v['vendor_id']; ?>" <?php echo (int)($_GET['vendor_id']??0)===(int)$v['vendor_id']?'selected':''; ?>><?php echo zb_e($v['name']); ?></option><?php endforeach; ?></optgroup>
<optgroup label="Contractors (services)"><?php foreach(ZenxChecksManager::vendors('contractor') as $v): ?><option value="<?php echo (int)$v['vendor_id']; ?>" <?php echo (int)($_GET['vendor_id']??0)===(int)$v['vendor_id']?'selected':''; ?>><?php echo zb_e($v['name']); ?></option><?php endforeach; ?></optgroup></select></label>
<label class="zb-field"><span>Invoice #*</span><input name="invoice_number" required></label>
<label class="zb-field"><span>Amount $</span><input name="amount" required placeholder="0.00"><small>(negative = credit memo)</small></label></p>
<p><label class="zb-field"><span>Bill date</span><input type="date" name="bill_date" value="<?php echo ZenxChecksManager::today(); ?>"></label>
<label class="zb-field"><span>Due date</span><input type="date" name="due_date"><small>(blank = vendor terms)</small></label>
<label class="zb-field"><span>Memo</span><input name="memo" size="30"></label>
<label class="zb-field"><span>Category</span><input name="category" placeholder="Materials / Freight / Rent"></label></p>
<p><label class="zb-field"><span>Attach bill PDF/photo/email</span><input type="file" name="bill_file" accept=".pdf,.jpg,.jpeg,.png,.eml,.msg"></label></p>
<button type="submit">Enter Bill</button></form></div>
<div class="zb-card"><table><tr><th>Payee</th><th>Invoice</th><th>Due</th><th>Days left</th><th>Status</th><th class="r">Amount</th><th class="r">Balance</th><th>File</th></tr>
<?php foreach(ZenxChecksManager::bills() as $b): ?><tr><td><?php echo zb_e($b['vendor_name']); ?></td><td><?php echo zb_e($b['invoice_number']); ?></td><td><?php echo zb_e($b['due_date']); ?></td><td><?php echo in_array($b['status'],['open','partial'],true)?'<strong>'.zb_e(ZenxChecksManager::dueLabel($b['due_date'])).'</strong>':''; ?></td><td><?php echo zb_e($b['status']); ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$b['amount_cents']); ?></td><td class="r"><?php echo ZenxChecksManager::money((int)$b['balance_cents']); ?></td>
<td><?php foreach(ZenxChecksManager::billFiles((int)$b['bill_id']) as $f): ?><a target="_blank" href="<?php echo zb_url('bill_file','file_id='.(int)$f['file_id']); ?>"><?php echo zb_e($f['original_filename']); ?></a> <?php endforeach; ?></td></tr><?php endforeach; ?>
</table></div>

<?php elseif ($view==='pay'): $open=ZenxChecksManager::openBills(); $runToken=bin2hex(random_bytes(8)); ?>
<div class="zb-card"><h2>Pay bills — one check per vendor</h2>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="run_token" value="<?php echo $runToken; ?>">
<p>Pay from account <select name="account_id"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>"><?php echo zb_e(ZenxChecksManager::accountLabel($a).' ('.ZenxChecksManager::accountTypeLabel($a).')'); ?></option><?php endforeach; ?></select>
Check date <input type="date" name="payment_date" value="<?php echo ZenxChecksManager::today(); ?>">
Starting check # <input name="start_check" value="<?php echo (int)($accounts[0]['next_check_number']??1001); ?>" size="8">
Check style <select name="check_style"><?php foreach(ZenxChecksPdf::styles() as $sk=>$sl): ?><option value="<?php echo $sk; ?>" <?php echo ZenxChecksPdf::defaultStyle()===$sk?'selected':''; ?>><?php echo zb_e($sl); ?></option><?php endforeach; ?></select>
Method <select name="method" id="zb-method"><option value="check">Check (print)</option><option value="paypal">PayPal</option><option value="ach">ACH</option><option value="card">Card</option><option value="cash">Cash</option><option value="other">Other</option></select></p>
<?php $seenV=[]; foreach($open as $b){ $vid=(int)$b['vendor_id']; if(isset($seenV[$vid])) continue; $seenV[$vid]=1; $warn=ZenxChecksManager::creditWarning(['vendor_id'=>$vid,'name'=>$b['vendor_name'],'credit_limit_cents'=>$b['credit_limit_cents']??0]); if($warn) echo '<p class="zb-warn-box"><strong>'.zb_e($warn).'</strong></p>'; } ?>
<table><tr><th>Vendor</th><th>Invoice</th><th>Due</th><th class="r">Balance</th><th>Pay in full</th><th>Pay $</th><th>Discount $</th></tr>
<?php foreach($open as $b): ?><tr><td><?php echo zb_e($b['vendor_name']); ?></td><td><?php echo zb_e($b['invoice_number']); ?></td><td><?php echo zb_e($b['due_date']); ?><br><small><strong><?php echo zb_e(ZenxChecksManager::dueLabel($b['due_date'])); ?></strong></small></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$b['balance_cents']); ?></td>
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
<?php foreach(ZenxChecksManager::payments($ids) as $p): ?><p>Check #<?php echo zb_e($p['check_number']); ?> — <?php echo zb_e($p['remit_name']?:$p['vendor_name']); ?> — <strong><?php echo ZenxChecksManager::money((int)$p['amount_cents']); ?></strong> (<?php echo zb_e($p['status']); ?>)</p><?php endforeach; ?>
<form method="get" target="_blank" style="display:inline"><input type="hidden" name="cmd" value="zenx_checks"><input type="hidden" name="view" value="check_pdf"><input type="hidden" name="ids" value="<?php echo implode(',',$ids); ?>">
Check style <select name="style"><?php foreach(ZenxChecksPdf::styles() as $sk=>$sl): ?><option value="<?php echo $sk; ?>" <?php echo ZenxChecksPdf::validStyle($_GET['style']??null)===$sk?'selected':''; ?>><?php echo zb_e($sl); ?></option><?php endforeach; ?></select>
<button><strong>Open check PDF</strong></button></form> — load voucher stock, print at <strong>100% / Actual size</strong> (never Fit to page).</p>
<p>Did they print OK? <strong>Printer jam / PDF lost but the check stock is still good?</strong> Open the check PDF again above — same check numbers, nothing new recorded. <strong>Check stock ruined (misprint on the check itself)?</strong> Do not reprint that number: go to the Register and use <strong>Void &amp; reissue (new #)</strong> — the bad number stays burned and a new number is issued.</p>
<p><a href="<?php echo zb_url('register'); ?>">Go to Register</a></p></div>

<?php elseif ($view==='register'): ?>
<div class="zb-card"><form method="get"><input type="hidden" name="cmd" value="zenx_checks"><input type="hidden" name="view" value="register">
<label>Account <select name="account_id" onchange="this.form.submit()"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>" <?php echo $accountId===(int)$a['account_id']?'selected':''; ?>><?php echo zb_e(ZenxChecksManager::accountLabel($a).' ('.ZenxChecksManager::accountTypeLabel($a).')'); ?> — <?php echo ZenxChecksManager::money(ZenxChecksManager::balance((int)$a['account_id'])); ?></option><?php endforeach; ?></select></label>
<button>Show account</button> Balance: <strong><?php echo ZenxChecksManager::money(ZenxChecksManager::balance($accountId)); ?></strong>
<?php if (count($accounts)>1): ?> · All accounts: <strong><?php echo ZenxChecksManager::money(ZenxChecksManager::totalBalance()); ?></strong><?php endif; ?>
<br><small>Pick an account above and its register shows right away. Transfers between accounts net to $0 — they are not new income.</small></form></div>

<?php if (count($accounts)>1 && ZenxChecksManager::canMoney()): ?>
<div class="zb-card"><h3>Transfer between accounts</h3>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="account_transfer">
<input type="hidden" name="transfer_token" value="<?php echo bin2hex(random_bytes(8)); ?>">
Date <input type="date" name="entry_date" value="<?php echo ZenxChecksManager::today(); ?>">
From <select name="from_account_id"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>" <?php echo ZenxChecksManager::accountType($a)==='paypal'?'selected':''; ?>><?php echo zb_e(ZenxChecksManager::accountLabel($a)); ?> — <?php echo ZenxChecksManager::money(ZenxChecksManager::balance((int)$a['account_id'])); ?></option><?php endforeach; ?></select>
To <select name="to_account_id"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>" <?php echo $accountId===(int)$a['account_id'] && ZenxChecksManager::accountType($a)!=='paypal'?'selected':''; ?>><?php echo zb_e(ZenxChecksManager::accountLabel($a)); ?> — <?php echo ZenxChecksManager::money(ZenxChecksManager::balance((int)$a['account_id'])); ?></option><?php endforeach; ?></select>
Amount $ <input name="amount" required size="10"> Memo <input name="memo" placeholder="PayPal weekly transfer">
<button>Record transfer</button></form>
<small>Use this when PayPal money moves to the bank: it comes out of PayPal and into the bank in one step. Do not also add it as a bank deposit, or it counts twice.</small></div>
<?php endif; ?>

<?php $sug=ZenxChecksManager::depositSuggestions(14,$accountId); if($sug): ?>
<div class="zb-card"><h3>Suggested deposits from store/POS sales — confirm before posting</h3>
<table><tr><th>Date</th><th>Orders</th><th class="r">Sales total</th><th>Deposit $</th><th></th></tr>
<?php foreach($sug as $s): ?><tr><td><?php echo zb_e($s['date']); ?></td><td><?php echo $s['orders']; ?></td><td class="r"><?php echo ZenxChecksManager::money($s['cents']); ?></td>
<td><form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="confirm_deposit">
<input type="hidden" name="account_id" value="<?php echo $accountId; ?>"><input type="hidden" name="entry_date" value="<?php echo zb_e($s['date']); ?>"><input type="hidden" name="ref" value="<?php echo zb_e($s['ref']); ?>"><input type="hidden" name="base_ref" value="<?php echo zb_e($s['base_ref']); ?>"><input type="hidden" name="max_id" value="<?php echo (int)$s['max_id']; ?>">
<input name="amount" value="<?php echo number_format($s['cents']/100,2,'.',''); ?>" size="10"> <button>Confirm deposit</button></form></td>
<td><form method="post" style="display:inline" onsubmit="return confirm('Mark <?php echo zb_e($s['date']); ?> already handled? Nothing will be posted, and that day will not be suggested again.');"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="dismiss_deposit">
<input type="hidden" name="account_id" value="<?php echo $accountId; ?>"><input type="hidden" name="entry_date" value="<?php echo zb_e($s['date']); ?>">
<button title="Already recorded another way — do not suggest this day again">Already handled</button></form></td></tr><?php endforeach; ?>
</table><small>Adjust the amount to the actual deposit (card/PayPal fees, cash float) before confirming. Only sales that land in this account are suggested (PayPal sales into PayPal, cash sales into the cash account, card/Zelle sales into the main bank account), nothing before the account opening date, and check, on-account, in-house, quote and store-credit orders are never suggested — record a check deposit by hand for the amount actually received. If a day is already recorded another way, use <b>Already handled</b> so it stops coming back. Nothing posts until you confirm.</small>
<form method="post" style="margin-top:8px" onsubmit="return confirm('Start fresh? Every suggested day above will be marked already handled and nothing will be posted. Only new sales will be suggested from here.');"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="deposits_start_fresh"><input type="hidden" name="account_id" value="<?php echo $accountId; ?>"><button>Start fresh — clear these suggestions</button></form></div><?php endif; ?>

<div class="zb-card"><h3>Add deposit / fee / withdrawal / tax</h3>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="register_add"><input type="hidden" name="account_id" value="<?php echo $accountId; ?>">
Date <input type="date" name="entry_date" value="<?php echo ZenxChecksManager::today(); ?>">
Type <select name="type"><option value="deposit">Deposit</option><option value="fee">Bank fee</option><option value="withdrawal">Withdrawal / debit</option><option value="interest">Interest</option><option value="adjustment">Adjustment</option><option value="tax_transfer">Tax transfer (set aside)</option><option value="tax_payment">Tax payment</option></select>
Payee/source <input name="payee"> Amount $ <input name="amount" required size="10"> Memo <input name="memo">
<button>Add</button></form></div>

<div class="zb-card"><table><tr><th>Date</th><th>Type / Check #</th><th>Payee</th><th>Memo</th><th class="r">Amount</th><th class="r">Balance</th><th>Status</th><th></th></tr>
<?php foreach(ZenxChecksManager::register($accountId) as $r): ?>
<tr class="<?php echo $r['status']==='void'?'void':''; ?>"><td><?php echo zb_e($r['entry_date']); ?></td>
<td><?php echo zb_e($r['type']); ?><?php echo $r['check_number']?' #'.(int)$r['check_number']:''; ?></td>
<td><?php echo zb_e($r['payee_or_source']); ?></td><td><?php echo zb_e($r['memo']); ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$r['amount_cents']); ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$r['balance_cents']); ?></td><td><?php echo zb_e($r['status']); ?></td>
<td><?php if($r['payment_id'] && $r['check_number'] && $r['status']!=='void' && ZenxChecksManager::canMoney()): ?><a target="_blank" href="<?php echo zb_url('check_pdf','ids='.(int)$r['payment_id']); ?>" title="Same check number — for a printer jam or lost PDF when the check stock is still good">Reprint PDF (same #)</a> <?php endif; ?>
<?php if($r['payment_id'] && $r['status']!=='void' && ZenxChecksManager::canMoney()): ?>
<form method="post" style="display:inline" onsubmit="return confirm('Void this check? Bills reopen, number stays burned.');"><?php echo $tokenField; ?>
<input type="hidden" name="zb_action" value="void_payment"><input type="hidden" name="payment_id" value="<?php echo (int)$r['payment_id']; ?>">
<input name="reason" placeholder="void reason" required size="12"><button>Void</button></form>
<?php if($r['check_number']): ?><form method="post" style="display:inline" onsubmit="return confirm('Void this number and reissue with a NEW check number? Use this when the check stock itself was ruined. If the stock is still good, cancel and use Reprint PDF (same #).');"><?php echo $tokenField; ?>
<input type="hidden" name="zb_action" value="reissue_payment"><input type="hidden" name="payment_id" value="<?php echo (int)$r['payment_id']; ?>">
<input type="hidden" name="reason" value="Misprint — void & reissue"><button>Void &amp; reissue (new #)</button></form><?php endif; ?>
<?php endif; ?></td></tr><?php endforeach; ?>
</table></div>

<?php elseif ($view==='reconcile'): ?>
<?php if (!ZenxChecksManager::canMoney()): ?><div class="zb-card">Reconciliation is restricted to allowed admin profiles.</div>
<?php else: $recon=ZenxChecksRecon::inProgress($accountId); $out=ZenxChecksRecon::outstanding($accountId); ?>
<div class="zb-card"><form method="get"><input type="hidden" name="cmd" value="zenx_checks"><input type="hidden" name="view" value="reconcile">
<label>Account <select name="account_id" onchange="this.form.submit()"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>" <?php echo $accountId===(int)$a['account_id']?'selected':''; ?>><?php echo zb_e(ZenxChecksManager::accountLabel($a).' ('.ZenxChecksManager::accountTypeLabel($a).')'); ?> — <?php echo ZenxChecksManager::money(ZenxChecksManager::balance((int)$a['account_id'])); ?></option><?php endforeach; ?></select></label>
<button>Show account</button> Balance: <strong><?php echo ZenxChecksManager::money(ZenxChecksManager::balance($accountId)); ?></strong></form></div>

<?php if (!$recon): ?>
<div class="zb-card"><h2>Begin reconciliation</h2>
<p>Beginning balance (last balanced statement, or opening balance): <strong><?php echo ZenxChecksManager::money(ZenxChecksRecon::priorEnding($accountId)); ?></strong></p>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="recon_begin"><input type="hidden" name="account_id" value="<?php echo $accountId; ?>">
<p>Statement ending date <input type="date" name="statement_date" required value="<?php echo ZenxChecksManager::today(); ?>">
Statement ending balance $ <input name="ending_balance" required placeholder="0.00">
Notes <input name="notes" size="30"> <button>Begin</button></p>
<small>Or upload the statement below first — OFX/QFX carries the ending balance for you.</small></form></div>
<?php else: $cands=ZenxChecksRecon::candidates((int)$recon['reconciliation_id']); $diff=ZenxChecksRecon::difference((int)$recon['reconciliation_id']); ?>
<div class="zb-card"><h2>Reconciliation in progress<?php echo $recon['status']==='reopened'?' (reopened)':''; ?></h2>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="recon_header"><input type="hidden" name="account_id" value="<?php echo $accountId; ?>"><input type="hidden" name="recon_id" value="<?php echo (int)$recon['reconciliation_id']; ?>">
Statement date <input type="date" name="statement_date" value="<?php echo zb_e($recon['statement_date']); ?>">
Ending balance $ <input name="ending_balance" value="<?php echo number_format(((int)$recon['statement_ending_balance_cents'])/100,2,'.',''); ?>">
Notes <input name="notes" value="<?php echo zb_e($recon['notes']); ?>" size="25"> <button>Save header</button></form>
<p>Beginning balance <strong><?php echo ZenxChecksManager::money((int)$recon['beginning_balance_cents']); ?></strong> ·
Statement ending <strong><?php echo ZenxChecksManager::money((int)$recon['statement_ending_balance_cents']); ?></strong> ·
Difference <span class="zb-big" id="zb-diff"><?php echo ZenxChecksManager::money($diff); ?></span>
<small>(must be exactly $0.00 to finalize)</small></p>
<?php if ($recon['reopen_reason']): ?><p><small>Reopen reason: <?php echo zb_e($recon['reopen_reason']); ?></small></p><?php endif; ?>
<form method="post" id="zb-recon-form"><?php echo $tokenField; ?><input type="hidden" name="account_id" value="<?php echo $accountId; ?>"><input type="hidden" name="recon_id" value="<?php echo (int)$recon['reconciliation_id']; ?>">
<table><tr><th>Cleared?</th><th>Date</th><th>Type / Check #</th><th>Payee</th><th>Memo</th><th class="r">Amount</th></tr>
<?php foreach($cands as $e): $ticked=(int)($e['reconciliation_id']??0)===(int)$recon['reconciliation_id']; ?>
<tr><td><input type="checkbox" class="zb-tick" name="tick[]" value="<?php echo (int)$e['entry_id']; ?>" data-amt="<?php echo (int)$e['amount_cents']; ?>" <?php echo $ticked?'checked':''; ?>></td>
<td><?php echo zb_e($e['entry_date']); ?></td><td><?php echo zb_e($e['type']); ?><?php echo $e['check_number']?' #'.(int)$e['check_number']:''; ?></td>
<td><?php echo zb_e($e['payee_or_source']); ?></td><td><?php echo zb_e($e['memo']); ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$e['amount_cents']); ?></td></tr><?php endforeach; ?>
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
<?php foreach(ZenxChecksRecon::statementFiles($accountId) as $f): ?>
<tr><td><?php echo (int)$f['file_id']; ?></td><td><?php echo zb_e($f['original_filename']); ?><br><small><?php echo zb_e($f['notes']); ?></small></td>
<td><?php echo zb_e(strtoupper($f['file_type'])); ?><?php echo $f['file_type']==='pdf'?' (stored only)':''; ?></td>
<td><?php echo zb_e(trim(($f['period_start']??'').' to '.($f['period_end']??''))); ?></td>
<td class="r"><?php echo $f['ending_balance_cents']!==null?ZenxChecksManager::money((int)$f['ending_balance_cents']):'—'; ?></td>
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
<button>Purge statements past retention (<?php echo (int)ZenxChecksManager::zbSetting('statement_retention_months','24'); ?> months)</button></form></div>

<div class="zb-card"><h3>Outstanding (not cleared yet)</h3>
<p><strong>Outstanding checks</strong></p>
<table><tr><th>Date</th><th>Check #</th><th>Payee</th><th>Age</th><th class="r">Amount</th></tr>
<?php foreach($out['checks'] as $e): ?><tr<?php echo (int)$e['age_days']>60?' class="zb-row-bad"':''; ?>><td><?php echo zb_e($e['entry_date']); ?></td><td><?php echo (int)$e['check_number']; ?></td><td><?php echo zb_e($e['payee_or_source']); ?></td><td><?php echo (int)$e['age_days']; ?>d<?php echo (int)$e['age_days']>60?' — over 60 days':''; ?></td><td class="r"><?php echo ZenxChecksManager::money(abs((int)$e['amount_cents'])); ?></td></tr><?php endforeach; ?>
<?php if (!$out['checks']): ?><tr><td colspan="5">None.</td></tr><?php endif; ?></table>
<p><strong>Deposits in transit / other uncleared</strong></p>
<table><tr><th>Date</th><th>Type</th><th>Source</th><th>Age</th><th class="r">Amount</th></tr>
<?php foreach(array_merge($out['deposits'],$out['other']) as $e): ?><tr><td><?php echo zb_e($e['entry_date']); ?></td><td><?php echo zb_e($e['type']); ?></td><td><?php echo zb_e($e['payee_or_source']); ?></td><td><?php echo (int)$e['age_days']; ?>d</td><td class="r"><?php echo ZenxChecksManager::money((int)$e['amount_cents']); ?></td></tr><?php endforeach; ?>
<?php if (!$out['deposits'] && !$out['other']): ?><tr><td colspan="5">None.</td></tr><?php endif; ?></table></div>

<div class="zb-card"><h3>Reconciliation history</h3>
<table><tr><th>Statement date</th><th class="r">Ending</th><th class="r">Beginning</th><th class="r">Outstanding checks</th><th class="r">Outstanding deposits</th><th>Status</th><th>Statement file</th><th></th></tr>
<?php foreach(ZenxChecksRecon::reconHistory($accountId) as $r): ?>
<tr><td><?php echo zb_e($r['statement_date']); ?></td><td class="r"><?php echo ZenxChecksManager::money((int)$r['statement_ending_balance_cents']); ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$r['beginning_balance_cents']); ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$r['outstanding_checks_cents']); ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$r['outstanding_deposits_cents']); ?></td>
<td><?php echo zb_e($r['status']); ?><?php echo $r['completed_at']?'<br><small>'.zb_e($r['completed_at']).'</small>':''; ?></td>
<td><?php echo zb_e($r['original_filename']??''); ?></td>
<td><a href="<?php echo zb_url('reconcile','account_id='.$accountId.'&recon_id='.(int)$r['reconciliation_id']); ?>">Detail</a>
<?php if ($r['status']==='balanced'): ?><form method="post" style="display:inline" onsubmit="return confirm('Reopen this finalized reconciliation? This is audited.');"><?php echo $tokenField; ?>
<input type="hidden" name="zb_action" value="recon_reopen"><input type="hidden" name="account_id" value="<?php echo $accountId; ?>"><input type="hidden" name="recon_id" value="<?php echo (int)$r['reconciliation_id']; ?>">
<input name="reason" placeholder="reopen reason" required size="14"><button>Reopen</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</table>
<?php if (!empty($_GET['recon_id'])): $dr=ZenxChecksRecon::recon((int)$_GET['recon_id']); if ($dr): ?>
<h4>Detail — statement <?php echo zb_e($dr['statement_date']); ?> (<?php echo zb_e($dr['status']); ?>)</h4>
<table><tr><th>Date</th><th>Type / Check #</th><th>Payee</th><th class="r">Amount</th><th>Status</th></tr>
<?php foreach(ZenxChecksRecon::reconClearedItems((int)$dr['reconciliation_id']) as $e): ?>
<tr><td><?php echo zb_e($e['entry_date']); ?></td><td><?php echo zb_e($e['type']); ?><?php echo $e['check_number']?' #'.(int)$e['check_number']:''; ?></td><td><?php echo zb_e($e['payee_or_source']); ?></td><td class="r"><?php echo ZenxChecksManager::money((int)$e['amount_cents']); ?></td><td><?php echo zb_e($e['status']); ?></td></tr><?php endforeach; ?>
</table><?php endif; endif; ?>
</div>
<?php endif; ?>

<?php elseif ($view==='statement'): $fid=(int)($_GET['file_id']??0); $f=ZenxChecksRecon::statementFile($fid); ?>
<?php if (!ZenxChecksManager::canMoney()): ?><div class="zb-card">Statement review is restricted to allowed admin profiles.</div>
<?php elseif (!$f): ?><div class="zb-card">Statement file not found.</div>
<?php else: $lines=ZenxChecksRecon::statementLines($fid); ?>
<div class="zb-card"><h2>Statement #<?php echo $fid; ?> — <?php echo zb_e($f['original_filename']); ?></h2>
<p><?php echo zb_e(strtoupper($f['file_type'])); ?> · status <?php echo zb_e($f['status']); ?>
<?php echo $f['period_start']?' · '.zb_e($f['period_start']).' to '.zb_e($f['period_end']):''; ?>
<?php echo $f['ending_balance_cents']!==null?' · ending '.ZenxChecksManager::money((int)$f['ending_balance_cents']):''; ?>
<?php echo $f['notes']?'<br><small>'.zb_e($f['notes']).'</small>':''; ?></p>
<p><a href="<?php echo zb_url('reconcile','account_id='.(int)$f['account_id']); ?>">Back to Reconcile</a>
<?php if ($f['status']!=='deleted'): ?> · <a href="<?php echo zb_url('statement_file','file_id='.$fid); ?>">Download original</a><?php endif; ?></p>
<?php if ($f['file_type']==='pdf'): ?><p><strong>PDF stored for records only — not parsed.</strong> Use the bank's CSV or OFX/QFX download for matching.</p><?php endif; ?>
<?php if ($f['status']==='pending_mapping' || $f['status']==='parse_failed'): [$hdr,$sample]=ZenxChecksRecon::csvPreview($fid); $saved=ZenxChecksRecon::csvMapping((int)$f['account_id'])?:[]; ?>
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
<td class="r"><?php echo ZenxChecksManager::money((int)$l['amount_cents']); ?></td>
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
<?php foreach($confirmed as $l) echo zb_e($l['line_date'].' '.$l['description'].' '.ZenxChecksManager::money((int)$l['amount_cents'])).'; '; ?></p><?php endif; ?>
</div>

<div class="zb-card"><h3>On statement, not in register (<?php echo count($unmatched); ?>)</h3>
<?php $manualOpts=ZenxChecksRecon::registerNotOnStatement($fid); ?>
<table><tr><th>Statement line</th><th class="r">Amount</th><th>Status</th><th>Add to register / match manually / ignore</th></tr>
<?php foreach($unmatched as $l): ?><tr>
<td><?php echo zb_e($l['line_date'].' — '.$l['description']); ?><?php echo $l['check_number']?' (check #'.(int)$l['check_number'].')':''; ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$l['amount_cents']); ?></td>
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
<?php foreach($manualOpts as $e): ?><option value="<?php echo (int)$e['entry_id']; ?>"><?php echo zb_e($e['entry_date'].' '.$e['payee_or_source'].' '.ZenxChecksManager::money((int)$e['amount_cents'])); ?></option><?php endforeach; ?></select>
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
<?php foreach($manualOpts as $e): ?><tr<?php echo (int)$e['age_days']>60?' class="zb-row-bad"':''; ?>>
<td><?php echo zb_e($e['entry_date']); ?></td><td><?php echo zb_e($e['type']); ?><?php echo $e['check_number']?' #'.(int)$e['check_number']:''; ?></td>
<td><?php echo zb_e($e['payee_or_source']); ?></td><td><?php echo (int)$e['age_days']; ?>d<?php echo (int)$e['age_days']>60?' — over 60 days':''; ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$e['amount_cents']); ?></td></tr><?php endforeach; ?>
<?php if (!$manualOpts): ?><tr><td colspan="5">None — register and statement agree.</td></tr><?php endif; ?></table>
<small>These carry forward to next month. Old ones (over 60 days, highlighted) are worth a phone call.</small></div>
<?php endif; ?>

<?php elseif ($view==='reports'): $year=(int)($_GET['year']??date('Y')); ?>
<?php if (!ZenxChecksManager::canMoney()): ?><div class="zb-card">Reports are restricted to allowed admin profiles.</div>
<?php else: ?>
<div class="zb-card"><h2>Reports — CSVs for your accountant</h2>
<form method="get"><input type="hidden" name="cmd" value="zenx_checks"><input type="hidden" name="view" value="reports">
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
<form method="get" target="_blank"><input type="hidden" name="cmd" value="zenx_checks"><input type="hidden" name="view" value="export">
<p>Format <select name="format"><?php foreach(ZenxChecksRecon::exportFormats() as $fk=>$fl): ?><option value="<?php echo $fk; ?>"><?php echo zb_e($fl); ?></option><?php endforeach; ?></select>
Account <select name="account_id"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>" <?php echo $accountId===(int)$a['account_id']?'selected':''; ?>><?php echo zb_e($a['name']); ?></option><?php endforeach; ?></select>
From <input type="date" name="from" value="<?php echo $year; ?>-01-01">
To <input type="date" name="to" value="<?php echo $year===(int)date('Y')?ZenxChecksManager::today():$year.'-12-31'; ?>">
<button><strong>Download export</strong></button></p>
<p><small>QuickBooks IIF carries bills + checks + deposits (double-entry, for QuickBooks Desktop:
File &gt; Utilities &gt; Import &gt; IIF Files). QuickBooks Online / Xero / Sage CSV and OFX/QFX carry
bank transactions only (checks, deposits, fees, payroll) — open bills are not bank transactions.
Generic CSV carries everything for a spreadsheet. Import each date range <strong>once</strong> —
re-importing the same file duplicates transactions. Back up the accounting file first, and if the
accountant's bank/expense account names differ, they can rename accounts after import or find/replace
the account name in the IIF text file before importing. Downloads are audit-logged.</small></p></form></div>

<div class="zb-card"><h3>AP aging (by due date, as of <?php echo ZenxChecksManager::today(); ?>)</h3>
<table><tr><th>Vendor</th><th class="r">Current</th><th class="r">1–30</th><th class="r">31–60</th><th class="r">61–90</th><th class="r">90+</th><th class="r">Total</th></tr>
<?php $tot=['current'=>0,'d1_30'=>0,'d31_60'=>0,'d61_90'=>0,'d90p'=>0,'total'=>0];
foreach(ZenxChecksRecon::apAging() as $r): foreach($tot as $k=>$v) $tot[$k]+=$r[$k]; ?>
<tr><td><?php echo zb_e($r['name']); ?></td><?php foreach(['current','d1_30','d31_60','d61_90','d90p','total'] as $k): ?><td class="r"><?php echo ZenxChecksManager::money($r[$k]); ?></td><?php endforeach; ?></tr>
<?php endforeach; ?>
<tr><th>Total</th><?php foreach($tot as $v): ?><th class="r"><?php echo ZenxChecksManager::money($v); ?></th><?php endforeach; ?></tr></table></div>

<div class="zb-card"><h3>Vendor &amp; contractor payment history</h3>
<table><tr><th>Payee</th><th>Type</th><th>Year</th><th>Payments</th><th class="r">Total paid</th><th></th></tr>
<?php foreach(ZenxChecksRecon::vendorHistory() as $r): ?>
<tr><td><?php echo zb_e($r['name']); ?><?php echo $r['is_1099']?' (1099)':''; ?></td><td><?php echo ZenxChecksManager::payeeTypeLabel($r['payee_type']??'vendor'); ?></td><td><?php echo (int)$r['yr']; ?></td><td><?php echo (int)$r['n']; ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$r['total_cents']); ?></td>
<td><a href="<?php echo zb_url('reports','year='.(int)$r['yr'].'&account_id='.$accountId.'&vendor_id='.(int)$r['vendor_id']); ?>">Drill down</a></td></tr><?php endforeach; ?>
</table>
<?php if (!empty($_GET['vendor_id'])): $vp=ZenxChecksRecon::vendorPayments((int)$_GET['vendor_id'],$year); ?>
<h4>Payments <?php echo $year; ?></h4>
<table><tr><th>Date</th><th>Method / Check #</th><th class="r">Amount</th><th>Status</th></tr>
<?php foreach($vp as $r): ?><tr><td><?php echo zb_e($r['payment_date']); ?></td><td><?php echo zb_e($r['method']); ?><?php echo $r['check_number']?' #'.(int)$r['check_number']:''; ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$r['amount_cents']); ?></td><td><?php echo zb_e($r['status']); ?></td></tr><?php endforeach; ?></table>
<?php endif; ?></div>

<div class="zb-card"><h3>1099 totals — <?php echo $year; ?></h3>
<p><small>Contractors (services), plus vendors flagged 1099. The $600 threshold is the usual IRS reporting line for services — Your accountant makes the final call on who gets a 1099.</small></p>
<table><tr><th>Payee</th><th>Type</th><th>Tax ID last 4</th><th>Payments</th><th class="r">Total paid</th><th>$600+</th></tr>
<?php foreach(ZenxChecksRecon::totals1099($year) as $r): ?>
<tr><td><?php echo zb_e($r['name']); ?></td><td><?php echo ZenxChecksManager::payeeTypeLabel($r['payee_type']??'vendor'); ?></td><td><?php echo zb_e($r['tax_id_last4']); ?></td><td><?php echo (int)$r['n']; ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$r['total_cents']); ?></td><td><?php echo (int)$r['total_cents']>=60000?'YES':'no'; ?></td></tr><?php endforeach; ?>
</table></div>

<div class="zb-card"><h3>Outstanding checks</h3>
<table><tr><th>Date</th><th>Check #</th><th>Payee</th><th>Age</th><th class="r">Amount</th></tr>
<?php foreach(ZenxChecksRecon::outstandingChecks($accountId) as $e): ?>
<tr<?php echo (int)$e['age_days']>60?' class="zb-row-bad"':''; ?>><td><?php echo zb_e($e['entry_date']); ?></td><td><?php echo (int)$e['check_number']; ?></td>
<td><?php echo zb_e($e['payee_or_source']); ?></td><td><?php echo (int)$e['age_days']; ?>d</td><td class="r"><?php echo ZenxChecksManager::money(abs((int)$e['amount_cents'])); ?></td></tr><?php endforeach; ?>
</table></div>

<div class="zb-card"><h3>Reconciliation history</h3>
<table><tr><th>Statement date</th><th class="r">Ending</th><th>Status</th><th>Completed</th></tr>
<?php foreach(ZenxChecksRecon::reconHistory($accountId) as $r): ?>
<tr><td><?php echo zb_e($r['statement_date']); ?></td><td class="r"><?php echo ZenxChecksManager::money((int)$r['statement_ending_balance_cents']); ?></td>
<td><?php echo zb_e($r['status']); ?></td><td><?php echo zb_e($r['completed_at']??''); ?></td></tr><?php endforeach; ?>
</table></div>
<?php endif; ?>

<?php elseif ($view==='payroll'): ?>
<?php if (!ZenxChecksManager::canMoney()): ?><div class="zb-card">Payroll is restricted to allowed admin profiles — pay rates are sensitive.</div>
<?php else: $editEmp=!empty($_GET['employee_id'])?ZenxChecksPayroll::employee((int)$_GET['employee_id']):null; $tcEmps=ZenxChecksPayroll::timeClockEmployees(); ?>
<div class="zb-card"><h2>Payroll — proper W-2, employees in their own names</h2>
<p><small><strong>Federal withholding is an ESTIMATE</strong> (configurable percentage-method brackets in Settings).
Verify the tax settings with your accountant / IRS Pub 15-T before paying anyone for real. State withholding defaults to 0% — set your state's rate in Settings.
Only SSN last-4 is stored here — full SSNs stay with your accountant.</small></p></div>

<div class="zb-card"><h3>Employees</h3>
<table><tr><th>Name</th><th>Pay</th><th>Frequency</th><th>W-4</th><th>SSN</th><th>Active</th><th></th></tr>
<?php foreach(ZenxChecksPayroll::employees() as $e): ?>
<tr><td><?php echo zb_e($e['name']); ?></td>
<td><?php echo $e['pay_type']==='salary'?ZenxChecksManager::money((int)$e['salary_period_cents']).' / period':ZenxChecksManager::money((int)$e['hourly_rate_cents']).' / hr'; ?><?php echo $e['exempt']?' (exempt)':''; ?></td>
<td><?php echo zb_e($e['frequency']); ?></td><td><?php echo zb_e($e['w4_filing_status']); ?></td>
<td><?php echo $e['ssn_last4']?'…'.zb_e($e['ssn_last4']):''; ?></td><td><?php echo $e['active']?'yes':'no'; ?></td>
<td><a href="<?php echo zb_url('payroll','employee_id='.(int)$e['employee_id']); ?>">Edit / recurring</a></td></tr><?php endforeach; ?>
</table></div>

<?php foreach([['vendor','Vendors','Materials / supplies companies. Paid through Bills / Pay Bills — not payroll checks.'],['contractor','Contractors (services)','People / crews paid when the job is done. Paid through Bills / Pay Bills and tracked for 1099 — no W-2 withholding, not on a pay run.']] as [$ptype,$ptitle,$pdesc]): $plist=ZenxChecksManager::vendors($ptype); $popen=0; $ppaid=0; foreach($plist as $pv){ $popen+=(int)$pv['open_cents']; $ppaid+=(int)($pv['paid_ytd_cents']??0); } ?>
<div class="zb-card"><h3><?php echo $ptitle; ?></h3>
<p><small><?php echo $pdesc; ?> <?php echo count($plist); ?> on file · open <?php echo ZenxChecksManager::money($popen); ?> · paid <?php echo date('Y'); ?> <?php echo ZenxChecksManager::money($ppaid); ?>.</small></p>
<form method="get" style="display:inline"><input type="hidden" name="cmd" value="zenx_checks"><input type="hidden" name="view" value="bills">
<label><?php echo $ptype==='contractor'?'Contractor':'Vendor'; ?> <select name="vendor_id" required><option value="">— pick —</option>
<?php foreach($plist as $pv): ?><option value="<?php echo (int)$pv['vendor_id']; ?>"><?php echo zb_e($pv['name']); ?><?php echo (int)$pv['open_cents']!==0?' — open '.ZenxChecksManager::money((int)$pv['open_cents']):''; ?></option><?php endforeach; ?></select></label>
<button>Enter bill / job pay</button></form>
<form method="post" style="display:inline"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="add_vendor">
<input type="hidden" name="payee_type" value="<?php echo $ptype; ?>"><input type="hidden" name="return_view" value="payroll">
<?php if ($ptype==='contractor'): ?><input type="hidden" name="is_1099" value="1"><input type="hidden" name="terms_select" value="0"><input type="hidden" name="default_category" value="Contract labor"><?php endif; ?>
<input name="name" required size="24" placeholder="New <?php echo $ptype==='contractor'?'contractor':'vendor'; ?> name">
<button>Add <?php echo $ptype==='contractor'?'contractor':'vendor'; ?></button></form>
<?php $pshow=array_values(array_filter($plist,function($pv){ return (int)$pv['open_cents']!==0 || (int)($pv['paid_ytd_cents']??0)!==0; })); ?>
<?php if ($pshow): ?><table><tr><th>Name</th><th class="r">Open</th><th class="r">Paid <?php echo date('Y'); ?></th><th></th></tr>
<?php foreach($pshow as $pv): ?><tr><td><?php echo zb_e($pv['name']); ?><?php echo !empty($pv['is_1099'])?' (1099)':''; ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$pv['open_cents']); ?></td><td class="r"><?php echo ZenxChecksManager::money((int)($pv['paid_ytd_cents']??0)); ?></td>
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
<?php foreach(ZenxChecksPayroll::recurring((int)$editEmp['employee_id']) as $r): ?>
<tr><td><?php echo zb_e($r['kind']); ?></td><td><?php echo zb_e($r['label']); ?></td>
<td><?php echo $r['calc_type']==='percent'?number_format(((int)$r['percent_bp'])/100,2).'% of gross':ZenxChecksManager::money((int)$r['amount_cents']); ?><?php echo (int)$r['cap_cents']>0?' (cap '.ZenxChecksManager::money((int)$r['cap_cents']).')':''; ?></td>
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
Account <select name="account_id"><?php foreach($accounts as $a): ?><option value="<?php echo (int)$a['account_id']; ?>"><?php echo zb_e(ZenxChecksManager::accountLabel($a).' ('.ZenxChecksManager::accountTypeLabel($a).')'); ?></option><?php endforeach; ?></select>
Period start <input type="date" name="period_start" required> Period end <input type="date" name="period_end" required>
Pay date <input type="date" name="pay_date" required value="<?php echo ZenxChecksManager::today(); ?>">
Frequency <select name="frequency"><?php foreach(['weekly','biweekly','semimonthly','monthly'] as $fr): ?><option value="<?php echo $fr; ?>"><?php echo $fr; ?></option><?php endforeach; ?></select>
<button>Create pay run</button></form>
<table><tr><th>Pay date</th><th>Period</th><th>Status</th><th>Employees</th><th class="r">Gross</th><th class="r">Net</th><th></th></tr>
<?php foreach(ZenxChecksPayroll::runs() as $r): ?>
<tr><td><?php echo zb_e($r['pay_date']); ?></td><td><?php echo zb_e($r['period_start'].' to '.$r['period_end']); ?></td>
<td><?php echo zb_e($r['status']); ?></td><td><?php echo (int)$r['items']; ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$r['gross_cents']); ?></td><td class="r"><?php echo ZenxChecksManager::money((int)$r['net_cents']); ?></td>
<td><a href="<?php echo zb_url('payroll_run','run_id='.(int)$r['run_id']); ?>">Open</a></td></tr><?php endforeach; ?>
</table></div>

<div class="zb-card"><h3>Year-to-date by employee — <?php echo date('Y'); ?></h3>
<table><tr><th>Employee</th><th class="r">Gross</th><th class="r">Taxable</th><th class="r">Federal</th><th class="r">SS</th><th class="r">Medicare</th><th class="r">Net</th></tr>
<?php foreach(ZenxChecksPayroll::ytdByEmployee((int)date('Y')) as $r): ?>
<tr><td><?php echo zb_e($r['name']); ?></td><td class="r"><?php echo ZenxChecksManager::money((int)$r['gross']); ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$r['taxable']); ?></td><td class="r"><?php echo ZenxChecksManager::money((int)$r['fed']); ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$r['ss_tax']); ?></td><td class="r"><?php echo ZenxChecksManager::money((int)$r['med_tax']); ?></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$r['net']); ?></td></tr><?php endforeach; ?>
</table>
<p><a href="<?php echo zb_url('csv','report=payroll_register&year='.date('Y')); ?>">Payroll register CSV</a> ·
<a href="<?php echo zb_url('csv','report=w2&year='.date('Y')); ?>">W-2 data CSV for your accountant</a></p></div>
<?php endif; ?>

<?php elseif ($view==='payroll_run'): $runId=(int)($_GET['run_id']??0); $run=ZenxChecksPayroll::run($runId); ?>
<?php if (!ZenxChecksManager::canMoney()): ?><div class="zb-card">Payroll is restricted to allowed admin profiles.</div>
<?php elseif (!$run): ?><div class="zb-card">Pay run not found. <a href="<?php echo zb_url('payroll'); ?>">Back to Payroll</a></div>
<?php else: $items=ZenxChecksPayroll::runItems($runId); $tot=ZenxChecksPayroll::runTotals($runId); $acct=ZenxChecksManager::account((int)$run['account_id']); ?>
<div class="zb-card"><h2>Pay run — <?php echo zb_e($run['period_start'].' to '.$run['period_end']); ?>, pay date <?php echo zb_e($run['pay_date']); ?> (<?php echo zb_e($run['status']); ?>)</h2>
<p><a href="<?php echo zb_url('payroll'); ?>">Back to Payroll</a> · Federal withholding is an <strong>estimate</strong> — verify with your accountant / IRS Pub 15-T.</p>
<table><tr><th>Employee</th><th>Hours reg/OT</th><th>Earnings &amp; deductions</th><th class="r">Gross</th><th class="r">Taxes (fed/state/SS/med)</th><th class="r">Net</th><th>Check</th><th></th></tr>
<?php foreach($items as $i): ?>
<tr><td><strong><?php echo zb_e($i['employee_name']); ?></strong><br><small><?php echo zb_e($i['status']); ?><?php echo $i['void_reason']?' — '.zb_e($i['void_reason']):''; ?></small></td>
<td><?php echo number_format(((int)$i['hours_regular_x100'])/100,2); ?> / <?php echo number_format(((int)$i['hours_overtime_x100'])/100,2); ?></td>
<td><small><?php foreach(ZenxChecksPayroll::itemLines((int)$i['item_id']) as $l): ?>
<?php echo zb_e($l['label']); ?> <?php echo $l['kind']==='deduction'?'−':''; ?><?php echo ZenxChecksManager::money((int)$l['amount_cents']); ?><br><?php endforeach; ?></small></td>
<td class="r"><?php echo ZenxChecksManager::money((int)$i['gross_cents']); ?></td>
<td class="r"><small><?php echo ZenxChecksManager::money((int)$i['federal_tax_cents']).' / '.ZenxChecksManager::money((int)$i['state_tax_cents']).' / '.ZenxChecksManager::money((int)$i['ss_tax_cents']).' / '.ZenxChecksManager::money((int)$i['medicare_tax_cents']); ?></small></td>
<td class="r"><strong><?php echo ZenxChecksManager::money((int)$i['net_cents']); ?></strong><br><small>YTD net <?php echo ZenxChecksManager::money((int)$i['ytd_net_cents']); ?></small></td>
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
<p>Totals: gross <strong><?php echo ZenxChecksManager::money($tot['gross']); ?></strong> · net <strong><?php echo ZenxChecksManager::money($tot['net']); ?></strong> ·
pre-tax deductions <?php echo ZenxChecksManager::money($tot['pre_tax']); ?> · post-tax <?php echo ZenxChecksManager::money($tot['post_tax']); ?></p>
<p><strong>Tax liability summary (owed):</strong> federal <?php echo ZenxChecksManager::money($tot['fed']); ?> ·
state <?php echo ZenxChecksManager::money($tot['state_tax']); ?> ·
Social Security employee <?php echo ZenxChecksManager::money($tot['ss']); ?> + employer <?php echo ZenxChecksManager::money($tot['emp_ss']); ?> ·
Medicare employee <?php echo ZenxChecksManager::money($tot['med']); ?> + employer <?php echo ZenxChecksManager::money($tot['emp_med']); ?> ·
FUTA <?php echo ZenxChecksManager::money($tot['futa']); ?> · SUTA <?php echo ZenxChecksManager::money($tot['suta']); ?> ·
<strong>total <?php echo ZenxChecksManager::money($tot['tax_liability_cents']); ?></strong></p></div>

<?php if ($run['status']==='draft'): ?>
<div class="zb-card"><h3>Add employee to this run</h3>
<form method="post"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="run_add_item"><input type="hidden" name="run_id" value="<?php echo $runId; ?>">
<p>Employee <select name="employee_id" required><option value="">— pick —</option>
<?php foreach(ZenxChecksPayroll::employees(true) as $e): ?><option value="<?php echo (int)$e['employee_id']; ?>"><?php echo zb_e($e['name'].' ('.$e['pay_type'].', '.$e['frequency'].')'); ?></option><?php endforeach; ?></select>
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
Check style <select name="check_style"><?php foreach(ZenxChecksPdf::styles() as $sk=>$sl): ?>
<option value="<?php echo $sk; ?>" <?php echo ZenxChecksPdf::defaultStyle()===$sk?'selected':''; ?>><?php echo zb_e($sl); ?></option><?php endforeach; ?></select>
<button type="submit" name="zb_action" value="run_preview" formtarget="_blank">Preview checks (no record)</button>
<button type="submit" name="zb_action" value="run_finalize" onclick="return confirm('Finalize payroll? Checks are recorded in the register with these numbers.');">Finalize payroll</button>
<small>Preview opens a watermarked PDF first — no check number used, run stays draft, nothing in the register. Review totals above, then Finalize issues sequential check numbers into the register.</small></form></div>
<?php else: ?>
<div class="zb-card"><h3>Print payroll checks + pay stubs</h3>
<form method="get" target="_blank"><input type="hidden" name="cmd" value="zenx_checks"><input type="hidden" name="view" value="payroll_pdf">
<input type="hidden" name="run_id" value="<?php echo $runId; ?>">
Check style <select name="style"><?php foreach(ZenxChecksPdf::styles() as $sk=>$sl): ?>
<option value="<?php echo $sk; ?>" <?php echo ZenxChecksPdf::validStyle($_GET['style']??null)===$sk?'selected':''; ?>><?php echo zb_e($sl); ?></option><?php endforeach; ?></select>
<button>Open payroll check PDF</button> <small>Print at 100% / Actual size. Voucher styles carry the pay stub; 3-per-page/wallet add stub summary pages after the checks.</small></form></div>
<?php endif; ?>
<?php endif; ?>

<?php elseif ($view==='settings'): $a=ZenxChecksManager::account($accountId)?:$accounts[0]; ?>
<div class="zb-card"><h2>Accounts</h2>
<form method="get"><input type="hidden" name="cmd" value="zenx_checks"><input type="hidden" name="view" value="settings">
<label>Account <select name="account_id" onchange="this.form.submit()"><?php foreach($accounts as $aa): ?><option value="<?php echo (int)$aa['account_id']; ?>" <?php echo (int)$a['account_id']===(int)$aa['account_id']?'selected':''; ?>><?php echo zb_e(ZenxChecksManager::accountLabel($aa).' ('.ZenxChecksManager::accountTypeLabel($aa).')'); ?> — <?php echo ZenxChecksManager::money(ZenxChecksManager::balance((int)$aa['account_id'])); ?></option><?php endforeach; ?></select></label>
<button>Show account</button></form>
<form method="post" style="margin-top:10px"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="add_account">
<strong>Add account:</strong> Name <input name="name" placeholder="PayPal" required size="14">
Institution <input name="bank_name" placeholder="PayPal" size="14">
Type <select name="account_type"><option value="paypal">PayPal</option><option value="bank">Bank</option><option value="cash">Cash</option><option value="other">Other</option></select>
Opening balance $ <input name="opening_balance" value="0.00" size="9">
Opening date <input type="date" name="opening_date" value="<?php echo ZenxChecksManager::today(); ?>">
<button>Add account</button><br><small>Opening balance = what is really in that account on the opening date. Money already recorded in another account (for example past PayPal transfers already deposited to the bank) must not be put in again.</small></form></div>
<div class="zb-card"><h2>Settings</h2>
<p class="zb-help">Labels and help on the left, fields on the right. Use Search above to find a setting, Expand/Collapse to open or close sections. Changing anything shows the sticky save bar at the bottom.</p>
<form method="post" enctype="multipart/form-data"><?php echo $tokenField; ?><input type="hidden" name="zb_action" value="save_settings">
<input type="hidden" name="account_id" value="<?php echo (int)$a['account_id']; ?>">
<details class="zb-section" open><summary>General &amp; access</summary><div class="zb-rows">
<div class="zb-row"><div><label>Allowed admin profile ids</label><div class="zb-help">Who may print / void / reconcile. 1 = Superuser (always allowed, cannot be locked out).</div></div>
<div><input name="allowed_profiles" value="<?php echo zb_e(ZenxChecksManager::setting('JNS_CHECKS_ALLOWED_PROFILES','1')); ?>"></div></div>
<div class="zb-row"><div><label>Time zone</label><div class="zb-help">IANA name, e.g. America/New_York.</div></div>
<div><input name="timezone" value="<?php echo zb_e(ZenxChecksManager::timezone()); ?>" size="28"></div></div>
<div class="zb-row"><div><label>Service model prefix</label><div class="zb-help">Optional; blank = no service-line memo split.</div></div>
<div><input name="service_model_prefix" value="<?php echo zb_e(ZenxChecksManager::zbSetting('service_model_prefix','')); ?>" size="12"></div></div>
<div class="zb-row"><div><label>Excluded order status ids</label><div class="zb-help">Blank = auto-detect cancelled/refunded/quote by status name.</div></div>
<div><input name="excluded_order_status_ids" value="<?php echo zb_e(ZenxChecksManager::zbSetting('excluded_order_status_ids','')); ?>" size="16"></div></div>
<div class="zb-row"><div><label>Print signature image on checks</label><div class="zb-help">Off = hand-sign (default).</div></div>
<div><label><input type="checkbox" name="signature_enabled" value="1" <?php echo ZenxChecksManager::setting('JNS_CHECKS_SIGNATURE_ENABLED','0')==='1'?'checked':''; ?>> Print signature image on checks</label></div></div>
<div class="zb-row"><div><label>Signature image</label><div class="zb-help">PNG/JPG signature to print on checks when the box above is ticked.</div></div>
<div><input type="file" name="signature_file" accept=".png,.jpg,.jpeg"></div></div>
</div></details>
<details class="zb-section" open><summary>Account — <?php echo zb_e(ZenxChecksManager::accountLabel($a)); ?></summary><div class="zb-rows">
<div class="zb-row"><div><label>Account name</label><div class="zb-help">The account picked in Accounts above.</div></div>
<div><input name="account_name" value="<?php echo zb_e($a['name']); ?>" size="16"></div></div>
<div class="zb-row"><div><label>Institution</label></div>
<div><input name="bank_name" value="<?php echo zb_e($a['bank_name']); ?>" size="16"></div></div>
<div class="zb-row"><div><label>Type</label><div class="zb-help">Printed checks can only come from a bank account.</div></div>
<div><select name="account_type"><?php foreach(['bank'=>'Bank','paypal'=>'PayPal','cash'=>'Cash','other'=>'Other'] as $tk=>$tl): ?><option value="<?php echo $tk; ?>" <?php echo ZenxChecksManager::accountType($a)===$tk?'selected':''; ?>><?php echo $tl; ?></option><?php endforeach; ?></select></div></div>
<div class="zb-row"><div><label>Last 4</label><div class="zb-help">Last 4 digits only — never a full account or routing number.</div></div>
<div><input name="account_last4" value="<?php echo zb_e($a['account_last4']); ?>" size="5"></div></div>
<div class="zb-row"><div><label>Opening balance $</label><div class="zb-help">What was really in this account on the opening date.</div></div>
<div><input name="opening_balance" value="<?php echo number_format(((int)$a['opening_balance_cents'])/100,2,'.',''); ?>" size="10"></div></div>
<div class="zb-row"><div><label>Opening date</label></div>
<div><input type="date" name="opening_date" value="<?php echo zb_e($a['opening_date']?:ZenxChecksManager::today()); ?>"></div></div>
<div class="zb-row"><div><label>Next check #</label><div class="zb-help">Bank accounts only. Check numbers are never reused.</div></div>
<div><input name="next_check_number" value="<?php echo (int)$a['next_check_number']; ?>" size="8"></div></div>
<div class="zb-row"><div><label>Print alignment offsets</label><div class="zb-help">Hundredths of an inch, for this account. Print the test on plain paper at 100% and hold it over blank stock.</div></div>
<div>X <input name="align_x" value="<?php echo (int)$a['align_x']; ?>" size="5"> Y <input name="align_y" value="<?php echo (int)$a['align_y']; ?>" size="5">
<a target="_blank" href="<?php echo zb_url('align_pdf','account_id='.(int)$a['account_id']); ?>">Print alignment test</a></div></div>
</div></details>
<details class="zb-section" open><summary>Check style &amp; alignment</summary><div class="zb-rows">
<div class="zb-row"><div><label>Default check style</label><div class="zb-help">You can also pick the style at print time on Pay Bills and Payroll. Default is voucher check-on-top.</div></div>
<div><select name="check_style"><?php foreach(ZenxChecksPdf::styles() as $sk=>$sl): ?>
<option value="<?php echo $sk; ?>" <?php echo ZenxChecksPdf::defaultStyle()===$sk?'selected':''; ?>><?php echo zb_e($sl); ?></option><?php endforeach; ?></select></div></div>
<div class="zb-row"><div><label>Per-style alignment</label><div class="zb-help">Offsets per style, in hundredths of an inch. Print the test on plain paper at 100%, hold it over blank stock, nudge until boxes line up.</div></div>
<div><table><tr><th>Style</th><th>Align X</th><th>Align Y</th><th>Alignment test</th></tr>
<?php foreach(ZenxChecksPdf::styles() as $sk=>$sl): [$aox,$aoy]=ZenxChecksPdf::offsets($sk,$a); ?>
<tr><td><?php echo zb_e($sl); ?></td>
<td><input name="align[<?php echo $sk; ?>][x]" value="<?php echo (int)round($aox*100); ?>" size="5"></td>
<td><input name="align[<?php echo $sk; ?>][y]" value="<?php echo (int)round($aoy*100); ?>" size="5"></td>
<td><a target="_blank" href="<?php echo zb_url('align_pdf','account_id='.(int)$a['account_id'].'&style='.$sk); ?>">Print test</a></td></tr><?php endforeach; ?>
</table></div></div>
<div class="zb-row"><div><label>Amount-only offset</label><div class="zb-help">Hundredths of an inch, on top of the style offset. Use this if only the numeric amount misses its $ box while everything else lines up. Positive Y moves it down, positive X moves it right.</div></div>
<div>X <input name="align_amount_x" value="<?php echo (int)ZenxChecksManager::zbSetting('align_amount_x','0'); ?>" size="5"> Y <input name="align_amount_y" value="<?php echo (int)ZenxChecksManager::zbSetting('align_amount_y','0'); ?>" size="5"></div></div>
</div></details>
<details class="zb-section" open><summary>Statements</summary><div class="zb-rows">
<div class="zb-row"><div><label>Keep uploaded statements (months)</label><div class="zb-help">0 = keep forever; purge from the Reconcile tab.</div></div>
<div><input name="retention_months" value="<?php echo (int)ZenxChecksManager::zbSetting('statement_retention_months','24'); ?>" size="4"> months</div></div>
</div></details>
<details class="zb-section" open><summary>Payroll tax settings — ESTIMATES, verify with your accountant / IRS Pub 15-T</summary><div class="zb-rows">
<?php $pct=function($k,$def){ return number_format(ZenxChecksPayroll::taxSetting($k,$def)/100,2); };
$dol=function($k,$def){ return number_format(ZenxChecksPayroll::taxSetting($k,$def)/100,2,'.',''); }; ?>
<div class="zb-row"><div><label>Social Security</label><div class="zb-help">Rate % on the first $ of wages (wage base).</div></div>
<div><input name="tax_ss_rate_bp" value="<?php echo $pct('tax_ss_rate_bp',620); ?>" size="6">% on first $
<input name="tax_ss_wage_base_cents" value="<?php echo $dol('tax_ss_wage_base_cents',17610000); ?>" size="10"></div></div>
<div class="zb-row"><div><label>Medicare</label><div class="zb-help">Rate %, plus the additional rate over the threshold.</div></div>
<div><input name="tax_medicare_rate_bp" value="<?php echo $pct('tax_medicare_rate_bp',145); ?>" size="6">% · Additional
<input name="tax_medicare_additional_rate_bp" value="<?php echo $pct('tax_medicare_additional_rate_bp',90); ?>" size="6">% over $
<input name="tax_medicare_additional_threshold_cents" value="<?php echo $dol('tax_medicare_additional_threshold_cents',20000000); ?>" size="10"></div></div>
<div class="zb-row"><div><label>FUTA (employer)</label><div class="zb-help">Rate % on the first $ of wages.</div></div>
<div><input name="tax_futa_rate_bp" value="<?php echo $pct('tax_futa_rate_bp',60); ?>" size="6">% on first $
<input name="tax_futa_wage_base_cents" value="<?php echo $dol('tax_futa_wage_base_cents',700000); ?>" size="10"></div></div>
<div class="zb-row"><div><label>SUTA (employer)</label><div class="zb-help">Rate % on the first $ of wages.</div></div>
<div><input name="tax_suta_rate_bp" value="<?php echo $pct('tax_suta_rate_bp',270); ?>" size="6">% on first $
<input name="tax_suta_wage_base_cents" value="<?php echo $dol('tax_suta_wage_base_cents',700000); ?>" size="10"></div></div>
<div class="zb-row"><div><label>State withholding</label><div class="zb-help">Set for your state; 0 if none.</div></div>
<div><input name="tax_state_rate_bp" value="<?php echo $pct('tax_state_rate_bp',0); ?>" size="6">%</div></div>
<div class="zb-row"><div><label>Standard deduction — single</label><div class="zb-help">Built into the federal withholding estimate.</div></div>
<div>$ <input name="tax_std_deduction_single_cents" value="<?php echo $dol('tax_std_deduction_single_cents',1500000); ?>" size="10"></div></div>
<div class="zb-row"><div><label>Standard deduction — married</label></div>
<div>$ <input name="tax_std_deduction_married_cents" value="<?php echo $dol('tax_std_deduction_married_cents',3000000); ?>" size="10"></div></div>
<div class="zb-row"><div><label>Standard deduction — head of household</label></div>
<div>$ <input name="tax_std_deduction_head_cents" value="<?php echo $dol('tax_std_deduction_head_cents',2250000); ?>" size="10"></div></div>
<div class="zb-row"><div><label>Federal brackets JSON</label><div class="zb-help">Per filing status: [annual cap in cents or null, rate in basis points].</div></div>
<div><textarea name="tax_federal_brackets_json" rows="4" cols="95"><?php echo zb_e(ZenxChecksManager::zbSetting('tax_federal_brackets_json','{}')); ?></textarea></div></div>
</div></details>
<div class="zb-savebar zb-savebar-inline on"><button>Save Settings</button><span class="zb-help">Saves every section above in one go. Nothing changes until you save.</span></div></form>
<p><small>Never enter a full bank account or routing number here — checks use pre-printed MICR stock.</small></p></div>

<?php elseif ($view==='audit'): ?>
<div class="zb-card"><table><tr><th>When</th><th>Who</th><th>Action</th><th>Item</th><th>Detail</th></tr>
<?php foreach(ZenxChecksManager::auditLog() as $r): ?><tr><td><?php echo zb_e($r['created_at']); ?></td><td><?php echo zb_e($r['admin_name']); ?></td><td><?php echo zb_e($r['action']); ?></td><td><?php echo zb_e($r['entity_type'].' #'.$r['entity_id']); ?></td><td><small><?php echo zb_e($r['detail']); ?></small></td></tr><?php endforeach; ?>
</table></div>
<?php endif; ?>
</div>
<script>
(function(){
  var wrap=document.querySelector('.zb-wrap'); if(!wrap) return;
  // Status badges: wrap a table cell that is exactly a known status word.
  var good=['paid','finalized','balanced','confirmed','active','yes','cleared','matched'];
  var warn=['open','partial','draft','suggested','pending','pending_mapping','reopened','in_progress','unmatched'];
  var bad=['void','voided','rejected','ignored','inactive','no','deleted','parse_failed','overdue'];
  wrap.querySelectorAll('td').forEach(function(td){
    if(td.children.length) return;
    var t=td.textContent.trim(), k=t.toLowerCase();
    var cls=good.indexOf(k)>-1?'zb-good':(warn.indexOf(k)>-1?'zb-warn':(bad.indexOf(k)>-1?'zb-bad':null));
    if(cls){var sp=document.createElement('span');sp.className='zb-badge '+cls;sp.textContent=t;td.textContent='';td.appendChild(sp);}
  });
  // Collapsible cards (heading stays visible).
  wrap.querySelectorAll('.zb-card').forEach(function(card){
    var h=card.querySelector(':scope > h2, :scope > h3'); if(!h) return;
    var b=document.createElement('button'); b.type='button'; b.className='zb-collapse-btn'; b.textContent='Collapse';
    b.addEventListener('click',function(){
      var c=card.classList.toggle('zb-collapsed'); b.textContent=c?'Expand':'Collapse';
    });
    card.insertBefore(b, card.firstChild);
  });
  var expand=document.getElementById('zbExpand'), collapse=document.getElementById('zbCollapse');
  if(expand)expand.addEventListener('click',function(){
    wrap.querySelectorAll('.zb-section').forEach(function(x){x.open=true;x.style.display='';});
    wrap.querySelectorAll('.zb-card').forEach(function(x){x.classList.remove('zb-collapsed');x.style.display='';});
    wrap.querySelectorAll('.zb-collapse-btn').forEach(function(x){x.textContent='Collapse';});
  });
  if(collapse)collapse.addEventListener('click',function(){
    wrap.querySelectorAll('.zb-section').forEach(function(x){x.open=false;});
    wrap.querySelectorAll('.zb-card').forEach(function(x){x.classList.add('zb-collapsed');});
    wrap.querySelectorAll('.zb-collapse-btn').forEach(function(x){x.textContent='Expand';});
  });
  // Search: filter setting rows, table rows and whole cards on this page.
  var search=document.getElementById('zbSearch');
  if(search)search.addEventListener('input',function(){
    var q=search.value.trim().toLowerCase(), any=false;
    wrap.querySelectorAll('.zb-row').forEach(function(row){
      var hit=!q||row.textContent.toLowerCase().indexOf(q)>-1;
      row.style.display=hit?'':'none'; if(hit)any=true;
      if(q&&hit){var sec=row.closest('.zb-section'); if(sec){sec.open=true;sec.style.display='';}}
    });
    wrap.querySelectorAll('.zb-card').forEach(function(card){
      if(card.querySelector('#zbSearch')) return;
      var rows=card.querySelectorAll('tr'), rowHit=false;
      rows.forEach(function(tr,i){
        if(i===0&&tr.querySelector('th'))return;
        var hit=!q||tr.textContent.toLowerCase().indexOf(q)>-1;
        tr.style.display=hit?'':'none'; if(hit)rowHit=true;
      });
      var cardHit=!q||card.textContent.toLowerCase().indexOf(q)>-1;
      card.style.display=cardHit?'':'none';
      if(cardHit)any=true;
    });
    var none=document.getElementById('zbNoMatch');
    if(none)none.style.display=(q&&!any)?'':'none';
  });
  // Unsaved warning + sticky save on settings / money forms only.
  // Immediate one-click forms inside table cells (void, remove, match...) are excluded.
  var bar=document.getElementById('zbSaveBar'), sticky=document.getElementById('zbStickySave');
  var dirtyForm=null, dirtyBtn=null, submitting=false;
  function isMoneyForm(f){
    if((f.method||'').toLowerCase()!=='post') return false;
    if(f.closest('td')) return false;
    if((f.getAttribute('style')||'').indexOf('display:inline')>-1) return false;
    return true;
  }
  wrap.querySelectorAll('form').forEach(function(f){
    if(!isMoneyForm(f)) return;
    var mark=function(){
      dirtyForm=f;
      var btns=f.querySelectorAll('button[type="submit"],button:not([type]),input[type="submit"]');
      var named=f.querySelectorAll('button[name=zb_action]');
      if(named.length>1){
        // Preview vs record/finalize: never pick the money action for them.
        dirtyBtn=null; sticky.textContent='Go to the save / record buttons';
      }else{
        dirtyBtn=btns.length?btns[btns.length-1]:null;
        sticky.textContent=dirtyBtn?(dirtyBtn.textContent.trim()||'Save'):'Save';
      }
      if(bar)bar.classList.add('on');
    };
    f.addEventListener('input',mark);
    f.addEventListener('change',mark);
    f.addEventListener('submit',function(e){
      var sub=e.submitter;
      if(sub&&(sub.formTarget==='_blank'||String(sub.value||'').indexOf('preview')>-1)) return; // preview records nothing; still unsaved
      submitting=true; dirtyForm=null; if(bar)bar.classList.remove('on');
    });
  });
  if(sticky)sticky.addEventListener('click',function(){
    if(!dirtyForm) return;
    if(dirtyBtn){ if(dirtyForm.requestSubmit)dirtyForm.requestSubmit(dirtyBtn); else dirtyBtn.click(); }
    else dirtyForm.scrollIntoView({behavior:'smooth',block:'end'});
  });
  window.addEventListener('beforeunload',function(e){
    if(dirtyForm&&!submitting){e.preventDefault();e.returnValue='Unsaved changes';}
  });
})();
</script>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body></html>
