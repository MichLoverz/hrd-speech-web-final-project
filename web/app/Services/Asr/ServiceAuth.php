<?php

namespace App\Services\Asr;

use App\Models\InterviewSession;
use App\Services\Billing\Quota;

/**
 * Access to the Python service (ADR-012).
 *
 * The browser streams audio straight to the service, which cannot see Laravel's login, so the
 * recording page gets a token signed for one session:
 *
 *   b64url(json claims) "." b64url(HMAC-SHA256(secret, b64url(json claims)))
 *   claims = {sid, take, max_ms, exp}
 *
 * Same format as services/app/security.py; both test suites check one shared vector.
 * Server-to-server calls send the secret itself in X-HireNote-Key.
 */
class ServiceAuth
{
    public const KEY_HEADER = 'X-HireNote-Key';

    public static function enabled(): bool
    {
        return (string) config('services.asr.secret') !== '';
    }

    /** Headers for Laravel -> service calls (/asr/transcribe, /nlp/embed, /usage). */
    public static function headers(): array
    {
        return self::enabled() ? [self::KEY_HEADER => (string) config('services.asr.secret')] : [];
    }

    /** Audio budget per take, in milliseconds: the session owner's plan (ADR-015), admin-owned = config default. */
    public static function maxMs(InterviewSession $session): int
    {
        return app(Quota::class)->maxMinutes($session) * 60_000;
    }

    public static function sign(array $claims, string $secret): string
    {
        $payload = self::b64(json_encode($claims, JSON_UNESCAPED_SLASHES));

        return $payload.'.'.self::b64(hash_hmac('sha256', $payload, $secret, true));
    }

    /** WebSocket URL for this session's recording page; plain URL when auth is off. */
    public static function streamUrl(InterviewSession $session): string
    {
        $url = (string) config('services.asr.ws');
        if (! self::enabled()) {
            return $url;
        }

        // Key order matters only for matching the shared test vector; the service reads by name.
        $token = self::sign([
            'sid' => $session->id,
            'take' => (int) $session->reset_count,
            'max_ms' => self::maxMs($session),
            'exp' => now()->addMinutes((int) config('services.asr.token_ttl_minutes'))->getTimestamp(),
        ], (string) config('services.asr.secret'));

        return $url.(str_contains($url, '?') ? '&' : '?').'token='.$token;
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
