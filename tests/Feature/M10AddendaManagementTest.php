<?php

namespace Tests\Feature;

use App\Models\Addendum;
use App\Models\AddendumSigningRequest;
use App\Models\Client;
use App\Models\Company;
use App\Models\ServiceQuote;
use App\Models\SignatureRequest;
use App\Models\SignedDocumentArtifact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use setasign\Fpdi\Fpdi;
use Tests\TestCase;

final class M10AddendaManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Laravel's shared test cache can retain throttles across isolated
        // RefreshDatabase cases. Keep actual route throttling enabled while
        // ensuring separate tests do not consume one another's limits.
        Cache::flush();
    }

    private function tenant(string $name='Owner Business'): array
    {
        $owner=User::factory()->create(['is_active'=>true,'email_verified_at'=>now()]);
        $company=Company::create(['name'=>$name,'owner_user_id'=>$owner->id,
            'status'=>'active','country_iso_code'=>'CH']);
        $company->users()->attach($owner->id,['role'=>'owner','status'=>'active']);
        $client=Client::create(['company_id'=>$company->id,
            'full_name'=>'Original Customer','source'=>'manual']);
        Sanctum::actingAs($owner);
        $this->withHeader('X-Company-Id',(string)$company->id);
        return [$owner,$company,$client];
    }

    private function signedOriginal(Company $company,Client $client): array
    {
        $pdf=new Fpdi();
        $pdf->AddPage();
        $pdf->SetFont('Helvetica','',12);
        $pdf->Cell(150,10,'Original signed quote - immutable');
        $bytes=$pdf->Output('S');
        $sha=hash('sha256',$bytes);
        $path='signatures/signed/'.$company->id.'/original-'.$sha.'.pdf';
        Storage::disk('local')->put($path,$bytes);
        $quote=ServiceQuote::create([
            'company_id'=>$company->id,'client_id'=>$client->id,
            'reference_number'=>'Q-SIGNED-'.$company->id,
            'client_name'=>'Original Customer',
            'client_email'=>'customer@example.test',
            'quote_date'=>'2026-11-04','currency'=>'CHF',
            'status'=>'sent','revision'=>2,'link_version'=>1,
            'terms'=>'Original approved agreement','subtotal_minor'=>10000,
            'vat_minor'=>810,'total_minor'=>10810,'deposit_minor'=>0,
            'approved_pdf_path'=>'quotes/approved/fake',
            'approved_pdf_sha256'=>str_repeat('1',64),'approved_pdf_revision'=>2,
        ]);
        $signing=SignatureRequest::create([
            'company_id'=>$company->id,'service_quote_id'=>$quote->id,
            'request_uuid'=>(string)\Illuminate\Support\Str::uuid(),
            'document_uuid'=>(string)\Illuminate\Support\Str::uuid(),
            'signer_uuid'=>(string)\Illuminate\Support\Str::uuid(),
            'token_sha256'=>hash('sha256','old-token-'.$company->id),
            'signer_name'=>'Original Customer',
            'signer_email'=>'customer@example.test',
            'approved_revision'=>2,'approved_pdf_sha256'=>str_repeat('1',64),
            'consent_reference'=>str_repeat('2',64),'quote_link_version'=>1,
            'status'=>'signed','mode'=>'remote','expires_at'=>now()->addDays(3),
            'signed_at'=>now(),
        ]);
        $artifact=SignedDocumentArtifact::create([
            'signature_request_id'=>$signing->id,'company_id'=>$company->id,
            'service_quote_id'=>$quote->id,
            'source_pdf_sha256'=>str_repeat('1',64),'source_revision'=>2,
            'signed_pdf_path'=>$path,'signed_pdf_sha256'=>$sha,
            'evidence'=>['mode'=>'remote'],'created_at'=>now(),
        ]);
        return [$artifact,$bytes,$sha];
    }

    private function signaturePng(): string
    {
        // Genuine PNG, as required by the hardened M8 shared composer.
        $width=300;$height=100;$raw='';
        for($y=0;$y<$height;$y++){
            $row="\x00";
            for($x=0;$x<$width;$x++){
                $ink=($x>20 && $x<280 && abs($y-(30+$x/9))<2);
                $row.=$ink?"\x12\x25\x36":"\xFF\xFF\xFF";
            }
            $raw.=$row;
        }
        $chunk=static function(string $type,string $data):string{
            return pack('N',strlen($data)).$type.$data.
                pack('N',crc32($type.$data));
        };
        return "\x89PNG\r\n\x1a\n".
            $chunk('IHDR',pack('NNCCCCC',$width,$height,8,2,0,0,0)).
            $chunk('IDAT',gzcompress($raw,6)).
            $chunk('IEND','');
    }

    private function body(int $id): array
    {
        return [
            'source_signed_artifact_id'=>$id,
            'number'=>'A-2026-0005','title'=>'Roof extension',
            'change_description'=>'Add waterproof tiles without changing the original contract.',
            'effective_date'=>'2026-11-04','additional_work'=>'Extra tiles',
            'quantity'=>3,'unit_price_minor'=>10000,'vat_basis_points'=>810,
        ];
    }

    public function test_real_signed_source_required_and_money_is_server_calculated(): void
    {
        Storage::fake('local');
        [$owner,$company,$client]=$this->tenant();
        $this->postJson('/api/v1/addenda',$this->body(999))->assertNotFound();
        [$artifact,$signed,$hash]=$this->signedOriginal($company,$client);
        $created=$this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertCreated()->assertJsonPath('data.addendum.total_minor',32430)
            ->assertJsonPath('data.addendum.vat_minor',2430)
            ->assertJsonPath('data.addendum.currency','CHF')
            ->assertJsonPath('data.addendum.status','draft');
        $id=$created->json('data.addendum.id');
        $this->assertDatabaseCount('addenda',1);
        $this->assertSame($hash,Addendum::findOrFail($id)->source_pdf_sha256);
        $this->getJson('/api/v1/addenda')->assertOk()
            ->assertJsonPath('data.addenda.0.id',$id);
        $this->getJson('/api/v1/addenda/'.$id.'/history')->assertOk()
            ->assertJsonPath('data.events.0.type','created');
        $this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertStatus(409);
        $this->assertSame($signed,Storage::disk('local')->get($artifact->signed_pdf_path));
    }

    public function test_structured_work_items_use_company_vat_and_preserve_frozen_pdf(): void
    {
        Storage::fake('local');
        [$owner,$company,$client]=$this->tenant();
        [$artifact,$original]=$this->signedOriginal($company,$client);
        \Illuminate\Support\Facades\DB::table('company_document_preferences')->insert([
            'company_id'=>$company->id,'vat_basis_points'=>810,'texts'=>'{}',
        ]);
        $this->getJson('/api/v1/addenda/next-number')->assertOk()
            ->assertJsonPath('data.number','ADD-001')->assertJsonPath('data.provisional',true);
        $photo=base64_encode($this->signaturePng());
        $body=array_diff_key($this->body($artifact->id),array_flip(['additional_work','quantity','unit_price_minor']));
        $body['items']=[
            ['title'=>'Roof tiles','description'=>'Fit two tiles','quantity'=>2,'unit_price_minor'=>10000,'photos'=>[$photo]],
            ['title'=>'Sealant','description'=>'Apply sealant','quantity'=>3,'unit_price_minor'=>5000],
        ];
        $this->postJson('/api/v1/addenda',[...$body,'vat_basis_points'=>0])->assertStatus(422);
        $this->assertDatabaseCount('addenda',0);
        $id=$this->postJson('/api/v1/addenda',$body)->assertCreated()
            ->assertJsonPath('data.addendum.subtotal_minor',35000)
            ->assertJsonPath('data.addendum.vat_minor',2835)
            ->assertJsonPath('data.addendum.total_minor',37835)
            ->assertJsonPath('data.addendum.items.0.photos.0',$photo)
            ->assertJsonPath('data.addendum.items.1.title','Sealant')->json('data.addendum.id');
        $this->getJson('/api/v1/addenda/'.$id)->assertOk()
            ->assertJsonPath('data.addendum.items.1.description','Apply sealant');
        $legacy=array_diff_key($this->body($artifact->id),['source_signed_artifact_id'=>null]);
        $this->patchJson('/api/v1/addenda/'.$id,[...$legacy,'expected_revision'=>1])->assertStatus(409);
        $this->postJson('/api/v1/addenda/'.$id.'/approve',['confirmed'=>true,'expected_revision'=>1])->assertOk();
        $item=Addendum::findOrFail($id);
        $pdf=Storage::disk('local')->get($item->approved_pdf_path);
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s',$pdf,$streams);
        $pageText='';
        foreach ($streams[1] as $stream) {
            $decoded=@gzuncompress($stream);
            if (is_string($decoded)) $pageText.=$decoded;
        }
        $this->assertStringContainsString('Roof tiles',$pageText);
        $this->assertStringContainsString('Sealant',$pageText);
        $this->assertStringContainsString('CHF 378.35',$pageText);
        $this->assertStringContainsString('/Subtype /Image',$pdf);
        $this->assertSame($original,Storage::disk('local')->get($artifact->signed_pdf_path));
    }

    public function test_edit_is_draft_only_revision_guarded_and_approval_freezes_bytes(): void
    {
        Storage::fake('local');
        [$owner,$company,$client]=$this->tenant();
        [$artifact,$signed]=$this->signedOriginal($company,$client);
        $id=$this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertCreated()->json('data.addendum.id');
        $update=$this->body($artifact->id);
        unset($update['source_signed_artifact_id']);
        $update['expected_revision']=1;
        $update['quantity']=2;
        $photo=base64_encode($this->signaturePng());
        $this->patchJson('/api/v1/addenda/'.$id,[...$update,'photos'=>['invalid']])->assertStatus(422);
        $update['photos']=[$photo];
        $this->patchJson('/api/v1/addenda/'.$id,[
            ...$update,'expected_revision'=>2,
        ])->assertStatus(409);
        $this->patchJson('/api/v1/addenda/'.$id,$update)->assertOk()
            ->assertJsonPath('data.addendum.revision',2)
            ->assertJsonPath('data.addendum.total_minor',21620)
            ->assertJsonPath('data.addendum.photos.0',$photo);
        $this->getJson('/api/v1/addenda/'.$id)->assertOk()->assertJsonPath('data.addendum.photos.0',$photo);
        $this->postJson('/api/v1/addenda/'.$id.'/approve',[
            'confirmed'=>true,'expected_revision'=>1,
        ])->assertStatus(409);
        $this->postJson('/api/v1/addenda/'.$id.'/approve',[
            'confirmed'=>true,'expected_revision'=>2,
        ])->assertOk()->assertJsonPath('data.addendum.status','approved');
        $item=Addendum::findOrFail($id);
        $frozen=Storage::disk('local')->get($item->approved_pdf_path);
        $this->assertStringStartsWith('%PDF-',$frozen);
        // Verify the actual PDF page content, not merely the PHP template:
        // same quotation-style document card, table, totals and signature.
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $frozen, $streams);
        $pageText = '';
        foreach ($streams[1] as $stream) {
            $decoded = @gzuncompress($stream);
            if (is_string($decoded)) $pageText .= "\n".$decoded;
        }
        $this->assertStringContainsString('Bill To:', $pageText);
        $this->assertStringContainsString('Description', $pageText);
        $this->assertStringContainsString('Unit Price', $pageText);
        $this->assertStringContainsString('Subtotal', $pageText);
        $this->assertStringContainsString('Total', $pageText);
        $this->assertStringContainsString('Customer Signature', $pageText);
        $this->assertStringContainsString('Attached Photos', $pageText);
        $this->assertStringContainsString('/Subtype /Image', $frozen);
        $this->assertStringContainsString('Original Signed Document', $pageText);
        $this->assertStringContainsString('Original SHA-256', $pageText);
        $this->assertStringContainsString('General Terms', $pageText);
        $this->assertSame(hash('sha256',$frozen),$item->approved_pdf_sha256);
        $this->get('/api/v1/addenda/'.$id.'/pdf')->assertOk()->assertContent($frozen);
        $this->patchJson('/api/v1/addenda/'.$id,$update)->assertStatus(409);
        $this->postJson('/api/v1/addenda/'.$id.'/approve',[
            'confirmed'=>true,'expected_revision'=>2,
        ])->assertStatus(409);
        $this->assertSame($signed,Storage::disk('local')->get($artifact->signed_pdf_path));
        $this->assertDatabaseCount('addendum_revisions',2);
    }

    public function test_cross_tenant_source_and_addendum_requests_are_never_visible(): void
    {
        Storage::fake('local');
        [$one,$company,$client]=$this->tenant();
        [$artifact]=$this->signedOriginal($company,$client);
        $id=$this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertCreated()->json('data.addendum.id');
        [$two,$other]=$this->tenant('Different Company');
        $this->postJson('/api/v1/addenda',$this->body($artifact->id))->assertNotFound();
        $this->getJson('/api/v1/addenda')->assertOk()->assertJsonPath('data.total',0);
        $this->getJson('/api/v1/addenda/'.$id)->assertNotFound();
        $this->patchJson('/api/v1/addenda/'.$id,[
            ...array_diff_key($this->body($artifact->id),['source_signed_artifact_id'=>null]),
            'expected_revision'=>1,
        ])->assertNotFound();
        $this->postJson('/api/v1/addenda/'.$id.'/approve',[
            'confirmed'=>true,'expected_revision'=>1,
        ])->assertNotFound();
        $this->get('/api/v1/addenda/'.$id.'/pdf')->assertNotFound();
    }

    public function test_only_approved_verified_addendum_can_issue_separate_hashed_signature_link(): void
    {
        Storage::fake('local');
        [$owner,$company,$client]=$this->tenant();
        [$artifact]=$this->signedOriginal($company,$client);
        $id=$this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertCreated()->json('data.addendum.id');
        $request=['signer_name'=>'Original Customer',
            'signer_email'=>'customer@example.test','delivery'=>'link'];
        $this->postJson('/api/v1/addenda/'.$id.'/signature-requests',$request)
            ->assertStatus(409);
        $this->postJson('/api/v1/addenda/'.$id.'/approve',[
            'confirmed'=>true,'expected_revision'=>1,
        ])->assertOk();
        $this->postJson('/api/v1/addenda/'.$id.'/signature-requests',[
            ...$request,'signer_email'=>'attacker@example.test',
        ])->assertStatus(422);
        $response=$this->postJson('/api/v1/addenda/'.$id.'/signature-requests',
            $request)->assertCreated()->assertJsonPath('data.delivered',false);
        $url=$response->json('data.secure_link');
        $token=basename(parse_url($url,PHP_URL_PATH));
        $this->assertSame(43,strlen($token));
        $sign=AddendumSigningRequest::firstOrFail();
        $this->assertSame(hash('sha256',$token),$sign->token_sha256);
        $this->assertNotSame($token,$sign->token_sha256);
        $this->postJson('/api/v1/addenda/'.$id.'/signature-requests',
            $request)->assertStatus(409);
        $this->getJson('/api/public/addenda/'.$token)->assertOk()
            ->assertJsonPath('data.addendum.id',$id);
        $this->get('/addendum-sign/'.$token)->assertOk()
            ->assertSee('Addendum Preview')->assertSee('Confirm Signature');
        $this->postJson('/api/v1/addenda/'.$id.'/signature-requests/'.$sign->id.
            '/revoke',[])->assertOk()
            ->assertJsonPath('data.request.status','revoked');
        $this->getJson('/api/public/addenda/'.$token)->assertStatus(410);
    }

    public function test_explicit_email_delivery_replaces_only_an_unsent_link_and_returns_no_token(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Storage::fake('local');
        [$owner,$company,$client]=$this->tenant();
        [$artifact]=$this->signedOriginal($company,$client);
        $id=$this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertCreated()->json('data.addendum.id');
        $this->postJson('/api/v1/addenda/'.$id.'/approve',[
            'confirmed'=>true,'expected_revision'=>1,
        ])->assertOk();
        $request=[
            'signer_name'=>'Original Customer',
            'signer_email'=>'customer@example.test',
            'delivery'=>'link',
        ];
        $old=$this->postJson('/api/v1/addenda/'.$id.'/signature-requests',
            $request)->assertCreated()->json('data.secure_link');
        $oldToken=basename(parse_url($old,PHP_URL_PATH));
        // Do not open this token: viewing it changes status to viewed and
        // must prohibit reissue. We test rotation of an untouched ready link.

        config(['mail.default'=>'smtp']);
        \Illuminate\Support\Facades\Mail::shouldReceive('raw')->once();
        // Changing a link into an email must NEVER silently revoke the old URL.
        $this->postJson('/api/v1/addenda/'.$id.'/signature-requests',[
            ...$request,'delivery'=>'email',
        ])->assertStatus(409);
        $sent=$this->postJson('/api/v1/addenda/'.$id.'/signature-requests',[
            ...$request,'delivery'=>'email','replace_ready_link'=>true,
        ])->assertCreated()
            ->assertJsonPath('data.request.status','sent')
            ->assertJsonPath('data.secure_link',null)
            ->assertJsonPath('data.transport_accepted',true)
            ->assertJsonPath('data.delivered',false);
        $this->assertNotNull($sent->json('data.request.sent_at'));
        $this->assertDatabaseHas('addenda',['id'=>$id,'status'=>'sent']);
        $this->assertDatabaseHas('addendum_signing_requests',[
            'addendum_id'=>$id,'status'=>'revoked',
        ]);
        $this->assertDatabaseHas('addendum_signing_requests',[
            'addendum_id'=>$id,'status'=>'sent',
        ]);
        $this->assertDatabaseHas('addendum_events',[
            'addendum_id'=>$id,'event_type'=>'signature_link_replaced',
        ]);
        $this->assertDatabaseCount('addendum_signing_requests',2);
        $this->get('/api/public/addenda/'.$oldToken)->assertStatus(410);
        $this->postJson('/api/v1/addenda/'.$id.'/signature-requests',[
            ...$request,'delivery'=>'email','replace_ready_link'=>true,
        ])->assertStatus(409);
        $this->assertDatabaseCount('addendum_signing_requests',2);
    }

    public function test_tampered_original_or_approved_bytes_are_never_accepted(): void
    {
        Storage::fake('local');
        [$owner,$company,$client]=$this->tenant();
        [$artifact]=$this->signedOriginal($company,$client);
        $id=$this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertCreated()->json('data.addendum.id');
        Storage::disk('local')->put($artifact->signed_pdf_path,'not-a-PDF');
        $this->postJson('/api/v1/addenda/'.$id.'/approve',[
            'confirmed'=>true,'expected_revision'=>1,
        ])->assertStatus(503);
        $this->assertDatabaseMissing('addenda',['id'=>$id,'status'=>'approved']);
    }
    public function test_public_customer_signs_separate_addendum_once_without_modifying_original(): void
    {
        // All security validations remain active; only the shared, per-IP
        // throttle state is bypassed for deterministic in-process PDF tests.
        // Production routes continue to use their actual 6/min rate limit.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Storage::fake('local');
        [$owner,$company,$client]=$this->tenant();
        [$artifact,$original]=$this->signedOriginal($company,$client);
        $id=$this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertCreated()->json('data.addendum.id');
        $this->postJson('/api/v1/addenda/'.$id.'/approve',[
            'confirmed'=>true,'expected_revision'=>1,
        ])->assertOk();
        $result=$this->postJson('/api/v1/addenda/'.$id.'/signature-requests',[
            'signer_name'=>'Original Customer',
            'signer_email'=>'customer@example.test','delivery'=>'link',
        ])->assertCreated();
        $token=basename(parse_url($result->json('data.secure_link'),PHP_URL_PATH));
        $request=AddendumSigningRequest::firstOrFail();
        $this->getJson('/api/public/addenda/'.$token)->assertOk()
            ->assertJsonPath('data.addendum.status','approved');
        $this->get('/api/public/addenda/'.$token.'/pdf')->assertOk()
            ->assertHeader('Content-Type','application/pdf');
        $payload=[
            'addendumId'=>$id,
            'documentId'=>$request->document_uuid,
            'requestId'=>$request->request_uuid,
            'signerId'=>$request->signer_uuid,
            'documentVersion'=>$request->approved_revision.':'.$request->approved_pdf_sha256,
            'consentReference'=>$request->consent_reference,
            'method'=>'draw',
            'signaturePngBase64'=>base64_encode($this->signaturePng()),
            'consentAccepted'=>true,
        ];
        $this->postJson('/api/public/addenda/'.$token.'/submit',[
            ...$payload,'consentReference'=>str_repeat('0',64),
        ])->assertForbidden();
        $response=$this->postJson('/api/public/addenda/'.$token.'/submit',$payload)
            ->assertCreated()->assertJsonPath('data.status','signed');
        $signed=Addendum::findOrFail($id);
        $this->assertSame('signed',$signed->status);
        $this->assertStringStartsWith('%PDF-',Storage::disk('local')
            ->get($signed->signed_pdf_path));
        $this->assertSame($signed->signed_pdf_sha256,
            hash('sha256',Storage::disk('local')->get($signed->signed_pdf_path)));
        $this->assertSame($original,
            Storage::disk('local')->get($artifact->signed_pdf_path));
        $this->postJson('/api/public/addenda/'.$token.'/submit',$payload)
            ->assertStatus(410);
        $this->getJson('/api/public/addenda/'.$token.'/receipt')->assertOk()
            ->assertJsonPath('data.signed_pdf_sha256',$signed->signed_pdf_sha256);
        $this->get('/api/public/addenda/'.$token.'/signed-pdf')->assertOk()
            ->assertContent(Storage::disk('local')->get($signed->signed_pdf_path));
        $this->getJson('/api/v1/documents?category=addends')->assertOk()
            ->assertJsonPath('data.documents.0.id','addendum-'.$id);
        $this->getJson('/api/v1/documents/addendum-'.$id)->assertOk()
            ->assertJsonPath('data.related.0.id','signed-'.$artifact->id);
    }

    public function test_platform_admin_manages_addenda_without_exposing_public_edit_or_forged_signature(): void
    {
        Storage::fake('local');
        [$owner,$company,$client]=$this->tenant();
        [$artifact]=$this->signedOriginal($company,$client);
        $id=$this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertCreated()->json('data.addendum.id');
        $admin=User::factory()->create([
            'is_active'=>true,'is_platform_admin'=>true,
        ]);
        $this->actingAs($admin);
        $this->get('/admin/addenda')->assertOk()
            ->assertSee('Addenda Management')->assertSee('A-2026-0005');
        $this->get('/admin/addenda/'.$id)->assertOk()
            ->assertSee('Original signed source');
        $this->get('/admin/addenda/'.$id.'/edit')->assertOk()
            ->assertSee('Edit Draft');
        $this->post('/admin/addenda/'.$id.'/approve',[
            'confirmed'=>'1','expected_revision'=>1,
        ])->assertRedirect();
        $this->assertDatabaseHas('addenda',['id'=>$id,'status'=>'approved']);
        $this->get('/admin/addenda/'.$id.'/pdf')->assertOk()
            ->assertHeader('Content-Type','application/pdf');
        $this->get('/admin/addenda/'.$id.'/edit')->assertStatus(409);
        $this->assertDatabaseCount('addendum_signing_requests',0);
    }


    public function test_customer_link_expiration_blocks_preview_and_signature(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Storage::fake('local');
        [$user,$company,$client]=$this->tenant();
        [$artifact]=$this->signedOriginal($company,$client);
        $id=$this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertCreated()->json('data.addendum.id');
        $this->postJson('/api/v1/addenda/'.$id.'/approve',[
            'confirmed'=>true,'expected_revision'=>1,
        ])->assertOk();
        $result=$this->postJson('/api/v1/addenda/'.$id.'/signature-requests',[
            'signer_name'=>'Original Customer','signer_email'=>'customer@example.test',
            'delivery'=>'link','expires_in_days'=>1,
        ])->assertCreated();
        $token=basename(parse_url($result->json('data.secure_link'),PHP_URL_PATH));
        $this->getJson('/api/public/addenda/'.$token)->assertOk();
        \Illuminate\Support\Carbon::setTestNow(now()->addDays(2));
        try {
            $this->getJson('/api/public/addenda/'.$token)->assertStatus(410);
            $this->get('/api/public/addenda/'.$token.'/pdf')->assertStatus(410);
            $this->postJson('/api/public/addenda/'.$token.'/submit',[
                'addendumId'=>$id,
            ])->assertStatus(410);
            $this->assertDatabaseMissing('addenda',['id'=>$id,'status'=>'signed']);
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_failed_mail_submission_revokes_link_and_allows_retry(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Storage::fake('local');
        [$user,$company,$client]=$this->tenant();
        [$artifact]=$this->signedOriginal($company,$client);
        $id=$this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertCreated()->json('data.addendum.id');
        $this->postJson('/api/v1/addenda/'.$id.'/approve',[
            'confirmed'=>true,'expected_revision'=>1,
        ])->assertOk();
        config(['mail.default'=>'smtp']);
        \Illuminate\Support\Facades\Mail::shouldReceive('raw')
            ->once()->andThrow(new \RuntimeException('SMTP unavailable'));
        $this->postJson('/api/v1/addenda/'.$id.'/signature-requests',[
            'signer_name'=>'Original Customer',
            'signer_email'=>'customer@example.test','delivery'=>'email',
        ])->assertStatus(502);
        $this->assertDatabaseHas('addendum_signing_requests',[
            'addendum_id'=>$id,'status'=>'revoked',
        ]);
        $this->assertDatabaseHas('addendum_events',[
            'addendum_id'=>$id,'event_type'=>'signature_delivery_failed',
        ]);
        $this->postJson('/api/v1/addenda/'.$id.'/signature-requests',[
            'signer_name'=>'Original Customer',
            'signer_email'=>'customer@example.test','delivery'=>'link',
        ])->assertCreated()->assertJsonPath('data.delivered',false)
            ->assertJsonPath('data.transport_accepted',false);
    }

    public function test_approved_pdf_tampering_fails_closed_in_all_channels(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Storage::fake('local');
        [$user,$company,$client]=$this->tenant();
        [$artifact]=$this->signedOriginal($company,$client);
        $id=$this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertCreated()->json('data.addendum.id');
        $this->postJson('/api/v1/addenda/'.$id.'/approve',[
            'confirmed'=>true,'expected_revision'=>1,
        ])->assertOk();
        $item=Addendum::findOrFail($id);
        Storage::disk('local')->put($item->approved_pdf_path,'%PDF-1.4 altered %%EOF');
        $this->get('/api/v1/addenda/'.$id.'/pdf')->assertStatus(503);
        $this->get('/api/v1/documents/addendum-'.$id.'/pdf')->assertStatus(503);
        $this->postJson('/api/v1/addenda/'.$id.'/signature-requests',[
            'signer_name'=>'Original Customer',
            'signer_email'=>'customer@example.test','delivery'=>'link',
        ])->assertStatus(503);
        $this->assertDatabaseCount('addendum_signing_requests',0);
    }

    public function test_addendum_attachments_and_versions_are_tenant_owned(): void
    {
        Storage::fake('local');
        [$user,$company,$client]=$this->tenant();
        [$artifact]=$this->signedOriginal($company,$client);
        $id=$this->postJson('/api/v1/addenda',$this->body($artifact->id))
            ->assertCreated()->json('data.addendum.id');
        $this->getJson('/api/v1/documents/addendum-'.$id.'/versions')
            ->assertOk()->assertJsonCount(1,'data.versions');
        $this->getJson('/api/v1/documents/addendum-'.$id.'/history')
            ->assertOk()->assertJsonFragment(['type'=>'created']);
        [$otherUser,$other]=$this->tenant('Second Company');
        $this->getJson('/api/v1/documents/addendum-'.$id.'/versions')->assertNotFound();
        $this->getJson('/api/v1/documents/addendum-'.$id.'/history')->assertNotFound();
        $this->getJson('/api/v1/addenda/'.$id.'/signature-requests')->assertNotFound();
        $this->postJson('/api/v1/addenda/'.$id.'/signature-requests',[
            'signer_name'=>'Original Customer',
            'signer_email'=>'customer@example.test','delivery'=>'link',
        ])->assertNotFound();
    }

}
