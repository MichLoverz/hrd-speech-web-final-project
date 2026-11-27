<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Counters for the usage limits (ADR-012). Kept on the session, not on the scorecard or the
     * recording, because "Ulangi rekaman" deletes those: a counter there would reset with them.
     * reset_count is also the `take` in the ASR stream token.
     */
    public function up(): void
    {
        Schema::table('interview_sessions', function (Blueprint $t) {
            $t->unsignedTinyInteger('reset_count')->default(0)->after('status');
            $t->unsignedSmallInteger('scorecard_runs')->default(0)->after('reset_count');
        });
    }

    public function down(): void
    {
        Schema::table('interview_sessions', fn (Blueprint $t) => $t->dropColumn(['reset_count', 'scorecard_runs']));
    }
};
