<?php

namespace Tests\Feature;

use App\Jobs\VerifyCertificateJob;
use App\Models\Certificate;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DuplicateCheckTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'services.fastapi' => ['url' => 'http://fastapi', 'token' => 'rahasia']]);
        Storage::fake('r2');
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->event = Event::create([
            'event_name' => 'Webinar Contoh', 'organizer' => 'Lab', 'academic_year' => '2022/2023', 'event_date' => '2022-10-23', 'uploaded_by' => $this->admin->id,
        ]);
        foreach (['111' => 'Budi Santoso', '222' => 'Rina Wati'] as $nim => $name) {
            $this->event->participants()->create(['nim' => (string) $nim, 'participant_name' => $name, 'attendance_status' => 'present']);
        }
    }

    private function check(?User $user, array $changes = []): Certificate
    {
        return Certificate::create($changes + [
            'user_id' => $user?->id, 'public_token' => fake()->uuid(), 'certificate_type' => 'internal', 'event_id' => $this->event->id,
            'nim' => '111', 'nama' => 'Budi Santoso', 'penyelenggara' => 'Lab', 'nama_kegiatan' => 'Webinar Contoh', 'final_score' => 0, 'verdict' => 'asli',
        ]);
    }

    public function test_only_admins_and_the_owner_see_earlier_checks(): void
    {
        $owner = User::factory()->create();
        $this->check($owner);
        $this->check($owner);
        $latest = $this->check($owner);
        $this->check($owner, ['nim' => '222']);
        $url = "/cek-internal/hasil/{$latest->public_token}";

        $this->get($url)->assertOk()->assertDontSee('Riwayat cek sebelumnya');
        $this->actingAs(User::factory()->create())->get($url)->assertOk()->assertDontSee('Riwayat cek sebelumnya');
        $this->actingAs($owner)->get($url)->assertOk()->assertSee('ini (2 kali)');
        $this->actingAs($this->admin)->get($url)->assertOk()->assertSee('ini (2 kali)');
    }

    public function test_attendance_answer_mentions_earlier_checks(): void
    {
        $this->check(User::factory()->create());
        $data = ['event_id' => $this->event->id, 'nim' => '111'];

        $this->followingRedirects()->post('/cek-internal', $data)->assertOk()->assertSee('Tercatat hadir')->assertDontSee('Riwayat cek sebelumnya');
        $this->actingAs($this->admin)->followingRedirects()->post('/cek-internal', $data)->assertOk()->assertSee('ini (1 kali)');
    }

    public function test_admin_history_numbers_repeated_checks(): void
    {
        foreach (range(1, 3) as $i) {
            $this->check($this->admin);
        }
        $this->check($this->admin, ['nim' => '222']);

        $this->actingAs($this->admin)->get('/admin/history')->assertOk()
            ->assertSee('Cek ke-1 dari 3')->assertSee('Cek ke-2 dari 3')->assertSee('Cek ke-3 dari 3')->assertDontSee('dari 1');
    }

    public function test_earlier_checks_say_whether_the_file_was_the_same(): void
    {
        $this->check($this->admin, ['file_hash' => null]);
        $this->check($this->admin, ['file_hash' => 'a']);
        $other = $this->check($this->admin, ['file_hash' => 'b']);
        $same = $this->check($this->admin, ['file_hash' => 'a']);
        $otherNim = $this->check($this->admin, ['file_hash' => 'a', 'nim' => '222']);
        $this->actingAs($this->admin);

        $this->get("/cek-internal/hasil/{$other->public_token}")->assertSee('NIM dan kegiatan ini (2 kali)')
            ->assertSeeInOrder(['Alasan putusan', 'Riwayat cek sebelumnya', 'bukan hasil file Anda sekarang'])->assertDontSee('file yang sama dengan sekarang');
        $this->get("/cek-internal/hasil/{$same->public_token}")->assertSee('file yang sama dengan sekarang');
        $this->get("/cek-internal/hasil/{$otherNim->public_token}")->assertSee('data atau file ini (2 kali)');
    }

    public function test_internal_reasons_speak_of_the_event_data(): void
    {
        $certificate = $this->check($this->admin);
        $certificate->analysisResults()->create(['analysis_version' => 'v2.0', 'checks' => [
            ['key' => 'name', 'status' => 'pass', 'code' => 'text_match'],
            ['key' => 'event_name', 'status' => 'fail', 'code' => 'text_mismatch'],
            ['key' => 'nim', 'status' => 'pass', 'code' => 'nim_match'],
        ]]);
        $url = "/cek-internal/hasil/{$certificate->public_token}";

        $this->get($url)->assertSee('Data kegiatan ini tidak ditemukan di sertifikat.')->assertSee('Nama pemilik NIM ini ditemukan')->assertSee('NIM di sertifikat sama')->assertDontSee('ejaannya');
        $certificate->update(['certificate_type' => 'external']);
        $this->actingAs($this->admin)->get("/admin/certificate/{$certificate->id}/result")->assertSee('ejaannya');
    }

    public function test_external_checks_match_on_file_or_on_name_and_event(): void
    {
        $external = ['certificate_type' => 'external', 'event_id' => null, 'nim' => null];
        $first = $this->check($this->admin, $external + ['file_hash' => 'a']);
        $sameFile = $this->check($this->admin, $external + ['file_hash' => 'a', 'nama_kegiatan' => 'Ditulis lain']);
        $sameData = $this->check($this->admin, $external + ['file_hash' => 'b']);
        $other = $this->check($this->admin, $external + ['file_hash' => 'c', 'nama' => 'Rina Wati']);

        $this->assertSame([$first->id], $sameFile->earlierChecks($this->admin)->pluck('id')->all());
        $this->assertSame([$first->id], $sameData->earlierChecks($this->admin)->pluck('id')->all());
        $this->assertCount(0, $other->earlierChecks($this->admin));
        $this->actingAs($this->admin)->get("/admin/certificate/{$sameFile->id}/result")->assertOk()->assertSee('ini (1 kali)');
    }

    public function test_number_on_someone_elses_certificate_is_only_information(): void
    {
        Http::fake(['*' => Http::response(['verdict' => 'asli', 'ocr_text' => 'Telkom No. 756/akdl/LABIF/2025 University', 'checks' => [
            ['key' => 'name', 'status' => 'pass', 'code' => 'text_match', 'score' => 100],
        ]])]);
        $codes = [];
        foreach (['111', '111', '222'] as $i => $nim) {
            Storage::disk('r2')->put("certificates/$i.pdf", "isi $i");
            $certificate = $this->check($this->admin, ['nim' => $nim, 'nama' => '-', 'verdict' => null, 'final_score' => -1, 'berkas' => "certificates/$i.pdf"]);
            (new VerifyCertificateJob($certificate->id))->handle();
            $certificate->refresh();
            $this->assertSame(['asli', '756/AKDL/LABIF/2025', hash('sha256', "isi $i")], [$certificate->verdict, $certificate->certificate_number, $certificate->file_hash]);
            $codes[] = collect($certificate->analysisResults()->first()->checks)->contains('code', 'number_reused');
        }

        $this->assertSame([false, false, true], $codes);
        $this->actingAs($this->admin)->get("/admin/certificate/{$certificate->id}/result")->assertOk()
            ->assertSee('Nomor ini juga ada')->assertDontSee('Budi Santoso');
    }

    public function test_text_without_a_number_gives_none(): void
    {
        foreach ([null, '', 'Bandung, 16 Juni 2025', 'No one 16/06', 'Tahun Ajaran 2024/2025'] as $text) {
            $this->assertNull(Certificate::findNumber($text));
        }
    }
}
