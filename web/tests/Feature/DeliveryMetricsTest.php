<?php

namespace Tests\Feature;

use App\Models\Answer;
use App\Models\Candidate;
use App\Models\InterviewSession;
use App\Models\JobOpening;
use App\Models\ManualAssessment;
use App\Models\TranscriptSegment;
use App\Models\User;
use App\Services\Delivery\DeliveryMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Delivery metrics (ADR-014): computed from stored segments, candidate speech only, turn-taking
 * is not a pause, described under the blind rule, exported for the research question.
 */
class DeliveryMetricsTest extends TestCase
{
    use RefreshDatabase;

    private User $hrd;
    private InterviewSession $session;
    private int $q1;
    private int $q2;
    private int $criterionId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hrd = User::factory()->create(['role' => User::ROLE_HRD]);
        $opening = JobOpening::factory()->for($this->hrd, 'creator')->create();
        $c = $opening->criteria()->create(['name' => 'Komunikasi', 'weight' => 1]);
        $this->criterionId = $c->id;
        $this->q1 = $c->questions()->create(['text' => 'Ceritakan proyek Anda.', 'position' => 1])->id;
        $this->q2 = $c->questions()->create(['text' => 'Apa kelemahan Anda?', 'position' => 2])->id;
        $this->session = InterviewSession::create(['candidate_id' => Candidate::factory()->for($opening)->create()->id,
            'interviewer_id' => $this->hrd->id, 'status' => 'ready_for_review', 'recording_mode' => 'interview']);
        $this->session->panel()->sync([$this->hrd->id]);
    }

    private function answer(int $qid, array $segments): Answer
    {
        $answer = Answer::create(['interview_session_id' => $this->session->id, 'question_id' => $qid, 'transcript_raw' => '-']);
        foreach ($segments as [$speaker, $text, $start, $end]) {
            TranscriptSegment::create(['interview_session_id' => $this->session->id, 'answer_id' => $answer->id, 'question_id' => $qid,
                'speaker' => $speaker, 'text' => $text, 'start_ms' => $start, 'end_ms' => $end, 'is_final' => true]);
        }

        return $answer;
    }

    /** 30 candidate words over 12 s of speech, a 3 s pause, a 4 s gap filled by the interviewer, fillers and a repeat. */
    private function scriptedInterview(): void
    {
        $this->answer($this->q1, [
            ['interviewer', 'Ceritakan proyek Anda.', 0, 2000],
            ['candidate', 'Eee saya saya membangun API pembayaran, hmm, untuk toko daring.', 2500, 6500],          // 10 words, 4 s
            ['candidate', 'Lalu kami pindah ke antrean supaya transaksi tidak hilang.', 9500, 13500],              // 9 words, 4 s; 3 s pause
            ['interviewer', 'Kenapa antrean?', 14000, 15000],
            ['candidate', 'Karena beban puncak bisa 8 kali lipat dan server lama tidak kuat.', 17500, 21500],    // 12 words, 4 s; gap is a turn
        ]);
    }

    public function test_metrics_count_only_the_candidate_and_turns_are_not_pauses(): void
    {
        $this->scriptedInterview();
        $m = app(DeliveryMetrics::class)->forSession($this->session)['answers'][0]['metrics'];

        $this->assertSame(31, $m['words'], 'interviewer words excluded; "8" counts');
        $this->assertSame(12_000, $m['speaking_ms']);
        $this->assertNear(155.0, $m['wpm']);                       // 31 words / 0.2 min
        $this->assertSame(3_000, $m['pause_ms'], 'only the 3 s silence; the gap around the interviewer is turn-taking');
        $this->assertSame(1, $m['long_pauses']);
        $this->assertSame(0.158, $m['pause_ratio']);              // 3 s of a 19 s span
        $this->assertSame(2, $m['fillers'], 'eee and hmm');
        $this->assertSame(1, $m['repetitions'], 'saya saya');
    }

    private function assertNear(float $expected, $actual): void
    {
        $this->assertEqualsWithDelta($expected, $actual, 0.01);
    }

    public function test_short_answers_get_no_rate_and_totals_are_ratios_of_sums(): void
    {
        $this->scriptedInterview();
        $this->answer($this->q2, [['candidate', 'Kadang terlalu teliti.', 0, 3000]]);
        $result = app(DeliveryMetrics::class)->forSession($this->session);

        $this->assertNull($result['answers'][1]['metrics']['wpm'], 'under 10 s of speech a rate is noise');
        $this->assertSame(34, $result['total']['words']);
        $this->assertNear(34 / (15_000 / 60_000), $result['total']['wpm']);
    }

    public function test_per_question_mode_has_no_labels_and_counts_everything(): void
    {
        $answer = Answer::create(['interview_session_id' => $this->session->id, 'question_id' => $this->q1, 'transcript_raw' => '-']);
        foreach ([['Saya membangun API pembayaran untuk toko daring kami.', 0, 6000], ['Lalu memindahkan prosesnya ke antrean.', 8500, 13000]] as [$t, $s, $e]) {
            TranscriptSegment::create(['answer_id' => $answer->id, 'text' => $t, 'start_ms' => $s, 'end_ms' => $e, 'is_final' => true]);
        }
        $m = app(DeliveryMetrics::class)->forSession($this->session)['answers'][0]['metrics'];
        $this->assertSame([13, 10_500, 2_500, 1], [$m['words'], $m['speaking_ms'], $m['pause_ms'], $m['long_pauses']]);
    }

    public function test_fillers_and_tokens(): void
    {
        $d = app(DeliveryMetrics::class);
        foreach (['e', 'eee', 'eh', 'ehm', 'em', 'emm', 'hm', 'hmmm', 'mm', 'uh', 'um', 'anu'] as $f) {
            $this->assertTrue($d->isFiller($f), $f);
        }
        foreach (['emas', 'hemat', 'saya', 'api', 'm', 'anuitas'] as $w) {
            $this->assertFalse($d->isFiller($w), $w);
        }
        $this->assertSame(['kata-kata', 'saya', 'query', '8', 'juta'], $d->tokens('Kata-kata, saya... "query" 8 juta!'));
    }

    public function test_page_shows_metrics_only_after_the_rater_has_scored(): void
    {
        $this->scriptedInterview();
        $show = route('interview-sessions.show', $this->session);

        $this->actingAs($this->hrd)->get($show)->assertSee('Cara bicara kandidat')->assertSee('Angka cara bicara tampil setelah')->assertDontSee('Kata/menit');

        ManualAssessment::create(['interview_session_id' => $this->session->id, 'rater_id' => $this->hrd->id, 'submitted_at' => now()]);
        $this->actingAs($this->hrd)->get($show)->assertSee('Kata/menit')->assertSee('155')->assertSee('bukan penilaian');
    }

    public function test_export_writes_answer_and_session_rows_with_human_scores(): void
    {
        Storage::fake('local');
        $this->scriptedInterview();
        $assessment = ManualAssessment::create(['interview_session_id' => $this->session->id, 'rater_id' => $this->hrd->id, 'submitted_at' => now()]);
        $assessment->scores()->create(['criterion_id' => $this->criterionId, 'score' => 7.5]);

        $this->artisan('hirenote:delivery-metrics --output=exports/t.csv')->assertSuccessful();

        $rows = array_map('str_getcsv', explode("\n", trim(Storage::get('exports/t.csv'))));
        $this->assertSame('level', $rows[0][0]);
        $byLevel = collect(array_slice($rows, 1))->map(fn ($r) => array_combine($rows[0], $r))->keyBy('level');
        $this->assertSame(['31', 'Komunikasi', '7.5', '1'], [$byLevel['answer']['words'], $byLevel['answer']['criterion'], $byLevel['answer']['human_score_mean'], $byLevel['answer']['human_raters']]);
        $this->assertSame('7.5', $byLevel['session']['human_score_mean']);
    }
}
