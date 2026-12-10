<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\InvoiceDocumentService;
use Illuminate\Http\Request;

final class PublicInvoiceController extends Controller
{
    public function __construct(private readonly InvoiceDocumentService $documents) {}

    public function show(Request $request,string $token)
    {
        $details=$this->documents->publicSummary($token);
        return response()->view('public.invoice',['details'=>$details,'token'=>$token],
            200,['Cache-Control'=>'private, no-store, max-age=0',
                'X-Content-Type-Options'=>'nosniff',
                'Referrer-Policy'=>'no-referrer']);
    }

    public function sign(Request $request,string $token)
    {
        $this->documents->signCustomer($request,$token);
        return redirect()->route('invoices.customer',['token'=>$token,'lang'=>\App\Support\AppLocale::current()],303);
    }

    public function photo(Request $request,string $token,int $attachment)
    {
        $file=$this->documents->customerPhoto($token,$attachment);
        return response($file['bytes'],200,[
            'Content-Type'=>$file['mime'],'Cache-Control'=>'private, no-store, max-age=0',
            'X-Content-Type-Options'=>'nosniff','Referrer-Policy'=>'no-referrer',
        ]);
    }

    public function paymentSlip(Request $request,string $token)
    {
        return $this->documents->paymentSlip($token);
    }

    public function pdf(Request $request,string $token)
    {
        $pdf=$this->documents->customerPdf($token);
        return response($pdf['bytes'],200,[
            'Content-Type'=>'application/pdf',
            'Content-Disposition'=>($request->boolean('download')?'attachment':'inline').'; filename="'.$pdf['filename'].'"',
            'Cache-Control'=>'private, no-store, max-age=0',
            'X-Content-Type-Options'=>'nosniff',
            'Referrer-Policy'=>'no-referrer',
        ]);
    }
}
