<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('job_expenses', function (Blueprint $table): void {
            $table->unsignedBigInteger('service_job_id')->nullable()->change();
        });
    }
    public function down(): void
    {
        if (DB::table('job_expenses')->whereNull('service_job_id')->exists()) {
            throw new \RuntimeException('Link all general expenses before reverting this migration.');
        }
        Schema::table('job_expenses', function (Blueprint $table): void {
            $table->unsignedBigInteger('service_job_id')->nullable(false)->change();
        });
    }
};
