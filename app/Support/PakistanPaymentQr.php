<?php
namespace App\Support;

/**
 * Reproduce a bank-issued reusable Raast merchant QR, without modifying
 * merchant identifiers, amount or references. No payment initiation or settlement.
 * Only the amount-free static subset of SBP's merchant QR standard is accepted.
 */
final class PakistanPaymentQr
{
    public static function checksum(string $data): string
    {
        $crc=0xffff;
        foreach(str_split($data) as $byte){
            $crc^=ord($byte)<<8;
            for($i=0;$i<8;$i++)$crc=(($crc<<1)^(($crc&0x8000)?0x1021:0))&0xffff;
        }
        return strtoupper(str_pad(dechex($crc),4,'0',STR_PAD_LEFT));
    }

    public static function fields(string $payload): ?array
    {
        if(strlen($payload)>512 || !preg_match('/^[\x20-\x7e]+$/D',$payload))return null;
        $fields=[];$i=0;$n=strlen($payload);
        while($i<$n){
            if($i+4>$n || !ctype_digit(substr($payload,$i,4)))return null;
            $id=substr($payload,$i,2);$size=(int)substr($payload,$i+2,2);$i+=4;
            if(!$size || $i+$size>$n || array_key_exists($id,$fields))return null;
            $fields[$id]=substr($payload,$i,$size);$i+=$size;
            if($id==='63' && ($size!==4 || $i!==$n))return null;
        }
        if(!str_starts_with($payload,'000201') || ($fields['00']??null)!=='01' ||
            ($fields['01']??'11')!=='11' || ($fields['53']??null)!=='586' ||
            ($fields['58']??null)!=='PK' || !preg_match('/^[0-9]{4}$/D',$fields['52']??'') ||
            empty(trim($fields['59']??'')) || strlen($fields['59'])>25 ||
            empty(trim($fields['60']??'')) || strlen($fields['60'])>15 ||
            !preg_match('/^[0-9A-F]{4}$/D',$fields['63']??'') ||
            self::checksum(substr($payload,0,-4))!==$fields['63'])return null;
        if(!isset($fields[28]) && !isset($fields[29]) && !isset($fields[30]))return null;
        foreach([54,55,56,57,82] as $id)if(isset($fields[$id]))return null;
        return $fields;
    }

    public static function payload(?array $payment,string $currency,int $minor): ?string
    {
        if(($payment['country']??null)!=='PK' || $currency!=='PKR' || $minor<=0 || $minor>99999999999)return null;
        $raw=(string)($payment['raastPayload']??'');
        return self::fields($raw)!==null?$raw:null;
    }

    public static function svgDataUrl(string $payload): string
    {
        $matrix=SwissPaymentQr::matrix($payload);$n=count($matrix);$path='';
        foreach($matrix as $y=>$row)foreach($row as $x=>$dark)if($dark)$path.='M'.$x.' '.$y.'h1v1h-1z';
        $svg='<svg xmlns="http://www.w3.org/2000/svg" viewBox="-4 -4 '.($n+8).' '.($n+8).'"><rect x="-4" y="-4" width="'.($n+8).'" height="'.($n+8).'" fill="white"/><path d="'.$path.'"/></svg>';
        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    public static function paymentPdfResponse(string $payload,int $minor,string $number): \Illuminate\Http\Response
    {
        $fields=self::fields($payload);abort_if($fields===null || $minor<=0,404);
        $pdf=new \FPDF('P','mm','A4');$pdf->AddPage();$pdf->SetFont('Arial','B',18);
        $pdf->Cell(0,12,'Raast payment details',0,1);
        $pdf->SetFont('Arial','',12);
        $pdf->MultiCell(0,8,'Merchant: '.$fields['59']."\nAmount to enter: PKR ".number_format($minor/100,2,'.',',')."\nDocument: ".preg_replace('/[^\x20-\x7e]/',' ',$number));
        $pdf->MultiCell(0,7,'Scan using your banking app, confirm the recipient, and enter the amount manually. This QR is reusable and does not include the invoice amount or reference.');
        $matrix=SwissPaymentQr::matrix($payload);$n=count($matrix);$unit=55/$n;
        $x=20;$y=$pdf->GetY()+12;
        $pdf->SetFillColor(255,255,255);$pdf->Rect($x-4*$unit,$y-4*$unit,55+8*$unit,55+8*$unit,'F');
        $pdf->SetFillColor(0,0,0);
        foreach($matrix as $r=>$row)foreach($row as $c=>$dark)if($dark)$pdf->Rect($x+$c*$unit,$y+$r*$unit,$unit,$unit,'F');
        return response($pdf->Output('S'),200,[
            'Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="Raast-payment.pdf"',
            'Cache-Control'=>'private, no-store, max-age=0','Referrer-Policy'=>'no-referrer','X-Content-Type-Options'=>'nosniff',
        ]);
    }
}
