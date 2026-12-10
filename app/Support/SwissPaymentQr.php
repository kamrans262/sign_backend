<?php
namespace App\Support;

final class SwissPaymentQr
{
    public static function payload(?array $payment,string $currency,int $minor,string $documentNumber): ?string
    {
        if(!$payment || $minor<=0 || $minor>99999999999 || !in_array($currency,['CHF','EUR'],true))return null;
        try{$p=CompanyQrBilling::normalize(['enabled'=>true]+$payment);}
        catch(\Illuminate\Validation\ValidationException){return null;}
        $message=mb_substr(preg_replace('/[\x00-\x1f\x7f]/u',' ',trim($documentNumber))??'',0,140);
        return implode("\n",[
            'SPC','0200','1',$p['iban'],'S',$p['accountHolder'],$p['street'],$p['buildingNumber'],$p['postalCode'],$p['city'],$p['country'],
            '','','','','','','',
            intdiv($minor,100).'.'.str_pad((string)($minor%100),2,'0',STR_PAD_LEFT),$currency,
            '','','','','','','',
            'NON','',$message,'EPD',
        ]);
    }
    public static function matrix(string $payload): array
    {
        require_once __DIR__.'/ThirdParty/QrCode/qrcode.php';
        $qr=new \QRCode();
        $qr->setErrorCorrectLevel(QR_ERROR_CORRECT_LEVEL_M);
        $qr->addData($payload,QR_MODE_8BIT_BYTE);
        for($v=1;$v<=25;$v++){
            if(strlen($payload)<=\QRUtil::getMaxLength($v,QR_MODE_8BIT_BYTE,QR_ERROR_CORRECT_LEVEL_M)){
                $qr->setTypeNumber($v);
                $qr->make();
                $n=$qr->getModuleCount();$out=[];
                for($r=0;$r<$n;$r++)for($c=0;$c<$n;$c++)$out[$r][$c]=(bool)$qr->isDark($r,$c);
                return $out;
            }
        }
        throw new \InvalidArgumentException('Payment QR exceeds supported capacity.');
    }
    /** 46 mm vector QR with four-module (at least 5 mm here) quiet space and Swiss cross. */
    public static function draw(\FPDF $pdf,string $payload,float $x,float $y): void
    {
        $matrix=self::matrix($payload);$n=count($matrix);$unit=46/$n;
        $quiet=max(5,4*$unit);
        $pdf->SetFillColor(255,255,255);$pdf->Rect($x-$quiet,$y-$quiet,46+2*$quiet,46+2*$quiet,'F');
        $pdf->SetFillColor(0,0,0);
        foreach($matrix as $r=>$row){
            $start=null;
            for($c=0;$c<=$n;$c++){
                if($c<$n && $row[$c]){$start??=$c;continue;}
                if($start!==null){$pdf->Rect($x+$start*$unit,$y+$r*$unit,($c-$start)*$unit,$unit,'F');$start=null;}
            }
        }
        $cx=$x+23;$cy=$y+23;
        $pdf->SetFillColor(255,255,255);$pdf->Rect($cx-3.5,$cy-3.5,7,7,'F');
        $pdf->SetFillColor(0,0,0);$pdf->Rect($cx-3,$cy-3,6,6,'F');
        $pdf->SetFillColor(255,255,255);$pdf->Rect($cx-.7,$cy-2.1,1.4,4.2,'F');$pdf->Rect($cx-2.1,$cy-.7,4.2,1.4,'F');
    }
}
