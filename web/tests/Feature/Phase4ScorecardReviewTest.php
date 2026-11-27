<?php

namespace Tests\Feature;

use App\Models\AnalysisResult;
use App\Models\Answer;
use App\Models\Candidate;
use App\Models\InterviewSession;
use App\Models\JobOpening;
use App\Models\ManualAssessment;
use App\Models\Score;
use App\Models\TranscriptSegment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * HRD review of the AI scorecard: edits measured against the AI draft, approval by the owning HRD
 * only after their own blind rating, the lock an approval puts on the session, and admin-only un-approve.
 * No LLM involved: the scorecard is written straight into the database as the generator would.
 */
class Phase4ScorecardReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $hrd;
    private User $interviewer;
    private User $admin;
    private InterviewSession $session;
    private AnalysisResult $result;
    private Score $tech;
    private Score $team;
    private Answer $answer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrd = User::factory()->create(['role' => User::ROLE_HRD]);
        $this->interviewer = User::factory()->create(['role' => User::ROLE_INTERVIEWER]);
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $opening = JobOpening::factory()->for($this->hrd, 'creator')->create();
        $techC = $opening->criteria()->create(['name' => 'Pengalaman teknis', 'weight' => 3]);
        $teamC = $opening->criteria()->create(['name' => 'Kerja tim', 'weight' => 1]);
        $q = $techC->questions()->create(['text' => 'Bagaimana menangani query lambat?', 'position' => 1]);

        $this->session = InterviewSession::create(['candidate_id' => Candidate::factory()->for($opening)->create()->id,
            'interviewer_id' => $this->interviewer->id, 'status' => 'ready_for_review', 'is_test_data' => false,
            'recording_mode' => 'interview']);
        $this->session->panel()->sync([$this->interviewer->id, $this->hrd->id]);

        $this->answer = Answer::create(['interview_session_id' => $this->session->id, 'question_id' => $q->id,
            'transcript_raw' => 'Saya cek slow query log dulu.']);
        TranscriptSegment::create(['interview_session_id' => $this->session->id, 'answer_id' => $this->answer->id,
            'speaker' => 'candidate', 'text' => 'Saya cek slow query log dulu.', 'start_ms' => 0, 'end_ms' => 2000, 'is_final' => true]);

        $this->result = AnalysisResult::create(['interview_session_id' => $this->session->id, 'status' => 'draft',
            'overall_summary' => 'Ringkasan AI.', 'raw_json' => ['response' => ['overall_summary' => 'Ringkasan AI.']]]);
        $make = function ($criterion, ?float $score, string $why) {
            $values = ['score' => $score, 'rationale' => $why, 'strengths' => ['Terukur'], 'weaknesses' => []];

            return $this->result->scores()->create($values + ['criterion_id' => $criterion->id, 'ai_original' => Score::normalize($values)]);
        };
        $this->tech = $make($techC, 7.5, 'Langkah jelas.');
        $this->team = $make($teamC, null, 'Tidak ada bukti.');
    }

    private function submitManual(User $rater): void
    {
        ManualAssessment::create(['interview_session_id' => $this->session->id, 'rater_id' => $rater->id, 'submitted_at' => now()]);
    }

    private function form(array $tech = [], array $team = [], string $summary = 'Ringkasan AI.'): array
    {
        $row = fn (Score $s, array $o) => array_merge(['score' => $s->score === null ? '' : (string) $s->score,
            'rationale' => $s->rationale, 'strengths' => implode("\n", $s->strengths), 'weaknesses' => ''], $o);

        return ['overall_summary' => $summary, 'scores' => [$this->tech->id => $row($this->tech, $tech), $this->team->id => $row($this->team, $team)]];
    }

    public function test_hrd_edits_are_measured_against_the_ai_draft(): void
    {
        $this->submitManual($this->hrd);

        $this->actingAs($this->hrd)->get(route('scorecard.edit', $this->session))->assertOk()->assertSee('versi AI: 7,5/10');

        // "No score" -> 0 is a change, although null == 0.0 in PHP.
        $this->actingAs($this->hrd)->put(route('scorecard.update', $this->session),
            $this->form(['score' => '6', 'strengths' => "Terukur\n\n  Rapi  "], ['score' => '0']))->assertRedirect();

        $tech = $this->tech->fresh();
        $this->assertSame(6.0, $tech->score);
        $this->assertSame(['Terukur', 'Rapi'], $tech->strengths, 'one point per line, blanks dropped');
        $this->assertSame(['score', 'strengths'], $tech->changedFields());
        $this->assertTrue($tech->edited_by_human);
        $this->assertSame(7.5, $tech->ai_original['score'], 'AI draft untouched');
        $this->assertSame(0.0, $this->team->fresh()->score);
        $this->assertTrue($this->team->fresh()->edited_by_human);
        $result = $this->result->fresh();
        $this->assertSame(['edited', $this->hrd->id], [$result->status, $result->edited_by]);

        $this->actingAs($this->hrd)->get(route('interview-sessions.show', $this->session))
            ->assertSee('draf, disunting HRD')->assertSee('diubah HRD')->assertSee('versi AI: 7,5/10');

        // Changing everything back clears the flags: the comparison is with the draft, not the last save.
        $this->actingAs($this->hrd)->put(route('scorecard.update', $this->session),
            $this->form(['score' => '7.5'], ['score' => '']));
        $this->assertFalse($this->tech->fresh()->edited_by_human);
        $this->assertFalse($this->team->fresh()->edited_by_human);
        $this->assertSame(['draft', null], [$this->result->fresh()->status, $this->result->fresh()->edited_by]);

        // A summary edit alone counts too.
        $this->actingAs($this->hrd)->put(route('scorecard.update', $this->session), $this->form(summary: 'Ringkasan HRD.'));
        $this->assertSame('edited', $this->result->fresh()->status);
    }

    public function test_off_scale_scores_are_rejected(): void
    {
        $this->submitManual($this->hrd);
        $this->actingAs($this->hrd)->put(route('scorecard.update', $this->session), $this->form(['score' => '7.3']))
            ->assertSessionHasErrors("scores.{$this->tech->id}.score");
        $this->assertSame(7.5, $this->tech->fresh()->score);
    }

    public function test_only_the_owning_hrd_who_has_rated_may_review(): void
    {
        // Panel interviewer: may view the session, may not edit or approve.
        $this->submitManual($this->interviewer);
        $this->actingAs($this->interviewer)->get(route('scorecard.edit', $this->session))->assertForbidden();
        $this->actingAs($this->interviewer)->post(route('scorecard.approve', $this->session))->assertForbidden();
        $this->actingAs($this->interviewer)->get(route('interview-sessions.show', $this->session))
            ->assertOk()->assertDontSee('>Setujui<', false)->assertDontSee('>Sunting<', false);

        // Owning HRD before their own blind rating: sent back, nothing approved.
        $this->actingAs($this->hrd)->post(route('scorecard.approve', $this->session))->assertSessionHas('status');
        $this->actingAs($this->hrd)->get(route('scorecard.edit', $this->session))->assertRedirect();
        $this->assertSame('ready_for_review', $this->session->fresh()->status);

        $this->submitManual($this->hrd);
        $this->actingAs($this->hrd)->get(route('interview-sessions.show', $this->session))
            ->assertSee('>Setujui<', false)->assertSee('>Sunting<', false);
    }

    public function test_approval_locks_the_session_and_only_admin_can_undo_it(): void
    {
        $this->submitManual($this->hrd);
        $this->actingAs($this->hrd)->put(route('scorecard.update', $this->session), $this->form(['score' => '6']));
        $this->actingAs($this->hrd)->post(route('scorecard.approve', $this->session))->assertRedirect();

        $this->assertSame('approved', $this->session->fresh()->status);
        $result = $this->result->fresh();
        $this->assertSame(['approved', $this->hrd->id], [$result->status, $result->approved_by]);
        $this->assertNotNull($result->approved_at);

        $show = route('interview-sessions.show', $this->session);
        $this->actingAs($this->hrd)->get($show)->assertSee('Disetujui oleh')->assertDontSee('Koreksi transkrip')
            ->assertDontSee('Ulangi rekaman')->assertDontSee('>Batalkan persetujuan<', false);

        // Every route that changes the session is refused, page and JSON alike.
        $segment = TranscriptSegment::first();
        $refused = [
            ['patch', route('answers.transcript', $this->answer), ['transcript_edited' => 'diubah']],
            ['post', route('live.reset', $this->session), []],
            ['post', route('live.rebuild', $this->session), []],
            ['patch', route('segments.update', $segment), ['speaker' => 'interviewer']],
            ['post', route('scorecard.store', $this->session), []],
            ['put', route('scorecard.update', $this->session), $this->form(['score' => '1'])],
            ['get', route('scorecard.edit', $this->session), []],
            ['get', route('live.show', $this->session), []],
        ];
        foreach ($refused as [$method, $url, $data]) {
            $this->actingAs($this->hrd)->$method($url, $data)->assertRedirect($show);
        }
        $this->actingAs($this->hrd)->postJson(route('live.segments', $this->session), [])->assertStatus(409);

        $this->assertNull($this->answer->fresh()->transcript_edited);
        $this->assertSame('candidate', $segment->fresh()->speaker);
        $this->assertSame(6.0, $this->tech->fresh()->score);
        $this->assertSame('approved', $this->session->fresh()->status);

        // HRD cannot take the approval back; admin can, and the edits survive.
        $this->actingAs($this->hrd)->delete(route('scorecard.unapprove', $this->session))->assertForbidden();
        $this->actingAs($this->admin)->get($show)->assertSee('>Batalkan persetujuan<', false);
        $this->actingAs($this->admin)->delete(route('scorecard.unapprove', $this->session))->assertRedirect();

        $this->assertSame('ready_for_review', $this->session->fresh()->status);
        $result = $this->result->fresh();
        $this->assertSame(['edited', null, null], [$result->status, $result->approved_by, $result->approved_at]);
        $this->assertSame(6.0, $this->tech->fresh()->score);
    }

    public function test_a_session_still_recording_cannot_be_approved(): void
    {
        $this->submitManual($this->hrd);
        $this->session->update(['status' => 'recording']);
        $this->actingAs($this->hrd)->post(route('scorecard.approve', $this->session))->assertSessionHas('status');
        $this->assertSame('recording', $this->session->fresh()->status);
    }

    public function test_comparison_shows_approved_ai_scores_only_to_raters_who_already_scored(): void
    {
        $this->submitManual($this->hrd);
        $this->actingAs($this->hrd)->post(route('scorecard.approve', $this->session));
        $compare = route('job-openings.compare', $this->session->candidate->jobOpening);

        // Weighted over scored criteria only: tech 7.5 (team has no score).
        $this->actingAs($this->hrd)->get($compare)->assertOk()->assertSee('AI disetujui')->assertSee('7,5');
        $this->actingAs($this->interviewer)->get($compare)->assertOk()->assertSee('1 disembunyikan sampai Anda menilai');

        $this->submitManual($this->interviewer);
        $this->actingAs($this->interviewer)->get($compare)->assertDontSee('disembunyikan sampai Anda menilai')->assertSee('7,5');
    }
}
