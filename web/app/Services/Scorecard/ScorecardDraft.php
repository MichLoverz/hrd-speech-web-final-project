<?php

namespace App\Services\Scorecard;

use App\Services\Llm\ChatResponse;

/**
 * A scorecard as the model produced it, already validated and with every quote verified,
 * but not saved. generate() persists one; comparisons only read them.
 */
final class ScorecardDraft
{
    /**
     * @param  list<array{score: array, quotes: list<array>}>  $rows
     * @param  array<string, int>  $stats  quote verification and validation counters
     */
    public function __construct(
        public readonly ChatResponse $response,
        public readonly array $data,
        public readonly array $rows,
        public readonly array $stats,
        public readonly ?array $evidence,
        public readonly string $condition,
    ) {}
}
