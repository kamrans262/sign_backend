<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('client_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['company_id', 'client_id', 'id']);
        });
        foreach (['service_quotes','service_invoices'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->text('special_instructions')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['service_quotes','service_invoices'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('special_instructions');
            });
        }
        Schema::dropIfExists('client_notes');
    }
};
