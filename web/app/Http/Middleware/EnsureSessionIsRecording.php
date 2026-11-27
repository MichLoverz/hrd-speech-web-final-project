<?php

namespace App\Http\Middleware;

use App\Models\InterviewSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Recording pages and the endpoints the recorder writes to accept data only while the
 * session is being recorded (draft or recording). Before this, transcript segments and
 * audio were accepted after "Akhiri wawancara" too, so a finished interview could keep
 * growing (audit 2026-10-20, ADR-012). Recording again goes through "Ulangi rekaman".
 */
class EnsureSessionIsRecording
{
    public const MESSAGE = 'Sesi ini sudah selesai direkam. Untuk merekam lagi, pakai "Ulangi rekaman" di halaman sesi.';

    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->route()->parameter('interviewSession');

        if ($session instanceof InterviewSession && ! in_array($session->status, ['draft', 'recording'], true)) {
            if ($request->expectsJson() || ! $request->isMethod('GET')) {
                return response()->json(['message' => self::MESSAGE], 409);
            }

            return redirect()->route('interview-sessions.show', $session)->with('status', self::MESSAGE);
        }

        return $next($request);
    }
}
