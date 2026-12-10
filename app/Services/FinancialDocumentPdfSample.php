<?php
namespace App\Services;

use App\Support\AppLocale;
use App\Support\SwissPaymentQr;

/** Synthetic samples only; no customer data and no invoice issuance. */
final class FinancialDocumentPdfSample
{
    public function render(string $style,string $kind,string $locale): string
    {
        $t=static fn($text)=>AppLocale::text($text,$locale);
        $quote=$kind==='quote';
        $work=[
            'en'=>['Installation and preparation','Finishing and inspection'],
            'fr'=>['Installation et préparation','Finitions et contrôle'],
            'de'=>['Montage und Vorbereitung','Abschlussarbeiten und Kontrolle'],
            'it'=>['Installazione e preparazione','Finiture e controllo'],
        ][$locale]??['Installation and preparation','Finishing and inspection'];
        $data=[
            'document_kind'=>$kind,'pdf_style'=>$style,'locale'=>$locale,
            'number'=>$quote?'Q-SAMPLE':'INV-SAMPLE',
            'company_name'=>'Example Atelier SA','company_address'=>'Rue Exemple 12, 1200 Genève, CH','company_vat'=>'CHE-000.000.000',
            'client_name'=>'Alex Example','billing_address'=>'Rue Exemple 25, 1201 Genève, CH','client_email'=>'alex@example.test',
            'invoice_date'=>'2026-12-10','due_date'=>'2027-01-10','currency'=>'CHF',
            'items'=>[
                ['description'=>$work[0],'quantity'=>2,'unit_price_minor'=>25000,'total_minor'=>50000],
                ['description'=>$work[1],'quantity'=>1,'unit_price_minor'=>10000,'total_minor'=>10000],
            ],
            'subtotal_minor'=>60000,'vat_basis_points'=>810,'vat_minor'=>4860,'total_minor'=>64860,
            'deposit_minor'=>0,'deposit_fixed_minor'=>null,'deposit_basis_points'=>0,'deposit_paid_minor'=>0,'received_minor'=>0,'amount_due_at_issue_minor'=>64860,
            'notes'=>'','terms'=>AppLocale::invoiceDefaults($locale)['invoice_terms'],'photos'=>[],
        ];
        // No payable account or scannable test bill in the style sample.
        return app(FinancialDocumentPdfRenderer::class)->render($data,static fn()=>throw new \LogicException('No sample photos.'));
    }
}
