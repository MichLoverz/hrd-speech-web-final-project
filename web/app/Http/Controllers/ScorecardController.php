<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateScorecard;
use App\Models\AnalysisResult;
use App\Models\InterviewSession;
use App\Services\Scorecard\ScorecardGenerator;
use App\Services\Scorecard\ScorecardPrompt;
use App\Support\ScoreScale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The AI scorecard's life cycle: generate (queued) -> HRD edits -> HRD approves -> (admin may un-approve).
 * Approval locks the session (EnsureSessionNotApproved); the AI draft per criterion stays in
 * scores.ai_original, so edits are always measured against what the model wrote.
 */
class ScorecardController extends Controller
{
    /** "Buat kartu skor": checks the guards now, runs the pipeline on the queue. */
    public function store(Request $request, InterviewSession $interviewSession, ScorecardGenerator $generator): RedirectResponse
    {
        $this->authorize('update', $interviewSession);

        if ($interviewSession->status === 'analyzing') {
            return back()->with('status', 'Kartu skor sedang dibuat. Muat ulang halaman ini sebentar lagi.');
        }
        if ($why = $generator->refusal($interviewSession)) {
            return back()->with('status', $why);
        }
        // Every run is a paid LLM call (ADR-012). Counted on success, in the generator.
        if ($interviewSession->scorecardRunsLeft($request->user()) === 0) {
            return back()->with('status', 'Batas pembuatan kartu skor untuk sesi ini ('.config('hirenote.max_scorecard_runs').' kali) sudah habis. Sunting draf yang ada, atau hubungi admin.');
        }

        $condition = in_array($request->input('condition'), ScorecardPrompt::CONDITIONS, true)
            ? $request->input('condition')
            : config('services.llm.scorecard_condition', 'full');

        $before = $interviewSession->status;
        $interviewSession->update(['status' => 'analyzing']);
        GenerateScorecard::dispatch($interviewSession, $condition, $before);

        return back()->with('status', 'Kartu skor sedang dibuat. Pastikan `php artisan queue:work` dan layanan Python berjalan, lalu muat ulang halaman ini.');
    }

    public function edit(Request $request, InterviewSession $interviewSession): View|RedirectResponse
    {
        $result = $this->reviewable($request, $interviewSession);
        if ($result instanceof RedirectResponse) {
            return $result;
        }
        $result->load('scores.criterion');

        return view('interview-sessions.scorecard-edit', ['session' => $interviewSession, 'result' => $result]);
    }

    public function update(Request $request, InterviewSession $interviewSession): RedirectResponse
    {
        $result = $this->reviewable($request, $interviewSession);
        if ($result instanceof RedirectResponse) {
            return $result;
        }
        $result->load('scores');

        $data = $request->validate([
            'overall_summary' => ['nullable', 'string', 'max:5000'],
            'scores' => ['array'],
            'scores.*.score' => ['nullable', Rule::in(array_map('strval', ScoreScale::values()))],
            'scores.*.rationale' => ['nullable', 'string', 'max:2000'],
            'scores.*.strengths' => ['nullable', 'string', 'max:3000'],
            'scores.*.weaknesses' => ['nullable', 'string', 'max:3000'],
        ], [
            'scores.*.score.in' => 'Skor harus 0–10 dengan kelipatan 0,5, atau kosong untuk "tidak dinilai".',
        ]);

        // One point per line in the form; blank lines dropped.
        $lines = fn (?string $text) => array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $text)), 'strlen'));

        DB::transaction(function () use ($request, $result, $data, $lines) {
            // Only this scorecard's own rows are looked up, so ids from another session are ignored.
            foreach ($result->scores as $score) {
                $in = $data['scores'][$score->id] ?? null;
                if ($in === null) {
                    continue;
                }
                $score->fill([
                    'score' => ($in['score'] ?? '') === '' ? null : (float) $in['score'],
                    'rationale' => trim((string) ($in['rationale'] ?? '')),
                    'strengths' => $lines($in['strengths'] ?? ''),
                    'weaknesses' => $lines($in['weaknesses'] ?? ''),
                ]);
                // Measured against the AI draft, not the previous save: changing back clears the flag.
                $score->edited_by_human = $score->changedFields() !== [];
                $score->save();
            }

            $result->overall_summary = trim((string) ($data['overall_summary'] ?? ''));
            $edited = $result->hasHumanEdits();
            $result->fill([
                'status' => $edited ? 'edited' : 'draft',
                'edited_by' => $edited ? $request->user()->id : null,
                'edited_at' => $edited ? now() : null,
            ])->save();
        });

        return redirect()->to(route('interview-sessions.show', $interviewSession).'#kartu-skor')
            ->with('status', 'Kartu skor disimpan. Belum disetujui; sesi masih bisa diubah sampai Anda menyetujuinya.');
    }

    public function approve(Request $request, InterviewSession $interviewSession): RedirectResponse
    {
        $result = $this->reviewable($request, $interviewSession);
        if ($result instanceof RedirectResponse) {
            return $result;
        }
        if ($interviewSession->status !== 'ready_for_review') {
            return back()->with('status', 'Hanya sesi yang sudah selesai direkam (status "Siap ditinjau") yang bisa disetujui.');
        }

        DB::transaction(function () use ($request, $result, $interviewSession) {
            $result->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now()]);
            $interviewSession->update(['status' => 'approved']);
        });

        return redirect()->to(route('interview-sessions.show', $interviewSession).'#kartu-skor')
            ->with('status', 'Kartu skor disetujui. Rekaman, transkrip, dan kartu skor sesi ini sekarang terkunci.');
    }

    /** Admin only: back to review, keeping every edit. */
    public function unapprove(InterviewSession $interviewSession): RedirectResponse
    {
        $this->authorize('unapprove', $interviewSession);
        $result = $interviewSession->analysisResult;
        abort_unless($interviewSession->isApproved() && $result, 404);

        DB::transaction(function () use ($result, $interviewSession) {
            $result->load('scores');
            $result->update(['status' => $result->hasHumanEdits() ? 'edited' : 'draft', 'approved_by' => null, 'approved_at' => null]);
            $interviewSession->update(['status' => 'ready_for_review']);
        });

        return redirect()->to(route('interview-sessions.show', $interviewSession).'#kartu-skor')
            ->with('status', 'Persetujuan dibatalkan. Sesi bisa diubah lagi dan perlu disetujui ulang.');
    }

    /**
     * The scorecard if this user may edit/approve it now, otherwise a redirect explaining why.
     * HRD must have seen the draft legitimately, i.e. after their own blind rating.
     */
    private function reviewable(Request $request, InterviewSession $session): AnalysisResult|RedirectResponse
    {
        $this->authorize('review', $session);
        $back = fn (string $why) => redirect()->to(route('interview-sessions.show', $session).'#kartu-skor')->with('status', $why);

        $result = $session->analysisResult;
        if (! $result || ! $result->scores()->exists()) {
            return $back('Belum ada kartu skor untuk ditinjau.');
        }
        if ($session->status === 'analyzing') {
            return $back('Kartu skor sedang dibuat ulang. Tunggu sampai selesai.');
        }
        if (! $session->aiDraftVisibleTo($request->user())) {
            return $back('Kirim penilaian manual Anda dulu. Draf AI baru boleh dilihat setelah itu.');
        }

        return $result;
    }
}
