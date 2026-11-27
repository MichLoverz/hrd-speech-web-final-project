<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Writes the secret shared by Laravel and the Python service (ADR-012) into both .env files,
 * so the two never drift and the value never has to be copied by hand or shown on screen.
 *
 *   web/.env        ASR_SECRET=...
 *   services/.env   HIRENOTE_SERVICE_SECRET=...
 *
 * An existing ASR_SECRET is kept (only copied to the service) unless --rotate is given.
 */
class AsrSecret extends Command
{
    protected $signature = 'hirenote:asr-secret {--rotate : Generate a new secret even if one exists}';

    protected $description = 'Create or sync the shared secret between web/.env and services/.env';

    public function handle(): int
    {
        $webEnv = base_path('.env');
        $serviceEnv = base_path('../services/.env');

        if (! is_file($webEnv)) {
            $this->error('web/.env tidak ditemukan.');

            return self::FAILURE;
        }
        if (! is_dir(dirname($serviceEnv))) {
            $this->error('Folder services/ tidak ditemukan di sebelah web/.');

            return self::FAILURE;
        }

        $current = $this->read($webEnv, 'ASR_SECRET');
        $secret = ($current === null || $current === '' || $this->option('rotate')) ? bin2hex(random_bytes(32)) : $current;

        $this->write($webEnv, 'ASR_SECRET', $secret);
        $this->write($serviceEnv, 'HIRENOTE_SERVICE_SECRET', $secret);
        $this->call('config:clear');

        $this->info($secret === $current ? 'Rahasia yang ada disalin ke services/.env.' : 'Rahasia baru ditulis ke web/.env dan services/.env.');
        $this->line('Restart layanan Python (uvicorn) dan `php artisan serve` supaya keduanya membaca nilai yang sama.');
        $this->line('Cek: http://127.0.0.1:8765/health harus berisi "auth": true.');

        return self::SUCCESS;
    }

    private function read(string $file, string $key): ?string
    {
        foreach (preg_split('/\R/', (string) @file_get_contents($file)) as $line) {
            if (preg_match('/^\s*'.preg_quote($key, '/').'\s*=(.*)$/', $line, $m)) {
                return trim($m[1], " \t\"'");
            }
        }

        return null;
    }

    /** Replaces the key's line, or appends it; every other line is left exactly as it was. */
    private function write(string $file, string $key, string $value): void
    {
        $text = is_file($file) ? (string) file_get_contents($file) : '';
        $pattern = '/^\s*'.preg_quote($key, '/').'\s*=.*$/m';
        $text = preg_match($pattern, $text)
            ? preg_replace($pattern, "{$key}={$value}", $text, 1)
            : rtrim($text, "\r\n").($text === '' ? '' : PHP_EOL)."{$key}={$value}".PHP_EOL;
        file_put_contents($file, $text);
    }
}
