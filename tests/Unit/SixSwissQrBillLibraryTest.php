<?php
namespace Tests\Unit;

use App\Support\{SixSwissQrBill,SwissPaymentQr};
use App\Services\SwissQrPdfCanvas;
use PHPUnit\Framework\TestCase;

final class SixSwissQrBillLibraryTest extends TestCase
{
    public function test_library_validates_chf_eur_and_draws_full_size_payment_part(): void
    {
        $this->assertTrue(SixSwissQrBill::available(),'The pinned QR-bill dependency is required.');
        $base=['iban'=>'CH9300762011623852957','accountHolder'=>'Example Company','street'=>'Example Street','buildingNumber'=>'1','postalCode'=>'1200','city'=>'Geneva','country'=>'CH'];
        $payment=SwissPaymentQr::withReference($base,'invoice',123);
        foreach(['CHF','EUR'] as $currency){
            $payload=SwissPaymentQr::payload($payment,$currency,123456,'INV-123');
            $this->assertNotNull($payload);
            $bill=SixSwissQrBill::fromPayload($payload);
            $this->assertTrue($bill->isValid());
            $this->assertSame($payload,$bill->getQrCode()->getText());
            $this->assertSame('1234.56',explode("\n",$payload)[18]);
            $this->assertSame('SCOR',explode("\n",$payload)[27]);
            $pdf=new SwissQrPdfCanvas('P','mm','A4');
            $pdf->AddPage();$pdf->SetY(150);
            SwissPaymentQr::appendPaymentPart($pdf,$payload,'fr',true);
            $this->assertSame(1,$pdf->PageNo());
            $this->assertStringStartsWith('%PDF-',$pdf->Output('S'));
        }
        $qr=SwissPaymentQr::withReference(array_replace($base,['iban'=>'CH4431999123000889012']),'invoice',124);
        $this->assertNotNull(SwissPaymentQr::payload($qr,'CHF',123456,'INV-124'));
        $this->assertNull(SwissPaymentQr::payload($qr,'EUR',123456,'INV-124'));
    }
}
