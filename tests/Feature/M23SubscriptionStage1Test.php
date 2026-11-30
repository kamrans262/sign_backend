<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\M23BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class M23SubscriptionStage1Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Exercise data/authorization behavior without prior tests' rate-cache.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function actor(bool $admin=false): User
    {
        $u=User::factory()->create([
            'is_active'=>true,'is_platform_admin'=>$admin,
            'email_verified_at'=>now(),
        ]);
        Sanctum::actingAs($u);
        return $u;
    }

    private function company(User $u,string $name='Stage 1 Company'): Company
    {
        $c=Company::create([
            'owner_user_id'=>$u->id,'name'=>$name,'country_iso_code'=>'CH',
            'status'=>'active',
        ]);
        $c->users()->attach($u->id,['role'=>'owner','status'=>'active']);
        $this->withHeader('X-Company-Id',(string)$c->id);
        return $c;
    }

    public function test_free_document_default_and_disabled_billing_never_fabricate_paid_state(): void
    {
        $owner=$this->actor();
        $c=$this->company($owner);
        $this->getJson('/api/v1/billing/overview')->assertOk()
            ->assertJsonPath('data.company_id',$c->id)
            ->assertJsonPath('data.status','free')
            ->assertJsonPath('data.allowance.limit',3)
            ->assertJsonPath('data.allowance.remaining',3)
            ->assertJsonPath('data.allowance.enforcement_enabled',false)
            ->assertJsonPath('data.can_checkout',false)
            ->assertJsonPath('data.demo_only',false)
            ->assertJsonPath('data.price_label',null);
        $this->getJson('/api/v1/billing/plans')->assertOk()
            ->assertJsonCount(2,'data.plans')
            ->assertJsonPath('data.plans.0.code','business')
            ->assertJsonPath('data.plans.0.period','monthly')
            ->assertJsonPath('data.plans.0.price_label','CHF 29.00 / month')
            ->assertJsonPath('data.plans.0.can_checkout',false)
            ->assertJsonPath('data.plans.1.period','yearly')
            ->assertJsonPath('data.plans.1.price_label','CHF 290.00 / year')
            ->assertJsonPath('data.plans.1.can_checkout',false);
        $this->getJson('/api/v1/billing/history')->assertOk()
            ->assertJsonCount(0,'data.invoices');
        $this->postJson('/api/v1/billing/checkout',[
            'plan_id'=>999,
            'request_id'=>'11111111-1111-4111-8111-111111111111',
        ])->assertStatus(503);
        $this->assertDatabaseCount('m23_company_subscriptions',0);
    }


    public function test_published_business_plans_are_editable_in_admin_before_subscribers_and_do_not_charge(): void
    {
        $admin=$this->actor(true);
        $month=DB::table('m23_plans')->where('code','business')
            ->where('period','monthly')->firstOrFail();
        $year=DB::table('m23_plans')->where('code','business')
            ->where('period','yearly')->firstOrFail();
        $this->assertSame(1900,(int)$month->amount_minor);
        $this->assertSame(22000,(int)$year->amount_minor);
        $this->assertSame('published',$month->status);
        $this->assertSame('published',$year->status);
        $this->assertNull($month->document_limit);
        $this->assertNull($year->stripe_price_id);
        $this->assertSame(12,count(json_decode($month->features,true)));
        $this->assertSame(1,DB::table('m23_plan_revisions')
            ->where('plan_id',$month->id)->count());

        $this->actingAs($admin)->patch('/admin/billing/plans/'.$month->id,[
            'code'=>'business','name'=>'Business','period'=>'monthly',
            'currency'=>'CHF','price_chf'=>'34.00',
            'description'=>'Pricing revised after client review',
            'features'=>['unlimitedProjects','quotes','invoices','expenses'],
            'document_limit'=>120,
        ])->assertRedirect();
        $updated=DB::table('m23_plans')->where('id',$month->id)->firstOrFail();
        $this->assertSame(3400,(int)$updated->amount_minor);
        $this->assertSame('published',$updated->status);
        $this->assertSame(2,(int)$updated->revision);
        $this->assertSame(2,DB::table('m23_plan_revisions')
            ->where('plan_id',$month->id)->count());
        $this->assertSame(22000,(int)DB::table('m23_plans')
            ->where('id',$year->id)->value('amount_minor'));
        $this->assertDatabaseCount('m23_company_subscriptions',0);
    }

    public function test_price_update_preserves_existing_stripe_mapping_and_configured_features(): void
    {
        $old = DB::table('m23_plans')->where('code','business')->where('period','monthly')->firstOrFail();
        $features = json_encode(['quotes','invoices'], JSON_THROW_ON_ERROR);
        DB::table('m23_plans')->where('id',$old->id)->update([
            'amount_minor'=>2900, 'stripe_price_id'=>'price_OldBusinessMonth',
            'features'=>$features, 'document_limit'=>120,
        ]);
        $migration = require database_path('migrations/2026_11_30_200000_update_business_subscription_prices.php');
        $migration->up();
        $migration->up();
        $archived = DB::table('m23_plans')->where('id',$old->id)->firstOrFail();
        $new = DB::table('m23_plans')->where('code','business')->where('period','monthly')->firstOrFail();
        $this->assertSame('archived',$archived->status);
        $this->assertSame(2900,(int)$archived->amount_minor);
        $this->assertSame('price_OldBusinessMonth',$archived->stripe_price_id);
        $this->assertSame(1900,(int)$new->amount_minor);
        $this->assertSame('published',$new->status);
        $this->assertNull($new->stripe_price_id);
        $this->assertSame(['quotes','invoices'],json_decode($new->features,true));
        $this->assertSame(120,(int)$new->document_limit);
        $this->assertSame(2,DB::table('m23_plans')->where('status','published')->count());
        $this->assertSame(3,DB::table('m23_plans')->count());
    }

    public function test_company_scope_never_uses_client_supplied_tenant_ids(): void
    {
        $owner=$this->actor();
        $a=$this->company($owner,'First Tenant');
        $b=$this->company($owner,'Second Tenant');
        app(M23BillingService::class)->recordIssue($a->id,'quote',11,$owner->id);
        $this->withHeader('X-Company-Id',(string)$a->id);
        $this->getJson('/api/v1/billing/usage')->assertOk()
            ->assertJsonPath('data.allowance.used',1);
        $this->withHeader('X-Company-Id',(string)$b->id);
        $this->getJson('/api/v1/billing/usage')->assertOk()
            ->assertJsonPath('data.allowance.used',0);
        $outsider=$this->actor();
        $this->withHeader('X-Company-Id',(string)$a->id);
        $this->getJson('/api/v1/billing/overview')->assertForbidden();
        $this->getJson('/api/v1/billing/plans')->assertForbidden();
        $this->withHeader('X-Company-Id','999999999');
        $this->getJson('/api/v1/billing/history')->assertForbidden();
        $this->assertNotEquals($owner->id,$outsider->id);
    }

    public function test_ledger_is_idempotent_and_quota_enforcement_is_default_off(): void
    {
        $owner=$this->actor();
        $company=$this->company($owner);
        $billing=app(M23BillingService::class);
        foreach(range(1,5)as $id){
            $billing->recordIssue($company->id,'quote',$id,$owner->id);
        }
        $billing->recordIssue($company->id,'quote',5,$owner->id);
        $this->assertDatabaseCount('m23_document_usage',5);
        $this->getJson('/api/v1/billing/eligibility')->assertOk()
            ->assertJsonPath('data.used',5)
            ->assertJsonPath('data.remaining',0)
            ->assertJsonPath('data.eligible',true);
        DB::table('m23_billing_settings')->where('id',1)
            ->update(['enforcement_enabled'=>true]);
        // This explicit test-only change is not accessible through M23 Admin.
        try {
            $billing->recordIssue($company->id,'report',900,$owner->id);
            $this->fail('The fourth paid-gated unique issuance must be denied.');
        } catch(HttpResponseException $e) {
            $this->assertSame(402,$e->getResponse()->getStatusCode());
        }
        $billing->recordIssue($company->id,'quote',5,$owner->id);
        $this->assertDatabaseCount('m23_document_usage',5);
        $this->assertDatabaseMissing('m23_document_usage',[
            'company_id'=>$company->id,'source_type'=>'report','source_id'=>900,
        ]);
    }

    public function test_addenda_acceptances_and_note_conversions_count_once(): void
    {
        $owner=$this->actor();
        $company=$this->company($owner);
        $billing=app(M23BillingService::class);
        foreach (['addendum','work_acceptance','note_document','managed_upload'] as $type) {
            $billing->recordIssue($company->id,$type,101,$owner->id);
            $billing->recordIssue($company->id,$type,101,$owner->id);
        }
        $this->assertDatabaseCount('m23_document_usage',4);
        $this->getJson('/api/v1/billing/usage')->assertOk()
            ->assertJsonPath('data.allowance.used',4)
            ->assertJsonPath('data.allowance.remaining',0);
        $this->getJson('/api/v1/billing/eligibility')->assertOk()
            ->assertJsonPath('data.enforcement_enabled',false)
            ->assertJsonPath('data.eligible',true);
    }

    public function test_admin_plan_publication_and_no_unverified_paid_access(): void
    {
        $owner=$this->actor();
        $company=$this->company($owner);
        $admin=$this->actor(true);
        $this->actingAs($admin)->get('/admin/billing')->assertOk()
            ->assertSee('Subscriptions & Billing');
        $this->actingAs($admin)->post('/admin/billing/plans',[
            'code'=>'client_review', 'name'=>'Client Review', 'period'=>'monthly',
            'currency'=>'CHF', 'amount_minor'=>2000,
            'description'=>'Business essentials',
            'features'=>['invoices','eSignature'],
        ])->assertRedirect();
        $plan=DB::table('m23_plans')->where('code','client_review')->firstOrFail();
        $this->assertSame('draft',$plan->status);
        $this->assertDatabaseHas('m23_plan_revisions',[
            'plan_id'=>$plan->id,'revision'=>1,'status'=>'draft',
        ]);
        $this->withHeader('X-Company-Id',(string)$company->id);
        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/billing/plans')->assertJsonCount(2,'data.plans');
        $this->actingAs($admin)->post('/admin/billing/plans/'.$plan->id.'/status',[
            'status'=>'published',
        ])->assertRedirect();
        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/billing/plans')->assertOk()
            ->assertJsonCount(3,'data.plans')
            ->assertJsonPath('data.plans.2.price_label','CHF 20.00 / month')
            ->assertJsonPath('data.plans.2.can_checkout',false);
        $this->assertDatabaseHas('m23_plan_revisions',[
            'plan_id'=>$plan->id,'revision'=>2,'status'=>'published',
        ]);
        $this->assertSame(2,DB::table('m23_plan_revisions')
            ->where('plan_id',$plan->id)->count());
        $this->getJson('/api/v1/billing/overview')->assertJsonPath('data.status','free');
    }

    public function test_grants_require_admin_reason_expiry_and_are_not_stripe_payments(): void
    {
        $owner=$this->actor();
        $company=$this->company($owner);
        $this->post('/admin/billing/grants',[
            'company_id'=>$company->id,'label'=>'Free forever',
            'reason'=>'not a platform admin','expires_at'=>now()->addDays(3),
        ])->assertForbidden();
        $admin=$this->actor(true);
        $this->actingAs($admin)->post('/admin/billing/grants',[
            'company_id'=>$company->id,'label'=>'QA access',
            'reason'=>'Verified temporary support review',
            'expires_at'=>now()->addDays(7)->toDateTimeString(),
        ])->assertRedirect();
        $grant=DB::table('m23_subscription_grants')->first();
        $this->assertNotNull($grant);
        $this->assertDatabaseCount('m23_company_subscriptions',0);
        $this->withHeader('X-Company-Id',(string)$company->id);
        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/billing/overview')
            ->assertJsonPath('data.status','granted')
            ->assertJsonPath('data.allowance.has_active_grant',true);
        $this->actingAs($admin)->post('/admin/billing/grants/'.$grant->id.'/revoke')
            ->assertRedirect();
        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/billing/overview')
            ->assertJsonPath('data.allowance.has_active_grant',false)
            ->assertJsonPath('data.status','free');
    }

    public function test_each_account_gets_three_free_creations_and_approval_does_not_count_twice(): void
    {
        $owner=$this->actor();
        $company=$this->company($owner);
        $member=User::factory()->create([
            'is_active'=>true,'email_verified_at'=>now(),
        ]);
        $company->users()->attach($member->id,[
            'role'=>'member','status'=>'active',
            'permissions'=>json_encode(['documents.write','documents.read']),
        ]);
        $billing=app(M23BillingService::class);
        foreach(range(1,3) as $n){
            $billing->recordCreate($company->id,'general_document',$n,$owner->id);
        }
        // An approval and PDF retry must not consume an extra free creation.
        $billing->recordIssue($company->id,'general_document',1,$member->id);
        $this->assertSame(3,$billing->allowance($company->id,$owner->id)['used']);
        $this->assertSame(0,$billing->allowance($company->id,$member->id)['used']);
        $this->assertDatabaseCount('m23_document_usage',3);

        $this->withHeader('X-Company-Id',(string)$company->id);
        $this->getJson('/api/v1/billing/overview')
            ->assertJsonPath('data.allowance.scope','account')
            ->assertJsonPath('data.allowance.remaining',0);

        // Enforcement starts only in this isolated test, not in production.
        DB::table('m23_billing_settings')->where('id',1)
            ->update(['enforcement_enabled'=>true]);
        try {
            $billing->recordCreate($company->id,'invoice',10,$owner->id);
            $this->fail('Owner fourth creation must be refused.');
        } catch(HttpResponseException $e) {
            $this->assertSame(402,$e->getResponse()->getStatusCode());
        }
        foreach(range(1,3) as $n){
            $billing->recordCreate($company->id,'report',100+$n,$member->id);
        }
        $this->assertSame(3,$billing->allowance($company->id,$member->id)['used']);
        $this->assertSame(3,$billing->allowance($company->id,$owner->id)['used']);
        Sanctum::actingAs($member);
        $this->getJson('/api/v1/billing/overview')
            ->assertJsonPath('data.allowance.used',3)
            ->assertJsonPath('data.allowance.remaining',0);
        $this->assertDatabaseCount('m23_document_usage',6);
        $this->assertDatabaseMissing('m23_document_usage',[
            'company_id'=>$company->id,'source_type'=>'invoice','source_id'=>10,
        ]);
    }

    public function test_configured_paid_document_quota_uses_current_verified_period_and_rejects_overage(): void
    {
        $owner=$this->actor();
        $company=$this->company($owner);
        $plan=DB::table('m23_plans')->insertGetId([
            'code'=>'metered','name'=>'Metered Plan','period'=>'monthly',
            'currency'=>'CHF','amount_minor'=>1500,
            'features'=>json_encode(['invoices']),
            'document_limit'=>2,'status'=>'published',
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('m23_company_subscriptions')->insert([
            'company_id'=>$company->id,'plan_id'=>$plan,
            'status'=>'active','stripe_customer_id'=>'cus_m23_fixture',
            'stripe_subscription_id'=>'sub_m23_fixture',
            'provider_synced_at'=>now()->subMinutes(5),
            'period_starts_at'=>now()->subDay(),
            'period_ends_at'=>now()->addDays(29),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('m23_document_usage')->insert([
            'company_id'=>$company->id,'source_type'=>'quote','source_id'=>901,
            'issue_event'=>'first_issuance','actor_user_id'=>$owner->id,
            'quota_account_user_id'=>$owner->id,
            'issued_at'=>now()->subMonths(2),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $billing=app(M23BillingService::class);
        DB::table('m23_billing_settings')->where('id',1)
            ->update(['enforcement_enabled'=>true]);
        $this->assertTrue($billing->hasVerifiedPlan($billing->subscription($company->id)));
        $billing->recordIssue($company->id,'invoice',10,$owner->id);
        $billing->recordIssue($company->id,'report',11,$owner->id);
        $policy=$billing->allowance($company->id);
        $this->assertSame(3,$policy['used']); // One older free document.
        $this->assertSame(2,$policy['paid_period_limit']);
        $this->assertSame(2,$policy['paid_period_used']);
        $this->assertSame(0,$policy['paid_period_remaining']);
        $this->assertTrue($policy['paid_plan_quota_exhausted']);
        $this->assertTrue($policy['subscription_required']);
        try {
            $billing->recordIssue($company->id,'general_document',12,$owner->id);
            $this->fail('The paid quota must apply to every unique document source.');
        } catch(HttpResponseException $e) {
            $this->assertSame(402,$e->getResponse()->getStatusCode());
        }
        // Retrying a previously counted PDF issuance is always idempotent.
        $billing->recordIssue($company->id,'invoice',10,$owner->id);
        $this->assertDatabaseCount('m23_document_usage',3);

        // A subscription whose provider verification expires must not grant access.
        DB::table('m23_company_subscriptions')->where('company_id',$company->id)
            ->update(['provider_synced_at'=>null]);
        $this->assertFalse($billing->allowance($company->id)['has_verified_subscription']);
    }

    public function test_non_admin_cannot_manage_settings_and_settings_never_enable_live_billing(): void
    {
        $owner=$this->actor();
        $this->company($owner);
        $this->post('/admin/billing/settings',[
            'free_document_limit'=>1,'currency'=>'CHF',
        ])->assertForbidden();
        $admin=$this->actor(true);
        $this->actingAs($admin)->post('/admin/billing/settings',[
            'free_document_limit'=>4,'currency'=>'CHF','trial_days'=>null,
        ])->assertRedirect();
        $this->assertDatabaseHas('m23_billing_settings',[
            'id'=>1,'free_document_limit'=>4,
            'enforcement_enabled'=>false,'stripe_enabled'=>false,
        ]);
        $this->actingAs($admin)->get('/admin/billing/plans/create')->assertOk();
    }
}
