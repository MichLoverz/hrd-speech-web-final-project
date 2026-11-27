<?php

/*
 * Usage limits that close the loopholes found in the 2026-10-20 audit (ADR-012).
 * Admins are exempt from the per-session counters, so a mistake can always be fixed.
 *
 * max_session_minutes is one number for everyone until per-account plans exist;
 * then it comes from the account's plan (config/plans.php, max_minutes).
 */
return [
    // Audio the ASR service accepts per take of a session, counted by the service itself.
    'max_session_minutes' => (int) env('HIRENOTE_MAX_SESSION_MINUTES', 60),

    // "Ulangi rekaman" per session. Each take gets its own audio budget, so this bounds the total.
    'max_resets' => (int) env('HIRENOTE_MAX_RESETS', 2),

    // Successful scorecard generations per session (every run is a paid LLM call).
    'max_scorecard_runs' => (int) env('HIRENOTE_MAX_SCORECARD_RUNS', 3),

    // Extra audio Laravel stores beyond the budget before refusing chunks: covers the
    // pre-roll and the seconds between the service's limit message and the browser stopping.
    'audio_slack_seconds' => 60,
];
