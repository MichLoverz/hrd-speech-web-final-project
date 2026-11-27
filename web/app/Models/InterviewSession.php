<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InterviewSession extends Model
{
    use HasFactory;

    public const STATUSES = [
        'draft', 'recording', 'transcribing', 'analyzing', 'ready_for_review', 'approved',
    ];

    protected $fillable = [
        'candidate_id',
        'interviewer_id',
        'started_at',
        'ended_at',
        'status',
        'notes',
        'recording_mode',
        'audio_path',
        'audio_duration_ms',
        'asr_model',
        'speaker_model',
        'is_test_data',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'is_test_data' => 'boolean',
            'reset_count' => 'integer',
            'scorecard_runs' => 'integer',
        ];
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    /** Lead interviewer. */
    public function interviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'interviewer_id');
    }

    /** Full interview panel (many-to-many via pivot). */
    public function panel(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'interview_session_interviewers')
            ->withTimestamps();
    }

    public function answers(): HasMany
    {
        return $this->hasMany(Answer::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class);
    }

    /** All transcript segments of the session (continuous-interview mode), in stream order. */
    public function transcriptSegments(): HasMany
    {
        return $this->hasMany(TranscriptSegment::class)->orderBy('start_ms')->orderBy('id');
    }

    /** Human scorecards, one per rater. */
    public function manualAssessments(): HasMany
    {
        return $this->hasMany(ManualAssessment::class);
    }

    /** One AI scorecard per session (one-to-one). */
    public function analysisResult(): HasOne
    {
        return $this->hasOne(AnalysisResult::class);
    }

    public function hasConsent(): bool
    {
        return $this->consents()->exists();
    }

    /** True only if the candidate agreed to wording that covers sending the transcript to an external LLM. */
    public function allowsExternalAi(): bool
    {
        return $this->consents()->whereIn('consent_text_version', Consent::EXTERNAL_AI_VERSIONS)->exists();
    }

    /** "Ulangi rekaman" left for this user; null = unlimited (admin). ADR-012. */
    public function resetsLeft(User $user): ?int
    {
        return $user->isAdmin() ? null : max(0, (int) config('hirenote.max_resets') - (int) $this->reset_count);
    }

    /** Scorecard generations left for this user; null = unlimited (admin). ADR-012. */
    public function scorecardRunsLeft(User $user): ?int
    {
        return $user->isAdmin() ? null : max(0, (int) config('hirenote.max_scorecard_runs') - (int) $this->scorecard_runs);
    }

    /** An approved session is a finished record: nothing about its recording, transcript or scorecard changes. */
    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    /**
     * Blind rating (ADR-004): a rater sees the AI draft only after submitting their own scores.
     * Test sessions are exempt (nobody's score is at stake), and so are admins.
     */
    public function aiDraftVisibleTo(User $user): bool
    {
        return $this->is_test_data
            || $user->isAdmin()
            || $this->manualAssessments()->where('rater_id', $user->id)->whereNotNull('submitted_at')->exists();
    }
}
