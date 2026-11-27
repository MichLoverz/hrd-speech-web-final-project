<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Score extends Model
{
    use HasFactory;

    protected $fillable = [
        'analysis_result_id',
        'criterion_id',
        'score',
        'rationale',
        'strengths',
        'weaknesses',
        'edited_by_human',
        'ai_original',
    ];

    /** The fields HRD may change; also the shape of `ai_original`. */
    public const EDITABLE = ['score', 'rationale', 'strengths', 'weaknesses'];

    protected function casts(): array
    {
        return [
            'score' => 'float',
            'strengths' => 'array',
            'weaknesses' => 'array',
            'edited_by_human' => 'boolean',
            'ai_original' => 'array',
        ];
    }

    /** Current values in the `ai_original` shape, so the two compare field by field. */
    public function currentValues(): array
    {
        return self::normalize([
            'score' => $this->score,
            'rationale' => $this->rationale,
            'strengths' => $this->strengths,
            'weaknesses' => $this->weaknesses,
        ]);
    }

    /**
     * One canonical form for comparison. Compared strictly afterwards, because loosely
     * null == 0.0: "AI gave no score" and "HRD gave 0" must count as a change.
     */
    public static function normalize(array $v): array
    {
        $list = fn ($x) => array_values(array_map(fn ($s) => trim((string) $s), (array) ($x ?? [])));

        return [
            'score' => ($v['score'] ?? null) === null ? null : (float) $v['score'],
            'rationale' => trim((string) ($v['rationale'] ?? '')),
            'strengths' => $list($v['strengths'] ?? []),
            'weaknesses' => $list($v['weaknesses'] ?? []),
        ];
    }

    /** Fields whose current value differs from the AI draft (empty = untouched). */
    public function changedFields(): array
    {
        if ($this->ai_original === null) {
            return [];
        }
        $original = self::normalize($this->ai_original);
        $current = $this->currentValues();

        return array_values(array_filter(self::EDITABLE, fn ($f) => $current[$f] !== $original[$f]));
    }

    public function analysisResult(): BelongsTo
    {
        return $this->belongsTo(AnalysisResult::class);
    }

    public function criterion(): BelongsTo
    {
        return $this->belongsTo(Criterion::class);
    }

    public function evidenceQuotes(): HasMany
    {
        return $this->hasMany(EvidenceQuote::class);
    }
}
