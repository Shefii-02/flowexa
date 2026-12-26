<?php

namespace App\Http\Controllers;

use App\Models\ListingSale;
use App\Models\User;
use App\Services\Mobile\SalesTeam\SalesTeamLists;
use App\Services\Mobile\SalesTeam\TeamActions;
use App\Services\Mobile\SalesTeam\TeamInbox;
use App\Services\Mobile\SalesTeam\TeamScope;
use App\Modules\Hr\Models\HrAttendance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Mobile Sales Team control panel (Home → Team).
 *   GET /home/sales/team              problems, lead-pool / today / overall figures and one row per person
 *   GET /home/sales/team/list?kind=   the drill-down lists behind each card
 * Mobile-only: the web dashboard does not call these, so nothing here changes web behaviour. Figures use the same definitions as
 * WorkspaceHomeController::sales() (My leads / Follow-ups / Missed …) so Home (Me), Home (Team) and the web agree.
 * Visible only to roles that lead a team; numbers cover only the people that person leads (the whole company for owner / admin).
 */
class SalesTeamHomeController extends Controller
{
    private const KINDS = ['leads', 'unassigned', 'pending', 'overdue', 'followups', 'activity', 'converted', 'lost', 'new'];

    private function cid(): int { return (int) auth()->user()->company_id; }

    private ?TeamScope $team = null;

    private function team(): TeamScope
    {
        return $this->team ??= TeamScope::for(auth()->user());   // the access check runs once per request
    }

    private function guard(): User
    {
        return $this->team()->user;
    }

    /** Staff ids this person leads; null = the whole company (owner / admin). */
    private function scope(User $u): ?array
    {
        return $this->team()->ids();
    }

    private function staff(User $u): \Illuminate\Support\Collection
    {
        return $this->team()->staff();
    }

    private function leads(?array $ids)
    {
        return $this->team()->leads($ids);
    }

    private function safe(callable $f, mixed $fallback = null): mixed
    {
        try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; }
    }

    public function show(): JsonResponse
    {
        $u = $this->guard();
        $cid = $this->cid();
        $ids = $this->scope($u);
        $staff = $this->staff($u);
        $staffIds = $staff->pluck('id')->all();
        $today = Carbon::today();
        $todayS = $today->toDateTimeString();
        $monthS = now()->startOfMonth()->toDateTimeString();
        $open = fn () => $this->leads($ids)->whereNotIn('leads.stage', ['enrolled', 'lost']);
        $tasks = fn () => DB::table('crm_tasks as t')->where('t.company_id', $cid)->where('t.type', 'followup')
            ->when($ids !== null, fn ($q) => $q->whereIn('t.assigned_to', $staffIds));

        // attendance today: who clocked in
        $att = $this->safe(fn () => HrAttendance::where('company_id', $cid)->whereDate('work_date', $today)->whereIn('user_id', $staffIds)->get()->keyBy('user_id'), collect());
        $isIn = fn ($id) => (bool) ($att[$id]->clock_in_at ?? null);
        $inCount = collect($staffIds)->filter($isIn)->count();
        $absentIds = collect($staffIds)->reject($isIn)->values()->all();

        $unassigned = $this->safe(fn () => $this->leads(null)->whereNull('leads.assigned_to')->whereNotIn('leads.stage', ['enrolled', 'lost'])->count(), 0);
        $oldestUnassigned = $this->safe(fn () => $this->leads(null)->whereNull('leads.assigned_to')->whereNotIn('leads.stage', ['enrolled', 'lost'])->min('leads.created_at'));
        $total = $this->safe(fn () => $this->leads($ids)->count(), 0);
        $assigned = $this->safe(fn () => $this->leads($ids)->whereNotNull('leads.assigned_to')->count(), 0);
        $pending = $this->safe(fn () => $open()->whereNotNull('leads.assigned_to')->where('leads.stage', 'new')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('lead_activities as a')->whereColumn('a.lead_id', 'leads.id'))->count(), 0);
        $overdue = $this->safe(fn () => \App\Modules\Lead\Services\LeadFollowUpService::scopeTasks(
            DB::table('crm_tasks as t')->where('t.company_id', $cid), 'missed_pending', null)
            ->when($ids !== null, fn ($q) => $q->whereIn('t.assigned_to', $staffIds))->distinct()->count('t.lead_id'), 0);
        $dueToday = $this->safe(fn () => $tasks()->where('t.status', 'open')->whereDate('t.due_at', $today)->count(), 0);
        $doneToday = $this->safe(fn () => $tasks()->where('t.status', 'done')->whereDate('t.completed_at', $today)->count(), 0);
        $absentFollowups = $this->safe(fn () => $tasks()->where('t.status', 'open')->whereDate('t.due_at', $today)->whereIn('t.assigned_to', $absentIds ?: [0])->count(), 0);

        $noOwner = $this->safe(fn () => $this->leads($ids)->whereNull('leads.assigned_to')->count(), 0);   // nobody owns them: open and lost together
        $absentLeads = $this->safe(fn () => $open()->whereIn('leads.assigned_to', $absentIds ?: [0])->count(), 0);   // open leads sitting with people who are not in today

        $acts = fn () => DB::table('lead_activities')->where('company_id', $cid)->where('happened_at', '>=', $todayS)->when($ids !== null, fn ($q) => $q->whereIn('user_id', $staffIds));
        $touched = $this->safe(fn () => $acts()->distinct()->count('lead_id'), 0);
        $missed = $this->safe(fn () => $acts()->where('kind', 'call')->where('direction', 'missed')->count(), 0);
        $called = $this->safe(fn () => $acts()->where('kind', 'call')->where('direction', '!=', 'missed')->count(), 0);

        $wonToday = $this->safe(fn () => \App\Modules\Lead\Services\LeadRules::onlyCountedAdmissions($this->leads($ids), $cid)->where('leads.stage', 'enrolled')->where('leads.enrolled_at', '>=', $todayS)->count(), 0);
        $wonTotal = $this->safe(fn () => \App\Modules\Lead\Services\LeadRules::onlyCountedAdmissions($this->leads($ids), $cid)->where('leads.stage', 'enrolled')->count(), 0);
        $lostToday = $this->safe(fn () => $this->leads($ids)->where('leads.stage', 'lost')->where('leads.lost_at', '>=', $todayS)->count(), 0);
        $lostTotal = $this->safe(fn () => $this->leads($ids)->where('leads.stage', 'lost')->count(), 0);
        $newToday = $this->safe(fn () => $this->leads($ids)->where('leads.created_at', '>=', $todayS)->count(), 0);
        $newPrev = $this->safe(fn () => $this->leads($ids)->where('leads.created_at', '>=', $today->copy()->subDay()->toDateTimeString())->where('leads.created_at', '<', $todayS)->count(), 0);

        $sales = fn () => ListingSale::counted($cid)->when($ids !== null, fn ($q) => $q->whereIn('staff_id', $staffIds));
        $wonValueToday = (float) $this->safe(fn () => $sales()->whereDate('sold_at', $today)->sum('amount'), 0);
        $wonValueMonth = (float) $this->safe(fn () => $sales()->whereYear('sold_at', now()->year)->whereMonth('sold_at', now()->month)->sum('amount'), 0);
        $target = 0.0;
        $this->safe(function () use (&$target, $cid, $staffIds) {
            $comp = app(\App\Modules\Hr\Support\StaffCompensation::class);
            foreach ($staffIds as $id) {
                $target += (float) $comp->monthlyTarget($cid, $id, now()->format('Y-m'), \App\Modules\Hr\Models\HrStaffProfile::forUser($cid, $id));
            }
        });
        $daysLeft = max(1, now()->endOfMonth()->diffInDays(now()) + 1);

        // per person
        $perCalls = $this->safe(fn () => $acts()->where('kind', 'call')->selectRaw('user_id, COUNT(*) n')->groupBy('user_id')->pluck('n', 'user_id'), collect());
        $perDone = $this->safe(fn () => $tasks()->where('t.status', 'done')->whereDate('t.completed_at', $today)->selectRaw('t.assigned_to u, COUNT(*) n')->groupBy('t.assigned_to')->pluck('n', 'u'), collect());
        $perDue = $this->safe(fn () => $tasks()->where('t.status', 'open')->whereDate('t.due_at', $today)->selectRaw('t.assigned_to u, COUNT(*) n')->groupBy('t.assigned_to')->pluck('n', 'u'), collect());
        $perLate = $this->safe(fn () => $tasks()->where('t.status', 'open')->where('t.due_at', '<', $todayS)->selectRaw('t.assigned_to u, COUNT(*) n')->groupBy('t.assigned_to')->pluck('n', 'u'), collect());
        $perWon = $this->safe(fn () => $sales()->whereDate('sold_at', $today)->selectRaw('staff_id, COUNT(*) n')->groupBy('staff_id')->pluck('n', 'staff_id'), collect());
        $perOpen = $this->safe(fn () => $open()->selectRaw('leads.assigned_to u, COUNT(*) n')->groupBy('leads.assigned_to')->pluck('n', 'u'), collect());
        $topCalls = $perCalls->max() ?: 0;

        $members = $staff->map(function ($s) use ($isIn, $perCalls, $perDone, $perDue, $perLate, $perWon, $perOpen, $topCalls) {
            $late = (int) ($perLate[$s->id] ?? 0);
            $calls = (int) ($perCalls[$s->id] ?? 0);
            $tag = ! $isIn($s->id) ? 'not_in' : ($late > 0 ? 'overdue' : ($topCalls > 0 && $calls === (int) $topCalls ? 'top' : 'in'));
            return ['id' => $s->id, 'name' => $s->name, 'avatar' => $s->avatar, 'status' => $isIn($s->id) ? 'in' : 'not_in', 'tag' => $tag, 'overdue' => $late,
                'calls' => $calls, 'followups_done' => (int) ($perDone[$s->id] ?? 0), 'followups_due' => (int) ($perDue[$s->id] ?? 0), 'won' => (int) ($perWon[$s->id] ?? 0), 'open_leads' => (int) ($perOpen[$s->id] ?? 0)];
        })->sortBy(fn ($m) => [$m['status'] === 'in' ? 1 : 0, -$m['overdue']])->values()->all();

        $closedBase = $this->safe(fn () => $this->leads($ids)->count(), 0);

        return response()->json([
            'header' => [
                'date' => $today->toDateString(), 'staff' => count($staffIds), 'in' => $inCount, 'not_in' => count($staffIds) - $inCount,
                'target' => ['achieved' => $wonValueMonth, 'target' => $target, 'progress' => $target > 0 ? round(min($wonValueMonth / $target * 100, 999), 1) : null,
                    'per_day_needed' => $target > $wonValueMonth ? (int) round(($target - $wonValueMonth) / $daysLeft) : 0],
            ],
            'needs_action' => [
                'absent_followups' => ['count' => $absentFollowups, 'people' => $staff->whereIn('id', $absentIds)->pluck('name')->values()->all()],
                'unassigned' => ['count' => $unassigned, 'oldest_at' => $oldestUnassigned],
                'absent_staff_leads' => ['count' => $absentLeads, 'people' => $staff->whereIn('id', $absentIds)->pluck('name')->values()->all()],
            ],
            'actions' => TeamActions::build(['unassigned' => $unassigned, 'absent_staff_leads' => $absentLeads, 'absent_followups' => $absentFollowups, 'overdue' => $overdue, 'pending' => $pending]),
            'pool' => ['total' => $total, 'assigned' => $assigned, 'assigned_people' => (int) collect($members)->where('open_leads', '>', 0)->count(), 'unassigned' => $unassigned,
                'pending' => $pending, 'overdue' => $overdue, 'absent_followups' => $absentFollowups,
                'no_owner' => $noOwner, 'absent_staff_leads' => $absentLeads],
            'today' => ['followups' => ['total' => $dueToday + $doneToday, 'done' => $doneToday, 'left' => $dueToday], 'activities' => $touched, 'missed' => $missed, 'called' => $called,
                'converted' => ['count' => $wonToday, 'value' => $wonValueToday], 'lost' => $lostToday, 'new' => ['today' => $newToday, 'yesterday' => $newPrev]],
            'overall' => ['lost' => $lostTotal, 'won' => ['count' => $wonTotal, 'value' => $wonValueMonth],
                'conversion' => $closedBase > 0 ? round($wonTotal / $closedBase * 100, 1) : 0],
            'members' => $members,
            'inbox' => $this->safe(fn () => app(TeamInbox::class)->summary($u, $this->team()), ['total_unread' => 0, 'channels' => []]),
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * GET /home/sales/team/list?kind=leads|unassigned|pending|overdue|followups|activity|converted|lost|new&offset=&limit=
     * → {kind, items:[{id, lead_id, name, phone, title, subtitle, at, owner_id, owner, value}], has_more}
     */
    public function list(Request $r): JsonResponse
    {
        $this->guard();   // 403 for anyone who leads nobody

        return response()->json(SalesTeamLists::for((string) $r->query('kind', 'leads'))->page(auth()->user(), $r));
    }
}
