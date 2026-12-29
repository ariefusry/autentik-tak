<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Certificate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Auth;
use App\Jobs\VerifyCertificateJob; // Job baru

class CertificateController extends Controller
{
    private function translateAiResponse($text)
    {
        if (!$text) return __('results.aiNotAvailable');

        $translations = [
            'Tidak ada hasil pencarian relevan.' => __('results.noSearchResults'),
            'Tidak ada halaman web yang cukup kuat sebagai bukti acara ini.' => __('results.aiNoEvidence'),
            'Verifikasi AI tidak tersedia.' => __('results.aiNotAvailable'),
        ];

        if (strpos($text, 'Verifikasi AI sementara tidak tersedia karena batas kuota') !== false) {
            return __('results.aiQuotaExceeded');
        }

        return $translations[$text] ?? $text;
    }

    public function create()
    {
        return view('form');
    }

    /** Reads the certificate to fill in the form. Nothing is stored. */
    public function suggest(Request $request)
    {
        $file = $request->validate(['berkas' => 'required|file|mimes:jpg,jpeg,png,pdf|max:5120'])['berkas'];

        try {
            $response = Http::timeout(45)
                ->withHeaders(['X-Service-Token' => (string) config('services.fastapi.token')])
                ->attach('berkas', $file->getContent(), 'berkas')
                ->post(config('services.fastapi.url') . '/certificate/suggest');
        } catch (ConnectionException) {
            abort(503);
        }
        abort_unless($response->ok(), 503);

        return response()->json($response->collect()->only(['nama_kegiatan', 'penyelenggara', 'tanggal_mulai', 'tanggal_selesai']));
    }

    public function store(Request $request)
    {
        $rules = [
            'nama' => 'required|string|max:255',
            'tahun_akademik' => 'nullable|string|max:255',
            'penyelenggara' => 'required|string|max:255',
            'tanggal_kegiatan' => 'nullable|date',
            'tanggal_mulai' => 'nullable|date',
            'tanggal_selesai' => 'nullable|date',
            'nama_kegiatan' => 'required|string|max:255',
            'nama_kegiatan_inggris' => 'nullable|string|max:255',
            'berkas' => 'required|mimes:jpg,jpeg,png,pdf|max:5120',
        ];

        $validated = $request->validate($rules);

        // Validate that at least one date schema is provided
        $hasEventDate = !empty($request->tanggal_kegiatan);
        $hasDateRange = !empty($request->tanggal_mulai) && !empty($request->tanggal_selesai);
        
        if (!$hasEventDate && !$hasDateRange) {
            return back()->withErrors(['tanggal' => 'Tanggal Kegiatan atau Tanggal Mulai dan Selesai harus diisi.'])->withInput();
        }

        if ($message = $this->externalLimitReached()) {
            return back()->withErrors(['limit' => $message])->withInput();
        }

        // EXTERNAL CERTIFICATE - DISPATCH JOB
        $file = $request->file('berkas');
        $path = $file->store('certificates', 'r2');

        $certificate = Certificate::create([
            'user_id' => Auth::id(),
            'certificate_type' => 'external',
            'nama' => $request->nama,
            'tahun_akademik' => $request->tahun_akademik,
            'penyelenggara' => $request->penyelenggara,
            'tanggal_kegiatan' => $request->tanggal_kegiatan,
            'tanggal_mulai' => $request->tanggal_mulai,
            'tanggal_selesai' => $request->tanggal_selesai,
            'nama_kegiatan' => $request->nama_kegiatan,
            'nama_kegiatan_inggris' => $request->nama_kegiatan_inggris,
            'berkas' => $path,
            'final_score' => -1, // Pending indicator
            'is_verified' => false,
        ]);

        VerifyCertificateJob::dispatch($certificate->id);

        return redirect()
            ->route('result.show', $certificate->id);
    }

    /** Counts this check, or says why it has to wait. A form with errors does not count. */
    private function externalLimitReached(): ?string
    {
        $limits = [
            ['external-check:user:' . Auth::id(), config('services.external_checks.per_hour'), 3600, 'form.limitUser'],
            ['external-check:site', config('services.external_checks.site_per_day'), 86400, 'form.limitSite'],
        ];
        $limits = array_filter($limits, fn ($limit) => $limit[1] > 0);

        foreach ($limits as [$key, $max, , $message]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = RateLimiter::availableIn($key);

                return __($message, ['max' => $max, 'minutes' => (int) ceil($wait / 60), 'hours' => (int) ceil($wait / 3600)]);
            }
        }
        foreach ($limits as [$key, , $seconds]) {
            RateLimiter::hit($key, $seconds);
        }

        return null;
    }

    public function history()
    {
        $histories = Certificate::where('user_id', Auth::id())
            ->orderBy('created_at', 'desc')
            ->paginate(10);
        return view('history', compact('histories'));
    }

    public function showResult($id)
    {
        $certificate = Certificate::where('id', $id)
            ->where('user_id', Auth::id())
            ->firstOrFail();

        if ($certificate->certificate_type === 'internal') {
            return view('internal.result', InternalCheckController::resultData($certificate));
        }

        if ($certificate->overall_status === 'pending') {
            return view('progress', compact('certificate'));
        }

        $ocr = $certificate->ocrResults()->latest()->first();
        $analysis = $certificate->analysisResults()->latest()->first();

        return view('results', [
            'certificate' => $certificate,
            'match_scores' => $analysis->match_scores ?? [],
            'checks' => $analysis->checks ?? [],
            'conclusion' => $analysis->conclusion ?? null,
            'verifikasi_ai' => $this->translateAiResponse($analysis->page_summary ?? null),
            'ocr_text' => $ocr->ocr_text ?? '',
            'google_results' => $analysis->google_results ?? [],
            'font_results' => $analysis->font_results ?? [],
            'ocr_details' => $ocr->ocr_details ?? [],
        ]);
    }

    /**
     * Check status of certificates (used by AJAX polling)
     */
    public function checkStatus(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer'
        ]);

        $ids = $request->input('ids');
        
        // Get certificates that belong to the authenticated user
        $certificates = Certificate::whereIn('id', $ids)
            ->where('user_id', Auth::id())
            ->get(['id', 'final_score', 'verdict', 'failed_at', 'certificate_type', 'internal_verified']);

        $statuses = [];
        foreach ($certificates as $cert) {
            $statuses[$cert->id] = $cert->overall_status;
        }

        return response()->json([
            'statuses' => $statuses
        ]);
    }

    /**
     * Get a temporary signed URL for viewing the certificate file
     */
    public function getCertificateFileUrl($id)
    {
        $certificate = Certificate::where('id', $id)
            ->where('user_id', Auth::id())
            ->firstOrFail();

        // Only external certificates have files
        if ($certificate->certificate_type !== 'external' || empty($certificate->berkas)) {
            return response()->json([
                'success' => false,
                'message' => __('results.noFileUploaded')
            ], 404);
        }

        try {
            // Generate a temporary signed URL (1 hour expiry)
            $url = $certificate->getTemporaryFileUrl(60);
            $fileType = $certificate->file_type;
            $filename = basename($certificate->berkas);

            return response()->json([
                'success' => true,
                'url' => $url,
                'file_type' => $fileType,
                'filename' => $filename
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => __('results.fileUrlError')
            ], 500);
        }
    }

    /**
     * Certificate with suspicious areas marked, for its owner and admins
     */
    public function showHighlight($id)
    {
        return $this->privateImage($id, fn ($certificate) => $certificate->highlightPath());
    }

    public function showPage($id)
    {
        return $this->privateImage($id, fn ($certificate) => $certificate->pagePath());
    }

    private function privateImage($id, callable $path)
    {
        $certificate = Certificate::findOrFail($id);
        abort_unless($certificate->user_id === Auth::id() || Auth::user()->isAdmin(), 404);

        $image = Storage::disk('r2')->get($path($certificate));
        abort_if($image === null, 404);

        return response($image)
            ->header('Content-Type', 'image/jpeg')
            ->header('Cache-Control', 'private, max-age=3600');
    }

    /**
     * Proxy endpoint to serve certificate file directly (bypasses CORS/CSP issues)
     */
    public function getCertificateFileProxy($id)
    {
        $certificate = Certificate::where('id', $id)
            ->where('user_id', Auth::id())
            ->firstOrFail();

        // Only external certificates have files
        if ($certificate->certificate_type !== 'external' || empty($certificate->berkas)) {
            abort(404, __('results.noFileUploaded'));
        }

        try {
            $disk = Storage::disk('r2');
            
            if (!$disk->exists($certificate->berkas)) {
                abort(404, __('results.fileNotFound'));
            }

            $fileContent = $disk->get($certificate->berkas);
            $mimeType = $disk->mimeType($certificate->berkas) ?: 'application/octet-stream';
            $filename = basename($certificate->berkas);

            return response($fileContent, 200)
                ->header('Content-Type', $mimeType)
                ->header('Content-Disposition', 'inline; filename="' . $filename . '"')
                ->header('Cache-Control', 'private, max-age=3600');
        } catch (\Exception $e) {
            \Log::error('Failed to proxy certificate file: ' . $e->getMessage());
            abort(500, __('results.fileUrlError'));
        }
    }
}
