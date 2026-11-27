<?php

namespace App\Console\Commands;

use App\Models\InterviewSession;
use App\Services\Delivery\DeliveryMetrics;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Delivery metrics as CSV for the research question (ADR-014): do these numbers agree with
 * the human scores at all? One row per answer, plus one per session, each next to the mean
 * submitted human score for the same criterion (answer rows) or weighted overall (session rows).
 * No names: sessions are identified by id only.
 */
class ExportDeliveryMetrics extends Command
{
    protected $signature = 'hirenote:delivery-metrics
        {--include-test : Include test-data sessions (read scripts, demos)}
        {--output= : Path under storage/app (default exports/delivery-metrics-<timestamp>.csv)}';

    protected $description = 'Export per-answer and per-session delivery metrics with human scores as CSV';

    private const COLUMNS = ['level', 'session_id', 'is_test_data', 'question_id', 'criterion', 'words', 'speaking_ms', 'span_ms',
        'wpm', 'pause_ms', 'pause_ratio', 'long_pauses', 'fillers', 'fillers_per_100', 'repetitions', 'human_score_mean', 'human_raters'];

    public function handle(DeliveryMetrics $metrics): int
    {
        $sessions = InterviewSession::query()
            ->when(! $this->option('include-test'), fn ($q) => $q->where('is_test_data', false))
            ->with(['manualAssessments' => fn ($q) => $q->whereNotNull('submitted_at'), 'manualAssessments.scores.criterion'])
            ->orderBy('id')->get();

        $lines = [self::COLUMNS];
        foreach ($sessions as $session) {
            $result = $metrics->forSession($session);
            if (! $result['total']) {
                continue;
            }
            $scores = $session->manualAssessments->flatMap->scores;

            foreach ($result['answers'] as ['answer' => $answer, 'metrics' => $m]) {
                $mine = $scores->where('criterion_id', $answer->question->criterion_id);
                $lines[] = $this->row('answer', $session, $answer->question_id, $answer->question->criterion->name, $m,
                    $mine->isEmpty() ? null : round($mine->avg('score'), 2), $mine->count());
            }
            $weighted = $session->manualAssessments->map->weightedScore()->filter(fn ($v) => $v !== null);
            $lines[] = $this->row('session', $session, null, null, $result['total'],
                $weighted->isEmpty() ? null : round($weighted->avg(), 2), $weighted->count());
        }

        $path = $this->option('output') ?: 'exports/delivery-metrics-'.now()->format('Ymd-His').'.csv';
        $fh = fopen('php://temp', 'r+');
        foreach ($lines as $line) {
            fputcsv($fh, $line, escape: '');
        }
        rewind($fh);
        Storage::put($path, stream_get_contents($fh));
        fclose($fh);

        $this->info((count($lines) - 1).' baris ditulis ke '.Storage::path($path));
        $this->line('Kolom human_score_mean: rata-rata skor manual yang sudah dikirim (kriteria pertanyaan itu; baris session = rata-rata berbobot).');

        return self::SUCCESS;
    }

    private function row(string $level, InterviewSession $s, ?int $questionId, ?string $criterion, array $m, ?float $human, int $raters): array
    {
        return [$level, $s->id, $s->is_test_data ? 1 : 0, $questionId, $criterion, $m['words'], $m['speaking_ms'], $m['span_ms'],
            $m['wpm'], $m['pause_ms'], $m['pause_ratio'], $m['long_pauses'], $m['fillers'], $m['fillers_per_100'], $m['repetitions'],
            $human, $raters];
    }
}
