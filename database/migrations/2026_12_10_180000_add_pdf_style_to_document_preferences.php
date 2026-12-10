<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('company_document_preferences',fn(Blueprint $t)=>$t->string('pdf_style',24)->default('default'));
    }
    public function down(): void {
        Schema::table('company_document_preferences',fn(Blueprint $t)=>$t->dropColumn('pdf_style'));
    }
};
