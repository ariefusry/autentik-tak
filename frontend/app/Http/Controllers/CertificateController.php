<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Certificate;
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
        
        // Ambil data ocr_details asli
        $ocrDetails = $ocr->ocr_details ?? [];

        // --- LOGIKA VALIDASI FONT (OPTIMIZED) ---
        // 1. Cari font dari sertifikat lain dengan nama kegiatan yang sama
        $existingFonts = [];
        $otherCertificates = Certificate::where('nama_kegiatan', $certificate->nama_kegiatan)
            ->where('id', '!=', $certificate->id) // Jangan bandingkan dengan diri sendiri
            ->whereHas('ocrResults')
            ->with('ocrResults')
            ->get();

        foreach ($otherCertificates as $otherCert) {
            foreach ($otherCert->ocrResults as $otherOcr) {
                $otherDetails = $otherOcr->ocr_details ?? [];
                foreach ($otherDetails as $detail) {
                    if (!empty($detail['font']['class'])) {
                        $existingFonts[] = $detail['font']['class'];
                    }
                }
            }
        }
        $existingFonts = array_unique($existingFonts); // Hilangkan duplikasi

        // 2. Lakukan perbandingan font pada sertifikat saat ini
        foreach ($ocrDetails as &$item) {
        
            if (empty($item['font']) || empty($item['font']['class'])) {
                continue;
            }
        
            $confidence = (float) ($item['font']['confidence'] ?? 0);
            $detectedFont = trim($item['font']['class']);
        
            // 1️⃣ UNKNOWN hanya untuk confidence rendah
            if ($confidence < 0.2) {
                $item['font']['class'] = 'UNKNOWN';
                $item['font']['status'] = 'unknown';
                continue;
            }
        
            // 2️⃣ Jika belum ada reference font sama sekali
            if (empty($existingFonts)) {
                $item['font']['status'] = 'no_reference';
                $item['font']['reference_font'] = null;
                continue;
            }
        
            // 3️⃣ Bandingkan dengan reference
            if (in_array($detectedFont, $existingFonts)) {
                $item['font']['status'] = 'match';
            } else {
                $item['font']['status'] = 'mismatch';
            }
        
            $item['font']['reference_font'] = implode(', ', $existingFonts);
        }



        // --- END LOGIKA VALIDASI FONT ---

        return view('results', [
            'certificate' => $certificate,
            'match_scores' => $analysis->match_scores ?? [],
            'checks' => $analysis->checks ?? [],
            'conclusion' => $analysis->conclusion ?? null,
            'verifikasi_ai' => $this->translateAiResponse($analysis->page_summary ?? null),
            'ocr_text' => $ocr->ocr_text ?? '',
            'google_results' => $analysis->google_results ?? [],
            'font_results' => $analysis->font_results ?? [],
            'ocr_details' => $ocrDetails, // Kirim ocrDetails yang sudah diperbarui statusnya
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
