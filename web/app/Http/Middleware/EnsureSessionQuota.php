<?php

namespace App\Http\Middleware;

use App\Models\InterviewSession;
use App\Services\Billing\Quota;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Session quota on the recording routes (ADR-015).
 *
 * Opening a recording page only checks (a page left unused costs nothing). The first recorded
 * data a session sends charges it to the opening owner's plan, checked again at that moment,
 * so several pages opened at once cannot start more sessions than the quota allows.
 */
class EnsureSessionQuota
{
    public function __construct(private Quota $quota) {}

    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->route()->parameter('interviewSession');
        if (! $session instanceof InterviewSession) {
            return $next($request);
        }

        $why = $request->isMethod('GET') ? $this->quota->refusal($session) : $this->quota->charge($session);
        if ($why === null) {
            return $next($request);
        }
        if ($request->isMethod('GET')) {
            return redirect()->route('interview-sessions.show', $session)->with('status', $why);
        }

        return response()->json(['message' => $why], 402);
    }
}
