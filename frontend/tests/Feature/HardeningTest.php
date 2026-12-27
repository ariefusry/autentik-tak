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
use Tests\TestCase;

class HardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'services.fastapi' => ['url' => 'http://fastapi', 'token' => 'rahasia']]);
        Storage::fake('r2');
    }

    private function submitSingleDay(User $user): Certificate
    {
        Queue::fake();
        $this->actingAs($user)->post('/form', [
            'certificate_type' => 'external',
            'nama' => 'Budi Santoso',
            'penyelenggara' => 'Laboratorium Contoh',
            'nama_kegiatan' => 'Webinar Contoh',
            'tanggal_kegiatan' => '2022-10-23',
            'berkas' => UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 contoh'),
        ])->assertRedirect();

        return Certificate::firstOrFail();
    }

    public function test_single_day_event_date_and_token_reach_the_service(): void
    {
        $certificate = $this->submitSingleDay(User::factory()->create());
        Http::fake(['*' => Http::response(['verdict' => 'tidak_pasti', 'match_scores' => [], 'checks' => []])]);

        (new VerifyCertificateJob($certificate->id))->handle();

        Http::assertSent(fn ($request) => $request->hasHeader('X-Service-Token', 'rahasia')
            && substr_count($request->body(), '2022-10-23') === 2);
        $this->assertSame('suspicious', $certificate->fresh()->overall_status);
    }

    public function test_unreadable_file_fails_at_once_and_is_not_pending_forever(): void
    {
        $user = User::factory()->create();
        $certificate = $this->submitSingleDay($user);
        Http::fake(['*' => Http::response(['detail' => 'x'], 415)]);

        $job = (new VerifyCertificateJob($certificate->id))->withFakeQueueInteractions();
        $job->handle();
        $job->assertFailed();
        $job->failed(new \RuntimeException('x'));

        $this->assertSame('failed', $certificate->fresh()->overall_status);
        $this->actingAs($user)->get('/history')->assertOk()->assertSee('Gagal diproses');
        $this->actingAs($user)->get("/certificate/result/{$certificate->id}")->assertOk()->assertSee('Gagal diproses')->assertDontSee('Palsu');
    }

    public function test_running_job_is_not_started_twice(): void
    {
        $this->assertGreaterThan((new VerifyCertificateJob(1))->timeout, config('queue.connections.database.retry_after'));
    }

    public function test_guest_cannot_open_an_ownerless_result(): void
    {
        $certificate = Certificate::create([
            'certificate_type' => 'external', 'nama' => 'A', 'penyelenggara' => 'B', 'nama_kegiatan' => 'C', 'final_score' => 10,
        ]);

        $this->get("/certificate/result/{$certificate->id}")->assertRedirect('/login');
    }

    public function test_login_is_limited_per_account(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'a@example.com', 'password' => 'x'])->assertRedirect();
        }

        $this->post('/login', ['email' => 'A@example.com', 'password' => 'x'])->assertTooManyRequests();
        $this->post('/login', ['email' => 'b@example.com', 'password' => 'x'])->assertRedirect();
    }
}
