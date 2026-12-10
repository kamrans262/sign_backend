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

    /** ISO 11649: RF, two MOD 97-10 check digits, then a unique document body. */
    private static function mod97(string $value): int
    {
        $mod=0;
        foreach(str_split($value) as $c){
            foreach(str_split(ctype_alpha($c)?(string)(ord($c)-55):$c) as $digit)
                $mod=($mod*10+(int)$digit)%97;
        }
        return $mod;
    }

    public static function creditorReference(string $type,int $id): string
    {
        if($id<1 || !in_array($type,['quote','invoice'],true))throw new \InvalidArgumentException('Invalid document reference.');
        $body=($type==='quote'?'Q':'I').(string)$id;
        return 'RF'.str_pad((string)(98-self::mod97($body.'RF00')),2,'0',STR_PAD_LEFT).$body;
    }

    public static function validCreditorReference(string $reference): bool
    {
        return preg_match('/^RF[0-9]{2}[A-Z0-9]{1,21}$/D',$reference)===1
            && (int)substr($reference,2,2)>=2 && (int)substr($reference,2,2)<=98
            && self::mod97(substr($reference,4).substr($reference,0,4))===1;
    }

    public static function displayReference(string $type,string $reference): string
    {
        return match($type){
            'QRR'=>substr($reference,0,2).' '.implode(' ',str_split(substr($reference,2),5)),
            'SCOR'=>implode(' ',str_split($reference,4)),
            default=>'',
        };
    }

    public static function withReference(?array $payment,string $type,int $id): ?array
    {
        if($payment && ($payment['country']??null)!=='PK'){
            $payment['paymentReference']=self::isQrIban($payment['iban']??'')
                ?self::reference($type,$id):self::creditorReference($type,$id);
        }
        return $payment;
    }

    public static function withDebtor(?array $payment,string $name,string $address,string $country): ?array
    {
        if(!$payment)return null;
        if(($payment['country']??null)==='PK')return $payment;
        unset($payment['debtor']);
        $name=trim($name);
        $parts=CompanyQrBilling::structuredAddress($address,$country);
        if($parts && $name!=='' && mb_strlen($name)<=70 && CompanyQrBilling::printable($name) && !preg_match('/[\x00-\x1f\x7f]/u',$name)){
            $payment['debtor']=['name'=>$name]+$parts;
        }
        return $payment;
    }

    /** Recover a missing legacy debtor only from the document's frozen billing
     * fields. Do not look up mutable client data or infer a country from IBAN. */
    public static function withFrozenDebtor(?array $payment,string $name,string $address,string $country=''): ?array
    {
        if(!$payment || !empty($payment['debtor']) || ($payment['country']??null)==='PK')return $payment;
        return self::withDebtor($payment,$name,$address,$country);
    }

    public static function payload(?array $payment,string $currency,int $minor,string $documentNumber): ?string
    {
        if(!$payment || ($payment['country']??null)==='PK' || $minor<=0 || $minor>99999999999 || !in_array($currency,['CHF','EUR'],true))return null;
        try{$p=CompanyQrBilling::normalize(['enabled'=>true]+$payment);}
        catch(\Illuminate\Validation\ValidationException){return null;}
        $qrr=self::isQrIban($p['iban']);
        $reference=strtoupper(trim((string)($payment['paymentReference']??'')));
        if(!$qrr && $reference!=='' && !self::validCreditorReference($reference))return null;
        if($qrr && ($currency!=='CHF' || !preg_match('/^[0-9]{27}$/D',$reference)
            || $reference===str_repeat('0',27) || self::checkDigit(substr($reference,0,26))!==(int)$reference[26]))return null;
        $message=mb_substr(preg_replace('/[\x00-\x1f\x7f]/u',' ',trim($documentNumber))??'',0,140);
        if(!CompanyQrBilling::printable($message))return null;
        $d=$payment['debtor']??null;
        $debtor=['','','','','','',''];
        if(is_array($d)){
            $fields=['name'=>70,'street'=>70,'buildingNumber'=>16,'postalCode'=>16,'city'=>35,'country'=>2];
            $valid=true;
            foreach($fields as $key=>$max){
                $value=(string)($d[$key]??'');
                if(mb_strlen($value)>$max || !CompanyQrBilling::printable($value) ||
                    ($key!=='buildingNumber' && trim($value)===''))$valid=false;
            }
            if($valid&&CompanyQrBilling::validDebtorCountry((string)$d['country']))$debtor=['S',$d['name'],$d['street'],$d['buildingNumber']??'',$d['postalCode'],$d['city'],$d['country']];
        }
        $payload=implode("\n",[
            'SPC','0200','1',$p['iban'],'S',$p['accountHolder'],$p['street'],$p['buildingNumber'],$p['postalCode'],$p['city'],$p['country'],
            '','','','','','','',
            intdiv($minor,100).'.'.str_pad((string)($minor%100),2,'0',STR_PAD_LEFT),$currency,
            ...$debtor,
            $qrr?'QRR':($reference!==''?'SCOR':'NON'),$reference,$message,'EPD',
        ]);
        return strlen($payload)<=997?$payload:null;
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
    /** A payment-only document is intentionally separate from the signed original. */
    public static function paymentPdfResponse(?string $payload): \Illuminate\Http\Response
    {
        abort_if($payload===null,404,'No payment is requested.');
        $pdf=new \FPDF('P','mm','A4');
        self::appendPaymentPart($pdf,$payload,AppLocale::current());
        return response($pdf->Output('S'),200,[
            'Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="Swiss-QR-Bill.pdf"',
            'Cache-Control'=>'private, no-store, max-age=0','Referrer-Policy'=>'no-referrer','X-Content-Type-Options'=>'nosniff',
        ]);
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
    private static function paymentLabels(string $locale): array
    {
        return [
            'en'=>['Receipt','Payment part','Account / Payable to','Reference','Additional information','Payable by (name/address)','Currency','Amount','Acceptance point','Separate before paying in'],
            'fr'=>['Récépissé','Section paiement','Compte / Payable à','Référence','Informations supplémentaires','Payable par (nom/adresse)','Monnaie','Montant','Point de dépôt','A détacher avant le versement'],
            'de'=>['Empfangsschein','Zahlteil','Konto / Zahlbar an','Referenz','Zusätzliche Informationen','Zahlbar durch (Name/Adresse)','Währung','Betrag','Annahmestelle','Vor der Einzahlung abzutrennen'],
            'it'=>['Ricevuta','Sezione pagamento','Conto / Pagabile a','Riferimento','Informazioni supplementari','Pagabile da (nome/indirizzo)','Valuta','Importo','Punto di accettazione','Da staccare prima del versamento'],
        ][$locale]??['Receipt','Payment part','Account / Payable to','Reference','Additional information','Payable by (name/address)','Currency','Amount','Acceptance point','Separate before paying in'];
    }

    /** Electronic presentation only: flow inside the invoice margins, without
     * a detachable-slip claim. The separate bank-format download is unchanged.
     * Preserve a 46 mm QR and its quiet zone at actual PDF size. */
    public static function appendInlinePaymentDetails(\FPDF $pdf,string $payload,string $locale,float $x,float $width,bool $measureOnly=false): float
    {
        $r=explode("\n",$payload);$l=self::paymentLabels($locale);
        $enc=static fn(string $v):string=>(string)iconv('UTF-8','Windows-1252//TRANSLIT//IGNORE',$v);
        $account=implode(' ',str_split($r[3],4));
        $creditCity=$r[8].' '.$r[9].($r[10]==='CH'?'':', '.$r[10]);
        $debtorCity=$r[24].' '.$r[25].($r[26]==='CH'?'':', '.$r[26]);
        $payer=$r[20]==='S';
        $payerLabel=['en'=>'Payable by','fr'=>'Payable par','de'=>'Zahlbar durch','it'=>'Pagabile da'][$locale]??'Payable by';
        $ref=self::displayReference($r[27],$r[28]);
        $leftWidth=$width*.29524;$middleWidth=59;
        $rightWidth=$width-$leftWidth-$middleWidth-8;
        $left=[[$l[2],$account."\n".$r[5]."\n".$creditCity]];
        $right=[[$l[2],$account."\n".$r[5]."\n".trim($r[6].' '.$r[7])."\n".$creditCity]];
        if($ref!==''){$left[]=[$l[3],$ref];$right[]=[$l[3],$ref];}
        if($r[29]!=='')$right[]=[$l[4],$r[29]];
        $left[]=[$payer?$payerLabel:$l[5],$payer?$r[21]."\n".$debtorCity:''];
        $right[]=[$payer?$payerLabel:$l[5],$payer?$r[21]."\n".trim($r[22].' '.$r[23])."\n".$debtorCity:''];
        // Measure text using the same font and widths that will be drawn.
        $wrap=static function(string $text,float $w,float $size,bool $bold)use($pdf,$enc):array{
            \App\Services\FinancialDocumentPdfStyle::font($pdf,$size,$bold);
            $lines=[];
            foreach(explode("\n",$enc($text)) as $paragraph){
                $line='';
                foreach(explode(' ',$paragraph) as $word){
                    $candidate=$line===''?$word:$line.' '.$word;
                    if($pdf->GetStringWidth($candidate)<=$w-2){$line=$candidate;continue;}
                    if($line!==''){$lines[]=$line;$line='';}
                    foreach(str_split($word) as $char){
                        if($line!==''&&$pdf->GetStringWidth($line.$char)>$w-2){$lines[]=$line;$line='';}
                        $line.=$char;
                    }
                }
                $lines[]=$line;
            }
            return $lines;
        };
        $measure=static function(array $fields,float $w,float $size)use($wrap):array{
            $out=[];$height=0;
            foreach($fields as [$label,$value]){
                $heading=$wrap($label,$w,$size==\App\Services\FinancialDocumentPdfStyle::QR_RECEIPT?\App\Services\FinancialDocumentPdfStyle::QR_RECEIPT_LABEL:\App\Services\FinancialDocumentPdfStyle::QR_LABEL,true);$body=$value===''?[]:$wrap($value,$w,$size,false);
                $h=count($heading)*3.5+($body?count($body)*3.8:13)+1.5;
                $out[]=[$heading,$body,$h,$size];$height+=$h;
            }
            return [$out,$height];
        };
        [$lf,$lh]=$measure($left,$leftWidth-8,\App\Services\FinancialDocumentPdfStyle::QR_RECEIPT);
        [$rf,$rh]=$measure($right,$rightWidth,\App\Services\FinancialDocumentPdfStyle::QR_BODY);
        // Heading + QR + currency row + acceptance point. Long addresses grow
        // the section instead of overlaying the QR or the amount.
        $moneyY=max(65,12+$lh,4+$rh);
        $height=$moneyY+14;
        $required=7+1+$height+2;
        if($measureOnly)return $required;
        if($pdf->GetY()+$required>$pdf->GetPageHeight()-13.4056)$pdf->AddPage();
        \App\Services\FinancialDocumentPdfStyle::heading($pdf,$enc(AppLocale::text('Payment Details',$locale)),$x,$width);
        $top=$pdf->GetY()+1;
        $pdf->SetTextColor(0,0,0);$pdf->SetDrawColor(0,0,0);$pdf->SetLineWidth(.2);
        $pdf->Rect($x,$top,$width,$height);$pdf->Line($x+$leftWidth,$top,$x+$leftWidth,$top+$height);
        $line=static function(float $xx,float $yy,float $w,string $v,float $size,bool $bold=false)use($pdf,$enc):void{
            \App\Services\FinancialDocumentPdfStyle::font($pdf,$size,$bold);$pdf->SetXY($xx,$yy);$pdf->Cell($w,4,$enc($v));
        };
        $fields=static function(array $data,float $xx,float $yy,float $w)use($pdf):void{
            foreach($data as [$head,$body,$h,$size]){
                $start=$yy;\App\Services\FinancialDocumentPdfStyle::font($pdf,$size==\App\Services\FinancialDocumentPdfStyle::QR_RECEIPT?\App\Services\FinancialDocumentPdfStyle::QR_RECEIPT_LABEL:\App\Services\FinancialDocumentPdfStyle::QR_LABEL,true);
                foreach($head as $v){$pdf->SetXY($xx,$yy);$pdf->Cell($w,3.5,$v);$yy+=3.5;}
                if($body){
                    \App\Services\FinancialDocumentPdfStyle::font($pdf,$size);
                    foreach($body as $v){$pdf->SetXY($xx,$yy);$pdf->Cell($w,3.8,$v);$yy+=3.8;}
                }else{
                    $pdf->SetLineWidth(.2);
                    foreach([[0,0,1,1],[$w-2,0,-1,1],[0,12,1,-1],[$w-2,12,-1,-1]] as [$a,$b,$dx,$dy]){
                        $pdf->Line($xx+$a,$yy+$b,$xx+$a+3*$dx,$yy+$b);
                        $pdf->Line($xx+$a,$yy+$b,$xx+$a,$yy+$b+3*$dy);
                    }
                }
                $yy=$start+$h;
            }
        };
        $line($x+4,$top+4,$leftWidth-8,$l[0],\App\Services\FinancialDocumentPdfStyle::QR_HEADING,true);
        $line($x+$leftWidth+4,$top+4,$middleWidth-8,$l[1],\App\Services\FinancialDocumentPdfStyle::QR_HEADING,true);
        self::draw($pdf,$payload,$x+$leftWidth+6.5,$top+13);
        $fields($lf,$x+4,$top+12,$leftWidth-8);
        $fields($rf,$x+$leftWidth+$middleWidth+4,$top+4,$rightWidth);
        $amount=number_format((float)$r[18],2,'.',' ');
        foreach([$x+4,$x+$leftWidth+4] as $xx){
            $line($xx,$top+$moneyY,18,$l[6],\App\Services\FinancialDocumentPdfStyle::QR_LABEL,true);$line($xx+18,$top+$moneyY,29,$l[7],\App\Services\FinancialDocumentPdfStyle::QR_LABEL,true);
            $line($xx,$top+$moneyY+4,18,$r[19],\App\Services\FinancialDocumentPdfStyle::QR_BODY);$line($xx+18,$top+$moneyY+4,29,$amount,\App\Services\FinancialDocumentPdfStyle::QR_BODY);
        }
        $pdf->SetXY($x+4,$top+$height-5);\App\Services\FinancialDocumentPdfStyle::font($pdf,\App\Services\FinancialDocumentPdfStyle::QR_ACCEPTANCE,true);
        $pdf->Cell($leftWidth-8,3,$enc($l[8]),0,0,'R');
        $pdf->SetXY($x,$top+$height+2);
        $pdf->SetTextColor(18,37,54);$pdf->SetDrawColor(228,234,240);
        return $required;
    }

    /** Full-size 210 x 105 mm slip at the lower edge of the current page
     * when there is room. Never overlap content or shrink the payment code.
     * Standalone downloads still get their own A4 page. */
    public static function appendPaymentPart(\FPDF $pdf,string $payload,string $locale,bool $integrate=false): void
    {
        $rows=explode("\n",$payload);
        $labels=self::paymentLabels($locale);
        if(!$integrate || $pdf->PageNo()===0 || $pdf->GetY()>182) $pdf->AddPage('P','A4');
        $pdf->SetAutoPageBreak(false);
        if($integrate){
            $pdf->SetFont('Arial','B',10);$pdf->SetTextColor(18,37,54);
            $pdf->SetXY(13.4056,182);$pdf->Cell(183,4.5,(string)iconv('UTF-8','Windows-1252//TRANSLIT',AppLocale::text('Payment Details',$locale)));
        }
        $pdf->SetTextColor(0,0,0);$pdf->SetDrawColor(0,0,0);$pdf->SetLineWidth(.2);
        $top=192.0;
        $encode=static fn(string $v): string => (string)iconv('UTF-8','Windows-1252//TRANSLIT//IGNORE',$v);
        $line=static function(float $x,float $y,float $w,string $v,int $size,bool $bold=false)use($pdf,$encode):void{
            $pdf->SetFont('Arial',$bold?'B':'',$size);$pdf->SetXY($x,$y);$pdf->Cell($w,3.8,$encode($v));
        };
        $field=static function(float $x,float $y,float $w,string $label,string $value,int $size)use($pdf,$encode):float{
            $pdf->SetFont('Arial','B',max(6,$size-2));$pdf->SetXY($x,$y);$pdf->MultiCell($w,3.1,$encode($label));
            $pdf->SetFont('Arial','',$size);$pdf->SetX($x);$pdf->MultiCell($w,max(2.6,$size*.35),$encode($value));
            return $pdf->GetY()+1.0;
        };
        $corners=static function(float $x,float $y,float $w,float $h)use($pdf):void{
            $pdf->SetLineWidth(.265);
            foreach([[0,0,1,1],[$w,0,-1,1],[0,$h,1,-1],[$w,$h,-1,-1]] as [$a,$b,$dx,$dy]){
                $pdf->Line($x+$a,$y+$b,$x+$a+3*$dx,$y+$b);
                $pdf->Line($x+$a,$y+$b,$x+$a,$y+$b+3*$dy);
            }
        };
        $account=implode(' ',str_split($rows[3],4))."\n".$rows[5]."\n".trim($rows[6].' '.$rows[7])."\n".$rows[8].' '.$rows[9].($rows[10]==='CH'?'':', '.$rows[10]);
        $ref=self::displayReference($rows[27],$rows[28]);
        $amount=number_format((float)$rows[18],2,'.',' ');
        $payer=$rows[20]==='S'?$rows[21]."\n".trim($rows[22].' '.$rows[23])."\n".$rows[24].' '.$rows[25].($rows[26]==='CH'?'':', '.$rows[26]):'';
        $payerLabel=['en'=>'Payable by','fr'=>'Payable par','de'=>'Zahlbar durch','it'=>'Pagabile da'][$locale]??'Payable by';
        $pdf->Line(0,$top,210,$top);$pdf->Line(62,$top,62,297);
        $line(5,$top-5,52,$labels[9],6);
        $line(67,$top-5,138,$labels[9],8);
        $line(5,$top+5,52,$labels[0],11,true);$line(67,$top+5,51,$labels[1],11,true);
        self::draw($pdf,$payload,67,$top+17);
        // SIX allows omission of street/house number in the narrow receipt.
        $receiptAccount=implode("\n",[implode(' ',str_split($rows[3],4)),$rows[5],$rows[8].' '.$rows[9].($rows[10]==='CH'?'':', '.$rows[10])]);
        $receiptPayer=$payer===''?'':$rows[21]."\n".$rows[24].' '.$rows[25].($rows[26]==='CH'?'':', '.$rows[26]);
        $y=$field(5,$top+13,52,$labels[2],$receiptAccount,7);
        if($ref!=='')$y=$field(5,$y,52,$labels[3],$ref,7);
        if($payer!=='')$field(5,$y,52,$payerLabel,$receiptPayer,7);
        else {$line(5,$y,52,$labels[5],6,true);$corners(5,$y+4,52,20);}
        $line(5,$top+68,20,$labels[6],6,true);$line(22,$top+68,35,$labels[7],6,true);
        $line(5,$top+72,20,$rows[19],8);$line(22,$top+72,35,$amount,8);
        $pdf->SetFont('Arial','B',6);$pdf->SetXY(5,$top+83);$pdf->Cell(52,4,$encode($labels[8]),0,0,'R');
        $y=$field(118,$top+5,87,$labels[2],$account,10);
        if($ref!=='')$y=$field(118,$y,87,$labels[3],$ref,10);
        if($rows[29]!=='')$y=$field(118,$y,87,$labels[4],$rows[29],10);
        if($payer!=='')$field(118,$y,87,$payerLabel,$payer,10);
        else {$line(118,$y,87,$labels[5],8,true);$corners(118,$y+4,65,25);}
        $line(67,$top+68,20,$labels[6],8,true);$line(85,$top+68,28,$labels[7],8,true);
        $line(67,$top+72,20,$rows[19],10);$line(85,$top+72,28,$amount,10);
    }

}
