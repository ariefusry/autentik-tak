<?php

namespace Tests\Feature;

use App\Jobs\VerifyCertificateJob;
use App\Models\Certificate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VerdictTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'services.fastapi.url' => 'http://fastapi']);
        Storage::fake('r2');
        Storage::disk('r2')->put('a.pdf', 'x');
        $this->user = User::factory()->create();
    }

    private function certificate(array $changes = []): Certificate
    {
        return Certificate::create($changes + [
            'user_id' => $this->user->id,
            'certificate_type' => 'external',
            'nama' => 'Budi Santoso',
            'penyelenggara' => 'Laboratorium Contoh',
            'nama_kegiatan' => 'Webinar Contoh',
            'tanggal_mulai' => '2022-10-23',
            'tanggal_selesai' => '2022-10-23',
            'berkas' => 'a.pdf',
            'final_score' => -1,
        ]);
    }

    private function runJob(Certificate $certificate, array $response): Certificate
    {
        Http::fake(['*' => Http::response($response)]);
        (new VerifyCertificateJob($certificate->id))->handle();

        return $certificate->fresh();
    }

    public static function verdicts(): array
    {
        return [
            ['asli', 'verified', 'Asli', true],
            ['palsu', 'not_verified', 'Palsu', false],
            ['tidak_pasti', 'suspicious', 'Tidak bisa dipastikan', false],
        ];
    }

    #[DataProvider('verdicts')]
    public function test_verdict_decides_the_status_and_reasons_are_shown(string $verdict, string $status, string $label, bool $verified): void
    {
        // Full text match in every case: the score must not matter
        $certificate = $this->runJob($this->certificate(), [
            'verdict' => $verdict,
            'match_scores' => ['name' => 100, 'event_name' => 100],
            'checks' => [['key' => 'event_evidence', 'status' => 'unclear', 'code' => 'evidence_not_found']],
        ]);

        $this->assertSame($status, $certificate->overall_status);
        $this->assertSame($verified, $certificate->is_verified);

        $this->actingAs($this->user)->get("/certificate/result/{$certificate->id}")
            ->assertOk()
            ->assertSee($label)
            ->assertSee('Tidak ada halaman web yang memuat nama kegiatan');
        $this->actingAs($this->user)->get('/history')->assertOk()->assertSee($label);
        $this->actingAs($this->user)->postJson('/api/certificates/check-status', ['ids' => [$certificate->id]])
            ->assertJson(['statuses' => [$certificate->id => $status]]);
    }

    public function test_response_without_verdict_is_rejected(): void
    {
        $certificate = $this->certificate();

        try {
            $this->runJob($certificate, ['final_score' => 100]);
            $this->fail('The job accepted a response without a verdict');
        } catch (\RuntimeException) {
            $this->assertSame('pending', $certificate->fresh()->overall_status);
        }
    }

    public function test_old_high_score_without_verdict_is_not_authentic(): void
    {
        $certificate = $this->certificate(['final_score' => 95, 'is_verified' => true]);

        $this->assertSame('suspicious', $certificate->overall_status);
        $this->actingAs($this->user)->get("/certificate/result/{$certificate->id}")
            ->assertOk()->assertSee('diproses dengan aturan lama');
    }

    public function test_admin_can_view_but_not_change_a_verdict(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $certificate = $this->certificate(['final_score' => 60, 'verdict' => 'tidak_pasti']);

        $this->actingAs($admin)->postJson("/admin/certificate/{$certificate->id}/update-status", ['new_status' => 'verified'])
            ->assertNotFound();
        $this->assertSame('tidak_pasti', $certificate->fresh()->verdict);
        $this->actingAs($admin)->get("/admin/certificate/{$certificate->id}/result")
            ->assertOk()->assertDontSee('adminStatusPanel');
        $this->actingAs($admin)->get('/admin/history')->assertOk()->assertSee('Tidak bisa dipastikan');
    }

    public function test_pending_result_is_not_shown_as_forged(): void
    {
        $certificate = $this->certificate();

        $this->actingAs($this->user)->get("/certificate/result/{$certificate->id}")
            ->assertOk()->assertSee('Dalam Proses Verifikasi')->assertDontSee('Palsu');
    }

    public function test_percentage_counts_every_check_and_not_only_text(): void
    {
        $certificate = $this->certificate(['final_score' => 100, 'verdict' => 'tidak_pasti']);
        $this->assertNull($certificate->checks_passed);
        $status = ['name' => 'pass', 'event_name' => 'pass', 'date' => 'pass', 'event_evidence' => 'unclear', 'tamper' => 'skipped', 'number' => 'info'];
        $certificate->analysisResults()->create([
            'checks' => array_map(fn ($key) => ['key' => $key, 'status' => $status[$key], 'code' => 'text_match'], array_keys($status)),
            'match_scores' => ['name' => 100], 'analysis_version' => 'v2.0',
        ]);

        $this->assertSame([3, 4, 75], $certificate->checks_passed);
        $this->actingAs($this->user)->get("/certificate/result/{$certificate->id}")->assertOk()->assertSee('75%')->assertSee('3 dari 4 pemeriksaan');
        $this->get('/history')->assertOk()->assertSee('Pemeriksaan yang lolos: 75%');
    }

    public static function unclearChecks(): array
    {
        $clean = 'Tidak ada kejanggalan yang ditemukan';
        $look = 'Ada yang perlu diperiksa';

        return [
            'no web proof' => [['event_evidence', 'unclear', 'evidence_not_found'], $clean],
            'name on a plain picture' => [['tamper', 'unclear', 'tamper_plain_image'], $clean],
            'covered name' => [['tamper', 'unclear', 'tamper_suspect'], $look],
            'other name' => [['name', 'fail', 'text_mismatch'], $look],
            'changed score' => [['official', 'unclear', 'official_detail_mismatch'], $look],
            'unreadable file' => [['name', 'unclear', 'ocr_empty'], $look],
        ];
    }

    #[DataProvider('unclearChecks')]
    public function test_unclear_result_says_whether_something_looks_wrong(array $check, string $note): void
    {
        $checks = array_map(fn ($c) => array_combine(['key', 'status', 'code'], $c), [['date', 'pass', 'date_match'], ['nim', 'skipped', 'nim_not_found'], $check]);
        $certificate = $this->certificate(['final_score' => 90, 'verdict' => 'tidak_pasti']);
        $certificate->analysisResults()->create(['checks' => $checks, 'analysis_version' => 'v2.0']);

        foreach (["/certificate/result/{$certificate->id}", '/history'] as $page) {
            $this->actingAs($this->user)->get($page)->assertOk()->assertSee('Tidak bisa dipastikan')->assertSee($note);
        }
        $certificate->update(['verdict' => 'asli']);
        $this->assertNull($certificate->fresh()->unclear_note);
    }

    public function test_external_form_offers_a_single_date(): void
    {
        $this->actingAs($this->user)->get('/form')->assertOk()->assertSee('id="singleDate"', false)->assertSee('Hanya satu tanggal')
            ->assertSee('maksimal 5 MB')->assertDontSee('readonly', false);
    }

    public function test_external_check_opens_the_progress_page_until_it_is_done(): void
    {
        Queue::fake();
        Storage::fake('r2');
        $upload = $this->actingAs($this->user)->post('/form', [
            'nama' => 'Budi', 'penyelenggara' => 'ARTEII', 'nama_kegiatan' => 'Seminar', 'tanggal_kegiatan' => '2024-11-22',
            'berkas' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'),
        ]);
        $certificate = Certificate::latest('id')->first();
        $page = "/certificate/result/{$certificate->id}";

        $upload->assertRedirect($page);
        $this->assertSame(['2024-11-22', null, null], [substr($certificate->tanggal_kegiatan, 0, 10), $certificate->tanggal_mulai, $certificate->tanggal_selesai]);
        $this->get($page)->assertOk()->assertSee('id="progress"', false)->assertSee('Sudah berjalan');

        $certificate->update(['final_score' => 60, 'verdict' => 'tidak_pasti']);
        $this->get($page)->assertOk()->assertDontSee('id="progress"', false)->assertSee('Tidak bisa dipastikan');
    }
}
