<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('user_signature_library', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->longText('encrypted_png');
            $table->boolean('is_default')->default(false);
            $table->index(['user_id', 'is_default']);
        });
        // Copy encrypted bytes without decrypting or touching signed documents.
        DB::table('user_saved_signatures')->orderBy('user_id')->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                DB::table('user_signature_library')->insert([
                    'user_id' => $row->user_id, 'encrypted_png' => $row->encrypted_png,
                    'is_default' => true,
                ]);
            }
        }, 'user_id');
    }

    public function down(): void
    {
        // Refuse a destructive rollback while additional saved signatures exist.
        if (DB::table('user_signature_library')->where('is_default', false)->exists()) {
            throw new RuntimeException('Remove or securely export additional signatures before rolling back.');
        }
        Schema::dropIfExists('user_signature_library');
    }
};
