<?php

namespace App\Http\Middleware;

use App\Support\AccessGate;
use Closure;
use Illuminate\Http\Request;

/**
 * Usage in routes: middleware('plan.limit:contacts')
 * Refuses a create when the company has already reached its plan's cap for that resource (see PlanLimits).
 */
class PlanLimitMiddleware
{
    /** Kept for callers that read the map; the single definition lives in PlanLimits::REGISTRY. */
    public const LIMITS = [];

    public function handle(Request $request, Closure $next, string $resource): mixed
    {
        $user = auth()->user();
        $violation = $user ? AccessGate::planLimit($user, $resource) : null;
        return $violation ? response()->json($violation, 403) : $next($request);
    }
}
