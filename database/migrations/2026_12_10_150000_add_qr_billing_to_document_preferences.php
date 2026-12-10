<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('company_document_preferences',fn(Blueprint $t)=>$t->json('qr_billing')->nullable());
    }
    public function down(): void {
        Schema::table('company_document_preferences',fn(Blueprint $t)=>$t->dropColumn('qr_billing'));
    }
};
