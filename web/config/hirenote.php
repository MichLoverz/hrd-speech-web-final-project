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

    // Days a participant session's audio is kept after the interview ends; then `hirenote:purge-audio`
    // deletes it (ADR-013). The consent text quotes this number, so it is the promise made to the
    // candidate: raise it BEFORE recording people if their audio is needed longer, never after.
    // Test-data sessions (read scripts, demos) are exempt: they hold no one's personal data.
    'recording_retention_days' => max(1, (int) env('RECORDING_RETENTION_DAYS', 30)),

    // Extra audio Laravel stores beyond the budget before refusing chunks: covers the
    // pre-roll and the seconds between the service's limit message and the browser stopping.
    'audio_slack_seconds' => 60,
];
