<?php
namespace App\Services;

/** Shared financial-document design tokens and drawing primitives.
 * Server-authoritative invoices and addenda keep their independent data
 * validation and signing boundaries, not independent typography.
 */
final class FinancialDocumentPdfStyle
{
    public const BLUE=[22,98,130], INK=[18,37,54], GREY=[102,112,133], RULE=[228,234,240];
    public const MARGIN=13.4056, WIDTH=183.1888;
    // Canonical customer-preview CSS pixel sizes. PDF uses physical points
    // (96 CSS pixels = 72 points), not the same raw number in a different unit.
    public const TITLE=18, NUMBER=12, BILL_TO=14, CONTACT=12, SECTION=15,
        BODY=14, TABLE_HEADER=12, TABLE_BODY=12, TOTAL=12, CAPTION=10,
        SIGNATURE_DATE=13, QR_HEADING=15, QR_RECEIPT=10, QR_BODY=12,
        QR_RECEIPT_LABEL=8.5, QR_LABEL=10.2, QR_ACCEPTANCE=9;
    public const CSS_FONT='Helvetica, Arial, sans-serif';
    public const PX_TO_PT=.75;

    public static function points(float $pixels): float { return $pixels*self::PX_TO_PT; }

    public static function font(\FPDF $pdf,float $size,bool $bold=false): void
    {
        // FPDF core Helvetica is the supported server fallback; no font
        // downloads, filesystem or external rendering service at issue time.
        $pdf->SetFont('Helvetica',$bold?'B':'',self::points($size));
    }

    public static function heading(\FPDF $pdf,string $encoded,float $x=self::MARGIN,float $width=self::WIDTH): void
    {
        $pdf->SetX($x);$pdf->SetTextColor(...self::INK);
        self::font($pdf,self::SECTION,true);
        $pdf->Cell($width,7,$encoded,0,1);
    }

    public static function totalRow(\FPDF $pdf,string $label,string $value,bool $total,float $height=7,?array $theme=null): void
    {
        // Use the same right cell edge and FPDF internal padding as the item Total column.
        $right=self::MARGIN+self::WIDTH;
        $size=$total?self::TOTAL:self::TABLE_BODY;
        self::font($pdf,$size,false);
        $lines=[];
        $line='';
        foreach(explode(' ',$label) as $word){
            $candidate=$line===''?$word:$line.' '.$word;
            if($pdf->GetStringWidth($candidate)<=48-2){$line=$candidate;continue;}
            if($line!=='')$lines[]=$line;
            $line=$word;
        }
        $lines[]=$line;
        $height=max($height,count($lines)*4.4+1);
        if($pdf->GetY()+$height>$pdf->GetPageHeight()-self::MARGIN)$pdf->AddPage();
        $y=$pdf->GetY();
        if($total){
            $pdf->SetFillColor(...($theme['totalFill']??self::BLUE));
            $pdf->Rect($right-85,$y,85,$height,'F');
        }
        $pdf->SetTextColor(...($total?($theme['totalText']??[255,255,255]):($theme['muted']??self::GREY)));
        foreach($lines as $i=>$part){
            $pdf->SetXY($right-85,$y+($height-count($lines)*4.4)/2+$i*4.4);
            $pdf->Cell(48,4.4,$part,0,0,'R');
        }
        $pdf->SetXY($right-37,$y);
        $pdf->SetTextColor(...($total?($theme['totalText']??[255,255,255]):($theme['ink']??self::INK)));
        $pdf->Cell(37,$height,$value,0,1,'R');
    }
}
