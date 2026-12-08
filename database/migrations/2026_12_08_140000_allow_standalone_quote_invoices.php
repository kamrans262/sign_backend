<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_invoices', function (Blueprint $table): void {
            $table->unsignedBigInteger('service_job_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('service_invoices')->whereNull('service_job_id')->exists()) {
            throw new \RuntimeException('Cannot remove standalone invoice support while standalone invoices exist.');
        }
        Schema::table('service_invoices', function (Blueprint $table): void {
            $table->unsignedBigInteger('service_job_id')->nullable(false)->change();
        });
    }
};
