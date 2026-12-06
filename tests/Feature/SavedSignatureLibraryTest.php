<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SavedSignatureLibraryTest extends TestCase
{
    use RefreshDatabase;

    private function png(int $ink): string
    {
        $chunk = static fn ($name, $data) => pack('N', strlen($data)).$name.$data.pack('N', crc32($name.$data));
        $pixels = str_repeat("\x00".str_repeat(chr($ink)."\x20\x30", 12), 12);
        return base64_encode("\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC',12,12,8,2,0,0,0)).
            $chunk('IDAT', gzcompress($pixels)).$chunk('IEND',''));
    }

    public function test_member_library_default_and_isolation(): void
    {
        $a = User::factory()->create(['is_active'=>true]);
        $b = User::factory()->create(['is_active'=>true]);
        Sanctum::actingAs($a);
        $first = $this->postJson('/api/v1/me/signatures', ['png'=>$this->png(10)])
            ->assertOk()->assertJsonPath('data.signatures.0.is_default',true)->json('data.signatures.0.id');
        $second = $this->postJson('/api/v1/me/signatures', ['png'=>$this->png(80)])
            ->assertOk()->assertJsonCount(2,'data.signatures')->assertJsonPath('data.signatures.1.is_default',false)
            ->json('data.signatures.1.id');
        $this->patchJson("/api/v1/me/signatures/$second/default")->assertOk()
            ->assertJsonPath('data.signatures.0.id',$second);
        $this->getJson('/api/v1/me/saved-signature')->assertOk()->assertJsonPath('data.png',$this->png(80));
        $this->assertNotSame($this->png(80), DB::table('user_signature_library')->where('id',$second)->value('encrypted_png'));
        Sanctum::actingAs($b);
        $this->getJson('/api/v1/me/signatures')->assertOk()->assertJsonCount(0,'data.signatures');
        $this->patchJson("/api/v1/me/signatures/$second/default")->assertNotFound();
        $this->deleteJson("/api/v1/me/signatures/$second")->assertNotFound();
        Sanctum::actingAs($a);
        $this->deleteJson("/api/v1/me/signatures/$second")->assertOk()
            ->assertJsonPath('data.signatures.0.id',$first)->assertJsonPath('data.signatures.0.is_default',true);
        $this->getJson('/api/v1/me/saved-signature')->assertOk()->assertJsonPath('data.png',$this->png(10));
        $this->deleteJson("/api/v1/me/signatures/$first")->assertOk()->assertJsonCount(0,'data.signatures');
        $this->getJson('/api/v1/me/saved-signature')->assertOk()->assertJsonPath('data.png',null);
    }
}
