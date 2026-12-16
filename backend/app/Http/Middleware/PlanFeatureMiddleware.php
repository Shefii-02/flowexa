<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * PlanFeatureMiddleware
 * Usage in routes: middleware('plan.feature:google_sheets')
 *
 * Boolean on/off gate for whole integrations, as opposed to PlanLimitMiddleware's
 * count-vs-max checks. A company with no plan (or a superadmin) is never gated —
 * same "no plan = unrestricted" convention PlanLimitMiddleware uses.
 */
class PlanFeatureMiddleware
{
    // Map feature names → Plan boolean column
    public const FEATURES = [
        'google_sheets'      => 'google_sheets_enabled',
        'google_drive'       => 'google_drive_enabled',
        'calendar'           => 'calendar_enabled',
        'email_integration'  => 'email_integration_enabled',
    ];

    /** Null when `$user` may use the feature; otherwise the refusal body (shared with the MCP tools). Superadmin, no company and no plan are never gated. */
    public static function denial(?\App\Models\User $user, string $feature): ?array
    {
        if (!$user || $user->isSuperAdmin()) { return null; }

        $company = $user->company;
        if (!$company) { return null; }

        $plan = $company->plan;
        if (!$plan) { return null; }

        $column = self::FEATURES[$feature] ?? null;
        if (!$column) { return null; }

        if (!$plan->$column) {
            $label = str_replace('_', ' ', $feature);
            return [
                'message'    => "The {$label} integration is not available on your plan. Upgrade your plan to enable it.",
                'error_code' => 'plan_feature_disabled',
                'feature'    => $feature,
            ];
        }

        return null;
    }

    public function handle(Request $request, Closure $next, string $feature): mixed
    {
        $deny = self::denial(auth()->user(), $feature);

        return $deny ? response()->json($deny, 403) : $next($request);
    }
}
