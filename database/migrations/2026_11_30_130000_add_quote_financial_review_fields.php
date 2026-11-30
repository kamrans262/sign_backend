<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('service_quotes', function (Blueprint $table): void {
            $table->boolean('vat_confirmed')->default(true);
            $table->unsignedBigInteger('deposit_fixed_minor')->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('service_quotes', function (Blueprint $table): void {
            $table->dropColumn(['vat_confirmed', 'deposit_fixed_minor']);
        });
    }
};
