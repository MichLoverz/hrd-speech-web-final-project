<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * HRD review of the AI draft. `scores.ai_original` keeps what the model produced for each
     * criterion so the HRD edit rate (ADR-004) is measured against the draft, not against the
     * previous edit. Existing rows have never been edited, so their current values ARE the draft.
     */
    public function up(): void
    {
        Schema::table('scores', function (Blueprint $t) {
            $t->json('ai_original')->nullable()->after('edited_by_human');
        });
        Schema::table('analysis_results', function (Blueprint $t) {
            $t->foreignId('edited_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $t->timestamp('edited_at')->nullable()->after('edited_by');
        });

        foreach (DB::table('scores')->get() as $row) {
            DB::table('scores')->where('id', $row->id)->update(['ai_original' => json_encode([
                'score' => $row->score === null ? null : (float) $row->score,
                'rationale' => (string) $row->rationale,
                'strengths' => json_decode($row->strengths ?? '[]', true) ?: [],
                'weaknesses' => json_decode($row->weaknesses ?? '[]', true) ?: [],
            ])]);
        }
    }

    public function down(): void
    {
        Schema::table('analysis_results', function (Blueprint $t) {
            $t->dropConstrainedForeignId('edited_by');
            $t->dropColumn('edited_at');
        });
        Schema::table('scores', fn (Blueprint $t) => $t->dropColumn('ai_original'));
    }
};
