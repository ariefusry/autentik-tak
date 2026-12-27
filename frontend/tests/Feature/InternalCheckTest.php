<?php

namespace Tests\Feature;

use App\Jobs\VerifyCertificateJob;
use App\Models\Certificate;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InternalCheckTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'services.fastapi' => ['url' => 'http://fastapi', 'token' => 'rahasia']]);
        Storage::fake('r2');
        Queue::fake();
        $this->event = Event::create([
            'event_name' => 'Webinar Contoh', 'organizer' => 'Laboratorium Contoh', 'academic_year' => '2022/2023', 'event_date' => '2022-10-23',
            'uploaded_by' => User::factory()->create(['role' => 'admin'])->id,
        ]);
        foreach (['111' => 'present', '222' => 'absent'] as $nim => $status) {
            $this->event->participants()->create(['nim' => (string) $nim, 'participant_name' => 'Budi Santoso', 'attendance_status' => $status]);
        }
    }

    private function submit(string $nim = '111'): Certificate
    {
        $this->post('/cek-internal', [
            'event_id' => $this->event->id,
            'nim' => $nim,
            'berkas' => UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 contoh'),
        ])->assertSessionHasNoErrors()->assertRedirect();

        return Certificate::latest('id')->firstOrFail();
    }

    private function runJob(Certificate $certificate, string $verdict, string $nameStatus): Certificate
    {
        Http::fake(['*' => Http::response(['verdict' => $verdict, 'checks' => [
            ['key' => 'name', 'status' => $nameStatus, 'code' => $nameStatus === 'pass' ? 'text_match' : 'text_mismatch', 'score' => 100],
        ]])]);
        (new VerifyCertificateJob($certificate->id))->handle();

        return $certificate->fresh();
    }

    public static function roles(): array
    {
        return [['guest'], ['user'], ['admin']];
    }

    #[DataProvider('roles')]
    public function test_everyone_can_check_and_see_the_result(string $role): void
    {
        if ($role !== 'guest') {
            $this->actingAs(User::factory()->create(['role' => $role]));
        }
        $this->get('/cek-internal')->assertOk()->assertSee('Webinar Contoh');

        $certificate = $this->submit();
        $file = $certificate->berkas;
        Storage::disk('r2')->assertExists($file);
        $certificate = $this->runJob($certificate, 'asli', 'pass');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/certificate/verify-internal')
            && str_contains($request->body(), 'Budi Santoso')
            && str_contains($request->body(), 'name="nim"')
            && preg_match_all('/^2022-10-23\r?$/m', $request->body()) === 2);
        $this->get("/cek-internal/hasil/{$certificate->public_token}")->assertOk()
            ->assertSee('Asli')->assertSee('Budi Santoso')->assertSee('NIM tercatat hadir');

        $role === 'guest' ? Storage::disk('r2')->assertMissing($file) : Storage::disk('r2')->assertExists($file);
    }

    public function test_name_of_the_nim_owner_is_not_revealed(): void
    {
        $certificate = $this->submit();
        $url = "/cek-internal/hasil/{$certificate->public_token}";
        $this->get($url)->assertOk()->assertDontSee('Budi Santoso');

        $this->runJob($certificate, 'tidak_pasti', 'fail');
        $this->get($url)->assertOk()->assertSee('Tidak bisa dipastikan')->assertDontSee('Budi Santoso');
    }

    #[DataProvider('notPresent')]
    public function test_nim_that_was_not_present_never_reaches_ocr(string $nim): void
    {
        $certificate = $this->submit($nim);

        Queue::assertNothingPushed();
        $this->assertSame([], Storage::disk('r2')->allFiles());
        $this->get("/cek-internal/hasil/{$certificate->public_token}")->assertOk()
            ->assertSee('Tidak bisa dipastikan')->assertSee('tidak tercatat hadir')->assertDontSee('Budi Santoso');
    }

    public static function notPresent(): array
    {
        return ['absent' => ['222'], 'unknown' => ['999']];
    }

    public function test_guest_file_is_deleted_when_the_check_fails(): void
    {
        $certificate = $this->submit();
        (new VerifyCertificateJob($certificate->id))->failed(new \RuntimeException('x'));

        $this->assertSame('failed', $certificate->fresh()->overall_status);
        $this->assertSame([], Storage::disk('r2')->allFiles());
    }

    public function test_guest_results_are_removed_after_a_day(): void
    {
        $guest = $this->submit();
        $this->actingAs(User::factory()->create());
        $kept = $this->submit();
        $this->travel(25)->hours();

        $this->artisan('model:prune', ['--model' => [Certificate::class]]);

        $this->assertNull(Certificate::find($guest->id));
        $this->assertNotNull(Certificate::find($kept->id));
        $this->assertSame([$kept->berkas], Storage::disk('r2')->allFiles());
    }

    public function test_checks_are_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->submit('999');
        }

        $this->post('/cek-internal', [])->assertTooManyRequests();
    }

    public function test_history_pages_open_internal_results(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $certificate = $this->submit('999');

        $this->get('/history')->assertOk()->assertSee('Webinar Contoh');
        $this->get("/certificate/result/{$certificate->id}")->assertOk()->assertSee('tidak tercatat hadir');
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get("/admin/certificate/{$certificate->id}/result")->assertOk()->assertSee('tidak tercatat hadir');
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('/cek-internal');
    }

    public function test_external_form_needs_login_and_links_to_the_internal_check(): void
    {
        $this->get('/')->assertOk()->assertSee('/cek-internal');
        $this->get('/form')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/form')->assertOk()->assertSee('/cek-internal')->assertDontSee('name="nim"', false);
    }

    public function test_marked_image_is_kept_for_users_and_hidden_from_others(): void
    {
        $response = ['verdict' => 'palsu', 'tamper_preview' => base64_encode('jpg'), 'checks' => [
            ['key' => 'name', 'status' => 'pass', 'code' => 'text_match'],
            ['key' => 'tamper', 'status' => 'fail', 'code' => 'tamper_patch', 'regions' => [['text' => 'Budi Santoso', 'score' => 2, 'box' => [0, 0, 1, 1]]]],
        ]];
        Http::fake(['*' => Http::response($response)]);

        $guest = $this->submit();
        (new VerifyCertificateJob($guest->id))->handle();
        $this->assertSame([], Storage::disk('r2')->allFiles());
        $this->get("/cek-internal/hasil/{$guest->public_token}")->assertOk()
            ->assertSee('Palsu')->assertSee('Area mencurigakan')->assertDontSee('/highlight');

        $owner = User::factory()->create();
        $this->actingAs($owner);
        $certificate = $this->submit();
        (new VerifyCertificateJob($certificate->id))->handle();
        $url = "/certificate/{$certificate->id}/highlight";
        $this->get("/certificate/result/{$certificate->id}")->assertOk()->assertSee($url);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get($url)->assertOk();
    }

    public function test_attendance_is_answered_at_once_without_a_file(): void
    {
        foreach (['111' => 'Tercatat hadir', '222' => 'Tidak tercatat hadir', '999' => 'Tidak tercatat hadir'] as $nim => $label) {
            $this->followingRedirects()->post('/cek-internal', ['event_id' => $this->event->id, 'nim' => (string) $nim])
                ->assertOk()->assertSee($label)->assertDontSee('Budi Santoso')->assertDontSee('Asli');
        }

        Queue::assertNothingPushed();
        $this->assertSame(0, Certificate::count());
    }

    public function test_attendance_is_shown_while_the_file_is_being_read(): void
    {
        $certificate = $this->submit();

        $this->get("/cek-internal/hasil/{$certificate->public_token}")->assertOk()
            ->assertSee('Dalam Proses Verifikasi')->assertSee('NIM tercatat hadir')->assertSee('sedang dibaca');
    }
}
