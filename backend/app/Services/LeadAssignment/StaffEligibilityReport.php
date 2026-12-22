<?php

namespace App\Services\LeadAssignment;

use App\Models\Company;
use App\Models\LeadAssignmentRule;
use App\Models\StaffAvailability;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "Who can receive the next lead right now, and why not the others?" — read live from the company's saved rules, with the same
 * pool / availability / capacity checks LeadAssignmentEngine applies (company-wide rules; a category / campaign routing rule can narrow it further).
 */
class StaffEligibilityReport
{
    public function __construct(private readonly LeadAssignmentEngine $engine, private readonly StaffPoolResolver $pools, private readonly StaffScorer $scorer) {}

    public function build(Company $company): array
    {
        $cid  = (int) $company->id;
        $rule = LeadAssignmentRule::where('company_id', $cid)->first() ?? new LeadAssignmentRule(LeadAssignmentRule::defaultForCompany($cid));
        $scope = $rule->staff_scope ?: 'all';
        $selected = array_map('intval', (array) ($rule->staff_ids ?? []));
        $strategy = $rule->strategy ?: 'round_robin';
        if ($this->pools->fallsBackToEveryone($cid, $scope)) { $strategy = 'round_robin'; }   // same as the engine: HR missing → everyone, round robin
        $rr = LeadAssignmentRule::rrChecks($cid);

        $pool = $this->pools->resolve($cid, $scope, $rule->staff_ids);
        $ignoreByScope = $this->pools->ignoresAvailability($scope);
        $gated = $scope !== 'selected_any' && ($rule->skip_absent_staff ?? true) && $this->pools->attendanceGated($cid);
        if ($gated) { $ignoreByScope = false; $pool = $this->pools->gate($cid, $pool); }
        $ignoreAvail = $ignoreByScope || ($strategy === 'round_robin' && !$rr['available']);
        $online = ($gated || in_array($scope, StaffPoolResolver::ATTENDANCE_SCOPES, true)) ? $this->pools->onlineIds($cid) : null;

        $users = User::where('company_id', $cid)->with('role')->orderBy('name')->limit(400)->get();
        $avail = StaffAvailability::where('company_id', $cid)->get()->keyBy('staff_id');
        $open = DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->whereNotNull('assigned_to')
            ->whereNotIn('stage', ['enrolled', 'lost'])->selectRaw('assigned_to, count(*) c')->groupBy('assigned_to')->pluck('c', 'assigned_to');

        $rows = $users->map(function (User $u) use ($pool, $scope, $selected, $online, $ignoreAvail, $avail, $open) {
            $a = $avail->get($u->id);
            $openN = (int) ($open[$u->id] ?? 0);
            $max = (int) $u->max_leads;
            $why = null;
            if (!$u->is_active) {
                $why = 'Account is inactive';
            } elseif (!$u->hasAnyPermission(['leads.view', 'leads.manage'])) {
                $why = 'Role has no access to leads';
            } elseif ($pool !== null && !in_array($u->id, $pool, true)) {
                if (in_array($scope, StaffPoolResolver::SELECTED_SCOPES, true) && !in_array($u->id, $selected, true)) { $why = 'Not in the selected staff'; }
                else { $why = 'Not clocked in (absent, on break, on leave or clocked out)'; }
            } elseif (!$ignoreAvail && $a && ($a->status === 'offline' || $a->status === 'busy' || !$a->is_available)) {
                $why = $a->status === 'busy' ? 'Marked busy' : ($a->status === 'offline' ? 'Marked offline' : 'Marked unavailable');
            } elseif ($max <= 0) {
                $why = 'Lead limit is 0';
            } elseif ($openN >= $max) {
                $why = "At lead limit ({$openN}/{$max})";
            }
            return [
                'id' => $u->id, 'name' => $u->name, 'role' => $u->role?->name,
                'eligible' => $why === null, 'reason' => $why,
                'status' => $a?->status ?? 'offline', 'open_leads' => $openN, 'max_leads' => $max, 'weight' => max(1, (int) ($u->lead_weight ?? 1)),
                'today' => (int) ($a?->today_leads_count ?? 0),
                'last_assigned_at' => ($a && StaffAvailability::hasRotationColumn()) ? $a->last_assigned_at?->toIso8601String() : null,
                'next' => false,
            ];
        })->values()->all();

        // who the engine would pick for the very next lead (same pick the engine makes; read-only)
        $nextId = null;
        $eligibleIds = array_column(array_filter($rows, fn ($r) => $r['eligible']), 'id');
        if ($eligibleIds) {
            $pick = $strategy === 'round_robin'
                ? $this->engine->roundRobinPick($company, [], $eligibleIds, $ignoreAvail)
                : ($this->scorer->rankStaff($company, $rule, null, [], $eligibleIds, $ignoreAvail)->first()->staff ?? null);
            $nextId = $pick?->id;
        }
        foreach ($rows as &$r) { $r['next'] = $r['id'] === $nextId; }
        unset($r);
        usort($rows, fn ($x, $y) => [!$x['eligible'], !$x['next'], $x['name']] <=> [!$y['eligible'], !$y['next'], $y['name']]);

        return [
            'at' => now()->toIso8601String(),
            'auto_assign' => (bool) ($rule->auto_assign_enabled ?? true),
            'strategy' => $strategy, 'scope' => $scope, 'notification_mode' => $rule->notification_mode,
            'attendance_gated' => $gated,
            'within_working_hours' => $this->engine->withinWorkingHours($company, $rule),
            'assign_outside_hours' => (bool) $rule->assign_outside_hours,
            'eligible_count' => count($eligibleIds), 'total' => count($rows),
            'staff' => $rows,
        ];
    }
}
