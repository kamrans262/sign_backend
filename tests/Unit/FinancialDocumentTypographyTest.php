<?php
namespace Tests\Unit;

use App\Services\FinancialDocumentPdfStyle as Style;
use Tests\TestCase;

final class FinancialDocumentTypographyTest extends TestCase
{
    public function test_default_terms_are_localized_without_changing_custom_contracts(): void
    {
        $locale=\App\Support\AppLocale::class;
        $original=$locale::invoiceDefaults('en')['invoice_terms'];
        foreach(['en','fr','de','it'] as $lang){
            $this->assertSame($locale::invoiceDefaults($lang)['invoice_terms'],$locale::invoiceTermsForDocument($original,$lang));
            $this->assertSame('Custom contract, do not translate.',$locale::invoiceTermsForDocument('Custom contract, do not translate.',$lang));
        }
        $this->assertSame('Photos jointes',$locale::text('Attached Photos','fr'));
        $this->assertSame('Beigefügte Fotos',$locale::text('Attached Photos','de'));
        $this->assertSame('Foto allegate',$locale::text('Attached Photos','it'));
    }

    public function test_preview_typography_and_pdf_use_same_tokens_and_physical_units(): void
    {
        $this->assertSame(13.5,Style::points(Style::TITLE));
        $this->assertSame(9.0,Style::points(Style::CONTACT));
        $this->assertSame(9.0,Style::points(Style::TABLE_BODY));
        $this->assertSame(11.25,Style::points(Style::SECTION));
        $this->assertSame(10.5,Style::points(Style::BODY));
        $this->assertSame(7.5,Style::points(Style::CAPTION));
        $pdf=new class extends \FPDF {
            public function sizeInPoints(): float { return $this->FontSizePt; }
        };
        Style::font($pdf,Style::SECTION,true);
        $this->assertSame(11.25,$pdf->sizeInPoints());
        // Compile the actual shared Blade partial: screen and PDF cannot
        // independently change these values.
        $css=view('public.financial-document-styles')->render();
        foreach(['title'=>Style::TITLE,'contact'=>Style::CONTACT,'section'=>Style::SECTION,
            'body'=>Style::BODY,'table'=>Style::TABLE_BODY,'total'=>Style::TOTAL,'caption'=>Style::CAPTION] as $key=>$size){
            $this->assertStringContainsString("--fd-$key: {$size}px;",$css);
        }
    }
}
