<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** When `hirenote:purge-audio` deleted this session's recordings (ADR-013). Null = audio not purged. */
    public function up(): void
    {
        Schema::table('interview_sessions', function (Blueprint $t) {
            $t->timestamp('audio_purged_at')->nullable()->after('audio_duration_ms');
        });
    }

    public function down(): void
    {
        Schema::table('interview_sessions', fn (Blueprint $t) => $t->dropColumn('audio_purged_at'));
    }
};
