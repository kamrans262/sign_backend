<?php

namespace App\Services;

use App\Models\Company;
use App\Models\ServiceQuote;
use Illuminate\Support\Facades\Storage;

final class QuoteFinancialPdfService
{
    public function render(ServiceQuote $quote,Company $company,string $locale,bool $businessOnly=false): string
    {
        abort_unless((int)$quote->company_id===(int)$company->id,404);
        abort_unless($quote->status==='draft' && $quote->total_minor!==null &&
            $quote->deposit_minor!==null && $quote->quote_date,409,'Complete the quotation first.');
        $quote->loadMissing('items');
        $items=[];$photos=[];
        foreach($quote->items as $item){
            abort_unless($item->quantity!==null && $item->unit_price_minor!==null,409,'Complete item pricing first.');
            $description=implode("\n",array_filter([(string)$item->title,(string)$item->description,
                $item->dimensions?'Dimensions: '.$item->dimensions:''],fn($v)=>trim($v)!==''));
            $items[]=['description'=>$description,'quantity'=>$item->quantity,
                'unit_price_minor'=>(int)$item->unit_price_minor,'total_minor'=>(int)$item->quantity*(int)$item->unit_price_minor];
            foreach($item->photo_paths??[] as $path){
                $bytes=Storage::disk('local')->get($path);
                abort_unless(is_string($bytes)&&$bytes!=='',503,'Quotation photo unavailable.');
                $info=@getimagesizefromstring($bytes);
                abort_unless(is_array($info)&&in_array($info[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG],true),422,'Invalid quotation photo.');
                $photos[]=['bytes'=>$bytes,'mime'=>$info['mime'],'sha256'=>hash('sha256',$bytes)];
            }
        }
        $payment=\App\Support\SwissPaymentQr::withFrozenDebtor($quote->payment_details,(string)$quote->client_name,(string)$quote->billing_address);
        $data=[
            'document_kind'=>'quote','number'=>$quote->custom_quote_number?:$quote->reference_number,
            'company_name'=>$company->name,'company_address'=>$company->address??'','company_vat'=>$company->vat_number??'',
            'company_logo'=>\App\Support\DocumentLogo::forDraft($quote,$company),
            'client_name'=>$quote->client_name,'billing_address'=>$quote->billing_address??'',
            'client_email'=>$quote->client_email??'','client_phone'=>$quote->client_phone??'',
            'invoice_date'=>$quote->quote_date->format('Y-m-d'),'due_date'=>$quote->valid_until?->format('Y-m-d'),
            'currency'=>$quote->currency,'locale'=>$locale,'payment_details'=>$payment,
            'pdf_style'=>\App\Support\CompanyPdfStyle::read((int)$company->id),
            'customer_signature_required'=>!$businessOnly,
            'subtotal_minor'=>(int)$quote->subtotal_minor,'vat_minor'=>(int)$quote->vat_minor,'total_minor'=>(int)$quote->total_minor,
            'vat_basis_points'=>(int)$quote->vat_basis_points,'deposit_minor'=>(int)$quote->deposit_minor,
            'deposit_fixed_minor'=>$quote->deposit_fixed_minor,'deposit_basis_points'=>(int)$quote->deposit_basis_points,
            'items'=>$items,'photos'=>$photos,'notes'=>'','terms'=>$quote->terms??'',
            'special_instructions'=>$quote->special_instructions??'',
        ];
        return app(FinancialDocumentPdfRenderer::class)->render($data,fn(array $photo)=>$photo);
    }
}
