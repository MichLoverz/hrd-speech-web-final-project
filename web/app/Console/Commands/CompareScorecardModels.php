<?php

namespace App\Console\Commands;

use App\Models\InterviewSession;
use App\Services\Llm\ChatClient;
use App\Services\Llm\LlmUnavailable;
use App\Services\Nlp\NlpServiceUnavailable;
use App\Services\Nlp\QuoteMatch;
use App\Services\Scorecard\ScorecardGenerator;
use App\Services\Scorecard\ScorecardInvalid;
use App\Services\Scorecard\ScorecardNotAllowed;
use App\Support\ScoreScale;
use Illuminate\Console\Command;

/**
 * Same session, same prompt, several models, several runs each: which LLM to use for the
 * scorecard (parked item 2, 2026-10-20). Runs ScorecardGenerator::draft(), so nothing in the
 * database changes: the session's own scorecard, its status and its run counter stay as they are.
 *
 * Measures what can be measured without a ground truth: score stability across runs,
 * whether quotes are real (verification tiers), criteria skipped, tokens, cost and latency.
 * Which model's judgement is *better* needs human scores, which this command only reports.
 */
class CompareScorecardModels extends Command
{
    protected $signature = 'hirenote:scorecard-compare
        {session : interview session id}
        {--model=* : OpenRouter model id; repeat for each model (default: the .env model)}
        {--runs=3 : runs per model, to see how stable the scores are}
        {--condition=full : full | retrieval}
        {--out= : folder for the JSON (default docs/experiments/raw/nlp)}';

    protected $description = 'Compare LLMs on one session\'s scorecard without saving anything to the database';

    public function handle(ScorecardGenerator $generator): int
    {
        $session = InterviewSession::with('candidate.jobOpening.criteria', 'manualAssessments.scores')->find($this->argument('session'));
        if (! $session) {
            $this->error('Sesi tidak ditemukan.');

            return self::FAILURE;
        }
        $base = ChatClient::fromConfig();
        $models = $this->option('model') ?: [$base->model()];
        $runs = max(1, (int) $this->option('runs'));
        $condition = (string) $this->option('condition');
        $criteria = $session->candidate->jobOpening->criteria->keyBy('id');

        $this->line("Sesi #{$session->id}".($session->is_test_data ? ' · DATA UJI' : '')." · kondisi {$condition} · {$runs} run per model · tidak menyimpan ke database");
        $out = ['session_id' => $session->id, 'is_test_data' => $session->is_test_data, 'condition' => $condition,
            'provider' => $base->provider(), 'temperature' => config('services.llm.temperature'),
            'reasoning_effort' => config('services.llm.reasoning_effort'), 'prompt_version' => \App\Services\Scorecard\ScorecardPrompt::VERSION,
            'run_at' => now()->toIso8601String(),
            'criteria' => $criteria->map(fn ($c) => ['name' => $c->name, 'weight' => $c->weight])->all(),
            'manual_assessments' => $session->manualAssessments->whereNotNull('submitted_at')->map(fn ($m) => [
                'rater_id' => $m->rater_id, 'submitted_at' => (string) $m->submitted_at,
                'scores' => $m->scores->pluck('score', 'criterion_id')->all(),
            ])->values()->all(),
            'runs' => []];

        foreach ($models as $model) {
            for ($i = 1; $i <= $runs; $i++) {
                $this->output->write(sprintf('  %-34s run %d ... ', $model, $i));
                try {
                    $d = $generator->draft($session, $condition, $base->withModel($model));
                } catch (ScorecardNotAllowed $e) {
                    $this->newLine();
                    $this->error($e->getMessage());

                    return self::FAILURE;
                } catch (ScorecardInvalid|LlmUnavailable|NlpServiceUnavailable $e) {
                    $this->line('<fg=red>gagal</>: '.mb_substr($e->getMessage(), 0, 160));
                    $out['runs'][] = ['model' => $model, 'run' => $i, 'error' => $e->getMessage()];

                    continue;
                }
                $scores = collect($d->rows)->mapWithKeys(fn ($r) => [$r['score']['criterion_id'] => $r['score']['score']])->all();
                $r = $d->response;
                $out['runs'][] = [
                    'model' => $model, 'run' => $i, 'model_reported' => $r->model,
                    'scores' => $scores, 'weighted' => $this->weighted($scores, $criteria),
                    'quotes' => collect($d->rows)->sum(fn ($row) => count($row['quotes'])),
                    'verification' => $d->stats,
                    'prompt_tokens' => $r->promptTokens, 'completion_tokens' => $r->completionTokens,
                    'reasoning_tokens' => $r->reasoningTokens, 'cost_usd' => $r->costUsd, 'latency_ms' => $r->latencyMs,
                    'finish_reason' => $r->finishReason,
                    'overall_summary' => $d->data['overall_summary'] ?? null,
                    'rows' => $d->rows,
                ];
                $this->line(sprintf('%s · %d ms%s', implode(' / ', array_map(fn ($s) => $s === null ? '–' : ScoreScale::format($s), $scores)),
                    $r->latencyMs, $r->costUsd !== null ? sprintf(' · $%.4f', $r->costUsd) : ''));
            }
        }

        $this->summary($out, $models, $criteria);

        $dir = $this->option('out') ?: base_path('../docs/experiments/raw/nlp');
        @mkdir($dir, 0777, true);
        $file = $dir.'/'.now()->format('Y-m-d_His')."_llm-compare_sesi{$session->id}.json";
        file_put_contents($file, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        $this->newLine();
        $this->line('Tersimpan: '.realpath($file));

        return self::SUCCESS;
    }

    private function weighted(array $scores, $criteria): ?float
    {
        $w = $sum = 0;
        foreach ($scores as $cid => $s) {
            if ($s !== null && $criteria->has($cid)) {
                $w += $criteria[$cid]->weight;
                $sum += $s * $criteria[$cid]->weight;
            }
        }

        return $w ? round($sum / $w, 2) : null;
    }

    private function summary(array $out, array $models, $criteria): void
    {
        $this->newLine();
        $head = ['Model', 'Run ok'];
        foreach ($criteria as $c) {
            $head[] = $c->name;
        }
        $rows = [];
        foreach ($models as $model) {
            $ok = array_values(array_filter($out['runs'], fn ($r) => $r['model'] === $model && ! isset($r['error'])));
            $row = [$model, count($ok).'/'.count(array_filter($out['runs'], fn ($r) => $r['model'] === $model))];
            foreach ($criteria as $cid => $c) {
                $vals = array_map(fn ($r) => $r['scores'][$cid] ?? null, $ok);
                $num = array_values(array_filter($vals, fn ($v) => $v !== null));
                $row[] = $ok === [] ? '' : implode(', ', array_map(fn ($v) => $v === null ? '–' : ScoreScale::format($v), $vals))
                    .($num && count($num) > 1 ? sprintf(' (rentang %s)', ScoreScale::format(max($num) - min($num))) : '');
            }
            $rows[] = $row;
        }
        $this->table($head, $rows);

        $rows = [];
        foreach ($models as $model) {
            $ok = array_values(array_filter($out['runs'], fn ($r) => $r['model'] === $model && ! isset($r['error'])));
            if ($ok === []) {
                continue;
            }
            $sum = fn (string $k) => array_sum(array_map(fn ($r) => $r['verification'][$k] ?? 0, $ok));
            $quotes = array_sum(array_column($ok, 'quotes'));
            $costs = array_filter(array_column($ok, 'cost_usd'), fn ($v) => $v !== null);
            $rows[] = [
                $model,
                $quotes,
                $quotes ? sprintf('%d%%', round(100 * $sum(QuoteMatch::EXACT) / $quotes)) : '–',
                sprintf('%d / %d / %d', $sum(QuoteMatch::NORMALIZED) + $sum(QuoteMatch::FUZZY), $sum(QuoteMatch::SIMILAR) + $sum(QuoteMatch::NONE), $sum('dropped_quotes')),
                $sum('missing_criteria'),
                (int) round(array_sum(array_column($ok, 'prompt_tokens')) / count($ok)).' / '.(int) round(array_sum(array_column($ok, 'completion_tokens')) / count($ok)),
                sprintf('%.1f s', array_sum(array_column($ok, 'latency_ms')) / count($ok) / 1000),
                $costs ? sprintf('$%.4f', array_sum($costs) / count($costs)) : '?',
            ];
        }
        $this->table(['Model', 'Kutipan', 'Exact', 'Normalized+fuzzy / similar+none / dibuang', 'Kriteria dilewati', 'Token in / out (rata2)', 'Latensi', 'Biaya per run'], $rows);
        $this->line('Exact = kutipan kata per kata ada di transkrip. Similar/none = kutipan tidak ditemukan apa adanya (kemungkinan dikarang).');
    }
}
