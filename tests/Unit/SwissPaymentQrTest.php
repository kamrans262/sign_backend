<?php
namespace Tests\Unit;

use App\Support\{CompanyQrBilling,SwissPaymentQr};
use PHPUnit\Framework\TestCase;

final class SwissPaymentQrTest extends TestCase
{
    public function test_valid_standard_iban_and_payment_amount_are_encoded(): void
    {
        $p=CompanyQrBilling::normalize(['enabled'=>true,'iban'=>'CH93 0076 2011 6238 5295 7','accountHolder'=>'Example Company','street'=>'Example Street','buildingNumber'=>'1','postalCode'=>'1200','city'=>'Geneva','country'=>'CH']);
        $payload=SwissPaymentQr::payload(CompanyQrBilling::payment($p),'CHF',12345,'INV-001');
        $this->assertNotNull($payload);
        $rows=explode("\n",$payload);
        $this->assertSame('SPC',$rows[0]);$this->assertSame('CH9300762011623852957',$rows[3]);$this->assertSame('123.45',$rows[18]);$this->assertSame('CHF',$rows[19]);$this->assertSame('NON',$rows[27]);$this->assertSame('INV-001',$rows[29]);
        $matrix=SwissPaymentQr::matrix($payload);$this->assertGreaterThan(20,count($matrix));$this->assertCount(count($matrix),$matrix[0]);
        $this->assertTrue($matrix[0][0]);
        $pdf=new \FPDF('P','mm','A4');$pdf->AddPage();SwissPaymentQr::draw($pdf,$payload,20,20);
        $this->assertStringStartsWith('%PDF-',$pdf->Output('S'));
        $this->assertNull(SwissPaymentQr::payload($p,'CHF',0,'INV-001'));
    }
}
