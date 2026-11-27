<?php

namespace Tests\Feature;

use App\Models\Answer;
use App\Models\Candidate;
use App\Models\InterviewSession;
use App\Models\JobOpening;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Audio retention (ADR-013): the consent text promises deletion after N days, and
 * hirenote:purge-audio keeps that promise for participant sessions only.
 */
class PurgeAudioTest extends TestCase
{
    use RefreshDatabase;

    private User $hrd;
    private JobOpening $opening;
    private int $qid;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['hirenote.recording_retention_days' => 30]);
        $this->hrd = User::factory()->create(['role' => User::ROLE_HRD]);
        $this->opening = JobOpening::factory()->for($this->hrd, 'creator')->create();
        $this->qid = $this->opening->criteria()->create(['name' => 'Teknis', 'weight' => 1])
            ->questions()->create(['text' => 'Ceritakan proyek Anda.', 'position' => 1])->id;
    }

    /** A session with a session WAV and one answer WAV, finished $daysAgo days ago. */
    private function recordedSession(int $daysAgo, array $attrs = []): InterviewSession
    {
        $s = InterviewSession::create(['candidate_id' => Candidate::factory()->for($this->opening)->create()->id,
            'interviewer_id' => $this->hrd->id, 'status' => 'ready_for_review', 'ended_at' => now()->subDays($daysAgo),
            'audio_path' => 'placeholder'] + $attrs);
        $s->panel()->sync([$this->hrd->id]);
        Storage::put("recordings/{$s->id}/session.wav", 'RIFF');
        Storage::put("recordings/{$s->id}/answer-1.wav", 'RIFF');
        $s->update(['audio_path' => "recordings/{$s->id}/session.wav"]);
        Answer::create(['interview_session_id' => $s->id, 'question_id' => $this->qid, 'transcript_raw' => 'Saya membangun API.',
            'audio_path' => "recordings/{$s->id}/answer-1.wav"]);

        return $s;
    }

    public function test_expired_participant_audio_is_deleted_and_the_text_kept(): void
    {
        $old = $this->recordedSession(31);
        $recent = $this->recordedSession(29);
        $test = $this->recordedSession(400, ['is_test_data' => true]);

        $this->artisan('hirenote:purge-audio')->assertSuccessful();

        $this->assertSame([], Storage::allFiles("recordings/{$old->id}"));
        $old->refresh();
        $this->assertNull($old->audio_path);
        $this->assertNotNull($old->audio_purged_at);
        $this->assertNull($old->answers()->first()->audio_path);
        $this->assertSame('Saya membangun API.', $old->answers()->first()->transcript_raw, 'only the audio goes');

        $this->assertCount(2, Storage::allFiles("recordings/{$recent->id}"), 'inside the retention period');
        $this->assertCount(2, Storage::allFiles("recordings/{$test->id}"), 'test data is exempt (ADR-013)');

        $this->actingAs($this->hrd)->get(route('interview-sessions.show', $old))->assertSee('Audio dihapus');
        $this->actingAs($this->hrd)->get(route('interview-sessions.show', $recent))->assertSee('Audio disimpan sampai');
        $this->actingAs($this->hrd)->get(route('interview-sessions.show', $test))->assertSee('audio tidak dihapus otomatis');

        // Idempotent: nothing left to do, and it says which session goes next under which period.
        // (One expectation per output line: Laravel matches each line against a single expectation.)
        $next = $recent->fresh()->audioExpiresAt()->format('Y-m-d H:i');
        $this->artisan('hirenote:purge-audio')
            ->expectsOutputToContain("Tidak ada audio peserta yang melewati masa simpannya. Berikutnya: sesi #{$recent->id} pada {$next} (masa simpan 30 hari).")
            ->assertSuccessful();
    }

    public function test_dry_run_deletes_nothing(): void
    {
        $old = $this->recordedSession(60);
        $this->artisan('hirenote:purge-audio --dry-run')->expectsOutputToContain('Belum ada yang dihapus')->assertSuccessful();
        $this->assertCount(2, Storage::allFiles("recordings/{$old->id}"));
        $this->assertNull($old->fresh()->audio_purged_at);
    }

    public function test_an_old_session_recorded_today_is_not_purged_mid_interview(): void
    {
        $s = $this->recordedSession(0, ['status' => 'recording', 'ended_at' => null]);
        $s->forceFill(['created_at' => now()->subDays(90), 'started_at' => now()->subDays(90)])->save();

        $this->artisan('hirenote:purge-audio')->assertSuccessful();
        $this->assertCount(2, Storage::allFiles("recordings/{$s->id}"), 'retention counts from the newest audio file');
    }

    public function test_a_draft_without_audio_is_not_marked_purged(): void
    {
        $draft = InterviewSession::create(['candidate_id' => Candidate::factory()->for($this->opening)->create()->id,
            'interviewer_id' => $this->hrd->id]);
        $draft->forceFill(['created_at' => now()->subDays(90)])->save();

        $this->artisan('hirenote:purge-audio')->assertSuccessful();
        $this->assertNull($draft->fresh()->audio_purged_at, 'audio recorded into it later must still expire');
    }

    public function test_consent_quotes_the_owners_plan_retention_and_freezes_it(): void
    {
        config(['plans.plans.free.retention_days' => 90]);
        $s = $this->recordedSession(0, ['status' => 'draft', 'ended_at' => null]);
        $this->actingAs($this->hrd)->get(route('recording.consent', $s))->assertSee('paling lama 90 hari');

        // Agreeing freezes the promise: a later, shorter plan does not shorten it (ADR-015).
        $this->actingAs($this->hrd)->post(route('recording.consent.store', $s), ['agree' => '1']);
        $this->assertSame(90, $s->fresh()->audio_retention_days);
        config(['plans.plans.free.retention_days' => 30]);
        $this->assertSame(90, app(\App\Services\Billing\Quota::class)->retentionDays($s->fresh()));
        $this->assertTrue($s->fresh()->audioExpiresAt()->greaterThan(now()->addDays(89)));
    }
}
