<?php

namespace Tests\Feature;

use App\Models\Answer;
use App\Models\Candidate;
use App\Models\InterviewSession;
use App\Models\JobOpening;
use App\Models\User;
use App\Services\Asr\ServiceAuth;
use App\Services\Nlp\EmbeddingClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Usage limits and access to the Python service (ADR-012), closing the 2026-10-20 audit's loopholes:
 * signed stream tokens, the shared key on server-to-server calls, no data after "Akhiri wawancara",
 * durations measured by the server, and caps on audio, re-recording and scorecard generation.
 */
class AsrAccessTest extends TestCase
{
    use RefreshDatabase;

    /** Shared with services/tests/test_security.py: both signers must produce exactly this. */
    private const VECTOR = 'eyJzaWQiOjUsInRha2UiOjAsIm1heF9tcyI6MzYwMDAwMCwiZXhwIjoyMDAwMDAwMDAwfQ.Ws7eTVU1V5WczQgkcSI2-dLEltOFoDXOF8qntKFK1bc';

    private User $hrd;
    private User $admin;
    private InterviewSession $session;
    private int $qid;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->hrd = User::factory()->create(['role' => User::ROLE_HRD]);
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $opening = JobOpening::factory()->for($this->hrd, 'creator')->create();
        $this->qid = $opening->criteria()->create(['name' => 'Teknis', 'weight' => 1])
            ->questions()->create(['text' => 'Ceritakan proyek terakhir Anda.', 'position' => 1])->id;
        $candidate = Candidate::factory()->for($opening)->create();
        $this->session = InterviewSession::create(['candidate_id' => $candidate->id, 'interviewer_id' => $this->hrd->id,
            'status' => 'recording', 'recording_mode' => 'interview']);
        $this->session->panel()->sync([$this->hrd->id]);
        $this->session->consents()->create(['candidate_id' => $candidate->id, 'agreed_at' => now(), 'consent_text_version' => 'v2']);
    }

    private function pcm(int $ms): string
    {
        return str_repeat("\x00\x00", 16 * $ms);
    }

    public function test_token_matches_the_python_signer_and_carries_the_take_and_budget(): void
    {
        $this->assertSame(self::VECTOR, ServiceAuth::sign(['sid' => 5, 'take' => 0, 'max_ms' => 3600000, 'exp' => 2000000000], 'test-secret'));

        // No secret: plain URL (local development), so nothing changes for a setup without one.
        $this->assertSame('ws://127.0.0.1:8765/asr/stream', ServiceAuth::streamUrl($this->session));

        config(['services.asr.secret' => 'test-secret', 'plans.plans.free.max_minutes' => 30]);
        $this->session->forceFill(['reset_count' => 2])->save();
        $url = ServiceAuth::streamUrl($this->session);
        [$payload] = explode('.', explode('token=', $url)[1]);
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $this->assertSame([$this->session->id, 2, 1_800_000], [$claims['sid'], $claims['take'], $claims['max_ms']]);
        $this->assertGreaterThan(time(), $claims['exp']);

        $this->actingAs($this->hrd)->get(route('live.show', $this->session))->assertOk()
            ->assertSee('token=', false)->assertSee('maks 30 menit');
    }

    public function test_server_to_server_calls_carry_the_key(): void
    {
        config(['services.asr.secret' => 'test-secret']);
        Http::fake(['*/nlp/embed' => Http::response(['model' => 'm', 'dim' => 1, 'vectors' => [[1.0]]])]);

        app(EmbeddingClient::class)->embed(['halo']);

        Http::assertSent(fn (Request $r) => $r->hasHeader('X-HireNote-Key', 'test-secret'));
    }

    public function test_nothing_is_accepted_after_the_interview_is_finished(): void
    {
        $s = $this->session;
        $seg = ['segments' => [['client_seq' => 1, 'text' => 'halo', 'is_final' => true, 'start_ms' => 0, 'end_ms' => 900]]];
        $this->actingAs($this->hrd)->postJson(route('live.segments', $s), $seg)->assertOk();
        $this->actingAs($this->hrd)->call('POST', route('live.audio', $s), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $this->pcm(1000))->assertOk();

        // The browser claims a 999-second interview; the stored audio says one second.
        $this->actingAs($this->hrd)->postJson(route('live.finish', $s), ['duration_ms' => 999_000])->assertOk();
        $finished = $s->fresh();
        $this->assertSame(['ready_for_review', 1000], [$finished->status, $finished->audio_duration_ms]);

        $late = ['segments' => [['client_seq' => 2, 'text' => 'tambahan', 'is_final' => true, 'start_ms' => 1000, 'end_ms' => 2000]]];
        $this->actingAs($this->hrd)->postJson(route('live.segments', $s), $late)->assertStatus(409);
        $this->actingAs($this->hrd)->call('POST', route('live.audio', $s), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $this->pcm(500))->assertStatus(409);
        $this->actingAs($this->hrd)->putJson(route('answers.store', [$s, $this->qid]), ['duration_ms' => 1, 'segments' => []])->assertStatus(409);
        $this->actingAs($this->hrd)->get(route('live.show', $s))->assertRedirect(route('interview-sessions.show', $s));
        $this->actingAs($this->hrd)->get(route('recording.show', $s))->assertRedirect(route('interview-sessions.show', $s));
        $this->assertSame(1, $s->transcriptSegments()->count());

        // A retried finish (lost response) succeeds without touching the finished session.
        $endedAt = $finished->ended_at;
        $this->actingAs($this->hrd)->postJson(route('live.finish', $s), [])->assertOk()->assertJson(['already_finished' => true]);
        $this->assertEquals($endedAt, $s->fresh()->ended_at);
    }

    public function test_without_audio_the_duration_comes_from_the_transcript_not_the_browser(): void
    {
        $seg = ['segments' => [['client_seq' => 1, 'text' => 'halo', 'is_final' => true, 'start_ms' => 0, 'end_ms' => 4200]]];
        $this->actingAs($this->hrd)->postJson(route('live.segments', $this->session), $seg);
        $this->actingAs($this->hrd)->postJson(route('live.finish', $this->session), ['duration_ms' => 999_000])->assertOk();
        $this->assertSame(4200, $this->session->fresh()->audio_duration_ms);
    }

    public function test_stored_audio_is_capped_at_the_session_budget(): void
    {
        config(['plans.plans.free.max_minutes' => 1, 'hirenote.audio_slack_seconds' => 0]);
        $post = fn (int $ms) => $this->actingAs($this->hrd)
            ->call('POST', route('live.audio', $this->session), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $this->pcm($ms));

        $post(50_000)->assertOk();
        $post(10_000)->assertOk();                 // exactly 60 s
        $post(200)->assertStatus(413)->assertJsonFragment(['message' => 'Batas durasi rekaman sesi ini tercapai; audio tidak disimpan lagi. Akhiri wawancara.']);
        $this->assertSame(60_000 * 32, Storage::size("recordings/{$this->session->id}/session.pcm"));
    }

    public function test_answer_duration_comes_from_the_uploaded_wav(): void
    {
        $this->session->update(['recording_mode' => 'question']);
        $this->actingAs($this->hrd)->putJson(route('answers.store', [$this->session, $this->qid]),
            ['transcript_raw' => 'halo', 'duration_ms' => 999_000, 'segments' => []])->assertOk();

        $data = $this->pcm(1500);
        $wav = 'RIFF'.pack('V', 36 + strlen($data)).'WAVE'.'fmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', strlen($data)).$data;
        $this->actingAs($this->hrd)->post(route('answers.audio', [$this->session, $this->qid]),
            ['audio' => UploadedFile::fake()->createWithContent('a.wav', $wav)])->assertOk();

        $this->assertSame(1500, Answer::first()->duration_ms);
    }

    public function test_re_recording_is_limited_and_admin_is_exempt(): void
    {
        config(['hirenote.max_resets' => 1]);
        $s = $this->session;
        $s->update(['status' => 'ready_for_review']);

        $this->actingAs($this->hrd)->get(route('interview-sessions.show', $s))->assertSee('Sisa jatah ulangi rekaman untuk sesi ini: 1 kali');
        $this->actingAs($this->hrd)->post(route('live.reset', $s))->assertRedirect();
        $this->assertSame(['draft', 1], [$s->fresh()->status, $s->fresh()->reset_count]);

        $s->refresh()->update(['status' => 'ready_for_review']);   // refresh: in memory it is still ready_for_review, so update() would skip it
        $this->actingAs($this->hrd)->get(route('interview-sessions.show', $s))->assertSee('Jatah ulangi rekaman habis')->assertDontSee('>Ulangi rekaman<', false);
        $this->actingAs($this->hrd)->post(route('live.reset', $s))->assertSessionHas('status');
        $this->assertSame(['ready_for_review', 1], [$s->fresh()->status, $s->fresh()->reset_count]);

        $this->actingAs($this->admin)->post(route('live.reset', $s));
        $this->assertSame(['draft', 2], [$s->fresh()->status, $s->fresh()->reset_count]);
    }

    public function test_scorecard_generation_is_limited_and_admin_is_exempt(): void
    {
        Queue::fake();
        config(['hirenote.max_scorecard_runs' => 2, 'services.llm.test_data_only' => false]);
        $s = $this->session;
        $s->forceFill(['status' => 'ready_for_review', 'scorecard_runs' => 2])->save();
        Answer::create(['interview_session_id' => $s->id, 'question_id' => $this->qid, 'transcript_raw' => 'halo']);

        $this->actingAs($this->hrd)->post(route('scorecard.store', $s))->assertSessionHas('status');
        Queue::assertNothingPushed();
        $this->assertSame('ready_for_review', $s->fresh()->status);

        $this->actingAs($this->admin)->post(route('scorecard.store', $s));
        Queue::assertPushed(\App\Jobs\GenerateScorecard::class, 1);
    }
}
