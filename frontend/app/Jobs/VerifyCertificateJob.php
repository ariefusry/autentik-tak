<?php

namespace App\Jobs;

use App\Models\Certificate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class VerifyCertificateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 5;
    public $backoff = [30, 60, 120];
    public $timeout = 360;

    public function __construct(public int $certificateId) {}

    public function handle()
    {
        $certificate = Certificate::find($this->certificateId);

        if (!$certificate) {
            Log::warning('Certificate not found, job stopped', [
                'certificate_id' => $this->certificateId
            ]);
            return;
        }

        // ✅ Ambil file dari R2
        if (!Storage::disk('r2')->exists($certificate->berkas)) {
            throw new \RuntimeException('File not found in R2: ' . $certificate->berkas);
        }

        $fileContents = Storage::disk('r2')->get($certificate->berkas);
        $filename = basename($certificate->berkas);

        $apiUrl = config('services.fastapi.url');
        if (!$apiUrl) {
            throw new \RuntimeException('FASTAPI_URL not configured');
        }

        $internal = $certificate->certificate_type === 'internal';
        $participant = $internal ? $certificate->event?->presentParticipant($certificate->nim) : null;
        if ($internal && !$participant) {
            $this->fail(new \RuntimeException('Event or participant was removed before the check ran'));
            return;
        }

        $response = Http::timeout(300)
            ->withHeaders(['X-Service-Token' => (string) config('services.fastapi.token')])
            ->asMultipart()
            ->attach('berkas', $fileContents, $filename)
            ->post($apiUrl . ($internal ? '/certificate/verify-internal' : '/certificate/verify'), [
                'nama' => $participant->participant_name ?? $certificate->nama,
                'nim' => $certificate->nim,
                'tahun_akademik' => $certificate->tahun_akademik,
                'penyelenggara' => $certificate->penyelenggara,
                'tanggal_mulai' => $certificate->tanggal_mulai ?? $certificate->tanggal_kegiatan,
                'tanggal_selesai' => $certificate->tanggal_selesai ?? $certificate->tanggal_kegiatan,
                'nama_kegiatan' => $certificate->nama_kegiatan,
                'nama_kegiatan_inggris' => $certificate->nama_kegiatan_inggris,
            ]);

        // The file itself is the problem, so trying again cannot help
        if (in_array($response->status(), [413, 415, 422], true)) {
            $this->fail(new \RuntimeException('FastAPI rejected the certificate: ' . $response->status()));
            return;
        }

        if (!$response->ok()) {
            throw new \RuntimeException(
                'FastAPI error: ' . $response->status() . ' - ' . $response->body()
            );
        }

        $result = $response->json();

        $verdict = $result['verdict'] ?? null;
        if (!in_array($verdict, ['asli', 'palsu', 'tidak_pasti'], true)) {
            throw new \RuntimeException('FastAPI response has no valid verdict');
        }

        // final_score is only the average text match shown to users, never the verdict
        $scores = $result['match_scores'] ?? [];
        $checks = $result['checks'] ?? [];

        if ($internal) {
            array_unshift($checks, ['key' => 'attendance', 'status' => 'pass', 'code' => 'attendance_found', 'score' => null]);

            // Only show the name to someone whose certificate already carries it
            if (collect($checks)->firstWhere('key', 'name')['status'] === 'pass') {
                $certificate->nama = $participant->participant_name;
            }
        }

        $certificate->file_hash = hash('sha256', $fileContents);
        $certificate->certificate_number = Certificate::findNumber($result['ocr_text'] ?? null);
        // Some organisers print one letter number on a whole batch, so this never changes the verdict
        if ($verdict === 'asli' && $certificate->numberUsedBySomeoneElse()) {
            $checks[] = ['key' => 'number', 'status' => 'info', 'code' => 'number_reused', 'score' => null];
        }

        $certificate->update([
            'final_score' => $scores ? array_sum($scores) / count($scores) : 0,
            'verdict' => $verdict,
            'is_verified' => $verdict === 'asli',
            'internal_verified' => $internal && $verdict === 'asli',
        ]);

        $certificate->ocrResults()->create([
            'ocr_engine' => 'rapidocr',
            'ocr_text' => $result['ocr_text'] ?? null,
            'ocr_details' => $result['ocr_details'] ?? [],
        ]);

        $certificate->analysisResults()->create([
            'google_results' => $result['google_results'] ?? [],
            'font_results' => $result['font_results'] ?? [],
            'match_scores' => $scores,
            'checks' => $checks,
            'verifikasi_ai' => $result['verifikasi_ai'] ?? null,
            'analysis_version' => 'v2.0',
        ]);

        // Guests get the reasons in words only, because nothing of their file is kept
        if ($certificate->user_id && !empty($result['tamper_preview'])) {
            Storage::disk('r2')->put($certificate->highlightPath(), base64_decode($result['tamper_preview']));
        }
        if ($certificate->user_id && !empty($result['page_image'])) {
            Storage::disk('r2')->put($certificate->pagePath(), base64_decode($result['page_image']));
        }

        $this->deleteGuestFile($certificate);
    }

    public function failed(Throwable $e)
    {
        $certificate = Certificate::find($this->certificateId);
        if ($certificate) {
            $certificate->update(['failed_at' => now()]);
            $this->deleteGuestFile($certificate);
        }

        Log::error('VerifyCertificateJob permanently failed', [
            'certificate_id' => $this->certificateId,
            'error' => $e->getMessage(),
        ]);
    }

    private function deleteGuestFile(Certificate $certificate): void
    {
        if (!$certificate->user_id) {
            $certificate->deleteFile();
        }
    }
}
