<?php

namespace App\Services\Delivery;

use App\Models\Answer;
use App\Models\InterviewSession;
use Illuminate\Support\Collection;

/**
 * How the candidate spoke, described in numbers (ADR-014): speaking rate, pauses, fillers,
 * repetitions. Computed on demand from the stored final transcript segments, so a corrected
 * speaker label changes the numbers at once and nothing can go stale.
 *
 * Descriptions, never verdicts: accent, a second language, nerves or neurodivergence change
 * how someone speaks without changing what they can do. These numbers never reach the LLM,
 * the score or the candidate comparison. They exist for HRD to read and for the research
 * question "do they agree with the human Communication scores at all?".
 *
 * Known limits, also shown on the page:
 *  - Whisper tends to drop fillers ("eee", "hmm"), so filler counts are a lower bound.
 *  - A segment ends after 500 ms of silence (VAD), so shorter pauses are invisible and the
 *    trailing silence inside a segment counts as speaking time (rate slightly underestimated).
 *  - Words come from the ASR text, not from HRD's corrected transcript, because only the
 *    ASR segments carry timings.
 */
class DeliveryMetrics
{
    /** A gap between two of the candidate's segments at least this long counts as a long pause. */
    public const LONG_PAUSE_MS = 2000;

    /** Below this much speech a rate is noise, so it is not reported. */
    public const MIN_SPEAKING_MS = 10_000;

    /** Single-token fillers, elongations included (eee, hmmm, emm). Multi-word ones ("apa ya") are too ambiguous. */
    private const FILLER = '/^(e+|e+h+|e+h*m+|h+m+|m{2,}|u+h+|u+h*m+|a+n+u+)$/u';

    /** @return array{answers: list<array>, total: ?array} */
    public function forSession(InterviewSession $session): array
    {
        $session->loadMissing('answers.question.criterion', 'answers.transcriptSegments');

        $rows = [];
        foreach ($session->answers->sortBy(fn (Answer $a) => [$a->question->criterion_id, $a->question->position]) as $answer) {
            $m = $this->measure($answer->transcriptSegments->where('is_final', true));
            if ($m !== null) {
                $rows[] = ['answer' => $answer, 'metrics' => $m];
            }
        }

        return ['answers' => $rows, 'total' => $this->combine(array_column($rows, 'metrics'))];
    }

    /**
     * Metrics for one answer's final segments. Interview mode labels speakers: only the candidate's
     * speech counts, and a gap with the interviewer speaking in it is turn-taking, not a pause.
     * Per-question mode has no labels: everything recorded is the answer.
     */
    public function measure(Collection $segments): ?array
    {
        $ordered = $segments->sortBy(fn ($s) => [$s->start_ms, $s->id])->values();
        $labelled = $ordered->contains(fn ($s) => $s->speaker !== null);
        $isCandidate = fn ($s) => ! $labelled || $s->speaker === 'candidate';

        $words = [];
        $speakingMs = 0;
        $pauseMs = 0;
        $longPauses = 0;
        $first = null;
        $last = null;
        $prev = null;   // previous segment of any speaker
        foreach ($ordered as $seg) {
            if ($isCandidate($seg)) {
                $speakingMs += max(0, $seg->end_ms - $seg->start_ms);
                array_push($words, ...$this->tokens((string) $seg->text));
                if ($prev !== null && $isCandidate($prev)) {
                    $gap = max(0, $seg->start_ms - $prev->end_ms);
                    $pauseMs += $gap;
                    $longPauses += $gap >= self::LONG_PAUSE_MS ? 1 : 0;
                }
                $first ??= $seg->start_ms;
                $last = $seg->end_ms;
            }
            $prev = $seg;
        }

        if ($words === [] || $speakingMs === 0) {
            return null;
        }

        return $this->finish([
            'words' => count($words),
            'speaking_ms' => $speakingMs,
            'span_ms' => max(0, $last - $first),
            'pause_ms' => $pauseMs,
            'long_pauses' => $longPauses,
            'fillers' => count(array_filter($words, fn ($w) => $this->isFiller($w))),
            'repetitions' => $this->repetitions($words),
        ]);
    }

    /** Session total: sums, then the same ratios over the sums (not an average of averages). */
    public function combine(array $metrics): ?array
    {
        if ($metrics === []) {
            return null;
        }
        $sum = fn (string $k) => array_sum(array_column($metrics, $k));

        return $this->finish([
            'words' => $sum('words'), 'speaking_ms' => $sum('speaking_ms'), 'span_ms' => $sum('span_ms'),
            'pause_ms' => $sum('pause_ms'), 'long_pauses' => $sum('long_pauses'),
            'fillers' => $sum('fillers'), 'repetitions' => $sum('repetitions'),
        ]);
    }

    public function isFiller(string $token): bool
    {
        return (bool) preg_match(self::FILLER, $token);
    }

    /** @return list<string> lower-case words without punctuation; numbers count as words */
    public function tokens(string $text): array
    {
        $clean = preg_replace('/[^\p{L}\p{N}\s\'-]+/u', ' ', mb_strtolower($text));

        return array_values(array_filter(preg_split('/\s+/u', trim((string) $clean)), fn ($w) => $w !== '' && $w !== '-'));
    }

    /** Immediate repeats of the same word ("saya saya"), fillers excluded: "eee eee" is one hesitation, not a stutter. */
    private function repetitions(array $words): int
    {
        $n = 0;
        for ($i = 1; $i < count($words); $i++) {
            if ($words[$i] === $words[$i - 1] && ! $this->isFiller($words[$i])) {
                $n++;
            }
        }

        return $n;
    }

    private function finish(array $m): array
    {
        $enough = $m['speaking_ms'] >= self::MIN_SPEAKING_MS;

        return $m + [
            'wpm' => $enough ? round($m['words'] / ($m['speaking_ms'] / 60_000), 0) : null,
            'pause_ratio' => $m['span_ms'] > 0 ? round($m['pause_ms'] / $m['span_ms'], 3) : null,
            'fillers_per_100' => round($m['fillers'] / $m['words'] * 100, 1),
            'enough_speech' => $enough,
        ];
    }
}
