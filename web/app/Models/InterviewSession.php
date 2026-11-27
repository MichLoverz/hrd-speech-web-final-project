<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Services\Billing\Quota;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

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
            'audio_purged_at' => 'datetime',
            'quota_counted_at' => 'datetime',
            'audio_retention_days' => 'integer',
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

    /** Folder holding every audio file of this session (live PCM/WAV and per-question WAVs). */
    public function recordingsDir(): string
    {
        return "recordings/{$this->id}";
    }

    /**
     * The moment the retention period counts from (ADR-013). Finished: when the interview ended.
     * Still being recorded: the newest audio file, so an old draft recorded today is never
     * purged mid-interview, while an abandoned recording still expires eventually.
     */
    public function audioRetentionStart(): Carbon
    {
        if (! in_array($this->status, ['draft', 'recording'], true)) {
            return $this->ended_at ?? $this->created_at;
        }
        $newest = collect(Storage::allFiles($this->recordingsDir()))->map(fn ($f) => Storage::lastModified($f))->max();

        return $newest ? Carbon::createFromTimestamp($newest) : ($this->started_at ?? $this->created_at);
    }

    /** When this session's audio is (or was due to be) deleted; null = never (test data) or already gone. */
    public function audioExpiresAt(): ?Carbon
    {
        if ($this->is_test_data || $this->audio_purged_at) {
            return null;
        }

        return $this->audioRetentionStart()->copy()->addDays(app(Quota::class)->retentionDays($this));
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
