<?php
namespace App\Support;

final class SwissPaymentQr
{
    public static function isQrIban(string $iban): bool
    {
        $iid=(int)substr(strtoupper(preg_replace('/\s+/u','',$iban)),4,5);
        return $iid>=30000 && $iid<=31999;
    }

    private static function checkDigit(string $digits): int
    {
        $table=[0,9,4,6,8,2,7,1,3,5];$carry=0;
        foreach(str_split($digits) as $digit)$carry=$table[($carry+(int)$digit)%10];
        return (10-$carry)%10;
    }

    /** Global document IDs and a type digit prevent quote/invoice collisions.
     * Banks requiring a particular reference prefix must approve this scheme. */
    public static function reference(string $type,int $id): string
    {
        if($id<1 || !in_array($type,['quote','invoice'],true))throw new \InvalidArgumentException('Invalid document reference.');
        $body=($type==='quote'?'1':'2').str_pad((string)$id,25,'0',STR_PAD_LEFT);
        return $body.self::checkDigit($body);
    }

    public static function withReference(?array $payment,string $type,int $id): ?array
    {
        if($payment && self::isQrIban($payment['iban']??''))$payment['paymentReference']=self::reference($type,$id);
        return $payment;
    }

    public static function payload(?array $payment,string $currency,int $minor,string $documentNumber): ?string
    {
        if(!$payment || $minor<=0 || $minor>99999999999 || !in_array($currency,['CHF','EUR'],true))return null;
        try{$p=CompanyQrBilling::normalize(['enabled'=>true]+$payment);}
        catch(\Illuminate\Validation\ValidationException){return null;}
        $qrr=self::isQrIban($p['iban']);
        $reference=$qrr?(string)($payment['paymentReference']??''):'';
        if($qrr && ($currency!=='CHF' || !preg_match('/^[0-9]{27}$/D',$reference)
            || $reference===str_repeat('0',27) || self::checkDigit(substr($reference,0,26))!==(int)$reference[26]))return null;
        $message=mb_substr(preg_replace('/[\x00-\x1f\x7f]/u',' ',trim($documentNumber))??'',0,140);
        return implode("\n",[
            'SPC','0200','1',$p['iban'],'S',$p['accountHolder'],$p['street'],$p['buildingNumber'],$p['postalCode'],$p['city'],$p['country'],
            '','','','','','','',
            intdiv($minor,100).'.'.str_pad((string)($minor%100),2,'0',STR_PAD_LEFT),$currency,
            '','','','','','','',
            $qrr?'QRR':'NON',$reference,$message,'EPD',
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
    /** Safe, local image: no banking data sent to third-party QR services. */
    public static function svgDataUrl(string $payload): string
    {
        $matrix=self::matrix($payload);$n=count($matrix);$path='';
        foreach($matrix as $y=>$row)foreach($row as $x=>$dark)if($dark)$path.='M'.$x.' '.$y.'h1v1h-1z';
        $scale=$n/46;$cx=$n/2;$quiet=max(4,5*$scale);
        $svg='<svg xmlns="http://www.w3.org/2000/svg" viewBox="'.(-$quiet).' '.(-$quiet).' '.($n+2*$quiet).' '.($n+2*$quiet).'"><rect x="'.(-$quiet).'" y="'.(-$quiet).'" width="'.($n+2*$quiet).'" height="'.($n+2*$quiet).'" fill="white"/><path d="'.$path.'"/>';
        $svg.='<rect x="'.($cx-3.5*$scale).'" y="'.($cx-3.5*$scale).'" width="'.(7*$scale).'" height="'.(7*$scale).'" fill="white"/><rect x="'.($cx-3*$scale).'" y="'.($cx-3*$scale).'" width="'.(6*$scale).'" height="'.(6*$scale).'"/>';
        $svg.='<rect x="'.($cx-.7*$scale).'" y="'.($cx-2.1*$scale).'" width="'.(1.4*$scale).'" height="'.(4.2*$scale).'" fill="white"/><rect x="'.($cx-2.1*$scale).'" y="'.($cx-.7*$scale).'" width="'.(4.2*$scale).'" height="'.(1.4*$scale).'" fill="white"/></svg>';
        return 'data:image/svg+xml;base64,'.base64_encode($svg);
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
