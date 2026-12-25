<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class M17InvoiceIssuanceTest extends TestCase
{
    use RefreshDatabase;

    private function readyInvoice(bool $qrBilling=false, string $instructions='', ?string $logo=null): array
    {
        $owner=User::factory()->create(['is_active'=>true,'email_verified_at'=>now()]);
        $company=Company::create(['owner_user_id'=>$owner->id,'name'=>'Invoice Issue Works AG',
            'country_iso_code'=>'CH','status'=>'active','iban'=>'CH9300762011623852957']);
        $company->users()->attach($owner->id,['role'=>'owner','status'=>'active']);
        $client=Client::create(['company_id'=>$company->id,
            'full_name'=>'Marie Dubois','email'=>'marie@example.test',
            'source'=>'manual','address'=>'Rue de Genève 1, 1201 Genève, CH','company_name'=>'Example Customer SARL','logo_data'=>$logo]);
        Sanctum::actingAs($owner);
        $this->withHeader('X-Company-Id',(string)$company->id);
        if($qrBilling){
            DB::table('company_document_preferences')->insert(['company_id'=>$company->id,
                'texts'=>'{}','qr_billing'=>json_encode(['enabled'=>true,'iban'=>'CH9300762011623852957',
                    'accountHolder'=>'Invoice Issue Works AG','street'=>'Example Street','buildingNumber'=>'1',
                    'postalCode'=>'1200','city'=>'Geneva','country'=>'CH'])]);
        }
        $job=(int)$this->postJson('/api/v1/jobs',[
            'client_id'=>$client->id,'description'=>'Fitting new doors',
            'start_date'=>'2026-11-05','due_date'=>'2026-12-05',
            'team_member_ids'=>[$owner->id],
        ])->assertCreated()->json('data.job.id');
        $id=(int)$this->postJson('/api/v1/invoices',[
            'job_id'=>$job,'invoice_type'=>'final',
            'invoice_date'=>'2026-11-05','due_date'=>'2026-12-05',
            'vat_basis_points'=>810,'iban'=>'CH9300762011623852957',
            ...($instructions!==''?['special_instructions'=>$instructions]:[]),
            'items'=>[['description'=>'Door fitting','quantity'=>2,'unit_price_minor'=>12000]],
        ])->assertCreated()->json('data.invoice.id');
        $this->postJson('/api/v1/invoices/'.$id.'/approve',
            ['confirm'=>true,'lock_version'=>1])->assertOk();
        return [$owner,$company,$id];
    }

    public function test_client_logo_is_captured_and_not_changed_on_issued_invoice(): void
    {
        Storage::fake('local');
        $logo='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAIAAAB7QOjdAAAADUlEQVR4nGMQS2oCIgAGBQH1EjZhBwAAAABJRU5ErkJggg==';
        [$owner,$company,$id]=$this->readyInvoice(false,'',$logo);
        $url='/api/v1/invoices/'.$id;
        $this->getJson($url)->assertOk()->assertJsonPath('data.invoice.document_logo',$logo);
        $this->postJson($url.'/issue',['confirm'=>true])->assertOk();
        $issue=DB::table('service_invoice_issues')->where('service_invoice_id',$id)->first();
        $snapshot=json_decode($issue->snapshot,true,512,JSON_THROW_ON_ERROR);
        $this->assertSame($logo,$snapshot['company_logo']);
        $bytes=$this->get($url.'/pdf')->assertOk()->baseResponse->getContent();
        $client=DB::table('service_invoices')->where('id',$id)->value('client_id');
        $this->patchJson('/api/v1/clients/'.$client,['logo_data'=>null])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.invoice.document_logo',$logo);
        $this->get($url.'/pdf')->assertOk()->assertContent($bytes);
    }

    public function test_special_instructions_are_frozen_without_private_client_notes(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice(false,'Call before arrival.');
        $url='/api/v1/invoices/'.$id;
        $client=DB::table('service_invoices')->where('id',$id)->value('client_id');
        $this->postJson('/api/v1/clients/'.$client.'/notes',['body'=>'Private access code'])->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('data.invoice.special_instructions','Call before arrival.');
        $this->postJson($url.'/issue',['confirm'=>true])->assertOk();
        $issue=DB::table('service_invoice_issues')->where('service_invoice_id',$id)->first();
        $snapshot=json_decode($issue->snapshot,true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('Call before arrival.',$snapshot['special_instructions']);
        $this->assertStringNotContainsString('Private access code',$issue->snapshot);
        $link=$this->postJson($url.'/customer-link')->assertOk()->json('data.secure_link');
        $this->get((string)parse_url($link,PHP_URL_PATH))->assertOk()
            ->assertSee('Call before arrival.')->assertDontSee('Private access code');
    }

    public function test_pdf_styles_are_company_scoped_and_frozen_with_invoice(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice(true);
        $prefs='/api/v1/document-preferences';
        $url='/api/v1/invoices/'.$id;
        $this->getJson($prefs)->assertOk()->assertJsonPath('data.pdf_style','default');
        $this->patchJson($prefs,['pdf_style'=>'invalid'])->assertUnprocessable();
        $this->patchJson($prefs,['pdf_style'=>'executive'])->assertOk()->assertJsonPath('data.pdf_style','executive');
        $this->patchJson($prefs,['vat_basis_points'=>810])->assertOk()->assertJsonPath('data.pdf_style','executive');
        $hashes=[];
        foreach(\App\Support\CompanyPdfStyle::OPTIONS as $style){
            foreach(['quote','invoice'] as $kind){
                $sample=$this->get($prefs.'/pdf-style-preview?style='.$style.'&kind='.$kind)->assertOk()->assertHeader('Content-Type','application/pdf')->baseResponse->getContent();
                $this->assertStringStartsWith('%PDF-',$sample);
                $reader=new \setasign\Fpdi\Fpdi();
                $pages=$reader->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($sample));
                $this->assertGreaterThan(0,$pages);
                $this->assertNotNull(app(\App\Services\SignedPdfService::class)->signatureAnchor($sample,$pages));
                $hashes[]=hash('sha256',$sample);
                if($dir=getenv('QR_TEST_OUTPUT_DIR'))file_put_contents($dir.'/style-'.$style.'-'.$kind.'.pdf',$sample);
            }
        }
        $this->assertCount(8,array_unique($hashes));
        $this->assertDatabaseCount('service_invoice_issues',0);
        $this->postJson($url.'/issue',['confirm'=>true])->assertOk();
        $issue=DB::table('service_invoice_issues')->where('service_invoice_id',$id)->first();
        $snapshot=json_decode($issue->snapshot,true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('executive',$snapshot['pdf_style']);
        $original=$this->get($url.'/pdf')->assertOk()->baseResponse->getContent();
        $this->patchJson($prefs,['pdf_style'=>'minimal'])->assertOk();
        $this->get($url.'/pdf')->assertOk()->assertContent($original);
        $renderer=app(\App\Services\FinancialDocumentPdfRenderer::class);
        foreach(\App\Support\CompanyPdfStyle::OPTIONS as $style){
            $fixture=array_replace($snapshot,['pdf_style'=>$style]);
            $bytes=$renderer->render($fixture,static fn()=>throw new \LogicException('No photos'));
            $reader=new \setasign\Fpdi\Fpdi();
            $pages=$reader->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($bytes));
            $this->assertNotNull(app(\App\Services\SignedPdfService::class)->signatureAnchor($bytes,$pages));
            if($dir=getenv('QR_TEST_OUTPUT_DIR'))file_put_contents($dir.'/style-'.$style.'-qr.pdf',$bytes);
        }
        if($dir=getenv('QR_TEST_OUTPUT_DIR'))file_put_contents($dir.'/styles-qr.txt',\App\Support\SwissPaymentQr::payload($snapshot['payment_details'],'CHF',$snapshot['amount_due_at_issue_minor'],$snapshot['number']));
        [$other,$otherCompany,$otherId]=$this->readyInvoice(false);
        $this->getJson($prefs)->assertOk()->assertJsonPath('data.pdf_style','default');
        $this->assertDatabaseHas('company_document_preferences',['company_id'=>$company->id,'pdf_style'=>'minimal']);
    }

    public function test_unissued_document_lookup_is_explicit_and_not_a_missing_invoice(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice(true);
        $url='/api/v1/invoices/'.$id;
        $this->getJson($url.'/document?allow_unissued=1')->assertOk()->assertJsonPath('data.document',null);
        $this->getJson($url.'/document')->assertNotFound();
        $this->getJson('/api/v1/invoices/99999999/document?allow_unissued=1')->assertNotFound();
        $issue=$this->postJson($url.'/issue',['confirm'=>true])->assertOk()->json('data.document');
        $this->getJson($url.'/document?allow_unissued=1')->assertOk()->assertJsonPath('data.document.sha256',$issue['sha256']);
    }

    public function test_send_bill_only_requires_valid_qr_and_preserves_invoice_state(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice(true);
        $url='/api/v1/invoices/'.$id;
        $this->postJson($url.'/issue',['confirm'=>true])->assertOk();
        config(['mail.default'=>'smtp']);
        Mail::fake();
        $params=['recipient_email'=>'marie@example.test','request_key'=>'bill-only-test-001'];
        $this->postJson($url.'/send-bill',array_replace($params,['recipient_email'=>'wrong@example.test']))->assertStatus(422);
        $this->postJson($url.'/send-bill',$params)->assertOk()->assertJsonPath('data.bill_attached',true);
        $this->postJson($url.'/send-bill',$params)->assertOk()->assertJsonPath('data.replayed',true);
        $this->assertDatabaseHas('service_invoice_deliveries',['service_invoice_id'=>$id,'mode'=>'bill','status'=>'sent','customer_link_id'=>null]);
        $this->assertDatabaseCount('service_invoice_deliveries',1);
        $this->assertDatabaseCount('service_invoice_customer_links',0);
        $this->assertDatabaseHas('service_invoices',['id'=>$id,'status'=>'approved']);
        $this->assertDatabaseHas('service_invoice_events',['service_invoice_id'=>$id,'event_type'=>'qr_bill_sent']);
        [$other,$otherCompany,$otherId]=$this->readyInvoice(false);
        $this->postJson('/api/v1/invoices/'.$otherId.'/issue',['confirm'=>true])->assertOk();
        $this->postJson('/api/v1/invoices/'.$otherId.'/send-bill',$params)->assertStatus(422);
        $this->assertDatabaseCount('service_invoice_deliveries',1);
    }

    public function test_qr_billing_freezes_account_and_issued_pdf_and_renders_payment_part(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice(true);
        $url='/api/v1/invoices/'.$id;
        $this->getJson($url)->assertOk()->assertJsonPath('data.invoice.payment_details.iban','CH9300762011623852957');
        DB::table('company_document_preferences')->where('company_id',$company->id)
            ->update(['qr_billing'=>json_encode(['enabled'=>false])]);
        $first=$this->postJson($url.'/issue',['confirm'=>true])->assertOk()->json('data.document');
        $issue=DB::table('service_invoice_issues')->where('service_invoice_id',$id)->first();
        $snapshot=json_decode($issue->snapshot,true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('CH9300762011623852957',$snapshot['payment_details']['iban']);
        $this->assertSame('Example Customer SARL',$snapshot['payment_details']['debtor']['name']);
        $this->assertSame('1201',$snapshot['payment_details']['debtor']['postalCode']);
        $ref=\App\Support\SwissPaymentQr::creditorReference('invoice',$id);
        $this->assertSame($ref,$snapshot['payment_details']['paymentReference']);
        $rows=explode("\n",\App\Support\SwissPaymentQr::payload($snapshot['payment_details'],'CHF',25944,$snapshot['number']));
        $this->assertSame('SCOR',$rows[27]);
        $this->assertSame($ref,$rows[28]);
        $this->assertSame(25944,$snapshot['amount_due_at_issue_minor']);
        $link=$this->postJson($url.'/customer-link')->assertOk()->json('data.secure_link');
        $path=(string)parse_url($link,PHP_URL_PATH);
        $this->get($path)->assertOk()->assertSee('data:image/svg+xml;base64,',false)
            ->assertSee('Download QR-bill')->assertDontSee('Use this on-screen code for electronic banking only.')->assertSee('data-payment-layout="swiss-qr-bill"',false)
            ->assertSee('Receipt')->assertSee('Payment part')->assertSee('Payable by')
            ->assertSee('Example Customer SARL')->assertSee('1201 Genève')->assertSee(\App\Support\SwissPaymentQr::displayReference('SCOR',$ref))
            ->assertDontSee('Download Signed PDF')
            ->assertSeeInOrder(['data-payment-layout="swiss-qr-bill"','id="invoice-terms"'],false);
        $slip=$this->get($path.'/payment-slip')->assertOk()->assertHeader('Content-Type','application/pdf')->baseResponse->getContent();
        $this->assertStringStartsWith('%PDF-',$slip);
        $this->get('/invoice-view/'.str_repeat('a',64).'/payment-slip')->assertNotFound();
        $pdf=$this->get($url.'/pdf')->assertOk()->baseResponse->getContent();
        $this->assertSame($first['sha256'],hash('sha256',$pdf));
        $this->assertStringStartsWith('%PDF-',$pdf);
        $reader=new \setasign\Fpdi\Fpdi();
        $pages=$reader->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($pdf));
        $this->assertContains($pages,[1,2]);
        $anchor=app(\App\Services\SignedPdfService::class)->signatureAnchor($pdf,$pages);
        $this->assertSame(1,$anchor['page']??null);
        $this->assertLessThan(270,$anchor['y']);
        // Exercise the two-line customer invoice shape as well, without
        // altering the frozen original or its financial snapshot in storage.
        $fixture=$snapshot;
        $fixture['items']=[
            ['description'=>'QR payment work','quantity'=>1,'unit_price_minor'=>1200,'total_minor'=>1200],
            ['description'=>'Additional work','quantity'=>1,'unit_price_minor'=>100,'total_minor'=>100],
        ];
        $fixture['subtotal_minor']=1300;$fixture['vat_minor']=105;
        $fixture['total_minor']=1405;$fixture['amount_due_at_issue_minor']=1405;
        $fixture['company_address']='Example Road 25, 1200 Geneva, CH';
        $fixture['company_vat']='CHE-123.456.789';
        $fixture['terms']='Payment is due by the stated due date. Please include the invoice number with your payment. Additional work listed on this invoice is charged as agreed. Contact us if you have any questions regarding this invoice.';
        $renderer=app(\App\Services\InvoiceDocumentService::class);
        $method=new \ReflectionMethod($renderer,'pdf');
        $sample=$method->invoke($renderer,$fixture);
        $reader=new \setasign\Fpdi\Fpdi();
        $this->assertContains($reader->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($sample)),[1,2]);
        if($dir=getenv('QR_TEST_OUTPUT_DIR'))file_put_contents($dir.'/invoice-two-items.pdf',$sample);
        if($dir=getenv('QR_TEST_OUTPUT_DIR')){
            file_put_contents($dir.'/invoice-inline.pdf',$pdf);
            file_put_contents($dir.'/invoice-inline.txt',\App\Support\SwissPaymentQr::payload($snapshot['payment_details'],'CHF',25944,$snapshot['number']));
        }
        $this->postJson($url.'/issue',['confirm'=>true])->assertOk()
            ->assertJsonPath('data.document.sha256',$first['sha256']);
    }

    public function test_signed_invoice_keeps_original_page_count_and_audit_evidence(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice(true);
        $url='/api/v1/invoices/'.$id;
        $issue=$this->postJson($url.'/issue',['confirm'=>true])->assertOk()->json('data.document');
        $original=$this->get($url.'/pdf')->assertOk()->baseResponse->getContent();
        $link=$this->postJson($url.'/customer-link')->assertOk()->json('data.secure_link');
        $path=(string)parse_url($link,PHP_URL_PATH);
        $image=imagecreatetruecolor(300,100);
        $white=imagecolorallocate($image,255,255,255);$black=imagecolorallocate($image,0,0,0);
        imagefill($image,0,0,$white);
        for($i=0;$i<80;$i++)imageline($image,10+$i*3,10+($i*17)%70,15+$i*3,20+($i*23)%70,$black);
        ob_start();imagepng($image);$png=ob_get_clean();imagedestroy($image);
        $this->post($path.'/sign',['sourceSha256'=>$issue['sha256'],'consentAccepted'=>true,'method'=>'draw','signaturePngBase64'=>base64_encode($png)])->assertStatus(303);
        $row=DB::table('service_invoice_customer_signatures')->where('service_invoice_id',$id)->first();
        $this->assertNotNull($row);
        $this->assertSame($issue['sha256'],$row->source_sha256);
        $this->assertSame(hash('sha256',$png),$row->signature_sha256);
        $this->assertNotEmpty($row->consent_reference);
        $signed=Storage::disk('local')->get($row->signed_pdf_path);
        $this->assertSame($row->signed_pdf_sha256,hash('sha256',$signed));
        $reader=new \setasign\Fpdi\Fpdi();
        $pages=$reader->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($original));
        $reader=new \setasign\Fpdi\Fpdi();
        $this->assertSame($pages,$reader->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($signed)));
        $this->assertNotSame(hash('sha256',$original),hash('sha256',$signed));
        $this->assertDatabaseHas('service_invoice_events',['service_invoice_id'=>$id,'event_type'=>'customer_signed']);
        if($dir=getenv('QR_TEST_OUTPUT_DIR')){
            file_put_contents($dir.'/invoice-signed.pdf',$signed);
            $stored=DB::table('service_invoice_issues')->where('service_invoice_id',$id)->first();
            $snapshot=json_decode($stored->snapshot,true,512,JSON_THROW_ON_ERROR);
            file_put_contents($dir.'/invoice-signed.txt',\App\Support\SwissPaymentQr::payload($snapshot['payment_details'],'CHF',$snapshot['amount_due_at_issue_minor'],$snapshot['number']));
        }
    }

    public function test_localized_invoice_photo_sections_and_frozen_terms(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice(true);
        $url='/api/v1/invoices/'.$id;
        $this->withHeader('X-App-Language','fr');
        DB::table('service_invoices')->where('id',$id)->update(['terms'=>\App\Support\AppLocale::invoiceDefaults('en')['invoice_terms']]);
        $this->postJson($url.'/issue',['confirm'=>true])->assertOk();
        $stored=DB::table('service_invoice_issues')->where('service_invoice_id',$id)->first();
        $snapshot=json_decode($stored->snapshot,true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('fr',$snapshot['locale']);
        $this->assertSame(\App\Support\AppLocale::invoiceDefaults('fr')['invoice_terms'],$snapshot['terms']);
        $link=$this->postJson($url.'/customer-link')->assertOk()->json('data.secure_link');
        $this->get((string)parse_url($link,PHP_URL_PATH))->assertOk()->assertSee($snapshot['terms']);
        $image=imagecreatetruecolor(320,200);
        imagefill($image,0,0,imagecolorallocate($image,40,100,130));
        ob_start();imagepng($image);$png=ob_get_clean();imagedestroy($image);
        $snapshot['photos']=array_fill(0,4,['sha256'=>hash('sha256',$png)]);
        $snapshot['company_vat']='CHE-123.456.789';
        $snapshot['notes']='Note de test';
        $renderer=app(\App\Services\FinancialDocumentPdfRenderer::class);
        foreach(['en','fr','de','it'] as $lang){
            $fixture=array_replace($snapshot,['locale'=>$lang,'terms'=>\App\Support\AppLocale::invoiceDefaults($lang)['invoice_terms']]);
            $pdf=$renderer->render($fixture,static fn()=>['bytes'=>$png,'mime'=>'image/png']);
            $this->assertStringStartsWith('%PDF-',$pdf);
            if($dir=getenv('QR_TEST_OUTPUT_DIR'))file_put_contents($dir.'/invoice-locale-'.$lang.'.pdf',$pdf);
        }
    }

    public function test_qr_billing_customer_payment_view_leaves_unverified_payer_blank(): void
    {
        $payment=['iban'=>'CH9300762011623852957','accountHolder'=>'Example Company',
            'street'=>'Example Street','buildingNumber'=>'1','postalCode'=>'1200','city'=>'Geneva','country'=>'CH'];
        $variables=['payment'=>$payment,'paymentMinor'=>129720,'paymentCurrency'=>'CHF','paymentNumber'=>'INV-009'];
        $html=view('public.payment-qr',$variables)->render();
        $this->assertSame(2,substr_count($html,'class="swiss-empty-payer"'));
        $this->assertStringNotContainsString('Download QR-bill',$html);
        $withLink=view('public.payment-qr',$variables+['paymentSlipUrl'=>'/test-payment-slip'])->render();
        $this->assertStringContainsString('Download QR-bill',$withLink);
        $this->assertStringContainsString('href="/test-payment-slip"',$withLink);
        $this->assertStringNotContainsString('Use this on-screen code',$withLink);
        $this->assertStringNotContainsString('Use this on-screen code',$html);
        $this->assertStringContainsString('Receipt',$html);
        $this->assertStringContainsString('Payment part',$html);
        $this->assertStringContainsString('1 297.20',$html);
        $this->assertStringContainsString('data:image/svg+xml;base64,',$html);
        $this->assertStringNotContainsString('swiss-payment-slip',view('public.payment-qr',array_replace($variables,['paymentMinor'=>0]))->render());
        $variables['payment']=\App\Support\SwissPaymentQr::withDebtor($payment,'Example Customer SARL','Rue de Lausanne 25, 1201 Genève, CH','');
        $html=view('public.payment-qr',$variables)->render();
        $this->assertSame(2,substr_count($html,'Example Customer SARL'));
        $this->assertStringContainsString('Rue de Lausanne 25',$html);
        $this->assertStringNotContainsString('class="swiss-empty-payer"',$html);
    }

    public function test_issue_is_server_authoritative_revision_bound_and_idempotent(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice();
        $url='/api/v1/invoices/'.$id;
        $this->getJson($url.'/document')->assertNotFound();
        $first=$this->postJson($url.'/issue',['confirm'=>true])
            ->assertOk()->assertJsonPath('data.document.revision',1)
            ->json('data.document');
        $this->postJson($url.'/issue',['confirm'=>true])
            ->assertOk()->assertJsonPath('data.document.sha256',$first['sha256']);
        $this->assertSame(1,DB::table('service_invoice_issues')
            ->where('service_invoice_id',$id)->count());
        $this->assertDatabaseHas('m23_document_usage',[
            'company_id'=>$company->id,'source_type'=>'invoice','source_id'=>$id,
        ]);
        $this->assertSame(1,DB::table('m23_document_usage')->where('company_id',$company->id)->count());
        $body=$this->get($url.'/pdf')->assertOk()
            ->assertHeader('Content-Type','application/pdf')->baseResponse->getContent();
        $this->assertStringStartsWith('%PDF-',$body);
        $this->assertSame($first['sha256'],hash('sha256',$body));
        // New official invoices use the quote's shared logo, blue table and
        // compact right-aligned Total row (both remain embedded in the frozen PDF).
        $this->assertGreaterThan(10000,strlen($body));
        preg_match_all('/stream\\r?\\n(.*?)\\r?\\nendstream/s',$body,$streams);
        $drawCommands='';
        foreach($streams[1] as $stream) {
            $decoded=@gzuncompress($stream);
            $drawCommands.=is_string($decoded)?$decoded:$stream;
        }
        $this->assertStringContainsString('0.086 0.384 0.510 rg',$drawCommands);
        $this->assertStringContainsString('h S',$drawCommands);
        $this->get($url.'/pdf/download')->assertOk()
            ->assertHeader('Cache-Control','max-age=0, no-store, private');
        $this->postJson($url.'/void',[
            'confirm'=>true,'lock_version'=>2,'reason'=>'Please void this issue',
        ])->assertStatus(409);
        $this->patchJson($url,['lock_version'=>2])->assertStatus(422);
    }

    public function test_customer_links_are_unpredictable_expiring_and_hash_only(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice();
        $url='/api/v1/invoices/'.$id;
        $this->postJson($url.'/issue',['confirm'=>true])->assertOk();
        $link=$this->postJson($url.'/customer-link')->assertOk()
            ->assertJsonPath('data.delivered',false)->json('data.secure_link');
        $path=(string)parse_url($link,PHP_URL_PATH);
        $token=basename($path);
        $this->assertSame(64,strlen($token));
        $this->assertDatabaseHas('service_invoice_customer_links',[
            'token_sha256'=>hash('sha256',$token),'company_id'=>$company->id]);
        $this->assertDatabaseMissing('service_invoice_customer_links',[
            'token_sha256'=>$token]);
        $this->get($path)->assertOk()
            ->assertSee('Invoice Preview')->assertSee('item-table',false)
            ->assertSee('Subtotal')->assertSee('Amount Due')
            ->assertSeeInOrder(['Amount Due','id="invoice-signature-fields"','Customer Signature','Date','id="invoice-terms"'],false)
            ->assertSee('Read the General Terms and Conditions')
            ->assertSee('href="#invoice-terms"',false)
            ->assertSee('name="consentAccepted"',false)
            ->assertSee('View PDF')->assertDontSee('Download Invoice')
            ->assertDontSee('Business Signature');
        $this->get($path.'?lang=fr')->assertOk()
            ->assertSee('Aperçu de la facture')
            ->assertSee('Montant dû')
            ->assertSee('Lire les conditions générales de l’artisan');
        $this->get($path.'/photos/999999')->assertNotFound();
        $linkedPdf=$this->get($path.'/pdf')->assertOk()
            ->assertHeader('Content-Type','application/pdf')
            ->baseResponse->getContent();
        $officialPdf=$this->get($url.'/pdf')->assertOk()
            ->baseResponse->getContent();
        // Existing customer links and attachment copies deliver the same
        // immutable issue; a backend design update must never rewrite it.
        $this->assertSame(hash('sha256',$officialPdf),hash('sha256',$linkedPdf));
        $download=$this->get($path.'/pdf?download=1')->assertOk()
            ->assertHeader('Content-Type','application/pdf')->assertDownload();
        $this->assertSame(hash('sha256',$linkedPdf),hash('sha256',$download->baseResponse->getContent()));
        $this->get('/invoice-view/'.str_repeat('1',64))->assertNotFound();
        $this->travel(8)->days();
        $this->get($path)->assertNotFound();
        $this->get($path.'/pdf')->assertNotFound();
    }

    public function test_issued_pdf_fails_closed_on_tampering_and_is_tenant_scoped(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice();
        $this->postJson('/api/v1/invoices/'.$id.'/issue',['confirm'=>true])->assertOk();
        $other=Company::create(['owner_user_id'=>$owner->id,'name'=>'Other Company',
            'country_iso_code'=>'CH','status'=>'active']);
        $other->users()->attach($owner->id,['role'=>'owner','status'=>'active']);
        $this->withHeader('X-Company-Id',(string)$other->id);
        $this->get('/api/v1/invoices/'.$id.'/pdf')->assertNotFound();
        $this->withHeader('X-Company-Id',(string)$company->id);
        $issue=DB::table('service_invoice_issues')->where('service_invoice_id',$id)->firstOrFail();
        Storage::disk('local')->put($issue->private_path,'corrupted');
        $this->get('/api/v1/invoices/'.$id.'/pdf')->assertStatus(409);
    }

    public function test_invoice_email_context_is_localized_and_manual_work_is_shown(): void
    {
        $snapshot=['number'=>'INV-003','client_name'=>'Marie Dubois','company_name'=>'Works AG',
            'job'=>'Door replacement','job_reference'=>'J-003','due_date'=>'2027-01-07'];
        $context=['quotation'=>'','additional_items'=>'','items'=>'Door fitting','first_item'=>'Door fitting'];
        foreach (['en'=>'Work items','fr'=>'Postes de travaux','de'=>'Leistungspositionen','it'=>'Voci di lavoro'] as $lang=>$label) {
            $snapshot['locale']=$lang;
            $template=\App\Support\AppLocale::invoiceDefaults($lang)['invoice_email_message'];
            $result=\App\Services\InvoiceEmailContent::render($snapshot,$context,$template,2535594);
            $this->assertStringContainsString($label.': Door fitting',$result['message']);
            $this->assertStringContainsString('Door replacement (J-003)',$result['message']);
            $this->assertStringContainsString('Works AG',$result['message']);
            $this->assertStringContainsString('2027',$result['message']);
            $this->assertStringNotContainsString('{',$result['message']);
            $this->assertStringContainsString('INV-003',$result['subject']);
            $this->assertStringContainsString('Door replacement',$result['subject']);
            $this->assertFalse(\App\Support\AppLocale::isLegacyInvoiceEmail($template));
            $this->assertTrue(\App\Support\AppLocale::isLegacyInvoiceEmail(str_replace(["\n\n{details}",'{company}'],['','Sign2Digital'],$template)));
        }
        $snapshot['locale']='en';
        $snapshot['job']=''; $snapshot['job_reference']='';
        $result=\App\Services\InvoiceEmailContent::render($snapshot,$context,"Dear {client},\nCustom text.",10000);
        $this->assertStringContainsString('Custom text.',$result['message']);
        $this->assertStringContainsString('Work items: Door fitting',$result['message']);
        $this->assertStringNotContainsString('Job:',$result['message']);
        $this->assertStringNotContainsString('Quotation:',$result['message']);
        $this->assertStringNotContainsString('Additional work:',$result['message']);
    }

    public function test_email_preview_uses_saved_invoice_without_issuing_it(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice();
        $email=$this->getJson('/api/v1/invoices/'.$id.'/email-preview')->assertOk()->json('data');
        $this->assertStringContainsString('Door fitting',$email['message']);
        $this->assertStringContainsString('Invoice Issue Works AG',$email['message']);
        $this->assertStringContainsString('CHF 259.44',$email['message']);
        $this->assertDatabaseCount('service_invoice_issues',0);
        $this->assertDatabaseCount('service_invoice_deliveries',0);
    }

    public function test_delivery_requires_real_transport_and_never_fabricates_success(): void
    {
        // This test exercises retries deliberately; route throttling is tested
        // separately and must not mask the idempotency assertions.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice();
        $url='/api/v1/invoices/'.$id;
        $this->postJson($url.'/issue',['confirm'=>true])->assertOk();
        config()->set('mail.default','log');
        $params=['recipient_email'=>'marie@example.test','mode'=>'pdf',
            'request_key'=>'m17-stage2-send-unique-one'];
        $this->postJson($url.'/send',$params)->assertStatus(503);
        $this->assertSame(0,DB::table('service_invoice_deliveries')->count());
        config()->set('mail.default','smtp');
        Mail::fake();
        $this->postJson($url.'/send',$params)->assertOk()
            ->assertJsonPath('data.delivered',true)
            ->assertJsonPath('data.pdf_attached',true);
        $this->postJson($url.'/send',$params)->assertOk()
            ->assertJsonPath('data.replayed',true);
        $this->assertSame(1,DB::table('service_invoice_deliveries')
            ->where('status','sent')->count());
        $this->postJson($url.'/send',array_merge($params,[
            'recipient_email'=>'wrong@example.test']))->assertStatus(409);
        $this->getJson($url.'/reconciliation')->assertOk()
            ->assertJsonPath('data.total_minor',25944)
            ->assertJsonPath('data.outstanding_minor',25944);
    }


    public function test_frozen_invoice_snapshot_fails_closed_if_audited_fields_change(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice();
        $url='/api/v1/invoices/'.$id;
        $this->postJson($url.'/issue',['confirm'=>true])->assertOk();
        $issue=DB::table('service_invoice_issues')->where('service_invoice_id',$id)
            ->firstOrFail();
        $snapshot=json_decode($issue->snapshot,true,512,JSON_THROW_ON_ERROR);
        $snapshot['total_minor']=1;
        DB::table('service_invoice_issues')->where('id',$issue->id)->update([
            'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),
        ]);
        $this->get($url.'/pdf')->assertStatus(409);
        $this->postJson($url.'/customer-link')->assertStatus(409);
    }

    public function test_manual_payment_changes_live_ledger_but_not_issued_pdf(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice();
        $url='/api/v1/invoices/'.$id;
        $hash=$this->postJson($url.'/issue',['confirm'=>true])
            ->assertOk()->json('data.document.sha256');
        $this->postJson($url.'/payments',[
            'confirm'=>true,'amount'=>'20.00','method'=>'bank_transfer',
            'payment_date'=>'2026-11-05','reference_number'=>'Paid externally',
        ])->assertCreated();
        $this->getJson($url.'/reconciliation')->assertOk()
            ->assertJsonPath('data.outstanding_minor',23944)
            ->assertJsonPath('data.snapshot_outstanding_minor',25944)
            ->assertJsonPath('data.issued_pdf_sha256',$hash);
        $this->assertSame($hash,hash('sha256',$this->get($url.'/pdf')
            ->assertOk()->baseResponse->getContent()));
    }

    public function test_business_only_invoice_freezes_signature_and_sends_pdf_without_customer_link(): void
    {
        Storage::fake('local');
        Mail::fake();
        [$owner,$company,$id]=$this->readyInvoice();
        $image=imagecreatetruecolor(200,80);
        imagefill($image,0,0,imagecolorallocate($image,255,255,255));
        $ink=imagecolorallocate($image,18,37,54);
        imageline($image,15,60,170,25,$ink);
        ob_start();
        imagepng($image);
        $png=ob_get_clean();
        imagedestroy($image);
        $this->postJson('/api/v1/me/signatures',['png'=>base64_encode($png)])
            ->assertOk()->assertJsonPath('data.signatures.0.is_default',true);

        $url='/api/v1/invoices/'.$id;
        $issued=$this->postJson($url.'/issue',[
            'confirm'=>true,'business_signature_only'=>true,
        ])->assertOk()->json('data.document');
        $this->assertSame(64,strlen($issued['sha256']));
        $issue=DB::table('service_invoice_issues')->where('service_invoice_id',$id)->firstOrFail();
        $snapshot=json_decode($issue->snapshot,true,512,JSON_THROW_ON_ERROR);
        $this->assertFalse($snapshot['customer_signature_required']);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.invoice.customer_signature_required',false);
        $pdf=$this->get($url.'/pdf')->assertOk()->baseResponse->getContent();
        $this->assertSame($issued['sha256'],hash('sha256',$pdf));
        $this->assertStringStartsWith('%PDF-',$pdf);
        $reader=new \setasign\Fpdi\Fpdi();
        $pages=$reader->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($pdf));
        $this->assertGreaterThan(0,$pages);
        // Stamping the issuer must not append a separate Signature Record page.
        $unsigned=app(\App\Services\FinancialDocumentPdfRenderer::class)->render(
            array_replace($snapshot,['customer_signature_required'=>false]),
            fn(array $photo)=>throw new \LogicException('No photos in this invoice'));
        $readerOriginal=new \setasign\Fpdi\Fpdi();
        $originalPages=$readerOriginal->setSourceFile(
            \setasign\Fpdi\PdfParser\StreamReader::createByString($unsigned));
        $this->assertSame($originalPages,$pages);
        $this->postJson($url.'/customer-link')->assertStatus(409);
        $this->assertDatabaseCount('service_invoice_customer_links',0);

        $sent=$this->postJson($url.'/send',[
            'mode'=>'pdf','recipient_email'=>'marie@example.test',
            'request_key'=>'bizonly-invoice-'.$id,
        ])->assertOk()->assertJsonPath('data.delivered',true)
          ->assertJsonPath('data.pdf_attached',true);
        $this->assertSame($issued['sha256'],$sent->json('data.pdf_sha256'));
        $this->assertDatabaseCount('service_invoice_customer_links',0);
        $this->assertDatabaseHas('service_invoice_deliveries',[
            'service_invoice_id'=>$id,'mode'=>'pdf','customer_link_id'=>null,'status'=>'sent',
        ]);
        Mail::assertSentCount(1);
        $this->get($url.'/pdf')->assertOk()->assertContent($pdf);
    }

    public function test_business_only_invoice_requires_a_real_saved_signature(): void
    {
        Storage::fake('local');
        [$owner,$company,$id]=$this->readyInvoice();
        $this->postJson('/api/v1/invoices/'.$id.'/issue',[
            'confirm'=>true,'business_signature_only'=>true,
        ])->assertStatus(422);
        $this->assertDatabaseCount('service_invoice_issues',0);
    }

}
