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
        $pdf=new \FPDF('P','mm','A4');$pdf->AddPage();SwissPaymentQr::appendPaymentPart($pdf,$payload,'fr');
        $bytes=$pdf->Output('S');
        $this->assertStringStartsWith('%PDF-',$bytes);
        if($dir=getenv('QR_TEST_OUTPUT_DIR')){
            file_put_contents($dir.'/backend-qr.pdf',$bytes);
            file_put_contents($dir.'/backend-qr.txt',$payload);
        }
        $this->assertTrue(CompanyQrBilling::printable('Genève'));
        $this->assertFalse(CompanyQrBilling::printable('Example 😀'));
        $this->assertNull(SwissPaymentQr::payload($p,'CHF',0,'INV-001'));
        $this->assertStringStartsWith('data:image/svg+xml;base64,',SwissPaymentQr::svgDataUrl($payload));
        $payer=SwissPaymentQr::withDebtor($p,'Example Customer',"Example Street 2\n1200 Geneva",'CH');
        $rows=explode("\n",SwissPaymentQr::payload($payer,'CHF',12345,'INV-001'));
        $this->assertSame(['S','Example Customer','Example Street','2','1200','Geneva','CH'],array_slice($rows,20,7));
        $this->assertNull(CompanyQrBilling::structuredAddress('Unstructured address','CH'));
        $this->assertNull(CompanyQrBilling::structuredAddress("Example Street 2\n1200 Geneva",'US'));
    }

    public function test_qr_iban_requires_valid_unique_reference_and_chf(): void
    {
        $p=['iban'=>'CH4431999123000889012','accountHolder'=>'Example Company','street'=>'Example Street','buildingNumber'=>'1','postalCode'=>'1200','city'=>'Geneva','country'=>'CH'];
        $p=SwissPaymentQr::withReference($p,'invoice',123);
        $payload=SwissPaymentQr::payload($p,'CHF',12345,'INV-123');
        $this->assertNotNull($payload);
        $rows=explode("\n",$payload);
        $this->assertSame('QRR',$rows[27]);
        $this->assertSame($p['paymentReference'],$rows[28]);
        $this->assertMatchesRegularExpression('/^[0-9]{27}$/',$rows[28]);
        $this->assertNotSame(SwissPaymentQr::reference('quote',123),$rows[28]);
        $this->assertNull(SwissPaymentQr::payload($p,'EUR',12345,'INV-123'));
        $p['paymentReference']='123';
        $this->assertNull(SwissPaymentQr::payload($p,'CHF',12345,'INV-123'));
    }
}
