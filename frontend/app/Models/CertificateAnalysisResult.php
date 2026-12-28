<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CertificateAnalysisResult extends Model
{
    use HasFactory;

    protected $fillable = [
        'certificate_id',
        'google_results',
        'font_results',
        'match_scores',
        'checks',
        'verifikasi_ai',
        'analysis_version',
    ];

    protected $casts = [
        'google_results' => 'array',
        'font_results'   => 'array',
        'match_scores'   => 'array',
        'checks'         => 'array',
    ];

    public function certificate()
    {
        return $this->belongsTo(Certificate::class);
    }

    /**
     * FastAPI puts the conclusion of all checks before the summary of the event page.
     */
    private function splitAiText(): array
    {
        $text = (string) $this->verifikasi_ai;
        if (!str_starts_with($text, 'Simpulan: ')) {
            return [null, $this->verifikasi_ai];
        }

        return array_pad(explode("\n\n", substr($text, strlen('Simpulan: ')), 2), 2, null);
    }

    public function getConclusionAttribute(): ?string
    {
        return $this->splitAiText()[0];
    }

    public function getPageSummaryAttribute(): ?string
    {
        return $this->splitAiText()[1];
    }
}
