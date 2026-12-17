<?php

namespace App\Services\LeadAssignment;

use App\Models\LeadAssignment;
use App\Models\LeadAssignmentRule;
use App\Models\StaffAvailability;
use App\Models\User;
use Illuminate\Support\Collection;

class StaffScorer
{
    public function score(
        User $staff,
        StaffAvailability $availability,
        LeadAssignmentRule $rule,
        ?LeadAssignment $previousAssignment = null,
        bool $ignoreAvailability = false,   // an admin picked this person by hand: online / away / offline is not asked
        ?\Carbon\CarbonInterface $lastAssignedAt = null   // when this person was last given a lead (null = never): feeds the "idle time" factor
    ): float {
        // Hard disqualification — at max leads or offline
        $maxLeads = (int) ($staff->max_leads ?? 0);
        if ($maxLeads <= 0 || $availability->current_leads_count >= $maxLeads) {   // 0 = an account that does not take leads
            return 0;
        }

        // Each factor is a checkbox on the rule: unticked = weight 0 = not considered at all (an unticked Availability no longer rules out offline / away staff)
        if ((int) $rule->weight_availability <= 0) $ignoreAvailability = true;

        // Factor 1: Availability
        $availScore = match ($availability->status) {
            'online'  => $availability->is_available ? 100 : 0,
            'away'    => 50,
            default   => 0,
        };
        if ($ignoreAvailability) {
            $availScore = 100;
        } elseif ($availability->status === 'offline') {
            return 0;
        }

        // Factor 2: Capacity / max leads
        $capScore = 80; // unlimited
        if ($maxLeads > 0) {
            $used = $availability->current_leads_count / $maxLeads;
            $capScore = match (true) {
                $used <= 0.25 => 100,
                $used <= 0.50 => 75,
                $used <= 0.75 => 50,
                $used < 1.00  => 25,
                default       => 0,
            };
            if ($capScore === 0) return 0;
        }

        // Factor 3: Performance
        $perfScore = $availability->conversion_rate;
        if ($availability->today_conversions > 2)  $perfScore = min(100, $perfScore + 20);
        if ($availability->avg_response_time_minutes < 10) $perfScore = min(100, $perfScore + 10);

        // Factor 4: Workload (fewer leads = higher score)
        $workScore = max(0, 100 - ($availability->current_leads_count * 10));

        // Factor 5: Reply speed (time). Faster average first reply = higher. No history yet is a neutral 60, so a new person is neither rewarded nor punished.
        $wResp = (int) ($rule->weight_response ?? 0);
        $mins = (float) $availability->avg_response_time_minutes;
        $respScore = $mins <= 0 ? 60 : match (true) { $mins <= 2 => 100, $mins <= 5 => 85, $mins <= 10 => 70, $mins <= 30 => 40, $mins <= 60 => 20, default => 5 };

        // Factor 6: Idle time. The longer since this person last got a lead, the higher (a fair turn). Never assigned = 100.
        $wIdle = (int) ($rule->weight_idle ?? 0);
        $idleMins = $lastAssignedAt ? max(0, $lastAssignedAt->diffInMinutes(now())) : PHP_INT_MAX;
        $idleScore = match (true) { $idleMins >= 240 => 100, $idleMins >= 120 => 80, $idleMins >= 60 => 60, $idleMins >= 30 => 40, $idleMins >= 10 => 20, default => 5 };

        // Weighted average. A factor whose box is unticked has weight 0 and does not count.
        $total = $rule->weight_availability + $rule->weight_max_leads
               + $rule->weight_performance + $rule->weight_workload + $wResp + $wIdle;
        $total = max($total, 1);

        $score = (
            ($availScore * $rule->weight_availability) +
            ($capScore   * $rule->weight_max_leads)    +
            ($perfScore  * $rule->weight_performance)  +
            ($workScore  * $rule->weight_workload)     +
            ($respScore  * $wResp)                     +
            ($idleScore  * $wIdle)
        ) / $total;

        // Previous handler bonus
        if ($previousAssignment) {
            if ($previousAssignment->staff_id === $staff->id) $score += 25;
        }

        // per-staff weightage (1–10): each step adds 25% to the score, so a weight-5 person ranks well above an equal weight-1 colleague
        if ($rule->use_staff_weightage ?? true) {   // the "Use staff weightage" tick box
            $score *= 1 + 0.25 * (max(1, min(10, (int) ($staff->lead_weight ?? 1))) - 1);
        }

        return min(100, $score);
    }

    public function rankStaff(
        \App\Models\Company $company,
        LeadAssignmentRule $rule,
        ?LeadAssignment $previousAssignment = null,
        array $excludeStaffIds = [],
        array $onlyStaffIds = [],   // optional: limit the pool (reply routing → "hand over to these people")
        bool $ignoreAvailability = false
    ): Collection {
        $staffList = User::where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNotIn('id', $excludeStaffIds)
            ->when($onlyStaffIds, fn ($q) => $q->whereIn('id', $onlyStaffIds))
            ->with('role')
            ->get()
            // anyone who can open leads — judged on the permissions the person really has (role + access sections + extras), not the role's stored list
            ->filter(fn (User $u) => $u->hasAnyPermission(['leads.view', 'leads.manage']));

        // when each person was last given a lead: one grouped query, and only when the "idle time" box is ticked
        $lastAssigned = [];
        if ((int) ($rule->weight_idle ?? 0) > 0 && $staffList->isNotEmpty()) {
            $lastAssigned = LeadAssignment::where('company_id', $company->id)->whereIn('staff_id', $staffList->pluck('id'))
                ->groupBy('staff_id')->selectRaw('staff_id, MAX(created_at) as last_at')->pluck('last_at', 'staff_id')
                ->map(fn ($v) => \Illuminate\Support\Carbon::parse($v))->all();
        }

        return $staffList->map(function (User $staff) use ($rule, $previousAssignment, $company, $ignoreAvailability, $lastAssigned) {
            $availability = StaffAvailability::ensureExists($company->id, $staff->id);
            $score = $this->score($staff, $availability, $rule, $previousAssignment, $ignoreAvailability, $lastAssigned[$staff->id] ?? null);
            return (object) ['staff' => $staff, 'availability' => $availability, 'score' => $score];
        })
        ->filter(fn($r) => $r->score > 0)
        ->sortByDesc('score')
        ->values();
    }
}
