<?php

namespace App\Services;

/**
 * PDF-only drawing primitive for the approved quotation's rounded 10pt cards.
 * FPDF has a rectangular border but no rounded rectangle method.
 */
final class Sign2DigitalInvoicePdfCanvas extends SwissQrPdfCanvas
{
    /** Measure already encoded core-font text without shrinking its font. */
    public function wrappedLines(string $text,float $width): array
    {
        $lines=[];
        foreach(explode("\n",$text) as $paragraph){
            $line='';
            foreach(preg_split('/\s+/',trim($paragraph))?:[] as $word){
                if($word==='')continue;
                $candidate=$line===''?$word:$line.' '.$word;
                if($this->GetStringWidth($candidate)<=$width-2){$line=$candidate;continue;}
                if($line!==''){$lines[]=$line;$line='';}
                foreach(str_split($word) as $char){
                    if($line!==''&&$this->GetStringWidth($line.$char)>$width-2){$lines[]=$line;$line='';}
                    $line.=$char;
                }
            }
            $lines[]=$line;
        }
        return $lines?:[''];
    }

    /** A single, centered 6 mm credit row. Absolute coordinates do not
     * consume content height or trigger FPDF's automatic page break. */
    public function brandCredit(string $credit,string $logo,float $y): void
    {
        $this->SetFont('Helvetica','',7.5);
        $this->SetTextColor(102,112,133);
        $size=is_readable($logo)?@getimagesize($logo):false;
        if(is_array($size)&&$size[0]>0&&$size[1]>0&&$size['mime']==='image/png'){
            $height=6.0;
            $width=$height*$size[0]/$size[1];
            $textWidth=$this->GetStringWidth($credit);
            // The source wordmark already contains its own white padding.
            $gap=.5;
            $x=($this->GetPageWidth()-$textWidth-$gap-$width)/2;
            try{
                $this->Image($logo,$x+$textWidth+$gap,$y,$width,$height,'PNG');
                $this->Text($x,$y+3.85,$credit);
                return;
            }catch(\Throwable $e){report($e);}
        }
        // The credit remains readable even if the static logo is unavailable.
        $credit.=' Sign2Digital';
        $this->Text(($this->GetPageWidth()-$this->GetStringWidth($credit))/2,$y+3.85,$credit);
    }

    private function curve(float $x1, float $y1, float $x2, float $y2,
        float $x3, float $y3): void
    {
        $k=$this->k;
        $h=$this->h;
        $this->_out(sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c',
            $x1*$k,($h-$y1)*$k,$x2*$k,($h-$y2)*$k,$x3*$k,($h-$y3)*$k));
    }

    public function quotationCard(float $x, float $y, float $w,
        float $h, float $radius = 3.53): void
    {
        $r=min($radius,$w/2,$h/2);
        $k=$this->k;
        $ph=$this->h;
        $c=$r*0.55228474983;
        $this->_out(sprintf('%.2F %.2F m',
            ($x+$r)*$k,($ph-$y)*$k));
        $this->_out(sprintf('%.2F %.2F l',
            ($x+$w-$r)*$k,($ph-$y)*$k));
        $this->curve($x+$w-$r+$c,$y,$x+$w,$y+$r-$c,$x+$w,$y+$r);
        $this->_out(sprintf('%.2F %.2F l',
            ($x+$w)*$k,($ph-($y+$h-$r))*$k));
        $this->curve($x+$w,$y+$h-$r+$c,$x+$w-$r+$c,$y+$h,$x+$w-$r,$y+$h);
        $this->_out(sprintf('%.2F %.2F l',
            ($x+$r)*$k,($ph-($y+$h))*$k));
        $this->curve($x+$r-$c,$y+$h,$x,$y+$h-$r+$c,$x,$y+$h-$r);
        $this->_out(sprintf('%.2F %.2F l',
            $x*$k,($ph-($y+$r))*$k));
        $this->curve($x,$y+$r-$c,$x+$r-$c,$y,$x+$r,$y);
        $this->_out('h S');
    }
}
