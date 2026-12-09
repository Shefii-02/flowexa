<?php

namespace App\Http\Controllers;

use App\Support\PlanLimits;
use Illuminate\Http\JsonResponse;

class PlanUsageController extends Controller
{
    /** Owner, or someone who manages staff / sees every lead / runs HR — the same people the app shows plan usage to. */
    private function runsCompany($u): bool
    {
        return $u->isOwner() || $u->hasAnyPermission(['leads.view_all', 'hr.manage', 'staff.manage']);
    }

    /** GET /plan/usage — every limit with used / allowed / remaining / exceeded for the signed-in user's company. */
    public function show(): JsonResponse
    {
        $user = auth()->user();
        $company = $user?->company;
        if (!$company || $user->isSuperAdmin()) {
            // no company or the platform owner: nothing is limited
            return response()->json(['plan' => null, 'unlimited' => true, 'resources' => (object) []]);
        }
        // the company's plan numbers are for the people who run the company; everyone else gets "nothing to show" (the server still enforces every limit)
        if (!$this->runsCompany($user)) { return response()->json(['plan' => null, 'unlimited' => true, 'resources' => (object) []]); }
        $plan = $company->plan;
        return response()->json([
            'plan' => $plan ? ['id' => $plan->id, 'name' => $plan->name] : null,
            'unlimited' => !$plan,
            'resources' => PlanLimits::usage((int) $company->id, $plan),
            'per_item' => $plan ? ['campaign_contacts' => $plan->max_campaign_contacts, 'messages_included' => $plan->messages_limit] : null,
            'features' => $plan ? [
                'google_sheets' => (bool) $plan->google_sheets_enabled, 'google_drive' => (bool) $plan->google_drive_enabled,
                'calendar' => (bool) $plan->calendar_enabled, 'email_integration' => (bool) $plan->email_integration_enabled,
            ] : null,
        ]);
    }

    /** GET /plan/notices — plan/trial ending, add-ons lapsing, exceeded limits (empty for the platform owner). */
    public function notices(): JsonResponse
    {
        $user = auth()->user();
        $company = $user?->company;
        if (!$company || $user->isSuperAdmin() || !$this->runsCompany($user)) {
            return response()->json(['notices' => []]);
        }
        return response()->json(['notices' => app(\App\Modules\PlanPurchase\Services\PlanNoticeService::class)->forCompany($company)]);
    }
}
