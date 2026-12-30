<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** Zen Books check PDFs. Pre-printed MICR/name stock assumed; module prints
 * variable fields only. Styles: voucher_top (default), voucher_middle,
 * voucher_bottom, three_per_page, standard_top, wallet.
 * Alignment X/Y offsets are stored per style (hundredths of an inch). */
class ZenxChecksPdf
{
    public static function styles(): array
    {
        return [
            'voucher_top'    => 'Voucher — check on top, 2 stubs',
            'voucher_middle' => 'Voucher — check in middle, stub top + bottom',
            'voucher_bottom' => 'Voucher — check on bottom, 2 stubs above',
            'three_per_page' => '3-per-page business checks (no stub)',
            'standard_top'   => 'Standard — check on top, 1 stub',
            'wallet'         => 'Wallet / personal checks (no stub)',
        ];
    }
    public static function validStyle($s): string
    {
        return (is_string($s) && isset(self::styles()[$s])) ? $s : 'voucher_top';
    }
    /** FPDF core fonts are Windows-1252. Decode any HTML entities Zen Cart
     *  admin stored in text fields, then convert UTF-8 to Windows-1252 so
     *  &, quotes and accented letters print as themselves (v1.1.0). */
    public static function pdfText($v): string
    {
        if (is_array($v)||is_object($v)) return '';
        $s=html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8');
        if (function_exists('mb_convert_encoding')) {
            $out=mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        } else {
            $out=@iconv('UTF-8', 'Windows-1252//IGNORE', $s);
        }
        return $out===false ? $s : $out;
    }
    public static function defaultStyle(): string
    {
        return self::validStyle(ZenxChecksManager::zbSetting('check_style','voucher_top'));
    }
    /** [x,y] offsets in inches for a style; voucher_top falls back to account offsets. */
    public static function offsets(string $style, $account=null): array
    {
        $x=ZenxChecksManager::zbSetting('align_'.$style.'_x','');
        $y=ZenxChecksManager::zbSetting('align_'.$style.'_y','');
        if ($x==='' && $style==='voucher_top' && $account) $x=(string)(int)$account['align_x'];
        if ($y==='' && $style==='voucher_top' && $account) $y=(string)(int)$account['align_y'];
        return [((int)$x)/100, ((int)$y)/100];
    }
    private static function newPdf()
    {
        $bundled = dirname(__DIR__,2) . '/includes/classes/fpdf/fpdf.php';
        if (!class_exists('FPDF', false)) {
            if (is_file($bundled)) require_once $bundled;
            elseif (defined('DIR_WS_CLASSES') && is_file(DIR_WS_CLASSES . 'fpdf/fpdf.php')) require_once DIR_WS_CLASSES . 'fpdf/fpdf.php';
            else throw new RuntimeException('Bundled FPDF library is missing from the Zen Books package.');
        }
        require_once dirname(__DIR__,2) . '/includes/classes/ZenxChecksFpdf.php';
        $pdf=new ZenxChecksFpdf('P','in','Letter');
        $pdf->SetAutoPageBreak(false);
        return $pdf;
    }
    private static function sigPath(): string
    {
        if (ZenxChecksManager::setting('JNS_CHECKS_SIGNATURE_ENABLED','0')!=='1') return '';
        $f=ZenxChecksManager::setting('JNS_CHECKS_SIGNATURE_FILE','');
        $p=$f?ZenxChecksManager::privateDir('signature').'/'.basename($f):'';
        return ($p && is_file($p) && ZenxChecksManager::validSignatureImage($p)) ? $p : '';
    }
    /** Draw one check face with its top edge at $top (inches). $w = check width. */
    private static function drawCheck($pdf, float $top, float $ox, float $oy, string $payee, int $amt, string $date, string $memo, array $addrLines, string $sigPath, float $w=8.5): void
    {
        $scale=$w/8.5;
        $pdf->SetFont('Helvetica','',11);
        $pdf->SetXY(($w-1.6)*$scale+0.0+$ox, $top+0.55+$oy); $pdf->Cell(1.2,0.25,$date,0,0,'R');
        $pdf->SetXY(1.1*$scale+$ox, $top+1.15+$oy); $pdf->Cell(4.8*$scale,0.3,$payee);
        $pdf->SetFont('Helvetica','B',12);
        // Numeric amount sits in the pre-printed $ box, which is below the
        // payee line on standard voucher stock (v1.0.15: down 0.24in, left
        // 0.15in from the old payee-line position). Fine-tune per store with
        // the amount-only offsets in Settings (hundredths of an inch).
        $amx=((int)ZenxChecksManager::zbSetting('align_amount_x','0'))/100;
        $amy=((int)ZenxChecksManager::zbSetting('align_amount_y','0'))/100;
        $pdf->SetXY(($w-2.25)+$ox+$amx, $top+1.39+$oy+$amy); $pdf->Cell(1.65,0.3,number_format($amt/100,2),0,0,'R');
        $pdf->SetFont('Helvetica','',10);
        $pdf->SetXY(0.7*$scale+$ox, $top+1.62+$oy); $pdf->Cell(6.6*$scale,0.3,ZenxChecksManager::amountInWords($amt).' DOLLARS');
        // Printed memo must stay left of the signature line: FPDF Cell text
        // overflows its width, so clip by measured width (internal notes in
        // a long memo never print across the signature area).
        $memoW=3.6*$scale; $memoPrint=self::pdfText(trim(preg_replace('/\s+/',' ',$memo)));
        while ($memoPrint!=='' && $pdf->GetStringWidth($memoPrint)>$memoW) $memoPrint=rtrim(substr($memoPrint,0,-1));
        if ($memoPrint!==self::pdfText(trim(preg_replace('/\s+/',' ',$memo))) && strlen($memoPrint)>3) $memoPrint=rtrim(substr($memoPrint,0,-3)).'...';
        $pdf->SetXY(0.7*$scale+$ox, $top+2.75+$oy); $pdf->CellConverted($memoW,0.25,$memoPrint); // already pdfText()-converted for measuring; converting again prints accents as ? (F11)
        if ($sigPath) { try { $pdf->Image($sigPath, ($w-2.9)+$ox, $top+2.45+$oy, 2.2, 0.55); } catch (Throwable $e) { /* damaged signature: print without it */ } }
        $pdf->SetFont('Helvetica','',10);
        $y=$top+2.0+$oy;
        foreach($addrLines as $line){ $pdf->SetXY(1.1*$scale+$ox,$y); $pdf->Cell(3.5,0.22,$line); $y+=0.22; }
    }
    private static function stubTops(string $style): array
    {
        switch($style){
            case 'voucher_top': return [3.65,7.05];
            case 'voucher_middle': return [0.35,7.15];
            case 'voucher_bottom': return [0.35,3.70];
            case 'standard_top': return [3.65];
            default: return [];
        }
    }
    private static function checkTop(string $style): float
    {
        switch($style){
            case 'voucher_middle': return 3.65;
            case 'voucher_bottom': return 7.05;
            default: return 0.0;
        }
    }
    /** Big PREVIEW marks so a preview can never pass as a real check. */
    private static function watermark($pdf): void
    {
        $pdf->SetTextColor(205,205,205);
        $pdf->SetFont('Helvetica','B',46);
        foreach([1.15,4.65,8.15] as $y){ $pdf->SetXY(0.5,$y); $pdf->Cell(7.5,0.85,'PREVIEW',0,0,'C'); }
        $pdf->SetTextColor(180,0,0);
        $pdf->SetFont('Helvetica','B',13);
        $pdf->SetXY(0.5,0.16); $pdf->Cell(7.5,0.3,'PREVIEW - NOT A CHECK - DO NOT CASH',0,0,'C');
        $pdf->SetXY(0.5,10.58); $pdf->Cell(7.5,0.3,'PREVIEW - NOT A CHECK - DO NOT CASH',0,0,'C');
        $pdf->SetTextColor(0,0,0);
    }
    /** Vendor checks. $payments rows from ZenxChecksManager::payments();
     * $preview=true renders watermarked pseudo-payments (no check number). */
    public static function render(array $payments, $style=null, bool $preview=false): string
    {
        $style=self::validStyle($style ?: self::defaultStyle());
        $pdf=self::newPdf(); $sig=self::sigPath();
        $perPage=$style==='three_per_page'?3:1;
        $i=0;
        foreach($payments as $p){
            $acct=ZenxChecksManager::account((int)$p['account_id']);
            [$ox,$oy]=self::offsets($style,$acct);
            if ($i%$perPage===0) $pdf->AddPage();
            $payee=$p['remit_name'] ?: $p['vendor_name'];
            $amt=(int)$p['amount_cents'];
            $date=date('m/d/Y',strtotime($p['payment_date']));
            $addr=array_filter([$payee,$p['address1']??'',$p['address2']??'',trim(($p['city']??'').', '.($p['state']??'').' '.($p['postcode']??''),', ')]);
            $memo=(string)($p['memo']??'');
            if ($style==='three_per_page' || $style==='wallet') {
                // no stub: put invoice numbers in the memo line (minimal)
                $invs=[];
                foreach(($p['_allocations'] ?? ZenxChecksManager::allocations((int)$p['payment_id'])) as $a) $invs[]=$a['invoice_number'];
                if ($invs) $memo=trim($memo.' Inv: '.implode(', ',$invs));
                $top=$style==='three_per_page' ? ($i%3)*3.5 : 0.0;
                self::drawCheck($pdf,$top,$ox,$oy,$payee,$amt,$date,substr($memo,0,70),$addr,$sig,$style==='wallet'?6.0:8.5);
            } else {
                self::drawCheck($pdf,self::checkTop($style),$ox,$oy,$payee,$amt,$date,$memo,$addr,$sig);
                foreach(self::stubTops($style) as $stubTop){
                    $pdf->SetFont('Helvetica','B',11);
                    // Voucher stock pre-prints company name (left) and check
                    // number (right) at the stub top; printed stub content
                    // starts below that header so nothing overlaps it.
                    $pdf->SetXY(0.6,$stubTop+0.30); $pdf->Cell(5,0.3,$payee);
                    $pdf->SetFont('Helvetica','',10);
                    $pdf->SetXY(5.6,$stubTop+0.30); $pdf->Cell(2.3,0.3,($preview?'PREVIEW (no check #)':'Check #'.($p['check_number']??'')).'  '.$date,0,0,'R');
                    $y=$stubTop+0.68;
                    $pdf->SetFont('Helvetica','B',9);
                    foreach([['Invoice',0.6,2.2],['Date',2.9,1.2],['Bill amount',4.2,1.3],['Discount',5.6,1.1],['Paid',6.8,1.1]] as [$h,$x,$w]){
                        $pdf->SetXY($x,$y); $pdf->Cell($w,0.25,$h,0,0,$x>4?'R':'L');
                    }
                    $y+=0.27; $pdf->SetFont('Helvetica','',10);
                    foreach(($p['_allocations'] ?? ZenxChecksManager::allocations((int)$p['payment_id'])) as $a){
                        $pdf->SetXY(0.6,$y); $pdf->Cell(2.2,0.25,$a['invoice_number']);
                        $pdf->SetXY(2.9,$y); $pdf->Cell(1.2,0.25,date('m/d/Y',strtotime($a['bill_date'])));
                        $pdf->SetXY(4.2,$y); $pdf->Cell(1.3,0.25,number_format(((int)$a['bill_amount'])/100,2),0,0,'R');
                        $pdf->SetXY(5.6,$y); $pdf->Cell(1.1,0.25,((int)$a['discount_cents'])?number_format(((int)$a['discount_cents'])/100,2):'',0,0,'R');
                        $pdf->SetXY(6.8,$y); $pdf->Cell(1.1,0.25,number_format(((int)$a['amount_cents'])/100,2),0,0,'R');
                        $y+=0.25; if ($y>$stubTop+2.65) break;
                    }
                    $pdf->SetFont('Helvetica','B',11);
                    $pdf->SetXY(5.6,$stubTop+2.92); $pdf->Cell(2.3,0.3,'Total '.ZenxChecksManager::money($amt),0,0,'R');
                    if (!empty($p['account_number'])){ $pdf->SetFont('Helvetica','',9); $pdf->SetXY(0.6,$stubTop+2.92); $pdf->Cell(4,0.3,'Account #'.$p['account_number']); }
                }
            }
            if ($preview && (($i+1)%$perPage===0 || $i===count($payments)-1)) self::watermark($pdf);
            $i++;
        }
        if (!$payments) { $pdf->AddPage(); if ($preview) self::watermark($pdf); }
        return $pdf->Output('S');
    }
    /** Payroll checks with pay stub. $items = pay_run_items joined with employee/run info. */
    public static function renderPayroll(array $items, $style=null, bool $preview=false): string
    {
        $style=self::validStyle($style ?: self::defaultStyle());
        $pdf=self::newPdf(); $sig=self::sigPath();
        $perPage=$style==='three_per_page'?3:1;
        $i=0; $summaryItems=[];
        foreach($items as $it){
            $run=ZenxChecksPayroll::run((int)$it['run_id']);
            $emp=ZenxChecksPayroll::employee((int)$it['employee_id']);
            $acct=ZenxChecksManager::account((int)$run['account_id']);
            [$ox,$oy]=self::offsets($style,$acct);
            if ($i%$perPage===0) $pdf->AddPage();
            $payee=$emp['name']; $amt=(int)$it['net_cents'];
            $date=date('m/d/Y',strtotime($run['pay_date']));
            $memo='Payroll '.$run['period_start'].' to '.$run['period_end'];
            $addr=array_filter([$payee,$emp['address1']??'',$emp['address2']??'',trim(($emp['city']??'').', '.($emp['state']??'').' '.($emp['postcode']??''),', ')]);
            if ($style==='three_per_page' || $style==='wallet') {
                $top=$style==='three_per_page' ? ($i%3)*3.5 : 0.0;
                self::drawCheck($pdf,$top,$ox,$oy,$payee,$amt,$date,$memo,$addr,$sig,$style==='wallet'?6.0:8.5);
                $summaryItems[]=$it; // stub summary pages follow
            } else {
                self::drawCheck($pdf,self::checkTop($style),$ox,$oy,$payee,$amt,$date,$memo,$addr,$sig);
                foreach(self::stubTops($style) as $stubTop){
                    self::drawPayStub($pdf,$stubTop,$it,$emp,$run,$preview);
                }
            }
            if ($preview && (($i+1)%$perPage===0 || $i===count($items)-1)) self::watermark($pdf);
            $i++;
        }
        // separate stub summary pages for no-stub styles
        foreach($summaryItems as $it){
            $run=ZenxChecksPayroll::run((int)$it['run_id']);
            $emp=ZenxChecksPayroll::employee((int)$it['employee_id']);
            $pdf->AddPage();
            $pdf->SetFont('Helvetica','B',13); $pdf->SetXY(0.6,0.4);
            $pdf->Cell(7,0.3,'Pay stub — '.$emp['name'].' '.($preview?'(PREVIEW, no check #)':'(check #'.$it['check_number'].')'));
            self::drawPayStub($pdf,0.9,$it,$emp,$run,$preview);
            if ($preview) self::watermark($pdf);
        }
        if (!$items) { $pdf->AddPage(); if ($preview) self::watermark($pdf); }
        return $pdf->Output('S');
    }
    private static function drawPayStub($pdf, float $stubTop, array $it, array $emp, array $run, bool $preview=false): void
    {
        $m=function($c){ return number_format(((int)$c)/100,2); };
        $pdf->SetFont('Helvetica','B',11);
        $pdf->SetXY(0.6,$stubTop+0.30); $pdf->Cell(5,0.3,$emp['name']);
        $pdf->SetFont('Helvetica','',10);
        $pdf->SetXY(4.6,$stubTop+0.30); $pdf->Cell(3.3,0.3,($preview?'PREVIEW (no check #)':'Check #'.$it['check_number']).'  Pay date '.date('m/d/Y',strtotime($run['pay_date'])),0,0,'R');
        $pdf->SetXY(0.6,$stubTop+0.58); $pdf->Cell(7,0.25,'Pay period '.$run['period_start'].' to '.$run['period_end']);
        $y=$stubTop+0.86;
        $left=[]; $right=[];
        foreach(ZenxChecksPayroll::itemLines((int)$it['item_id']) as $l){
            if ($l['kind']==='earning') {
                $label=$l['label'];
                if ((int)$l['hours_x100']>0) $label.=' '.number_format(((int)$l['hours_x100'])/100,2).'h';
                if ((int)$l['rate_cents']>0) $label.=' @ '.$m($l['rate_cents']);
                $left[]=[$label,$m($l['amount_cents'])];
            } else {
                $right[]=[$l['label'].($l['pre_tax']?' (pre-tax)':''),$m($l['amount_cents'])];
            }
        }
        $left[]=['Gross pay',$m($it['gross_cents'])];
        $right[]=['Federal tax (estimate)',$m($it['federal_tax_cents'])];
        if ((int)$it['state_tax_cents']!==0) $right[]=['State tax',$m($it['state_tax_cents'])];
        $right[]=['Social Security',$m($it['ss_tax_cents'])];
        $right[]=['Medicare',$m($it['medicare_tax_cents'])];
        $rows=max(count($left),count($right));
        $pdf->SetFont('Helvetica','',9.5);
        for($k=0;$k<$rows;$k++){
            if (isset($left[$k])){ $pdf->SetXY(0.6,$y); $pdf->Cell(2.6,0.22,$left[$k][0]); $pdf->SetXY(3.2,$y); $pdf->Cell(0.9,0.22,$left[$k][1],0,0,'R'); }
            if (isset($right[$k])){ $pdf->SetXY(4.4,$y); $pdf->Cell(2.5,0.22,$right[$k][0]); $pdf->SetXY(6.9,$y); $pdf->Cell(1.0,0.22,$right[$k][1],0,0,'R'); }
            $y+=0.23;
            if ($y>$stubTop+2.55) break;
        }
        $pdf->SetFont('Helvetica','B',11);
        $pdf->SetXY(0.6,$stubTop+2.68); $pdf->Cell(3.5,0.3,'Net pay '.$m($it['net_cents']));
        $pdf->SetFont('Helvetica','',9);
        $pdf->SetXY(4.0,$stubTop+2.68);
        $pdf->Cell(3.9,0.3,'YTD gross '.$m($it['ytd_gross_cents']).'  YTD net '.$m($it['ytd_net_cents']),0,0,'R');
        $pdf->SetXY(4.0,$stubTop+2.92);
        $pdf->Cell(3.9,0.25,'YTD fed '.$m($it['ytd_federal_cents']).'  SS '.$m($it['ytd_ss_tax_cents']).'  Med '.$m($it['ytd_medicare_tax_cents']),0,0,'R');
    }

    /** Installer bill / work order PDF (no signature lines): WO number = order number, labor lines
     *  only, at installer prices with qty and line amount (qty x installer price) plus installer
     *  total; no materials, no customer prices. */
    public static function renderWorkOrder(array $d, string $payee=''): string
    {
        $o=$d['order']; $pdf=self::newPdf(); $pdf->SetAutoPageBreak(true,0.6); $pdf->AddPage();
        $t=function($v){ return (string)$v; }; // Cell/MultiCell convert via pdfText()
        $pdf->SetFont('Helvetica','B',20); $pdf->SetXY(0.6,0.5);
        $pdf->Cell(5.0,0.4,$t('WORK ORDER '.$d['wo']));
        $pdf->SetFont('Helvetica','',11); $pdf->SetXY(5.6,0.55);
        $pdf->Cell(2.3,0.3,$t('Order #'.(int)$o['orders_id']),0,0,'R');
        $pdf->SetXY(5.6,0.85); $pdf->Cell(2.3,0.3,$t('Date: '.date('m/d/Y')),0,0,'R');
        $y=1.25; $pdf->SetFont('Helvetica','',11);
        $addr=array_filter([trim(($o['delivery_name']??'').(!empty($o['delivery_company'])?' / '.$o['delivery_company']:'')),$o['delivery_street_address']??'',trim(($o['delivery_city']??'').', '.($o['delivery_state']??'').' '.($o['delivery_postcode']??''))]);
        $pdf->SetXY(0.6,$y); $pdf->SetFont('Helvetica','B',11); $pdf->Cell(3.6,0.25,$t('Job site / customer'));
        $pdf->SetXY(4.4,$y); $pdf->Cell(3.5,0.25,$t('Installer'));
        $pdf->SetFont('Helvetica','',11); $y+=0.28;
        $left=array_merge([($o['customers_name']??'').(!empty($o['customers_company'])?' / '.$o['customers_company']:'')],$addr);
        if(!empty($o['customers_telephone'])) $left[]='Phone: '.$o['customers_telephone'];
        $right=array_filter([$payee,'Labor only']);
        for($i=0;$i<max(count($left),count($right));$i++){
            if(isset($left[$i])){ $pdf->SetXY(0.6,$y); $pdf->Cell(3.7,0.24,$t($left[$i])); }
            if(isset($right[$i])){ $pdf->SetXY(4.4,$y); $pdf->Cell(3.5,0.24,$t($right[$i])); }
            $y+=0.24;
        }
        $y+=0.25;
        $cols=[['Model',1.1,'L'],['Labor',3.7,'L'],['Qty',0.85,'R'],['Installer price',1.0,'R'],['Amount',1.05,'R']];
        $pdf->SetFillColor(235,238,245); $pdf->SetFont('Helvetica','B',10); $x=0.6; $pdf->SetXY($x,$y);
        foreach($cols as $c){ $pdf->Cell($c[1],0.32,$t($c[0]),1,0,$c[2],true); }
        $y+=0.32; $pdf->SetFont('Helvetica','',10);
        $fmtQty=function($q){ $q=(float)$q; return rtrim(rtrim(number_format($q,2,'.',''),'0'),'.'); };
        foreach($d['lines'] as $l){
            $desc=$l['name'].($l['attributes']?' ('.implode('; ',$l['attributes']).')':'');
            $lines=max(1,(int)ceil($pdf->GetStringWidth(self::pdfText($desc))/3.5)); // measure converted text; MultiCell converts once for print
            $h=max(0.32,$lines*0.2+0.12);
            if($y+$h>9.6){ $pdf->AddPage(); $y=0.6; }
            $pdf->SetXY(0.6,$y); $pdf->Cell(1.1,$h,$t($l['model']),1);
            $pdf->SetXY(1.7,$y); $pdf->MultiCell(3.7,$h/max(1,$lines),$t($desc),1);
            $pdf->SetXY(5.4,$y); $pdf->Cell(0.85,$h,$fmtQty($l['qty']??0),1,0,'R');
            $pdf->SetXY(6.25,$y); $pdf->Cell(1.0,$h,'$'.number_format($l['installer_unit'],2),1,0,'R');
            $pdf->SetXY(7.25,$y); $pdf->Cell(1.05,$h,'$'.number_format(((int)($l['installer_cents']??0))/100,2),1,0,'R');
            $y+=$h;
        }
        $pdf->SetFont('Helvetica','B',10);
        $pdf->SetXY(0.6,$y); $pdf->Cell(6.65,0.34,$t('Installer total'),1,0,'R',true);
        $pdf->SetXY(7.25,$y); $pdf->Cell(1.05,0.34,'$'.number_format(((int)($d['installer_cents']??0))/100,2),1,0,'R',true);
        $y+=0.34;
        $y+=0.35; $pdf->SetFont('Helvetica','',10);
        $pdf->SetXY(0.6,$y); $pdf->MultiCell(7.7,0.24,$t('Notes: ___________________________________________________________________________'."\n".'___________________________________________________________________________________'));
        $pdf->SetFont('Helvetica','I',9); $pdf->SetXY(0.6,10.35);
        $pdf->Cell(7.7,0.25,$t($d['wo'].' = order #'.(int)$o['orders_id'].' - labor only, installer prices.'));
        return $pdf->Output('S');
    }
    public static function alignmentTest(int $accountId, $style=null): string
    {
        $style=self::validStyle($style ?: self::defaultStyle());
        $acct=ZenxChecksManager::account($accountId);
        [$ox,$oy]=self::offsets($style,$acct);
        $pdf=self::newPdf(); $pdf->AddPage();
        $pdf->SetFont('Helvetica','B',12); $pdf->SetXY(0.6,0.25);
        $pdf->Cell(7.3,0.3,'Zen Books alignment test — '.self::styles()[$style]);
        $pdf->SetFont('Helvetica','',10); $pdf->SetXY(0.6,0.55);
        $pdf->Cell(7.3,0.25,'Print at 100% / Actual size on plain paper, hold over blank stock.');
        $tops=$style==='three_per_page' ? [0,3.5,7.0] : [self::checkTop($style)];
        $w=$style==='wallet'?6.0:8.5;
        foreach($tops as $top){
            $amx=((int)ZenxChecksManager::zbSetting('align_amount_x','0'))/100;
            $amy=((int)ZenxChecksManager::zbSetting('align_amount_y','0'))/100;
            $fields=[['DATE',$w-1.6,0.55,1.2],['PAYEE',1.1,1.15,4.8],['AMOUNT',$w-2.25+$amx,1.39+$amy,1.65],['AMOUNT IN WORDS',0.7,1.62,6.6],['MEMO',0.7,2.75,3.8],['SIGNATURE',$w-2.9,2.45,2.2]];
            foreach($fields as [$label,$x,$y,$fw]){
                $pdf->Rect($x+$ox,$top+$y+$oy,$fw,0.32);
                $pdf->SetXY($x+$ox,$top+$y+$oy); $pdf->Cell($fw,0.32,$label);
            }
            $pdf->Rect(0.25+$ox,$top+0.1+$oy,$w-0.5,3.3);
        }
        foreach(self::stubTops($style) as $stubTop){
            $pdf->Rect(0.5,$stubTop,7.5,3.0);
            $pdf->SetXY(0.6,$stubTop+0.1); $pdf->Cell(7,0.3,'STUB');
        }
        $pdf->SetXY(0.6,10.55);
        $pdf->Cell(7.3,0.3,'Adjust this style\'s X/Y offsets in Zen Books Settings (hundredths of an inch).');
        return $pdf->Output('S');
    }
}

// Legacy class alias for cross-plugin/template references (dual-read).
if (!class_exists('JnsChecksPdf', false)) class_alias('ZenxChecksPdf', 'JnsChecksPdf');
