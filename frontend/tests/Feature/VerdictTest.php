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

    public function test_percentage_weighs_every_check_and_not_only_text(): void
    {
        $certificate = $this->certificate(['final_score' => 96, 'verdict' => 'tidak_pasti']);
        $this->assertNull($certificate->check_score);
        $checks = [
            ['name', 'pass', 'text_match', 100], ['event_name', 'unclear', 'text_partial', 84], ['organizer', 'fail', 'text_mismatch', 50],
            ['date', 'pass', 'date_match', null], ['event_evidence', 'unclear', 'evidence_not_found', null],
            // Its score is not a percentage, so it must earn nothing
            ['tamper', 'unclear', 'tamper_suspect', 1.8],
            ['nim', 'skipped', 'nim_not_found', null], ['number', 'info', 'number_reused', null],
        ];
        $certificate->analysisResults()->create([
            'checks' => array_map(fn ($c) => array_combine(['key', 'status', 'code', 'score'], $c), $checks),
            'match_scores' => ['name' => 100], 'analysis_version' => 'v2.0',
        ]);

        $this->assertSame([43, 100, 43], $certificate->check_score);
        $this->actingAs($this->user)->get("/certificate/result/{$certificate->id}")->assertOk()
            ->assertSeeInOrder(['43%', '43 dari 100 poin', '20 dari 20 poin', '13 dari 15 poin', '0 dari 10 poin', '10 dari 10 poin', '0 dari 25 poin', '0 dari 20 poin']);
        $this->get('/history')->assertOk()->assertSee('Skor semua pemeriksaan: 43%');
    }

    public function test_conclusion_is_shown_at_the_status_and_not_in_the_page_summary(): void
    {
        $certificate = $this->certificate(['final_score' => 90, 'verdict' => 'tidak_pasti']);
        $analysis = $certificate->analysisResults()->create([
            'checks' => [], 'match_scores' => [], 'analysis_version' => 'v2.0',
            'verifikasi_ai' => "Simpulan: Nama <b>cocok</b>.\n\nWebinar data.\nSumber: https://a.id",
        ]);
        $this->assertSame("Webinar data.\nSumber: https://a.id", $analysis->page_summary);
        $this->actingAs($this->user)->get("/certificate/result/{$certificate->id}")->assertOk()
            ->assertSee('Nama <b>cocok</b>.')->assertSee('Webinar data.')->assertDontSee('Simpulan: ')
            ->assertSeeInOrder(['Ringkasan AI', 'Tentang acaranya', 'Webinar data.', 'href="https://a.id"', 'Alasan putusan'], false);

        $analysis->verifikasi_ai = 'Teks lama';
        $this->assertNull($analysis->conclusion);
        $this->assertSame('Teks lama', $analysis->page_summary);
    }

    public function test_event_without_a_proven_date_earns_part_of_its_points(): void
    {
        $points = fn ($status, $code) => Certificate::checkPoints(['key' => 'event_evidence', 'status' => $status, 'code' => $code]);
        $this->assertSame([[25, 25], [15, 25], [0, 25]], [$points('pass', 'evidence_course'), $points('unclear', 'evidence_no_date'), $points('unclear', 'evidence_not_found')]);
        foreach (['id', 'en'] as $locale) {
            foreach (['evidence_course', 'evidence_no_date'] as $code) {
                $this->assertNotSame("results.reason_$code", __("results.reason_$code", [], $locale));
            }
        }
    }

    public function test_file_info_is_shown_without_changing_the_score(): void
    {
        $certificate = $this->certificate(['final_score' => 100, 'verdict' => 'asli']);
        $certificate->analysisResults()->create(['match_scores' => [], 'analysis_version' => 'v2.0', 'checks' => [
            ['key' => 'name', 'status' => 'pass', 'code' => 'text_match', 'score' => 100],
            ['key' => 'file', 'status' => 'info', 'code' => 'file_info', 'score' => null, 'app' => 'Photoshop',
                'created' => '2025-06-01', 'modified' => '2025-09-15', 'before_event' => true, 'resaved' => false],
        ]]);
        $this->actingAs($this->user)->get("/certificate/result/{$certificate->id}")->assertOk()->assertSee('20 dari 20 poin')
            ->assertSeeInOrder(['Info berkas', 'Aplikasi: Photoshop. Dibuat 1 Juni 2025. Itu sebelum tanggal kegiatan. Diubah 15 September 2025. Info ini mudah dihapus'])
            ->assertDontSee('disimpan ulang');
        $this->assertSame([20, 20, 100], $certificate->check_score);
    }

    public function test_matched_text_is_shown_on_the_certificate_and_stays_private(): void
    {
        Storage::fake('r2');
        Storage::disk('r2')->put('certificates/a.pdf', 'x');
        $certificate = $this->certificate(['berkas' => 'certificates/a.pdf']);
        $box = [0.1, 0.2, 0.5, 0.25];
        $this->runJob($certificate, [
            'verdict' => 'tidak_pasti', 'page_image' => base64_encode('gambar'), 'match_scores' => ['name' => 100, 'organizer' => 20],
            'checks' => [
                ['key' => 'name', 'status' => 'pass', 'code' => 'text_match', 'score' => 100, 'found' => [['text' => 'BUDI SANTOSO', 'box' => $box]]],
                ['key' => 'organizer', 'status' => 'fail', 'code' => 'text_mismatch', 'score' => 20],
            ],
            'ocr_details' => [['easyocr' => 'BUDI SANTOSO', 'trocr' => 'BUDI SANTOSO', 'confidence' => 0.9, 'accuracy' => null, 'box' => $box,
                'font' => ['class' => 'Arimo', 'google_font' => ['Arimo', 'regular'], 'confidence' => 0.9]]],
        ]);

        $page = "/certificate/{$certificate->id}/page";
        $this->get($page)->assertRedirect('/login');
        $response = $this->actingAs($this->user)->get("/certificate/result/{$certificate->id}")->assertOk()
            ->assertSeeInOrder(['Isian Anda:', 'Budi Santoso', 'Potongan sertifikat: BUDI SANTOSO', 'Tidak ada teks yang mirip di sertifikat.', '<b>Nama</b>', 'Belum ada sertifikat Asli lain', 'Potongan sertifikat: BUDI SANTOSO'], false);
        $this->assertSame(6, substr_count($response->getContent(), $page . '"'));
        $this->assertSame('gambar', $this->get($page)->assertOk()->getContent());
        $this->actingAs(User::factory()->create())->get($page)->assertNotFound();
    }

    public function test_font_guesses_are_neutral_and_unsure_ones_are_not_named(): void
    {
        $item = fn ($text, $font, $confidence) => ['easyocr' => $text, 'trocr' => $text, 'confidence' => 0.9, 'accuracy' => null,
            'font' => $font ? ['class' => $font, 'google_font' => [$font, 'bold'], 'confidence' => $confidence] : null];
        $result = fn (...$items) => ['verdict' => 'tidak_pasti', 'checks' => [], 'ocr_details' => $items];
        $certificate = $this->certificate();
        $this->runJob($certificate, $result(
            $item('BUDI', 'Arimo', 0.9), $item('WEBINAR', 'Lobster', 0.3), $item('LAB', 'Pacifico', 0.1), $item('Hiasan', null, 0)
        ));
        $url = "/certificate/result/{$certificate->id}";

        $this->actingAs($this->user)->get($url)->assertOk()
            ->assertSeeInOrder(['Sistem membaca 4 teks', 'ada 3,', 'BUDI', 'Arimo, bold', 'WEBINAR', 'belum bisa dikenali', 'LAB', 'belum bisa dikenali'])
            ->assertDontSee(['Lobster', 'Pacifico', 'Hiasan', 'NO_REFERENCE', 'untuk kegiatan yang sama']);
    }

    public function test_font_is_compared_with_earlier_authentic_certificates_of_the_event(): void
    {
        $font = fn (int ...$values) => base64_encode(pack('c*', ...$values));
        $check = fn ($key, $signature) => ['key' => $key, 'status' => 'pass', 'code' => 'text_match', 'found' => [['text' => 'X', 'box' => [0, 0, 1, 1]]], 'font_signature' => $signature];
        $add = function (array $certificate, array $checks = []) {
            $new = $this->certificate($certificate);
            $new->analysisResults()->create(['checks' => $checks, 'verifikasi_ai' => '']);

            return $new;
        };
        $name = $check('name', $font(100, 10, 0));
        $add(['verdict' => 'asli', 'file_hash' => 'a'], [$name, $check('date', $font(0, 0, 90))]);
        $add(['verdict' => 'asli', 'file_hash' => 'a'], [$name, $check('date', $font(0, 0, 90))]);
        $add(['verdict' => 'asli', 'file_hash' => 'b'], [$check('name', $font(0, 100, 0))]);
        $add(['verdict' => 'tidak_pasti', 'file_hash' => 'c'], [$name]);
        $add(['verdict' => 'asli', 'file_hash' => 'd', 'nama_kegiatan' => 'Lain'], [$name]);
        $add(['verdict' => 'asli', 'file_hash' => 'mine'], [$name]);
        $certificate = $this->certificate(['file_hash' => 'mine', 'verdict' => 'tidak_pasti', 'final_score' => 0]);
        $add(['verdict' => 'asli', 'file_hash' => 'later'], [$name]);
        $checks = [$check('name', $font(90, 0, 5)), $check('date', $font(90, 0, 0)), $check('organizer', $font(1, 1, 1)), $check('event_name', null)];

        $this->assertSame(['certificates' => 2, 'fields' => [
            'name' => ['status' => 'same', 'same' => 1, 'total' => 2],
            'date' => ['status' => 'different', 'same' => 0, 'total' => 1],
            'organizer' => ['status' => 'unclear', 'same' => 0, 'total' => 0],
            'event_name' => ['status' => 'unclear', 'same' => 0, 'total' => 0],
        ]], $certificate->fontComparison($checks));

        $certificate->analysisResults()->create(['checks' => $checks, 'verifikasi_ai' => '']);
        $certificate->ocrResults()->create(['ocr_engine' => 'x', 'ocr_text' => '', 'ocr_details' => [['easyocr' => 'X', 'trocr' => 'X', 'box' => [0, 0, 1, 1]]]]);
        $this->actingAs($this->user)->get("/certificate/result/{$certificate->id}")->assertOk()
            ->assertSeeInOrder(['Dibandingkan dengan 2 sertifikat', 'Sama dengan 1 dari 2 sertifikat', 'Berbeda', 'Tidak bisa dibandingkan', 'Font berbeda belum tentu palsu']);
    }

    #[DataProvider('eventNames')]
    public function test_event_names_match_despite_typos(string $first, string $second, bool $same): void
    {
        $this->assertSame($same, Certificate::sameEventName($first, $second));
        $this->assertSame($same, Certificate::sameEventName($second, $first));
    }

    public static function eventNames(): array
    {
        return [
            'case and punctuation' => ['Webinar: Keamanan Data (2025)', 'webinar keamanan data 2025', true],
            'missing space' => ['Web Design Dasar', 'Webdesign Dasar', true],
            'missing letter' => ['Preparation Course for Azure AI Fundamentals (AI-900)', 'Preparation Course for Azure AI Fundamentls (AI-900)', true],
            'swapped letters' => ['Webinar Data', 'Wbeinar Data', true],
            'other batch' => ['Bootcamp Laravel Batch 1', 'Bootcamp Laravel Batch 2', false],
            'other year' => ['Hackathon 2024', 'Hackathon 2025', false],
            'other exam code' => ['Azure AI-900', 'Azure AI-901', false],
            'other level' => ['Pelatihan Level A', 'Pelatihan Level B', false],
            'roman number' => ['Seminar Nasional II', 'Seminar Nasional III', false],
            'other topic' => ['Pelatihan Laravel Dasar', 'Pelatihan Laravel Lanjut', false],
            'extra word' => ['Lomba Desain', 'Lomba Desain Poster', false],
            'empty' => ['', '!', false],
        ];
    }

    public function test_earlier_checks_include_the_same_event_with_a_typo(): void
    {
        $first = $this->certificate(['verdict' => 'asli', 'nama_kegiatan' => 'Webinar Keamanan Data']);
        $this->certificate(['verdict' => 'asli', 'nama_kegiatan' => 'Webinar Keamanan Jaringan']);
        $second = $this->certificate(['nama_kegiatan' => 'webinar keamann data']);

        $this->assertSame([$first->id], $second->earlierChecks($this->user)->pluck('id')->all());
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
