<?php

namespace Tests\Unit;

use App\Models\Company;
use App\Support\CompanyDocumentLogo;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class CompanyDocumentLogoTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aA1sAAAAASUVORK5CYII=';

    public function test_logo_is_private_tenant_scoped_and_snapshot_survives_replacement(): void
    {
        Storage::fake('local');
        $company = new Company(['name'=>'Example Company']);
        $company->id = 7;
        $company->logo_path = 'company-private/7/logo-example.png';
        $bytes = base64_decode(self::PNG);
        Storage::disk('local')->put($company->logo_path, $bytes);
        $snapshot = CompanyDocumentLogo::capture($company);
        $this->assertSame('data:image/png;base64,'.self::PNG, $snapshot);
        $this->assertSame(1, CompanyDocumentLogo::decode($snapshot)['width']);
        Storage::disk('local')->delete($company->logo_path);
        $this->assertNull(CompanyDocumentLogo::capture($company));
        $this->assertSame($bytes, CompanyDocumentLogo::decode($snapshot)['bytes']);
        $company->logo_path = 'company-private/8/logo-other.png';
        Storage::disk('local')->put($company->logo_path, $bytes);
        $this->assertNull(CompanyDocumentLogo::capture($company));
    }

    public function test_invalid_logo_and_svg_are_not_exposed(): void
    {
        $this->assertNull(CompanyDocumentLogo::decode('data:image/svg+xml;base64,PHN2Zz4='));
        $this->assertNull(CompanyDocumentLogo::decode('data:image/jpeg;base64,'.self::PNG));
        $this->assertNull(CompanyDocumentLogo::decode('data:image/png;base64,invalid'));
        $this->assertNull(CompanyDocumentLogo::capture(null));
    }
}
