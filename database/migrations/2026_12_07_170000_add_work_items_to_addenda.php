<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('addenda', fn (Blueprint $table) => $table->longText('work_items')->nullable());
    }
    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('addenda')->whereNotNull('work_items')->exists()) {
            throw new \RuntimeException('Cannot drop structured addendum work items.');
        }
        Schema::table('addenda', fn (Blueprint $table) => $table->dropColumn('work_items'));
    }
};
