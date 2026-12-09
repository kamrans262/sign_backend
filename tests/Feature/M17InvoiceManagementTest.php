<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class M17InvoiceManagementTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(string $name='M17 Invoice Tests'): array
    {
        $owner=User::factory()->create(['is_active'=>true,'email_verified_at'=>now()]);
        $company=Company::create(['owner_user_id'=>$owner->id,'name'=>$name,
            'country_iso_code'=>'CH','status'=>'active']);
        $company->users()->attach($owner->id,['role'=>'owner','status'=>'active']);
        $client=Client::create(['company_id'=>$company->id,
            'full_name'=>'Marie Dubois','email'=>'invoice@example.test',
            'source'=>'manual','address'=>'Rue de Genève 1']);
        Sanctum::actingAs($owner);
        $this->withHeader('X-Company-Id',(string)$company->id);
        $job=(int)$this->postJson('/api/v1/jobs',[
            'client_id'=>$client->id,'description'=>'Invoice repair project',
            'start_date'=>'2026-11-05','due_date'=>'2026-12-05',
            'team_member_ids'=>[$owner->id],
        ])->assertCreated()->json('data.job.id');
        return [$owner,$company,$client,$job];
    }

    private function fields(int $job,?string $key=null): array
    {
        return [
            'job_id'=>$job,'invoice_type'=>'final',
            'invoice_date'=>'2026-11-05','due_date'=>'2026-12-05',
            'vat_basis_points'=>810,
            'invoice_number'=>'INV-2026-TEST-'.$job,
            'iban'=>'CH9300762011623852957',
            'notes'=>'Work billed from completed job',
            'terms'=>'Payment within 30 days.',
            'allocate_deposits'=>true,
            'items'=>[
                ['description'=>'Parts','quantity'=>2,'unit_price_minor'=>10000],
                ['description'=>'Labour','quantity'=>1,'unit_price_minor'=>5000],
            ],
            ...($key===null?[]:['request_key'=>$key]),
        ];
    }

    private function createInvoice(int $job,?string $key=null): int
    {
        return (int)$this->postJson('/api/v1/invoices',$this->fields($job,$key))
            ->assertCreated()->assertJsonPath('data.invoice.total_minor',27025)
            ->assertJsonPath('data.invoice.vat_minor',2025)
            ->assertJsonPath('data.invoice.status','draft')
            ->json('data.invoice.id');
    }

    public function test_manual_invoice_approval_and_partial_payments_never_overpay(): void
    {
        // Keep the pending/overdue assertions independent of the calendar date.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-06 12:00:00'));
        [$owner,$company,$client,$job]=$this->tenant();
        $id=$this->createInvoice($job,'create-invoice-test-one');
        $this->getJson('/api/v1/invoices/'.$id)->assertOk()
            ->assertJsonCount(2,'data.items')
            ->assertJsonCount(1,'data.history');
        $this->postJson('/api/v1/invoices/'.$id.'/payments',[
            'amount'=>'1.00','method'=>'cash','payment_date'=>'2026-11-05',
            'confirm'=>true,
        ])->assertStatus(409);
        $this->postJson('/api/v1/invoices/'.$id.'/approve',[
            'confirm'=>true,'lock_version'=>1,
        ])->assertOk()->assertJsonPath('data.invoice.status','pending')
            ->assertJsonPath('data.invoice.lock_version',2);
        $this->postJson('/api/v1/invoices/'.$id.'/approve',[
            'confirm'=>true,'lock_version'=>1,
        ])->assertStatus(409);
        $this->patchJson('/api/v1/invoices/'.$id,array_merge($this->fields($job),
            ['lock_version'=>2]))->assertStatus(409);
        $first=(int)$this->postJson('/api/v1/invoices/'.$id.'/payments',[
            'amount'=>'50.00','method'=>'bank_transfer','payment_date'=>'2026-11-05',
            'reference_number'=>'WIRE-111','confirm'=>true,
            'request_key'=>'payment-m17-first-2026',
        ])->assertCreated()->assertJsonPath('data.invoice.status','partially_paid')
            ->assertJsonPath('data.invoice.amount_due_minor',22025)
            ->json('data.payment_id');
        $this->postJson('/api/v1/invoices/'.$id.'/payments',[
            'amount'=>'50.00','method'=>'bank_transfer','payment_date'=>'2026-11-05',
            'reference_number'=>'WIRE-111','confirm'=>true,
            'request_key'=>'payment-m17-first-2026',
        ])->assertCreated()->assertJsonPath('data.payment_id',$first)
            ->assertJsonPath('data.replayed',true);
        $this->postJson('/api/v1/invoices/'.$id.'/payments',[
            'amount'=>'221.00','method'=>'cash','payment_date'=>'2026-11-05',
            'confirm'=>true,
        ])->assertStatus(409);
        $this->postJson('/api/v1/invoices/'.$id.'/payments',[
            'amount'=>'220.25','method'=>'cash','payment_date'=>'2026-11-05',
            'confirm'=>true,
        ])->assertCreated()->assertJsonPath('data.invoice.status','paid')
            ->assertJsonPath('data.invoice.amount_due_minor',0);
        $this->getJson('/api/v1/invoices/'.$id)->assertOk()
            ->assertJsonCount(2,'data.payments')
            ->assertJsonCount(4,'data.history');
        $this->postJson('/api/v1/invoices/'.$id.'/payments/'.$first.'/void',[
            'confirm'=>true,'reason'=>'Recorded transfer was reversed by bank.',
        ])->assertOk()->assertJsonPath('data.invoice.status','partially_paid')
            ->assertJsonPath('data.invoice.amount_due_minor',5000);
        $this->postJson('/api/v1/invoices/'.$id.'/payments/'.$first.'/void',[
            'confirm'=>true,'reason'=>'Duplicate correction not allowed.',
        ])->assertStatus(409);
        $this->assertDatabaseCount('service_invoices',1);
        $this->assertDatabaseCount('service_invoice_payments',2);
    }

    public function test_invoice_defaults_are_localized_and_custom_terms_are_preserved(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('Localized invoice defaults');
        foreach (['en','fr','de','it'] as $locale) {
            $this->withHeader('X-App-Language',$locale);
            $defaults=$this->getJson('/api/v1/document-preferences')->assertOk()->json('data.defaults');
            $this->assertSame(\App\Support\AppLocale::invoiceDefaults($locale),$defaults);
            $this->assertStringContainsString('{number}',$defaults['invoice_email_message']);
            $this->assertStringContainsString('{date}',$defaults['invoice_email_message']);
        }
        $this->withHeader('X-App-Language','fr');
        $fields=$this->fields($job,'french-invoice-defaults');
        unset($fields['terms']);
        $this->postJson('/api/v1/invoices',$fields)->assertCreated()
            ->assertJsonPath('data.invoice.terms',\App\Support\AppLocale::invoiceDefaults('fr')['invoice_terms']);
        $this->patchJson('/api/v1/document-preferences',['texts'=>['invoice_terms'=>'Paiement pour {client}.']])->assertOk();
        $fields['request_key']='french-invoice-custom';
        $this->postJson('/api/v1/invoices',$fields)->assertCreated()
            ->assertJsonPath('data.invoice.terms','Paiement pour Marie Dubois.');
        $this->patchJson('/api/v1/document-preferences',['texts'=>['invoice_terms'=>null]])->assertOk()
            ->assertJsonPath('data.defaults.invoice_terms',\App\Support\AppLocale::invoiceDefaults('fr')['invoice_terms']);
    }

    public function test_manual_invoice_accepts_selected_client_without_job_and_sends_pdf(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('Manual selected client invoice');
        Storage::fake('local');
        $fields=$this->fields($job,'manual-selected-client');
        $fields['job_id']=null;
        $fields['client_id']=$client->id;
        $fields['iban']='';
        $fields['items']=[['description'=>"Kitchen repair\nAdditional labour",'quantity'=>1,'unit_price_minor'=>5000]];
        $id=(int)$this->postJson('/api/v1/invoices',$fields)->assertCreated()
            ->assertJsonPath('data.invoice.client_id',$client->id)
            ->assertJsonPath('data.invoice.job_id',null)
            ->assertJsonPath('data.invoice.iban','')
            ->assertJsonPath('data.invoice.total_minor',5405)
            ->json('data.invoice.id');
        $this->postJson('/api/v1/invoices/'.$id.'/approve',['confirm'=>true,'lock_version'=>1])->assertOk();
        $this->postJson('/api/v1/invoices/'.$id.'/issue',['confirm'=>true])->assertOk();
        $issue=DB::table('service_invoice_issues')->where('service_invoice_id',$id)->first();
        $this->assertSame('',json_decode($issue->snapshot,true)['iban']);
        config()->set('mail.default','smtp');
        \Illuminate\Support\Facades\Mail::fake();
        $this->postJson('/api/v1/invoices/'.$id.'/send',[
            'recipient_email'=>$client->email,'mode'=>'pdf','request_key'=>'manual-selected-client-send',
        ])->assertOk()->assertJsonPath('data.delivered',true);
        $this->getJson('/api/v1/invoices/'.$id)->assertOk()
            ->assertJsonPath('data.invoice.lifecycle_status','sent');
        $this->assertDatabaseHas('service_invoice_deliveries',['service_invoice_id'=>$id,'status'=>'sent']);
    }

    public function test_timestamp_invoice_numbers_do_not_pollute_new_sequences(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('Legacy invoice numbering');
        $first=$this->createInvoice($job,'legacy-invoice-test');
        DB::table('service_invoices')->where('id',$first)
            ->update(['invoice_number'=>'INV-1794492384059861']);
        DB::table('company_document_sequences')->where('company_id',$company->id)
            ->where('document_type','invoice')->update(['last_number'=>1794492384059862]);
        $this->assertSame('INV-001',app(\App\Services\CompanyDocumentNumberService::class)
            ->preview((int)$company->id,'invoice'));
        $this->postJson('/api/v1/invoices',$this->fields($job,'recovered-invoice-one'))
            ->assertCreated()->assertJsonPath('data.invoice.number','INV-001');
        $this->postJson('/api/v1/invoices',$this->fields($job,'recovered-invoice-two'))
            ->assertCreated()->assertJsonPath('data.invoice.number','INV-002');
        $this->assertDatabaseHas('service_invoices',['id'=>$first,'invoice_number'=>'INV-1794492384059861']);
    }

    public function test_invoice_numbering_uses_separate_company_sequence(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('Invoice Numbering');
        $quoteNumber=DB::transaction(fn()=>app(\App\Services\CompanyDocumentNumberService::class)
            ->next((int)$company->id,'quote'));
        $this->assertSame('Q-001',$quoteNumber);
        $this->postJson('/api/v1/invoices',$this->fields($job,'invoice-number-one'))
            ->assertCreated()->assertJsonPath('data.invoice.number','INV-001')
            ->assertJsonPath('data.invoice.created_by_name',$owner->name);
        $this->postJson('/api/v1/invoices',$this->fields($job,'invoice-number-two'))
            ->assertCreated()->assertJsonPath('data.invoice.number','INV-002');
        $this->assertSame('Q-002',DB::transaction(fn()=>app(\App\Services\CompanyDocumentNumberService::class)
            ->next((int)$company->id,'quote')));
    }

    public function test_idempotent_invoice_create_rejects_payload_changes_and_stale_edits(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('M17 Idempotency');
        $key='local-invoice-20261105-001';
        $id=$this->createInvoice($job,$key);
        $this->postJson('/api/v1/invoices',$this->fields($job,$key))
            ->assertCreated()->assertJsonPath('data.invoice.id',$id);
        $change=$this->fields($job,$key);
        $change['items'][0]['unit_price_minor']=11000;
        $this->postJson('/api/v1/invoices',$change)->assertStatus(409);
        // CompanyDocumentNumberService allocates the canonical immutable number.
        $change['invoice_number']=$this->getJson('/api/v1/invoices/'.$id)
            ->assertOk()->json('data.invoice.number');
        $this->patchJson('/api/v1/invoices/'.$id,array_merge($change,[
            'request_key'=>null,'lock_version'=>1,
        ]))->assertOk()->assertJsonPath('data.invoice.total_minor',29187)
            ->assertJsonPath('data.invoice.lock_version',2);
        $this->patchJson('/api/v1/invoices/'.$id,array_merge($change,[
            'lock_version'=>1,
        ]))->assertStatus(409);
        $this->assertDatabaseCount('service_invoices',1);
        $this->assertDatabaseCount('service_invoice_items',2);
    }

    public function test_confirmed_deposits_apply_only_once_to_one_final_invoice(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('M17 Deposit Allocations');
        $deposit=(int)$this->postJson('/api/v1/deposits',[
            'job_id'=>$job,'client_name'=>'Marie Dubois','amount'=>'100.00',
            'deposit_date'=>'2026-11-05','payment_method'=>'cash',
        ])->assertCreated()->json('data.deposit.id');
        $this->postJson('/api/v1/deposits/'.$deposit.'/receive',[
            'confirm'=>true,'lock_version'=>1,
        ])->assertOk();
        $id=$this->createInvoice($job,'invoice-with-deposit-100');
        $this->getJson('/api/v1/invoices/'.$id)->assertOk()
            ->assertJsonPath('data.invoice.deposit_paid_minor',10000)
            ->assertJsonPath('data.invoice.amount_due_minor',17025);
        $other=$this->fields($job,'invoice-second-2026');
        $other['invoice_number']='INV-ANOTHER-'.$job;
        $new=(int)$this->postJson('/api/v1/invoices',$other)
            ->assertCreated()->assertJsonPath('data.invoice.deposit_paid_minor',0)
            ->json('data.invoice.id');
        $this->assertNotSame($id,$new);
        $other['invoice_number']=$this->getJson('/api/v1/invoices/'.$new)
            ->assertOk()->json('data.invoice.number');
        $this->assertDatabaseCount('service_invoice_deposit_allocations',1);
        $this->postJson('/api/v1/invoices/'.$id.'/void',[
            'confirm'=>true,'lock_version'=>1,
            'reason'=>'Invoice was created against the wrong work phase.',
        ])->assertOk()->assertJsonPath('data.invoice.status','void');
        $this->patchJson('/api/v1/invoices/'.$new,
            array_merge($other,['lock_version'=>1]))
            ->assertOk()->assertJsonPath('data.invoice.deposit_paid_minor',10000);
        $this->assertDatabaseCount('service_invoice_deposit_allocations',1);
    }

    public function test_cross_company_invoice_and_payment_ids_are_not_accessible(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('M17 Company Alpha');
        $id=$this->createInvoice($job);
        [$other,$companyB,$clientB,$jobB]=$this->tenant('M17 Company Beta');
        $this->getJson('/api/v1/invoices/'.$id)->assertNotFound();
        $this->postJson('/api/v1/invoices/'.$id.'/approve',[
            'confirm'=>true,'lock_version'=>1,
        ])->assertNotFound();
        $this->patchJson('/api/v1/invoices/'.$id,
            array_merge($this->fields($jobB),['lock_version'=>1]))
            ->assertNotFound();
        $this->getJson('/api/v1/invoices')->assertOk()
            ->assertJsonCount(0,'data.records');
        $this->postJson('/api/v1/invoices',array_merge($this->fields($jobB),[
            'quote_id'=>999999,
        ]))->assertNotFound();
        $this->assertDatabaseCount('service_invoices',1);
    }

    public function test_invoice_amounts_are_validated_without_floating_point(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('M17 Amounts');
        $invalid=$this->fields($job);
        $invalid['items'][0]['quantity']=100001;
        $this->postJson('/api/v1/invoices',$invalid)->assertUnprocessable();
        $invalid=$this->fields($job);
        $invalid['vat_basis_points']=10001;
        $this->postJson('/api/v1/invoices',$invalid)->assertUnprocessable();
        $invalid=$this->fields($job);
        $invalid['items'][0]['unit_price_minor']=99999999999;
        $this->postJson('/api/v1/invoices',$invalid)->assertStatus(422);
        $invalid=$this->fields($job);
        $invalid['due_date']='2026-11-01';
        $this->postJson('/api/v1/invoices',$invalid)->assertUnprocessable();
        $this->assertDatabaseCount('service_invoices',0);
    }

    public function test_invoice_originals_private_hash_verified_and_frozen_after_approval(): void
    {
        Storage::fake('local');
        [$owner,$company,$client,$job]=$this->tenant('M17 Attachments');
        $id=$this->createInvoice($job);
        $file=UploadedFile::fake()->image('invoice.jpg',100,100);
        $proof=(int)$this->post('/api/v1/invoices/'.$id.'/attachments',[
            'file'=>$file,
        ],['Accept'=>'application/json'])->assertCreated()->json('data.id');
        $this->get('/api/v1/invoices/'.$id.'/attachments/'.$proof)
            ->assertOk()->assertHeader('Content-Type','image/jpeg');
        $this->postJson('/api/v1/invoices/'.$id.'/approve',[
            'confirm'=>true,'lock_version'=>1,
        ])->assertOk();
        $this->deleteJson('/api/v1/invoices/'.$id.'/attachments/'.$proof)
            ->assertStatus(409);
        $proofRow=DB::table('service_invoice_attachments')->find($proof);
        Storage::disk('local')->put($proofRow->private_path,'tampered');
        $this->get('/api/v1/invoices/'.$id.'/attachments/'.$proof)
            ->assertStatus(409);
        $admin=User::factory()->create(['is_platform_admin'=>true,'is_active'=>true]);
        $this->actingAs($admin);
        $this->get('/admin/invoices')->assertOk()->assertSee('Invoice Management');
        $this->get('/admin/invoices/'.$id.'/edit')
            ->assertOk()->assertSee('Verified Original');
    }

    public function test_only_company_managers_can_approve_and_record_payments(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('M17 Permission');
        $id=$this->createInvoice($job);
        $worker=User::factory()->create([
            'is_active'=>true,'email_verified_at'=>now(),
        ]);
        $company->users()->attach($worker->id,[
            'role'=>'member','status'=>'active',
            'permissions'=>json_encode(['jobs.read','documents.read','documents.write']),
        ]);
        Sanctum::actingAs($worker);
        $this->withHeader('X-Company-Id',(string)$company->id);
        $this->postJson('/api/v1/invoices/'.$id.'/approve',[
            'confirm'=>true,'lock_version'=>1,
        ])->assertForbidden();
        $this->postJson('/api/v1/invoices/'.$id.'/payments',[
            'amount'=>'12.00','method'=>'cash','payment_date'=>'2026-11-05',
            'confirm'=>true,
        ])->assertForbidden();
    }

    public function test_approved_quote_same_company_and_job_is_required(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('M17 Quote Source');
        $quote=DB::table('service_quotes')->insertGetId([
            'company_id'=>$company->id,'client_id'=>$client->id,
            'service_job_id'=>$job,'reference_number'=>'Q-M17-001',
            'client_name'=>$client->full_name,'quote_date'=>'2026-11-05',
            'valid_until'=>'2026-12-05','currency'=>'CHF',
            'status'=>'draft','source_method'=>'manual',
            'revision'=>1,'subtotal_minor'=>25000,'vat_minor'=>2025,
            'total_minor'=>27025,'deposit_minor'=>0,
            'deposit_basis_points'=>0,'created_at'=>now(),'updated_at'=>now(),
        ]);
        $p=$this->fields($job);
        $p['quote_id']=$quote;
        $this->postJson('/api/v1/invoices',$p)->assertUnprocessable();
        DB::table('service_quotes')->where('id',$quote)->update([
            'status'=>'approved','approved_at'=>now(),
        ]);
        $this->postJson('/api/v1/invoices',$p)
            ->assertCreated()->assertJsonPath('data.invoice.quote_id',$quote);
    }

    public function test_standalone_approved_quote_converts_with_additional_work_and_no_job(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('M17 Standalone Quote');
        $quote=DB::table('service_quotes')->insertGetId([
            'company_id'=>$company->id,'client_id'=>$client->id,
            'service_job_id'=>null,'reference_number'=>'Q-STANDALONE',
            'client_name'=>$client->full_name,'client_email'=>$client->email,
            'quote_date'=>'2026-11-05','currency'=>'CHF','status'=>'approved',
            'source_method'=>'manual','approved_at'=>now(),'revision'=>1,
            'vat_basis_points'=>810,'subtotal_minor'=>20000,'vat_minor'=>1620,
            'total_minor'=>21620,'created_at'=>now(),'updated_at'=>now(),
        ]);
        Storage::fake('local');
        $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aA1sAAAAASUVORK5CYII=');
        Storage::disk('local')->put('quotes/source.png',$png);
        DB::table('service_quote_items')->insert([
            'service_quote_id'=>$quote,'position'=>1,'title'=>'Original work',
            'quantity'=>1,'unit_price_minor'=>20000,
            'photo_paths'=>json_encode(['quotes/source.png']),
        ]);
        $fields=$this->fields($job,'standalone-quote-conversion');
        $fields['job_id']=null;
        $fields['quote_id']=$quote;
        $fields['copy_quote_photos']=true;
        $fields['items']=[
            ['description'=>'Original work','quantity'=>1,'unit_price_minor'=>20000],
            ['description'=>'Additional work','quantity'=>1,'unit_price_minor'=>5000],
        ];
        $id=(int)$this->postJson('/api/v1/invoices',$fields)->assertCreated()
            ->assertJsonPath('data.invoice.job_id',null)
            ->assertJsonPath('data.invoice.quote_id',$quote)
            ->assertJsonPath('data.invoice.total_minor',27025)
            ->assertJsonPath('data.invoice.deposit_paid_minor',0)->json('data.invoice.id');
        $this->postJson('/api/v1/invoices',$fields)->assertCreated()
            ->assertJsonPath('data.invoice.id',$id);
        $this->getJson('/api/v1/invoices/'.$id)->assertOk()
            ->assertJsonCount(2,'data.items')->assertJsonCount(1,'data.attachments');
        $this->getJson('/api/v1/invoices')->assertOk()
            ->assertJsonPath('data.records.0.id',$id);
        $this->assertDatabaseHas('service_quotes',['id'=>$quote,'status'=>'approved',
            'service_job_id'=>null,'total_minor'=>21620]);
        $this->assertDatabaseCount('service_invoice_attachments',1);
        // Additional invoice photos must survive alongside copied quotation photos.
        $extra=UploadedFile::fake()->image('extra.jpg',100,100);
        $extraBytes=file_get_contents($extra->getRealPath());
        $extraId=$this->post('/api/v1/invoices/'.$id.'/attachments',['file'=>$extra])
            ->assertCreated()->json('data.id');
        $this->post('/api/v1/invoices/'.$id.'/attachments',['file'=>$extra])
            ->assertCreated()->assertJsonPath('data.id',$extraId);
        $this->assertDatabaseCount('service_invoice_attachments',2);
        $this->getJson('/api/v1/invoices/'.$id)->assertOk()->assertJsonCount(2,'data.attachments');
        $this->assertDatabaseCount('service_invoice_deposit_allocations',0);
        $this->postJson('/api/v1/invoices/'.$id.'/approve',['confirm'=>true,'lock_version'=>1])
            ->assertOk();
        $this->postJson('/api/v1/invoices/'.$id.'/issue',['confirm'=>true])->assertOk();
        $issued=DB::table('service_invoice_issues')->where('service_invoice_id',$id)->first();
        $snapshot=json_decode($issued->snapshot,true);
        $this->assertCount(2,$snapshot['photos']);
        $this->assertContains(hash('sha256',$extraBytes),array_column($snapshot['photos'],'sha256'));
        $this->assertSame(hash('sha256',$png),$snapshot['photos'][0]['sha256']);
        $this->assertSame('Q-STANDALONE',$snapshot['email_context']['quotation']);
        $this->assertSame('Additional work',$snapshot['email_context']['additional_items']);
        $email=$this->getJson('/api/v1/invoices/'.$id.'/email-preview')->assertOk()->json('data');
        $this->assertStringContainsString('Quotation: Q-STANDALONE',$email['message']);
        $this->assertStringContainsString('Additional work: Additional work',$email['message']);
        $this->assertStringContainsString('CHF 270.25',$email['message']);
        $this->assertStringNotContainsString('Job:',$email['message']);
        $this->assertStringNotContainsString('Original work',$email['message']);

        $this->patchJson('/api/v1/invoices/'.$id.'/job',['job_id'=>$job])
            ->assertOk()->assertJsonPath('data.invoice.job_id',$job)
            ->assertJsonPath('data.invoice.total_minor',27025);
        $this->assertDatabaseHas('service_invoice_issues',['id'=>$issued->id,'pdf_sha256'=>$issued->pdf_sha256]);
        $this->assertDatabaseHas('service_quotes',['id'=>$quote,'service_job_id'=>null]);
    }

    public function test_job_sources_include_only_approved_priced_quotes_and_unpriced_work_remains_unpriced(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('M17 Verified Sources');
        $query='/api/v1/jobs/'.$job.'/invoice-sources';
        $this->getJson($query)->assertOk()->assertJsonPath('data.job_id',$job)
            ->assertJsonCount(0,'data.quotes')
            ->assertJsonCount(0,'data.addenda');
        $quote=DB::table('service_quotes')->insertGetId([
            'company_id'=>$company->id,'client_id'=>$client->id,
            'service_job_id'=>$job,'reference_number'=>'Q-M17-SRC',
            'client_name'=>$client->full_name,
            'quote_date'=>'2026-11-05','currency'=>'CHF',
            'status'=>'draft','source_method'=>'manual','revision'=>1,
            'vat_basis_points'=>810,'subtotal_minor'=>20000,'vat_minor'=>1620,
            'total_minor'=>21620,'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('service_quote_items')->insert([
            'service_quote_id'=>$quote,'position'=>1,
            'title'=>'Actual signed work','description'=>'Supply one part',
            'quantity'=>1,'unit_price_minor'=>20000,
        ]);
        $this->getJson($query)->assertJsonCount(0,'data.quotes');
        DB::table('service_quotes')->where('id',$quote)->update([
            'status'=>'approved','approved_at'=>now(),
        ]);
        $this->getJson($query)->assertOk()
            ->assertJsonCount(1,'data.quotes')
            ->assertJsonPath('data.quotes.0.id',$quote)
            ->assertJsonPath('data.quotes.0.items.0.quantity',1)
            ->assertJsonPath('data.quotes.0.items.0.unit_price_minor',20000)
            ->assertJsonPath('data.quotes.0.items.0.priced',true);
    }

    public function test_available_deposit_credit_excludes_already_allocated_and_refunded_money(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('M17 Available Deposits');
        $source='/api/v1/jobs/'.$job.'/invoice-deposits';
        $this->getJson($source)->assertOk()
            ->assertJsonPath('data.available_minor',0);
        $deposit=(int)$this->postJson('/api/v1/deposits',[
            'job_id'=>$job,'client_name'=>'Marie Dubois',
            'amount'=>'120.00','deposit_date'=>'2026-11-05',
            'payment_method'=>'bank_transfer',
        ])->assertCreated()->json('data.deposit.id');
        $this->getJson($source)->assertJsonPath('data.available_minor',0);
        $this->postJson('/api/v1/deposits/'.$deposit.'/receive',[
            'confirm'=>true,'lock_version'=>1,
        ])->assertOk();
        $this->getJson($source)->assertJsonPath('data.available_minor',12000);
        $this->getJson($source)->assertJsonPath('data.deposit_candidates.0.id',$deposit)
            ->assertJsonPath('data.deposit_candidates.0.amount_minor',12000);
        $this->createInvoice($job);
        $this->getJson($source)->assertJsonPath('data.available_minor',0);
    }

    public function test_invoice_allocates_only_whole_deposits_that_fit_and_refunds_remove_credit(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('M17 Exact Deposit');
        $large=(int)$this->postJson('/api/v1/deposits',[
            'job_id'=>$job,'client_name'=>'Marie Dubois',
            'amount'=>'120.00','deposit_date'=>'2026-11-05',
            'payment_method'=>'cash',
        ])->assertCreated()->json('data.deposit.id');
        $small=(int)$this->postJson('/api/v1/deposits',[
            'job_id'=>$job,'client_name'=>'Marie Dubois',
            'amount'=>'20.00','deposit_date'=>'2026-11-05',
            'payment_method'=>'cash',
        ])->assertCreated()->json('data.deposit.id');
        foreach([$large,$small] as $deposit){
            $this->postJson('/api/v1/deposits/'.$deposit.'/receive',[
                'confirm'=>true,'lock_version'=>1,
            ])->assertOk();
        }
        $this->getJson('/api/v1/jobs/'.$job.'/invoice-deposits')
            ->assertOk()->assertJsonPath('data.available_minor',14000)
            ->assertJsonPath('data.deposit_candidates.0.amount_minor',12000)
            ->assertJsonPath('data.deposit_candidates.1.amount_minor',2000);
        $fields=$this->fields($job,'m17-exact-credit-2026');
        $fields['vat_basis_points']=0;
        $fields['items']=[[
            'description'=>'One priced job item','quantity'=>1,
            'unit_price_minor'=>10000,
        ]];
        $id=(int)$this->postJson('/api/v1/invoices',$fields)
            ->assertCreated()
            ->assertJsonPath('data.invoice.total_minor',10000)
            ->assertJsonPath('data.invoice.deposit_paid_minor',2000)
            ->assertJsonPath('data.invoice.amount_due_minor',8000)
            ->json('data.invoice.id');
        $this->assertDatabaseCount('service_invoice_deposit_allocations',1);
        $this->assertDatabaseHas('service_invoice_deposit_allocations',[
            'service_invoice_id'=>$id,'job_deposit_id'=>$small,
            'amount_minor'=>2000,
        ]);
        $this->postJson('/api/v1/deposits/'.$small.'/refund',[
            'confirm'=>true,'lock_version'=>2,
            'reason'=>'The deposit was returned to the customer externally.',
        ])->assertOk();
        $this->getJson('/api/v1/invoices/'.$id)
            ->assertOk()->assertJsonPath('data.invoice.deposit_paid_minor',0)
            ->assertJsonPath('data.invoice.amount_due_minor',10000);
    }

    public function test_admin_manual_invoice_creation_and_approval_reuse_server_ledger(): void
    {
        [$owner,$company,$client,$job]=$this->tenant('M17 Admin Invoice');
        $admin=User::factory()->create(['is_platform_admin'=>true,'is_active'=>true]);
        $this->actingAs($admin);
        $this->get('/admin/invoices/create')->assertOk()
            ->assertSee('Invoice Items')->assertSee('Signed Addenda');
        $payload=array_merge($this->fields($job),[
            'company_id'=>$company->id,'request_key'=>'admin-invoice-20261105',
            'items'=>[
                ['description'=>'Labour','quantity'=>2,'unit_price_minor'=>12500],
                ['description'=>'','quantity'=>1,'unit_price_minor'=>''],
            ],
        ]);
        $this->post('/admin/invoices',$payload)->assertRedirect();
        $this->post('/admin/invoices',$payload)->assertRedirect();
        $id=(int)DB::table('service_invoices')->where('company_id',$company->id)
            ->value('id');
        $this->assertSame(1,DB::table('service_invoices')->count());
        $this->get('/admin/invoices/'.$id.'/edit')->assertOk()
            ->assertSee('Approve Invoice');
        $this->post('/admin/invoices/'.$id.'/approve',[
            'confirm'=>true,'lock_version'=>1,
        ])->assertRedirect();
        $this->post('/admin/invoices/'.$id.'/payments',[
            'confirm'=>true,'amount'=>'50.00','payment_date'=>'2026-11-05',
            'method'=>'cash','request_key'=>'admin-invoice-payment-5000',
        ])->assertRedirect();
        $this->get('/admin/invoices/'.$id.'/edit')->assertOk()
            ->assertSee('Payment History');
        $this->assertDatabaseCount('service_invoice_payments',1);
    }

}
