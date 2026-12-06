<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('company_document_preferences', function (Blueprint $table) {
            $table->foreignId('company_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('vat_basis_points')->nullable();
            $table->json('texts')->nullable();
        });
        Schema::create('user_saved_signatures', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->longText('encrypted_png');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_saved_signatures');
        Schema::dropIfExists('company_document_preferences');
    }
};
