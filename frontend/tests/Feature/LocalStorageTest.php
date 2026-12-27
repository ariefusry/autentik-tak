<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LocalStorageTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = 'certificates/uji-penyimpanan-lokal.pdf';

    protected function tearDown(): void
    {
        Storage::disk('r2')->delete(self::FILE);
        parent::tearDown();
    }

    public function test_certificates_work_without_r2_and_stay_private(): void
    {
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        Storage::disk('r2')->put(self::FILE, '%PDF-1.4 contoh');
        $this->assertFileExists(storage_path('app/private/r2/' . self::FILE));

        $owner = User::factory()->create();
        $certificate = Certificate::create([
            'user_id' => $owner->id, 'certificate_type' => 'external', 'nama' => 'A', 'penyelenggara' => 'B',
            'nama_kegiatan' => 'C', 'final_score' => 10, 'berkas' => self::FILE,
        ]);

        $url = $this->actingAs($owner)->get("/certificate/{$certificate->id}/file-url")->assertOk()->json('url');
        $this->get($url)->assertOk();
        $this->get('/berkas/' . self::FILE)->assertForbidden();
        $this->get("/certificate/{$certificate->id}/file")->assertOk();
        $this->actingAs(User::factory()->create())->get("/certificate/{$certificate->id}/file")->assertNotFound();
    }
}
