<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $table = 'service_invoice_customer_signatures';
        // MySQL may have created the table before rejecting an overly long
        // generated constraint name. Resume that migration without dropping data.
        if (!Schema::hasTable($table)) {
            Schema::create($table, function(Blueprint $t): void {
                $t->id();
                $t->foreignId('company_id');
                $t->foreignId('service_invoice_id');
                $t->foreignId('service_invoice_issue_id');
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
            });
        }
        $indexes = Schema::getIndexes($table);
        $hasUnique = collect($indexes)->contains(fn($i) =>
            $i['unique'] && $i['columns'] === ['service_invoice_issue_id']);
        $hasScope = collect($indexes)->contains(fn($i) =>
            $i['columns'] === ['company_id','service_invoice_id']);
        if (!$hasUnique || !$hasScope) {
            Schema::table($table, function(Blueprint $t) use ($hasUnique,$hasScope): void {
                if (!$hasUnique) $t->unique('service_invoice_issue_id','inv_cust_sig_issue_uq');
                if (!$hasScope) $t->index(['company_id','service_invoice_id'],'inv_cust_sig_scope_idx');
            });
        }
        $keys = Schema::getForeignKeys($table);
        foreach ([
            'company_id'=>['companies','inv_cust_sig_company_fk'],
            'service_invoice_id'=>['service_invoices','inv_cust_sig_invoice_fk'],
            'service_invoice_issue_id'=>['service_invoice_issues','inv_cust_sig_issue_fk'],
        ] as $column=>[$target,$name]) {
            $exists = collect($keys)->contains(fn($key) =>
                $key['columns'] === [$column] && $key['foreign_table'] === $target
                && $key['foreign_columns'] === ['id']);
            if (!$exists) {
                Schema::table($table, function(Blueprint $t) use ($column,$target,$name): void {
                    $t->foreign($column,$name)->references('id')->on($target)->restrictOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_invoice_customer_signatures');
    }
};
