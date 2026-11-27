<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Plans per HRD account, activated by an admin (ADR-015).
     *
     * A session is charged once, when its first recorded data arrives: `quota_counted_at` and
     * `charged_user_id` are never cleared, so "Ulangi rekaman" neither counts twice nor refunds.
     * Existing sessions are NOT charged retroactively: quotas start counting from this migration.
     *
     * `audio_retention_days` freezes the retention the candidate was told on the consent screen,
     * so a later plan change cannot quietly break that promise.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('plan', 16)->default('free')->after('role');
            $t->timestamp('plan_started_at')->nullable()->after('plan');
            $t->timestamp('plan_expires_at')->nullable()->after('plan_started_at');
        });
        Schema::table('interview_sessions', function (Blueprint $t) {
            $t->timestamp('quota_counted_at')->nullable()->after('scorecard_runs');
            $t->foreignId('charged_user_id')->nullable()->after('quota_counted_at')->constrained('users')->nullOnDelete();
            $t->unsignedSmallInteger('audio_retention_days')->nullable()->after('audio_purged_at');
            $t->index(['charged_user_id', 'quota_counted_at']);
        });

        // The ledger the quota is counted from. Separate from interview_sessions on purpose:
        // deleting a session (or its whole opening) must not give the quota back.
        Schema::create('quota_charges', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('interview_session_id')->nullable()->constrained()->nullOnDelete();
            $t->string('plan', 16);
            $t->timestamp('charged_at');
            $t->index(['user_id', 'charged_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quota_charges');
        Schema::table('interview_sessions', function (Blueprint $t) {
            $t->dropIndex(['charged_user_id', 'quota_counted_at']);
            $t->dropConstrainedForeignId('charged_user_id');
            $t->dropColumn(['quota_counted_at', 'audio_retention_days']);
        });
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['plan', 'plan_started_at', 'plan_expires_at']));
    }
};
