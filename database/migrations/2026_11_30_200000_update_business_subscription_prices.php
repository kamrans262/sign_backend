<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (['monthly' => 1900, 'yearly' => 22000] as $period => $amount) {
                $plan = DB::table('m23_plans')->where('code', 'business')
                    ->where('period', $period)->lockForUpdate()->first();
                if (!$plan || (int) $plan->amount_minor === $amount) continue;
                if ($plan->currency !== 'CHF') {
                    throw new \RuntimeException('Business subscription currency must be CHF.');
                }

                // Stripe recurring prices are immutable. Keep any linked price
                // and referenced plan intact for existing subscriptions and Checkout.
                $referenced = $plan->stripe_price_id !== null
                    || DB::table('m23_company_subscriptions')->where('plan_id', $plan->id)->exists()
                    || DB::table('m23_checkout_intents')->where('plan_id', $plan->id)->exists();
                $now = now();
                if ($referenced) {
                    $legacyCode = 'business-legacy-'.$plan->id;
                    DB::table('m23_plans')->where('id', $plan->id)->update([
                        'code' => $legacyCode, 'status' => 'archived',
                        'revision' => (int) $plan->revision + 1, 'updated_at' => $now,
                        'updated_by_user_id' => null,
                    ]);
                    $this->snapshot((int) $plan->id, $now);
                    $id = DB::table('m23_plans')->insertGetId([
                        'code' => 'business', 'name' => $plan->name,
                        'period' => $period, 'currency' => $plan->currency,
                        'amount_minor' => $amount, 'description' => $plan->description,
                        'features' => $plan->features, 'document_limit' => $plan->document_limit,
                        'stripe_price_id' => null, 'status' => $plan->status,
                        'revision' => 1, 'updated_by_user_id' => null,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $this->snapshot($id, $now);
                } else {
                    DB::table('m23_plans')->where('id', $plan->id)->update([
                        'amount_minor' => $amount, 'revision' => (int) $plan->revision + 1,
                        'updated_by_user_id' => null, 'updated_at' => $now,
                    ]);
                    $this->snapshot((int) $plan->id, $now);
                }
            }
        }, 3);
    }

    private function snapshot(int $id, $now): void
    {
        $row = DB::table('m23_plans')->where('id', $id)->firstOrFail();
        DB::table('m23_plan_revisions')->insert([
            'plan_id' => $id, 'revision' => (int) $row->revision,
            'status' => $row->status, 'snapshot' => json_encode($row, JSON_THROW_ON_ERROR),
            'changed_by_user_id' => null, 'created_at' => $now,
        ]);
    }

    public function down(): void
    {
        // Do not reverse approved pricing or remove historical subscriber records.
    }
};
