<?php
/** Zen Books check PDFs. Pre-printed MICR/name stock assumed; module prints
 * variable fields only. Styles: voucher_top (default), voucher_middle,
 * voucher_bottom, three_per_page, standard_top, wallet.
 * Alignment X/Y offsets are stored per style (hundredths of an inch). */
class JnsChecksPdf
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
        return ($s!==null && isset(self::styles()[$s])) ? $s : 'voucher_top';
    }
    public static function defaultStyle(): string
    {
        return self::validStyle(JnsChecksManager::zbSetting('check_style','voucher_top'));
    }
    /** [x,y] offsets in inches for a style; voucher_top falls back to account offsets. */
    public static function offsets(string $style, $account=null): array
    {
        $x=JnsChecksManager::zbSetting('align_'.$style.'_x','');
        $y=JnsChecksManager::zbSetting('align_'.$style.'_y','');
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
        $pdf=new FPDF('P','in','Letter');
        $pdf->SetAutoPageBreak(false);
        return $pdf;
    }
    private static function sigPath(): string
    {
        if (JnsChecksManager::setting('JNS_CHECKS_SIGNATURE_ENABLED','0')!=='1') return '';
        $f=JnsChecksManager::setting('JNS_CHECKS_SIGNATURE_FILE','');
        $p=$f?JnsChecksManager::privateDir('signature').'/'.basename($f):'';
        return ($p && is_file($p) && JnsChecksManager::validSignatureImage($p)) ? $p : '';
    }
    /** Draw one check face with its top edge at $top (inches). $w = check width. */
    private static function drawCheck($pdf, float $top, float $ox, float $oy, string $payee, int $amt, string $date, string $memo, array $addrLines, string $sigPath, float $w=8.5): void
    {
        $scale=$w/8.5;
        $pdf->SetFont('Helvetica','',11);
        $pdf->SetXY(($w-1.6)*$scale+0.0+$ox, $top+0.55+$oy); $pdf->Cell(1.2,0.25,$date,0,0,'R');
        $pdf->SetXY(1.1*$scale+$ox, $top+1.15+$oy); $pdf->Cell(4.8*$scale,0.3,$payee);
        $pdf->SetFont('Helvetica','B',12);
        $pdf->SetXY(($w-2.1)+$ox, $top+1.15+$oy); $pdf->Cell(1.7,0.3,number_format($amt/100,2),0,0,'R');
        $pdf->SetFont('Helvetica','',10);
        $pdf->SetXY(0.7*$scale+$ox, $top+1.62+$oy); $pdf->Cell(6.6*$scale,0.3,JnsChecksManager::amountInWords($amt).' DOLLARS');
        $pdf->SetXY(0.7*$scale+$ox, $top+2.75+$oy); $pdf->Cell(3.8*$scale,0.25,$memo);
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
    /** Vendor checks. $payments rows from JnsChecksManager::payments();
     * $preview=true renders watermarked pseudo-payments (no check number). */
    public static function render(array $payments, $style=null, bool $preview=false): string
    {
        $style=self::validStyle($style ?: self::defaultStyle());
        $pdf=self::newPdf(); $sig=self::sigPath();
        $perPage=$style==='three_per_page'?3:1;
        $i=0;
        foreach($payments as $p){
            $acct=JnsChecksManager::account((int)$p['account_id']);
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
                foreach(($p['_allocations'] ?? JnsChecksManager::allocations((int)$p['payment_id'])) as $a) $invs[]=$a['invoice_number'];
                if ($invs) $memo=trim($memo.' Inv: '.implode(', ',$invs));
                $top=$style==='three_per_page' ? ($i%3)*3.5 : 0.0;
                self::drawCheck($pdf,$top,$ox,$oy,$payee,$amt,$date,substr($memo,0,70),$addr,$sig,$style==='wallet'?6.0:8.5);
            } else {
                self::drawCheck($pdf,self::checkTop($style),$ox,$oy,$payee,$amt,$date,$memo,$addr,$sig);
                foreach(self::stubTops($style) as $stubTop){
                    $pdf->SetFont('Helvetica','B',11);
                    $pdf->SetXY(0.6,$stubTop); $pdf->Cell(5,0.3,$payee);
                    $pdf->SetFont('Helvetica','',10);
                    $pdf->SetXY(5.6,$stubTop); $pdf->Cell(2.3,0.3,($preview?'PREVIEW (no check #)':'Check #'.($p['check_number']??'')).'  '.$date,0,0,'R');
                    $y=$stubTop+0.45;
                    $pdf->SetFont('Helvetica','B',9);
                    foreach([['Invoice',0.6,2.2],['Date',2.9,1.2],['Bill amount',4.2,1.3],['Discount',5.6,1.1],['Paid',6.8,1.1]] as [$h,$x,$w]){
                        $pdf->SetXY($x,$y); $pdf->Cell($w,0.25,$h,0,0,$x>4?'R':'L');
                    }
                    $y+=0.3; $pdf->SetFont('Helvetica','',10);
                    foreach(($p['_allocations'] ?? JnsChecksManager::allocations((int)$p['payment_id'])) as $a){
                        $pdf->SetXY(0.6,$y); $pdf->Cell(2.2,0.25,$a['invoice_number']);
                        $pdf->SetXY(2.9,$y); $pdf->Cell(1.2,0.25,date('m/d/Y',strtotime($a['bill_date'])));
                        $pdf->SetXY(4.2,$y); $pdf->Cell(1.3,0.25,number_format(((int)$a['bill_amount'])/100,2),0,0,'R');
                        $pdf->SetXY(5.6,$y); $pdf->Cell(1.1,0.25,((int)$a['discount_cents'])?number_format(((int)$a['discount_cents'])/100,2):'',0,0,'R');
                        $pdf->SetXY(6.8,$y); $pdf->Cell(1.1,0.25,number_format(((int)$a['amount_cents'])/100,2),0,0,'R');
                        $y+=0.27; if ($y>$stubTop+2.7) break;
                    }
                    $pdf->SetFont('Helvetica','B',11);
                    $pdf->SetXY(5.6,$stubTop+2.85); $pdf->Cell(2.3,0.3,'Total '.JnsChecksManager::money($amt),0,0,'R');
                    if (!empty($p['account_number'])){ $pdf->SetFont('Helvetica','',9); $pdf->SetXY(0.6,$stubTop+2.85); $pdf->Cell(4,0.3,'Account #'.$p['account_number']); }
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
            $run=JnsChecksPayroll::run((int)$it['run_id']);
            $emp=JnsChecksPayroll::employee((int)$it['employee_id']);
            $acct=JnsChecksManager::account((int)$run['account_id']);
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
            $run=JnsChecksPayroll::run((int)$it['run_id']);
            $emp=JnsChecksPayroll::employee((int)$it['employee_id']);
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
        $pdf->SetXY(0.6,$stubTop); $pdf->Cell(5,0.3,$emp['name']);
        $pdf->SetFont('Helvetica','',10);
        $pdf->SetXY(4.6,$stubTop); $pdf->Cell(3.3,0.3,($preview?'PREVIEW (no check #)':'Check #'.$it['check_number']).'  Pay date '.date('m/d/Y',strtotime($run['pay_date'])),0,0,'R');
        $pdf->SetXY(0.6,$stubTop+0.3); $pdf->Cell(7,0.25,'Pay period '.$run['period_start'].' to '.$run['period_end']);
        $y=$stubTop+0.62;
        $left=[]; $right=[];
        foreach(JnsChecksPayroll::itemLines((int)$it['item_id']) as $l){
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
            if ($y>$stubTop+2.45) break;
        }
        $pdf->SetFont('Helvetica','B',11);
        $pdf->SetXY(0.6,$stubTop+2.55); $pdf->Cell(3.5,0.3,'Net pay '.$m($it['net_cents']));
        $pdf->SetFont('Helvetica','',9);
        $pdf->SetXY(4.0,$stubTop+2.55);
        $pdf->Cell(3.9,0.3,'YTD gross '.$m($it['ytd_gross_cents']).'  YTD net '.$m($it['ytd_net_cents']),0,0,'R');
        $pdf->SetXY(4.0,$stubTop+2.8);
        $pdf->Cell(3.9,0.25,'YTD fed '.$m($it['ytd_federal_cents']).'  SS '.$m($it['ytd_ss_tax_cents']).'  Med '.$m($it['ytd_medicare_tax_cents']),0,0,'R');
    }
    public static function alignmentTest(int $accountId, $style=null): string
    {
        $style=self::validStyle($style ?: self::defaultStyle());
        $acct=JnsChecksManager::account($accountId);
        [$ox,$oy]=self::offsets($style,$acct);
        $pdf=self::newPdf(); $pdf->AddPage();
        $pdf->SetFont('Helvetica','B',12); $pdf->SetXY(0.6,0.25);
        $pdf->Cell(7.3,0.3,'Zen Books alignment test — '.self::styles()[$style]);
        $pdf->SetFont('Helvetica','',10); $pdf->SetXY(0.6,0.55);
        $pdf->Cell(7.3,0.25,'Print at 100% / Actual size on plain paper, hold over blank stock.');
        $tops=$style==='three_per_page' ? [0,3.5,7.0] : [self::checkTop($style)];
        $w=$style==='wallet'?6.0:8.5;
        foreach($tops as $top){
            $fields=[['DATE',$w-1.6,0.55,1.2],['PAYEE',1.1,1.15,4.8],['AMOUNT',$w-2.1,1.15,1.7],['AMOUNT IN WORDS',0.7,1.62,6.6],['MEMO',0.7,2.75,3.8],['SIGNATURE',$w-2.9,2.45,2.2]];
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
