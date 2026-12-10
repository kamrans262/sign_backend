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
        $pdf=new \App\Services\SwissQrPdfCanvas('P','mm','A4');$pdf->AddPage();SwissPaymentQr::appendPaymentPart($pdf,$payload,'fr');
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

    public function test_explicit_billing_country_and_company_name(): void
    {
        $client=(object)['full_name'=>'Jean Dupont','company_name'=>'Kamran S.R.L'];
        $parts=CompanyQrBilling::structuredAddress('Rue de Lausanne 25, 1201 Genève, CH','');
        $this->assertSame(['street'=>'Rue de Lausanne','buildingNumber'=>'25','postalCode'=>'1201','city'=>'Genève','country'=>'CH'],$parts);
        $this->assertSame('Kamran S.R.L',CompanyQrBilling::payerName('Jean Dupont',$client));
        $this->assertSame('Jean Dupont Personal',CompanyQrBilling::payerName('Jean Dupont Personal',$client));
        $this->assertNull(CompanyQrBilling::structuredAddress('Rue de Lausanne 25, 1201 Genève, US','CH'));
        $this->assertNull(CompanyQrBilling::structuredAddress('Rue de Lausanne 25','CH'));
        $p=['iban'=>'CH9300762011623852957','accountHolder'=>'Example Company','street'=>'Example Street','postalCode'=>'1200','city'=>'Geneva','country'=>'CH'];
        $p=SwissPaymentQr::withDebtor($p,CompanyQrBilling::payerName('Jean Dupont',$client),'Rue de Lausanne 25, 1201 Genève, CH','');
        $payload=SwissPaymentQr::payload($p,'CHF',129720,'INV-009');
        $this->assertSame(['S','Kamran S.R.L','Rue de Lausanne','25','1201','Genève','CH'],array_slice(explode("\n",$payload),20,7));
        $pdf=new \App\Services\SwissQrPdfCanvas('P','mm','A4');$pdf->AddPage();$pdf->SetY(150);
        SwissPaymentQr::appendPaymentPart($pdf,$payload,'en',true);
        $this->assertSame(1,$pdf->PageNo());
        $pdf=new \App\Services\SwissQrPdfCanvas('P','mm','A4');$pdf->AddPage();$pdf->SetY(200);
        SwissPaymentQr::appendPaymentPart($pdf,$payload,'en',true);
        $this->assertSame(2,$pdf->PageNo());
    }

    public function test_foreign_and_alternative_structured_debtors(): void
    {
        $p=['iban'=>'CH9300762011623852957','accountHolder'=>'Example Company','street'=>'Example Street','postalCode'=>'1200','city'=>'Geneva','country'=>'CH'];
        foreach(['Rue de Lausanne 25, 1201 Genève CH'=>'CH','Rue Exemple, 25, 75001 Paris, FR'=>'FR','Example Road 25, Multan 60000, Pakistan'=>'PK'] as $address=>$country){
            $payment=SwissPaymentQr::withDebtor($p,'Example Customer',$address,'');
            $rows=explode("\n",SwissPaymentQr::payload($payment,'CHF',34916,'INV-011'));
            $this->assertSame('S',$rows[20]);
            $this->assertSame('Example Customer',$rows[21]);
            $this->assertSame($country,$rows[26]);
        }
        $this->assertNull(CompanyQrBilling::structuredAddress('Addenda address 1234','CH'));
    }

    public function test_legacy_frozen_debtor_is_recovered_without_guessing_or_overwriting(): void
    {
        $p=['iban'=>'CH9300762011623852957','accountHolder'=>'Example Company','street'=>'Example Street','postalCode'=>'1200','city'=>'Geneva','country'=>'CH'];
        $complete=SwissPaymentQr::withFrozenDebtor($p,'Example Customer','Rue de Lausanne 25, 1201 Genève, CH');
        $rows=explode("\n",SwissPaymentQr::payload($complete,'CHF',34916,'INV-011'));
        $this->assertSame(['S','Example Customer','Rue de Lausanne','25','1201','Genève','CH'],array_slice($rows,20,7));
        $this->assertSame($complete,SwissPaymentQr::withFrozenDebtor($complete,'Different Customer','Other Street 1, 1202 Geneva, CH'));
        $this->assertSame($p,SwissPaymentQr::withFrozenDebtor($p,'Example Customer','Addenda address 1234'));
        $this->assertNull(SwissPaymentQr::withFrozenDebtor(null,'Example Customer','Rue de Lausanne 25, 1201 Genève, CH'));
    }

    public function test_standard_iban_uses_iso_creditor_reference_for_new_documents(): void
    {
        $p=['iban'=>'CH9300762011623852957','accountHolder'=>'Example Company','street'=>'Example Street','buildingNumber'=>'1','postalCode'=>'1200','city'=>'Geneva','country'=>'CH'];
        $p=SwissPaymentQr::withReference($p,'invoice',123);
        $ref=$p['paymentReference'];
        $this->assertTrue(SwissPaymentQr::validCreditorReference('RF18539007547034'));
        $this->assertTrue(SwissPaymentQr::validCreditorReference($ref));
        $this->assertNotSame($ref,SwissPaymentQr::creditorReference('quote',123));
        $this->assertNotSame($ref,SwissPaymentQr::creditorReference('invoice',124));
        $this->assertLessThanOrEqual(25,strlen(SwissPaymentQr::creditorReference('invoice',PHP_INT_MAX)));
        $this->assertSame($ref,SwissPaymentQr::withReference($p,'invoice',123)['paymentReference']);
        foreach(['CHF','EUR'] as $currency){
            $payload=SwissPaymentQr::payload($p,$currency,1405,'INV-123');
            $this->assertNotNull($payload);
            $rows=explode("\n",$payload);
            $this->assertSame('SCOR',$rows[27]);
            $this->assertSame($ref,$rows[28]);
            $this->assertSame('INV-123',$rows[29]);
        }
        $this->assertSame($ref,str_replace(' ','',SwissPaymentQr::displayReference('SCOR',$ref)));
        $p['paymentReference']='RF00I123';
        $this->assertNull(SwissPaymentQr::payload($p,'CHF',1405,'INV-123'));
        $p['paymentReference']='123';
        $this->assertNull(SwissPaymentQr::payload($p,'CHF',1405,'INV-123'));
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
