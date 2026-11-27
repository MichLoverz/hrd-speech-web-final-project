<?php

namespace App\Http\Middleware;

use App\Models\Answer;
use App\Models\InterviewSession;
use App\Models\TranscriptSegment;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks every route that changes a session's recording, transcript or scorecard once the
 * scorecard is approved. One middleware instead of a check per controller, so a new route
 * cannot forget it: add it to the `not-approved` group in routes/web.php.
 */
class EnsureSessionNotApproved
{
    public const MESSAGE = 'Kartu skor sesi ini sudah disetujui, jadi rekaman, transkrip, dan kartu skornya terkunci. Hanya admin yang bisa membatalkan persetujuan.';

    public function handle(Request $request, Closure $next): Response
    {
        $session = $this->session($request);

        if ($session?->isApproved()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => self::MESSAGE], 409);
            }

            return redirect()->route('interview-sessions.show', $session)->with('status', self::MESSAGE);
        }

        return $next($request);
    }

    private function session(Request $request): ?InterviewSession
    {
        $route = $request->route();

        return match (true) {
            $route->parameter('interviewSession') instanceof InterviewSession => $route->parameter('interviewSession'),
            $route->parameter('answer') instanceof Answer => $route->parameter('answer')->interviewSession,
            $route->parameter('segment') instanceof TranscriptSegment => $route->parameter('segment')->interviewSession
                ?? $route->parameter('segment')->answer?->interviewSession,
            default => null,
        };
    }
}
