<?php
if (!defined('IS_ADMIN_FLAG')) { die('Illegal Access'); }
/** FPDF with Zen Books text conversion: every Cell/MultiCell string is
 *  entity-decoded and converted UTF-8 -> Windows-1252 (the encoding of
 *  the FPDF core fonts) before printing. Loaded by ZenxChecksPdf after
 *  the bundled FPDF itself.
 *
 *  Conversion must run exactly ONCE per string (F11): a second pass
 *  turns every accented letter into "?". MultiCell() therefore sets a
 *  flag while FPDF prints its lines through Cell(), so those inner
 *  Cell() calls skip conversion, and CellConverted() prints text the
 *  caller already converted (e.g. a memo measured with pdfText()). */
class ZenxChecksFpdf extends FPDF
{
    private bool $inMultiCell = false;

    public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '')
    {
        if (!$this->inMultiCell) {
            $txt = ZenxChecksPdf::pdfText($txt);
        }
        return parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link);
    }

    /** Print text already converted by ZenxChecksPdf::pdfText(). */
    public function CellConverted($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '')
    {
        return parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link);
    }

    public function MultiCell($w, $h, $txt, $border = 0, $align = 'J', $fill = false)
    {
        $this->inMultiCell = true;
        try {
            return parent::MultiCell($w, $h, ZenxChecksPdf::pdfText($txt), $border, $align, $fill);
        } finally {
            $this->inMultiCell = false;
        }
    }
}
