<?php

namespace Tests\Feature;

use App\Models\Candidate;
use App\Models\InterviewSession;
use App\Models\JobOpening;
use App\Models\User;
use App\Services\Billing\Quota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Plans per HRD account (ADR-015): a session is charged to the opening owner on its first recorded
 * data, once; the free trial is a one-off pool; plans are activated by an admin and expire.
 */
class QuotaTest extends TestCase
{
    use RefreshDatabase;

    private User $hrd;
    private User $interviewer;
    private User $admin;
    private JobOpening $opening;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['plans.plans.free.sessions' => 2]);
        $this->hrd = User::factory()->create(['role' => User::ROLE_HRD]);
        $this->interviewer = User::factory()->create(['role' => User::ROLE_INTERVIEWER]);
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->opening = JobOpening::factory()->for($this->hrd, 'creator')->create();
        $this->opening->criteria()->create(['name' => 'Teknis', 'weight' => 1])
            ->questions()->create(['text' => 'Ceritakan proyek Anda.', 'position' => 1]);
    }

    private function newSession(?JobOpening $opening = null, array $attrs = []): InterviewSession
    {
        $opening ??= $this->opening;
        $s = InterviewSession::create(['candidate_id' => Candidate::factory()->for($opening)->create()->id,
            'interviewer_id' => $this->interviewer->id, 'recording_mode' => 'interview'] + $attrs);
        $s->panel()->sync([$this->interviewer->id]);
        $s->consents()->create(['candidate_id' => $s->candidate_id, 'agreed_at' => now(), 'consent_text_version' => 'v2']);

        return $s;
    }

    private function record(InterviewSession $s, int $seq = 1)
    {
        return $this->actingAs($this->interviewer)->postJson(route('live.segments', $s), ['segments' => [
            ['client_seq' => $seq, 'text' => 'halo', 'is_final' => true, 'start_ms' => 0, 'end_ms' => 900, 'speaker' => 'candidate'],
        ]]);
    }

    public function test_sessions_are_charged_to_the_opening_owner_on_first_data_once(): void
    {
        $quota = app(Quota::class);
        $a = $this->newSession();

        // Opening the page and leaving costs nothing.
        $this->actingAs($this->interviewer)->get(route('live.show', $a))->assertOk();
        $this->assertSame(0, $quota->used($this->hrd));

        $this->record($a)->assertOk();
        $this->record($a, 2)->assertOk();
        $a->refresh();
        $this->assertNotNull($a->quota_counted_at);
        $this->assertSame($this->hrd->id, $a->charged_user_id, 'the opening owner pays, not the interviewer who recorded');
        $this->assertSame(1, $quota->used($this->hrd));
        $this->assertSame(0, $quota->used($this->interviewer));

        // "Ulangi rekaman" neither refunds nor charges again.
        $a->update(['status' => 'ready_for_review']);
        $this->actingAs($this->hrd)->post(route('live.reset', $a));
        $this->record($a->fresh(), 3)->assertOk();
        $this->assertSame(1, $quota->used($this->hrd));
    }

    public function test_an_exhausted_trial_blocks_new_sessions_but_not_started_ones(): void
    {
        [$a, $b, $c] = [$this->newSession(), $this->newSession(), $this->newSession()];
        $this->record($a)->assertOk();
        $this->record($b)->assertOk();

        // Third session: page refused with the reason, and first data refused even if the page was opened earlier.
        $this->actingAs($this->interviewer)->get(route('live.show', $c))->assertRedirect(route('interview-sessions.show', $c));
        $this->record($c)->assertStatus(402)->assertJsonFragment(['message' => app(Quota::class)->refusal($c)]);
        $this->assertNull($c->fresh()->quota_counted_at);
        $this->actingAs($this->hrd)->get(route('interview-sessions.show', $c))->assertSee('Kuota habis')->assertSee('sudah terpakai semua');

        // A session already charged keeps going.
        $this->record($a, 2)->assertOk();

        // Test data counts too: ticking "data uji" is not a way around the quota.
        $d = $this->newSession(attrs: ['is_test_data' => true]);
        $this->record($d)->assertStatus(402);
    }

    public function test_admin_activates_a_plan_which_expires_and_resets_monthly(): void
    {
        $quota = app(Quota::class);
        [$a, $b, $c] = [$this->newSession(), $this->newSession(), $this->newSession()];
        $this->record($a);
        $this->record($b);

        $this->travel(1)->minutes();   // timestamps are per second: keep the activation apart from the trial sessions
        $this->actingAs($this->hrd)->patch(route('admin.users.plan', $this->hrd), ['plan' => 'monthly'])->assertForbidden();
        $this->actingAs($this->admin)->patch(route('admin.users.plan', $this->hrd), ['plan' => 'monthly'])->assertRedirect();

        $hrd = $this->hrd->fresh();
        $this->assertSame('monthly', $hrd->plan);
        $this->assertTrue($hrd->plan_expires_at->between(now()->addMonth()->subMinute(), now()->addMonth()->addMinute()));
        $this->assertSame(0, $quota->used($hrd), 'the new plan counts from its activation');
        $this->record($c)->assertOk();
        $this->actingAs($hrd)->get(route('plans.index'))->assertSee('Paket Anda: Bulanan')->assertSee('maks 90 menit');
        $this->actingAs($this->admin)->get(route('admin.users.index'))->assertSee('1/40 sesi');

        // Next month the counter restarts; after expiry nothing new starts.
        $this->travel(40)->days();
        $this->assertSame(0, $quota->used($hrd->fresh()));
        $d = $this->newSession();
        $this->record($d)->assertStatus(402);
        $this->assertStringContainsString('berakhir', $quota->refusal($d));
    }

    public function test_deleting_sessions_or_the_opening_gives_no_quota_back(): void
    {
        $quota = app(Quota::class);
        [$a, $b] = [$this->newSession(), $this->newSession()];
        $this->record($a);
        $this->record($b);

        // Record -> reset to draft -> delete the draft, then delete the whole opening.
        $a->update(['status' => 'ready_for_review']);
        $this->actingAs($this->hrd)->post(route('live.reset', $a));
        $this->actingAs($this->hrd)->delete(route('interview-sessions.destroy', $a))->assertRedirect();
        $this->assertNull(InterviewSession::find($a->id));
        $this->opening->delete();

        $this->assertSame(2, $quota->used($this->hrd));
        $fresh = JobOpening::factory()->for($this->hrd, 'creator')->create();
        $this->record($this->newSession($fresh))->assertStatus(402);
    }

    public function test_the_free_trial_cannot_be_renewed_by_reactivating_it(): void
    {
        [$a, $b, $c] = [$this->newSession(), $this->newSession(), $this->newSession()];
        $this->record($a);
        $this->record($b);
        $this->actingAs($this->admin)->patch(route('admin.users.plan', $this->hrd), ['plan' => 'free']);
        $this->record($c)->assertStatus(402);
    }

    public function test_plan_sets_the_audio_budget_and_admin_openings_are_unlimited(): void
    {
        config(['plans.plans.free.max_minutes' => 30, 'hirenote.max_session_minutes' => 120]);
        $quota = app(Quota::class);
        $this->assertSame(30, $quota->maxMinutes($this->newSession()));

        $adminOpening = JobOpening::factory()->for($this->admin, 'creator')->create();
        $sessions = collect(range(1, 4))->map(fn () => $this->newSession($adminOpening));
        foreach ($sessions as $s) {
            $this->record($s)->assertOk();
        }
        $this->assertSame(120, $quota->maxMinutes($sessions[0]));
        $this->assertNull($sessions[0]->fresh()->charged_user_id);
    }
}
