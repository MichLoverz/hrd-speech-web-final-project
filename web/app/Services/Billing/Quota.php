<?php

namespace App\Services\Billing;

use App\Models\InterviewSession;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Plans and session quota per HRD account (ADR-015). No payment: an admin activates a plan.
 *
 * The account charged for a session is the HRD who owns its job opening, whoever records it,
 * so panel interviewers never spend their own quota and one opening is one bill. A session is
 * charged once, when its first recorded data arrives (charge()); a draft that is never recorded
 * costs nothing, and "Ulangi rekaman" neither counts again nor refunds.
 *
 * Admin-owned openings are not limited (staff, demos): they use the config/hirenote.php defaults.
 * Test-data sessions DO count: otherwise ticking "data uji" would be a way around the quota.
 */
class Quota
{
    /** The plan config for this account, with its key; null = unlimited (admin). */
    public function plan(User $user): ?array
    {
        if ($user->isAdmin()) {
            return null;
        }
        $key = array_key_exists($user->plan, config('plans.plans')) ? $user->plan : 'free';

        return ['key' => $key] + config("plans.plans.{$key}");
    }

    public function owner(InterviewSession $session): ?User
    {
        return $session->candidate?->jobOpening?->creator;
    }

    public function isExpired(User $user): bool
    {
        return ! $user->isAdmin() && $user->plan_expires_at !== null && $user->plan_expires_at->isPast();
    }

    /** Start of the window sessions are counted in; null = since the beginning (free trial, quota pack). */
    public function periodStart(User $user, ?Carbon $now = null): ?Carbon
    {
        $plan = $this->plan($user);
        $now ??= now();
        if (! $plan || ! $plan['reset_months'] || ! $user->plan_started_at) {
            return $plan && $plan['valid_months'] && $user->plan_started_at ? $user->plan_started_at->copy() : null;
        }
        $cycles = intdiv((int) $user->plan_started_at->diffInMonths($now), $plan['reset_months']);

        return $user->plan_started_at->copy()->addMonthsNoOverflow($cycles * $plan['reset_months']);
    }

    /** When the counter restarts next; null = it does not (free trial, quota pack). */
    public function periodEnd(User $user): ?Carbon
    {
        $plan = $this->plan($user);
        $start = $this->periodStart($user);

        return $plan && $plan['reset_months'] && $start ? $start->copy()->addMonthsNoOverflow($plan['reset_months']) : null;
    }

    /** Counted from the quota_charges ledger, which survives deleting the session or its opening. */
    public function used(User $user): int
    {
        $start = $this->periodStart($user);

        return DB::table('quota_charges')
            ->where('user_id', $user->id)
            ->when($start, fn ($q) => $q->where('charged_at', '>=', $start))
            ->count();
    }

    /** Sessions this account may still start; null = unlimited. */
    public function remaining(User $user): ?int
    {
        $plan = $this->plan($user);
        if (! $plan) {
            return null;
        }

        return $this->isExpired($user) ? 0 : max(0, (int) $plan['sessions'] - $this->used($user));
    }

    /** Why this session may not start recording, or null when it may. A session already charged may always continue. */
    public function refusal(InterviewSession $session): ?string
    {
        $owner = $this->owner($session);
        if ($session->quota_counted_at || ! $owner || $owner->isAdmin()) {
            return null;
        }
        $plan = $this->plan($owner);
        if ($this->isExpired($owner)) {
            return "Paket {$plan['name']} akun {$owner->name} berakhir pada {$owner->plan_expires_at->translatedFormat('d M Y')}. Minta admin memperpanjang paket untuk memulai wawancara baru.";
        }
        if ($this->remaining($owner) === 0) {
            $when = $this->periodEnd($owner);

            return "Kuota {$plan['name']} akun {$owner->name} sudah terpakai semua ({$plan['sessions']} sesi"
                .($when ? ", terisi lagi {$when->translatedFormat('d M Y')}" : '')
                .'). Sesi yang sudah mulai direkam tetap bisa dilanjutkan; untuk wawancara baru, minta admin mengaktifkan paket.';
        }

        return null;
    }

    /** Charges the session to its owner on its first recorded data. Idempotent; returns the refusal if it may not start. */
    public function charge(InterviewSession $session): ?string
    {
        if ($session->quota_counted_at) {
            return null;
        }
        if ($why = $this->refusal($session)) {
            return $why;
        }
        $owner = $this->owner($session);
        $charged = $owner && ! $owner->isAdmin() ? $owner : null;
        DB::transaction(function () use ($session, $charged) {
            $now = now();
            $session->forceFill(['quota_counted_at' => $now, 'charged_user_id' => $charged?->id])->save();
            if ($charged) {
                DB::table('quota_charges')->insert(['user_id' => $charged->id, 'interview_session_id' => $session->id,
                    'plan' => $this->plan($charged)['key'], 'charged_at' => $now]);
            }
        });

        return null;
    }

    /** Audio budget per take, from the owner's plan (admin: config default). */
    public function maxMinutes(InterviewSession $session): int
    {
        $owner = $this->owner($session);
        $plan = $owner ? $this->plan($owner) : null;

        return max(1, (int) ($plan['max_minutes'] ?? config('hirenote.max_session_minutes')));
    }

    /** Retention promised for this session: frozen at consent, else the owner's plan, else the config default. */
    public function retentionDays(InterviewSession $session): int
    {
        if ($session->audio_retention_days) {
            return (int) $session->audio_retention_days;
        }
        $owner = $this->owner($session);
        $plan = $owner ? $this->plan($owner) : null;

        return max(1, (int) ($plan['retention_days'] ?? config('hirenote.recording_retention_days')));
    }

    /** Admin activation: plan from now, ending after valid_months (none for the free trial). */
    public function activate(User $user, string $planKey): void
    {
        $plan = config("plans.plans.{$planKey}");
        abort_unless($plan, 422);
        $user->forceFill([
            'plan' => $planKey,
            'plan_started_at' => now(),
            'plan_expires_at' => $plan['valid_months'] ? now()->addMonthsNoOverflow($plan['valid_months']) : null,
        ])->save();
    }
}
