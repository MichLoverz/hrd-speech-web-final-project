<?php

namespace App\Console\Commands;

use App\Models\InterviewSession;
use App\Services\Billing\Quota;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Keeps the consent text's promise: "Rekaman suara disimpan paling lama N hari lalu dihapus
 * otomatis" (ADR-013). Deletes the audio files of participant sessions whose retention period
 * has passed. Transcripts, scorecards and ratings stay; test-data sessions are never touched.
 *
 * The period is per session, not one number: frozen at consent, otherwise the opening owner's
 * plan (ADR-015). Scheduled hourly (routes/console.php). Safe to run any time and repeatedly.
 */
class PurgeAudio extends Command
{
    protected $signature = 'hirenote:purge-audio
        {--dry-run : List what would be deleted without deleting anything}';

    protected $description = 'Delete participant interview audio past its retention period (transcripts and scorecards are kept)';

    public function handle(Quota $quota): int
    {
        $dry = (bool) $this->option('dry-run');
        $now = now();

        // No files = nothing to delete; marking such a session would exempt audio recorded into it later.
        $withAudio = InterviewSession::query()
            ->where('is_test_data', false)
            ->whereNull('audio_purged_at')
            ->get()
            ->filter(fn (InterviewSession $s) => Storage::allFiles($s->recordingsDir()) !== []);
        $due = $withAudio->filter(fn (InterviewSession $s) => $s->audioExpiresAt()?->lessThanOrEqualTo($now));

        $rows = [];
        foreach ($due as $session) {
            $files = Storage::allFiles($session->recordingsDir());
            $bytes = array_sum(array_map(fn ($f) => Storage::size($f), $files));
            $rows[] = [$session->id, $session->status, $session->audioRetentionStart()->format('Y-m-d H:i'),
                $quota->retentionDays($session).' hari', count($files), number_format($bytes / 1048576, 1).' MB'];

            if (! $dry) {
                $this->purge($session);
            }
        }

        if ($rows === []) {
            $next = $withAudio->sortBy(fn (InterviewSession $s) => $s->audioExpiresAt())->first();
            $this->info('Tidak ada audio peserta yang melewati masa simpannya.'.($next
                ? " Berikutnya: sesi #{$next->id} pada {$next->audioExpiresAt()->format('Y-m-d H:i')} (masa simpan {$quota->retentionDays($next)} hari)."
                : ''));

            return self::SUCCESS;
        }

        $this->table(['Sesi', 'Status', 'Dihitung sejak', 'Masa simpan', 'Berkas', 'Ukuran'], $rows);
        $this->info($dry
            ? count($rows).' sesi akan dihapus audionya. Belum ada yang dihapus: --dry-run.'
            : count($rows).' sesi dihapus audionya. Transkrip dan kartu skor tetap ada.');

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
