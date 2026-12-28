<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Certificate extends Model
{
    use HasFactory, Prunable;

    protected $fillable = [
        'user_id',
        'event_id',
        'public_token',
        'certificate_type',
        'nim',
        'internal_verified',
        'internal_verification_notes',
        'nama',
        'tahun_akademik',
        'penyelenggara',
        'tanggal_kegiatan',
        'tanggal_mulai',
        'tanggal_selesai',
        'nama_kegiatan',
        'nama_kegiatan_inggris',
        'berkas',
        'file_hash',
        'certificate_number',
        'is_verified',
        'verdict',
        'failed_at',
        'final_score',
    ];

    /**
     * How much each check says about authenticity. Chosen by judgement, not measured.
     * The six checks of an external certificate without an official QR code add up to 100.
     */
    public const CHECK_WEIGHTS = [
        'event_evidence' => 25,
        'official' => 25,
        'attendance' => 25,
        'name' => 20,
        'tamper' => 20,
        'event_name' => 15,
        'nim' => 15,
        'organizer' => 10,
        'date' => 10,
    ];

    protected $casts = [
        'is_verified' => 'boolean',
        'internal_verified' => 'boolean',
        'final_score' => 'float',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * Finished checks of the same certificate: same file, or same event and person.
     */
    public function sameCertificate()
    {
        return static::whereNotNull('verdict')->where(function ($query) {
            if ($this->certificate_type === 'internal') {
                $query->where(fn ($same) => $same->where('event_id', $this->event_id)->where('nim', $this->nim));
            } else {
                $query->where(fn ($same) => $same->where('certificate_type', 'external')
                    ->where('nama', $this->nama)->whereIn('nama_kegiatan', $this->eventNameVariants()));
            }
            if ($this->file_hash) {
                $query->orWhere('file_hash', $this->file_hash);
            }
        });
    }

    /**
     * Other spellings of this event name in earlier checks, such as a typo or other punctuation.
     */
    private function eventNameVariants(): array
    {
        return static::where('certificate_type', 'external')->distinct()->pluck('nama_kegiatan')
            ->filter(fn ($name) => self::sameEventName($name, $this->nama_kegiatan))
            ->push($this->nama_kegiatan)->all();
    }

    /**
     * Long words may differ by a typo. Short words and words with a digit must be equal,
     * so "Batch 1" and "Batch 2", or "Level A" and "Level B", stay different events.
     */
    public static function sameEventName(?string $first, ?string $second): bool
    {
        [$a, $b] = array_map(
            fn ($name) => preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($name ?? '')), -1, PREG_SPLIT_NO_EMPTY),
            [$first, $second]
        );
        if (implode('', $a) === implode('', $b)) {
            return $a !== [];
        }
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $i => $word) {
            $length = min(strlen($word), strlen($b[$i]));
            $typos = $length < 5 || preg_match('/\d/', $word . $b[$i]) ? 0 : ($length < 9 ? 1 : 2);
            // Two swapped letters count as one typo
            if (levenshtein($word, $b[$i]) > $typos && !($typos && self::lettersSwapped($word, $b[$i]))) {
                return false;
            }
        }

        return true;
    }

    private static function lettersSwapped(string $a, string $b): bool
    {
        $at = strspn($a ^ $b, "\0");

        return strlen($a) === strlen($b) && substr($a, $at + 2) === substr($b, $at + 2)
            && $a[$at] === $b[$at + 1] && $a[$at + 1] === $b[$at];
    }

    /**
     * Admins see every earlier check, users only their own and guests none,
     * so nobody can look up the verdicts of someone else's NIM.
     */
    public function earlierChecks(?User $viewer)
    {
        if (!$viewer) {
            return collect();
        }

        return $this->sameCertificate()
            ->when($this->id, fn ($query) => $query->where('id', '<', $this->id))
            ->when(!$viewer->isAdmin(), fn ($query) => $query->where('user_id', $viewer->id))
            ->latest('id')->get();
    }

    /**
     * Compares the font of each text with earlier "asli" certificates of the same event.
     * Information only: it does not change the verdict or the score.
     */
    public function fontComparison(array $checks): array
    {
        $signatures = array_filter(array_column($checks, 'font_signature', 'key'));
        $earlier = static::where('certificate_type', 'external')
            ->whereIn('nama_kegiatan', $this->eventNameVariants())
            ->where('verdict', 'asli')
            ->where('id', '<', $this->id)
            ->when($this->file_hash, fn ($query) => $query->where(fn ($other) => $other->whereNull('file_hash')->orWhere('file_hash', '!=', $this->file_hash)))
            ->with('analysisResults')
            ->latest('id')->take(20)->get()
            // The same file checked twice counts once
            ->unique(fn ($other) => $other->file_hash ?? $other->id)
            ->map(fn ($other) => array_filter(array_column($other->analysisResults->sortByDesc('id')->first()->checks ?? [], 'font_signature', 'key')))
            ->filter();

        $fields = [];
        foreach ($checks as $check) {
            if (empty($check['found'])) {
                continue;
            }
            $others = $earlier->pluck($check['key'])->filter();
            $mine = $signatures[$check['key']] ?? null;
            $same = $mine ? $others->filter(fn ($other) => self::fontSimilarity($mine, $other) >= config('services.fonts.match'))->count() : 0;
            $fields[$check['key']] = [
                'status' => !$mine || $others->isEmpty() ? 'unclear' : ($same ? 'same' : 'different'),
                'same' => $same,
                'total' => $others->count(),
            ];
        }

        return ['certificates' => $earlier->count(), 'fields' => $fields];
    }

    /**
     * Cosine similarity of two signatures from FastAPI/model/font_signature.py.
     */
    private static function fontSimilarity(string $first, string $second): float
    {
        [$a, $b] = [array_values(unpack('c*', base64_decode($first))), array_values(unpack('c*', base64_decode($second)))];
        if (count($a) !== count($b)) {
            return 0;
        }
        $dot = $lengthA = $lengthB = 0;
        foreach ($a as $i => $value) {
            $dot += $value * $b[$i];
            $lengthA += $value ** 2;
            $lengthB += $b[$i] ** 2;
        }

        return $lengthA && $lengthB ? $dot / sqrt($lengthA * $lengthB) : 0;
    }

    /**
     * Number such as "No. 756/AKDL/LABIF/2025" in the text read from a certificate.
     */
    public static function findNumber(?string $text): ?string
    {
        return preg_match('~\b(?:No|Nomor|Number)\b[\s.:]*([A-Z0-9][\w.-]*(?:/[\w.-]+){2,})~i', $text ?? '', $match)
            ? mb_substr(mb_strtoupper(rtrim($match[1], '.-')), 0, 100)
            : null;
    }

    /**
     * Whether an earlier "asli" certificate of another person has the same number.
     */
    public function numberUsedBySomeoneElse(): bool
    {
        return $this->certificate_number && static::where('certificate_number', $this->certificate_number)
            ->where('id', '<', $this->id)
            ->where('verdict', 'asli')
            ->get(['nim', 'nama'])
            ->contains(fn ($other) => $this->nim && $other->nim
                ? $other->nim !== $this->nim
                : mb_strtolower(trim($other->nama)) !== mb_strtolower(trim($this->nama)));
    }

    /**
     * Guest checks are only kept for a day.
     */
    public function prunable()
    {
        return static::whereNull('user_id')->whereNotNull('public_token')->where('created_at', '<', now()->subDay());
    }

    protected function pruning(): void
    {
        $this->deleteFile();
    }

    /**
     * Copy of the certificate with the suspicious areas marked.
     */
    public function highlightPath(): string
    {
        return "highlights/{$this->id}.jpg";
    }

    /**
     * The certificate as an image, used to show where each text was found.
     */
    public function pagePath(): string
    {
        return "pages/{$this->id}.jpg";
    }

    public function deleteFile(): void
    {
        if ($this->berkas) {
            Storage::disk('r2')->delete($this->berkas);
            $this->forceFill(['berkas' => null])->save();
        }
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function ocrResults()
    {
        return $this->hasMany(CertificateOcrResult::class);
    }

        public function analysisResults()
    {
        return $this->hasMany(CertificateAnalysisResult::class);
    }

    /**
     * Get the status change logs for this certificate.
     */
    public function statusLogs()
    {
        return $this->hasMany(CertificateStatusLog::class)->orderBy('created_at', 'desc');
    }

    /**
     * Get the latest status log.
     */
    public function latestStatusLog()
    {
        return $this->hasOne(CertificateStatusLog::class)->latestOfMany();
    }

    /**
     * Check if this certificate has been manually reviewed by admin.
     */
    public function wasManuallyReviewed(): bool
    {
        return $this->statusLogs()->exists();
    }

    /**
     * Get a temporary signed URL for viewing the certificate file.
     * URL expires after 60 minutes (1 hour).
     */
    public function getTemporaryFileUrl(int $expirationMinutes = 60): ?string
    {
        if (empty($this->berkas)) {
            return null;
        }

        try {
            return Storage::disk('r2')->temporaryUrl(
                $this->berkas,
                now()->addMinutes($expirationMinutes)
            );
        } catch (\Exception $e) {
            \Log::error('Failed to generate temporary URL for certificate: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Get the file extension/type of the certificate.
     */
    public function getFileTypeAttribute(): ?string
    {
        if (empty($this->berkas)) {
            return null;
        }

        $extension = strtolower(pathinfo($this->berkas, PATHINFO_EXTENSION));
        
        return match ($extension) {
            'pdf' => 'pdf',
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp' => 'image',
            default => 'unknown',
        };
    }
    
    public function getOverallStatusAttribute(): string
    {
        if ($this->failed_at) {
            return 'failed';
        }

        // Still processing (final_score is -1)
        if ($this->final_score < 0) {
            return 'pending';
        }

        // Older rows have no verdict: a score or a typed NIM never proved anything
        return match ($this->verdict) {
            'asli' => 'verified',
            'palsu' => 'not_verified',
            default => 'suspicious',
        };
    }

    /**
     * Get the human-readable status text.
     */
    public function getStatusTextAttribute(): string
    {
        $status = $this->overall_status;

        if ($status === 'pending') {
            return __('results.pending');
        }

        if ($status === 'failed') {
            return __('results.failed');
        }

        return match ($status) {
            'verified' => __('results.verdictAsli'),
            'not_verified' => __('results.verdictPalsu'),
            default => __('results.verdictTidakPasti'),
        };
    }

    private function latestChecks()
    {
        return collect($this->analysisResults()->latest('id')->first()?->checks);
    }

    /**
     * Points of one check as [points, weight], or null when it could not be done.
     */
    public static function checkPoints(array $check): ?array
    {
        $weight = self::CHECK_WEIGHTS[$check['key']] ?? null;
        if (!$weight || in_array($check['status'], ['skipped', 'info'], true)) {
            return null;
        }
        $share = match (true) {
            $check['status'] === 'pass' => 1,
            // Text that is almost right earns its similarity
            $check['code'] === 'text_partial' => ($check['score'] ?? 0) / 100,
            // The event exists, only its date is not proven
            $check['code'] === 'evidence_no_date' => 0.6,
            default => 0,
        };

        return [(int) round($weight * $share), $weight];
    }

    /**
     * The file info row as one line of text.
     */
    public static function fileInfoText(array $check): string
    {
        $day = fn ($value) => \Carbon\Carbon::parse($value)->locale(app()->getLocale())->isoFormat('D MMMM YYYY');

        return implode(' ', array_filter([
            $check['app'] ? __('results.fileApp', ['app' => $check['app']]) : null,
            $check['created'] ? __('results.fileCreated', ['date' => $day($check['created'])]) : null,
            $check['before_event'] ? __('results.fileBeforeEvent') : null,
            $check['modified'] ? __('results.fileModified', ['date' => $day($check['modified'])]) : null,
            $check['resaved'] ? __('results.fileResaved') : null,
            __('results.reason_file_info'),
        ]));
    }

    /**
     * Total of all checks as [points, possible points, percent]. Checks that could not be done do not count.
     * Not a chance of being authentic: one failed check can be enough for "palsu".
     */
    public function getCheckScoreAttribute(): ?array
    {
        $points = $this->latestChecks()->map(fn ($check) => self::checkPoints($check))->filter();
        if ($points->isEmpty()) {
            return null;
        }
        $earned = $points->sum(fn ($pair) => $pair[0]);
        $possible = $points->sum(fn ($pair) => $pair[1]);

        return [$earned, $possible, (int) round(100 * $earned / $possible)];
    }

    /**
     * Why a certificate is "tidak bisa dipastikan": something looks wrong, or only proof is missing.
     * Null for every other status and for older rows without checks.
     */
    public function getUnclearNoteAttribute(): ?string
    {
        $checks = $this->overall_status === 'suspicious' ? $this->latestChecks() : collect();
        if ($checks->isEmpty()) {
            return null;
        }

        $onlyProofMissing = $checks->every(fn ($check) => in_array($check['status'], ['pass', 'skipped', 'info'], true)
            || in_array($check['code'], ['evidence_not_found', 'evidence_no_date', 'search_empty', 'search_unavailable', 'tamper_plain_image'], true));

        return __($onlyProofMissing ? 'results.unclearNoProof' : 'results.unclearLook');
    }

    /**
     * Get the academic year display value.
     * If tahun_akademik is filled, use it directly.
     * If empty, generate from created_at date:
     * - July-December (months 7-12) = Odd Semester = Year X/X+1
     * - January-June (months 1-6) = Even Semester = Year (X-1)/X
     */
    public function getAcademicYearDisplayAttribute(): string
    {
        // If tahun_akademik has value, return as-is
        if (!empty($this->tahun_akademik)) {
            return $this->tahun_akademik;
        }

        // Generate from created_at
        $date = $this->created_at ?? now();
        $month = (int) $date->format('n'); // 1-12
        $year = (int) $date->format('Y');

        if ($month >= 7) {
            // July-December: Odd Semester (Ganjil) = Year/Year+1
            return $year . '/' . ($year + 1);
        } else {
            // January-June: Even Semester (Genap) = (Year-1)/Year
            return ($year - 1) . '/' . $year;
        }
    }
}

