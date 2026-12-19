<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->mediumText('logo_data')->nullable();
        });
        foreach (['service_quotes', 'service_invoices'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('logo_mode', 16)->nullable();
                $table->mediumText('document_logo')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['service_quotes', 'service_invoices'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['logo_mode','document_logo']));
        }
        Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('logo_data'));
    }
};
