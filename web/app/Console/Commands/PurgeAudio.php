<?php

namespace App\Console\Commands;

use App\Models\InterviewSession;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Keeps the consent text's promise: "Rekaman suara disimpan paling lama N hari lalu dihapus
 * otomatis" (ADR-013). Deletes the audio files of participant sessions whose retention period
 * has passed. Transcripts, scorecards and ratings stay; test-data sessions are never touched.
 *
 * Scheduled daily (routes/console.php). Safe to run any time and repeatedly.
 */
class PurgeAudio extends Command
{
    protected $signature = 'hirenote:purge-audio
        {--dry-run : List what would be deleted without deleting anything}';

    protected $description = 'Delete participant interview audio older than RECORDING_RETENTION_DAYS (transcripts and scorecards are kept)';

    public function handle(): int
    {
        $days = (int) config('hirenote.recording_retention_days');
        $dry = (bool) $this->option('dry-run');
        $now = now();

        $due = InterviewSession::query()
            ->where('is_test_data', false)
            ->whereNull('audio_purged_at')
            ->get()
            // No files = nothing to delete; marking such a session would exempt audio recorded into it later.
            ->filter(fn (InterviewSession $s) => Storage::allFiles($s->recordingsDir()) !== []
                && $s->audioExpiresAt()?->lessThanOrEqualTo($now));

        $rows = [];
        foreach ($due as $session) {
            $files = Storage::allFiles($session->recordingsDir());
            $bytes = array_sum(array_map(fn ($f) => Storage::size($f), $files));
            $rows[] = [$session->id, $session->status, $session->audioRetentionStart()->format('Y-m-d H:i'), count($files), number_format($bytes / 1048576, 1).' MB'];

            if (! $dry) {
                $this->purge($session);
            }
        }

        if ($rows === []) {
            $this->info("Tidak ada audio peserta yang melewati masa simpan {$days} hari.");

            return self::SUCCESS;
        }

        $this->table(['Sesi', 'Status', 'Dihitung sejak', 'Berkas', 'Ukuran'], $rows);
        $this->info($dry
            ? count($rows)." sesi akan dihapus audionya (masa simpan {$days} hari). Belum ada yang dihapus: --dry-run."
            : count($rows)." sesi dihapus audionya (masa simpan {$days} hari). Transkrip dan kartu skor tetap ada.");

        return self::SUCCESS;
    }

    private function purge(InterviewSession $session): void
    {
        // Files first: if that fails, audio_purged_at stays null and the next run tries again.
        // If the rows fail after, the paths point at missing files, which every reader already checks.
        if (! Storage::deleteDirectory($session->recordingsDir()) && Storage::allFiles($session->recordingsDir()) !== []) {
            $this->error("Sesi {$session->id}: berkas audio tidak bisa dihapus; dicoba lagi pada run berikutnya.");

            return;
        }
        DB::transaction(function () use ($session) {
            $session->answers()->whereNotNull('audio_path')->update(['audio_path' => null]);
            $session->forceFill(['audio_path' => null, 'audio_purged_at' => now()])->save();
        });
    }
}
