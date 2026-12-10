<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('service_invoices',fn(Blueprint $t)=>$t->json('payment_details')->nullable()); }
    public function down(): void { Schema::table('service_invoices',fn(Blueprint $t)=>$t->dropColumn('payment_details')); }
};
