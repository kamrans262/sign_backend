<?php
namespace App\Support;

use Sprain\SwissQrBill\QrBill;
use Sprain\SwissQrBill\DataGroup\Element\{StructuredAddress,CreditorInformation,PaymentAmountInformation,PaymentReference,AdditionalInformation};
use Sprain\SwissQrBill\PaymentPart\Output\FpdfOutput\FpdfOutput;
use Sprain\SwissQrBill\PaymentPart\Output\DisplayOptions;

/** Adapter for sprain/swiss-qr-bill 5.5.1. Uses frozen Sign2Digital data.
 * The QR-bill library is independent of SIX; official portal validation is a separate step. */
final class SixSwissQrBill
{
    public static function available(): bool
    {
        return class_exists(QrBill::class) && class_exists(FpdfOutput::class);
    }

    public static function fromPayload(string $payload): QrBill
    {
        $r=explode("\n",$payload);
        if(count($r)!==31 || array_slice($r,0,3)!==['SPC','0200','1'] ||
            $r[4]!=='S' || $r[30]!=='EPD' ||
            array_slice($r,11,7)!==array_fill(0,7,'') ||
            !in_array($r[20],['','S'],true) ||
            !in_array($r[19],['CHF','EUR'],true) ||
            !in_array($r[27],['NON','SCOR','QRR'],true) ||
            ($r[19]==='EUR' && $r[27]==='QRR') ||
            !preg_match('/^[0-9]{1,9}\.[0-9]{2}$/D',$r[18]) ||
            (float)$r[18]<=0) {
            throw new \InvalidArgumentException('Invalid Swiss payment fields.');
        }
        $bill=QrBill::create()
            ->setCreditorInformation(CreditorInformation::create($r[3]))
            ->setCreditor(StructuredAddress::createWithStreet($r[5],$r[6],$r[7]?:null,$r[8],$r[9],$r[10]))
            ->setPaymentAmountInformation(PaymentAmountInformation::create($r[19],(float)$r[18]))
            ->setPaymentReference(PaymentReference::create($r[27],$r[28]?:null))
            ->setAdditionalInformation(AdditionalInformation::create($r[29]));
        if($r[20]==='S'){
            $bill->setUltimateDebtor(StructuredAddress::createWithStreet($r[21],$r[22],$r[23]?:null,$r[24],$r[25],$r[26]));
        }elseif(array_slice($r,20,7)!==array_fill(0,7,'')){
            throw new \InvalidArgumentException('Incomplete debtor fields.');
        }
        if(!$bill->isValid())throw new \InvalidArgumentException('QR-bill data failed library validation.');
        // Never silently remove unsupported characters or modify payment data.
        // The library canonicalizes whitespace; use the canonical payload for all outputs.
        return $bill;
    }

    public static function payload(string $candidate): ?string
    {
        try{
            $result=self::fromPayload($candidate)->getQrCode()->getText();
            $expected=implode("\n",array_map(static fn($line)=>trim(preg_replace('/[ \t]+/u',' ',$line)??''),explode("\n",$candidate)));
            return $result===$expected && strlen($result)<=997?$result:null;
        }catch(\InvalidArgumentException|\Sprain\SwissQrBill\Exception\InvalidQrBillDataException){
            return null;
        }
    }

    public static function svg(string $payload): string
    {
        $bill=self::fromPayload($payload);
        if($bill->getQrCode()->getText()!==$payload)throw new \InvalidArgumentException('QR payload changed.');
        return $bill->getQrCode()->getDataUri('svg');
    }

    public static function paymentPart(\setasign\Fpdi\Fpdi $pdf,string $payload,string $locale): void
    {
        $bill=self::fromPayload($payload);
        if($bill->getQrCode()->getText()!==$payload)throw new \InvalidArgumentException('QR payload changed.');
        $output=new FpdfOutput($bill,in_array($locale,['en','fr','de','it'],true)?$locale:'en',$pdf);
        $options=(new DisplayOptions())->setPrintable(false)->setDisplayScissors(false);
        $output->setDisplayOptions($options)->getPaymentPart();
    }
}
