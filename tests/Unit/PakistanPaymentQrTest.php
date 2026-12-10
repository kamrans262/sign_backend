<?php
namespace Tests\Unit;

use App\Support\{CompanyQrBilling,PakistanPaymentQr,SwissPaymentQr};
use PHPUnit\Framework\TestCase;

final class PakistanPaymentQrTest extends TestCase
{
    private function fixture(string $extra='',string $method='11'): string
    {
        // Synthetic structural fixture, NOT a real merchant account.
        $body='0002010102'.$method.'2808TEST00015204599953035865802PK5912TESTMERCHANT6006MULTAN'.$extra.'6304';
        return $body.PakistanPaymentQr::checksum($body);
    }

    public function test_static_qr_is_preserved_and_only_used_for_pkr_due(): void
    {
        $raw=$this->fixture();
        $settings=CompanyQrBilling::normalize(['enabled'=>true,'country'=>'PK','raastPayload'=>$raw]);
        $p=CompanyQrBilling::payment($settings);
        $this->assertSame('TESTMERCHANT',$settings['accountHolder']);
        $this->assertSame($raw,PakistanPaymentQr::payload($p,'PKR',12345));
        $this->assertNull(PakistanPaymentQr::payload($p,'CHF',12345));
        $this->assertNull(PakistanPaymentQr::payload($p,'PKR',0));
        $this->assertNull(SwissPaymentQr::payload($p,'CHF',12345,'Q-1'));
        $this->assertStringStartsWith('data:image/svg+xml;base64,',PakistanPaymentQr::svgDataUrl($raw));
    }

    public function test_rejects_fixed_amount_dynamic_and_corrupted_payload(): void
    {
        $this->assertNull(PakistanPaymentQr::fields($this->fixture('5403100')));
        $this->assertNull(PakistanPaymentQr::fields($this->fixture('','12')));
        $this->assertNull(PakistanPaymentQr::fields($this->fixture().'0'));
        $this->assertNull(PakistanPaymentQr::fields(str_replace('TESTMERCHANT','FAKEMERCHANT',$this->fixture())));
        $this->assertSame('29B1',PakistanPaymentQr::checksum('123456789'));
    }
}
