<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('service_invoice_customer_signatures', function(Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->foreignId('service_invoice_id')->constrained('service_invoices')->restrictOnDelete();
            $t->foreignId('service_invoice_issue_id')->unique()->constrained('service_invoice_issues')->restrictOnDelete();
            $t->char('source_sha256',64);
            $t->char('consent_reference',64);
            $t->string('method',16);
            $t->char('signature_sha256',64);
            $t->string('signature_path',512);
            $t->string('signed_pdf_path',512);
            $t->char('signed_pdf_sha256',64);
            $t->unsignedBigInteger('byte_size');
            $t->timestamp('signed_at');
            $t->string('ip_address',45)->nullable();
            $t->string('user_agent',500)->nullable();
            $t->index(['company_id','service_invoice_id'],'invoice_customer_signature_scope');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('service_invoice_customer_signatures');
    }
};
