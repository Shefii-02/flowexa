<?php

namespace App\Http\Controllers;

use App\Models\ListingSale;
use App\Models\User;
use App\Modules\Analytics\Http\Controllers\TeamMembersController;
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

    private function guard(): User
    {
        $u = auth()->user()->loadMissing('role');
        abort_unless(TeamMembersController::canSeeTeam($u) || count((array) $u->accessible_user_ids) > 0, 403, 'Team view is only for people who lead a team.');
        return $u;
    }

    /** Staff ids this person leads; null = the whole company (owner / admin). */
    private function scope(User $u): ?array
    {
        if ($u->isSuperAdmin() || $u->isOwner() || $u->role?->name === 'admin') return null;
        return $u->leadOwnerIds();
    }

    private function staff(User $u): \Illuminate\Support\Collection
    {
        $ids = $this->scope($u);
        return User::where('company_id', $this->cid())->where('is_active', true)
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->get(['id', 'name', 'avatar']);
    }

    private function leads(?array $ids)
    {
        return DB::table('leads')->where('leads.company_id', $this->cid())->whereNull('leads.deleted_at')
            ->when($ids !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('leads.assigned_to', $ids)->orWhereNull('leads.assigned_to')));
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

        $acts = fn () => DB::table('lead_activities')->where('company_id', $cid)->where('happened_at', '>=', $todayS)->when($ids !== null, fn ($q) => $q->whereIn('user_id', $staffIds));
        $touched = $this->safe(fn () => $acts()->distinct()->count('lead_id'), 0);
        $missed = $this->safe(fn () => $acts()->where('kind', 'call')->where('direction', 'missed')->count(), 0);
        $called = $this->safe(fn () => $acts()->where('kind', 'call')->where('direction', '!=', 'missed')->count(), 0);

        $wonToday = $this->safe(fn () => $this->leads($ids)->where('leads.stage', 'enrolled')->where('leads.enrolled_at', '>=', $todayS)->count(), 0);
        $wonTotal = $this->safe(fn () => $this->leads($ids)->where('leads.stage', 'enrolled')->count(), 0);
        $lostToday = $this->safe(fn () => $this->leads($ids)->where('leads.stage', 'lost')->where('leads.lost_at', '>=', $todayS)->count(), 0);
        $lostTotal = $this->safe(fn () => $this->leads($ids)->where('leads.stage', 'lost')->count(), 0);
        $newToday = $this->safe(fn () => $this->leads($ids)->where('leads.created_at', '>=', $todayS)->count(), 0);
        $newPrev = $this->safe(fn () => $this->leads($ids)->where('leads.created_at', '>=', $today->copy()->subDay()->toDateTimeString())->where('leads.created_at', '<', $todayS)->count(), 0);

        $sales = fn () => ListingSale::where('company_id', $cid)->when($ids !== null, fn ($q) => $q->whereIn('staff_id', $staffIds));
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
            ],
            'pool' => ['total' => $total, 'assigned' => $assigned, 'assigned_people' => (int) collect($members)->where('open_leads', '>', 0)->count(), 'unassigned' => $unassigned,
                'pending' => $pending, 'overdue' => $overdue, 'absent_followups' => $absentFollowups],
            'today' => ['followups' => ['total' => $dueToday + $doneToday, 'done' => $doneToday, 'left' => $dueToday], 'activities' => $touched, 'missed' => $missed, 'called' => $called,
                'converted' => ['count' => $wonToday, 'value' => $wonValueToday], 'lost' => $lostToday, 'new' => ['today' => $newToday, 'yesterday' => $newPrev]],
            'overall' => ['lost' => $lostTotal, 'won' => ['count' => $wonTotal, 'value' => $wonValueMonth],
                'conversion' => $closedBase > 0 ? round($wonTotal / $closedBase * 100, 1) : 0],
            'members' => $members,
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * GET /home/sales/team/list?kind=leads|unassigned|pending|overdue|followups|activity|converted|lost|new&offset=&limit=
     * → {kind, items:[{id, lead_id, name, phone, title, subtitle, at, owner_id, owner, value}], has_more}
     */
    public function list(Request $r): JsonResponse
    {
        $u = $this->guard();
        $kind = (string) $r->query('kind', 'leads');
        abort_unless(in_array($kind, self::KINDS, true), 422, 'Unknown list.');
        $cid = $this->cid();
        $ids = $this->scope($u);
        $staffIds = $this->staff($u)->pluck('id')->all();
        $offset = max(0, (int) $r->query('offset', 0));
        $limit = min(50, max(1, (int) $r->query('limit', 20)));
        $todayS = Carbon::today()->toDateTimeString();

        $rows = $this->safe(function () use ($kind, $cid, $ids, $staffIds, $offset, $limit, $todayS) {
            $base = fn () => $this->leads($ids)->leftJoin('contacts as c', 'c.id', '=', 'leads.contact_id')->leftJoin('users as o', 'o.id', '=', 'leads.assigned_to');
            $cols = ['leads.id', 'leads.stage', 'leads.assigned_to', 'leads.created_at', 'leads.updated_at', 'leads.lost_at', 'leads.enrolled_at', 'leads.close_reason', 'c.name', 'c.phone', 'o.name as owner'];
            $shape = fn ($l, string $sub, ?string $at) => ['id' => $l->id, 'lead_id' => $l->id, 'name' => $l->name ?: $l->phone, 'phone' => $l->phone, 'title' => $l->name ?: $l->phone,
                'subtitle' => $sub, 'at' => $at, 'owner_id' => $l->assigned_to, 'owner' => $l->owner, 'stage' => $l->stage];
            $stage = fn ($l) => ucfirst(str_replace('_', ' ', (string) $l->stage));

            return match ($kind) {
                'leads' => $base()->orderByRaw('leads.assigned_to IS NULL DESC')->orderBy('o.name')->orderByDesc('leads.id')->offset($offset)->limit($limit + 1)->get($cols)
                    ->map(fn ($l) => $shape($l, $stage($l) . ' · ' . ($l->owner ?: 'No owner'), $l->created_at))->all(),
                'unassigned' => $base()->whereNull('leads.assigned_to')->whereNotIn('leads.stage', ['enrolled', 'lost'])->orderBy('leads.created_at')->offset($offset)->limit($limit + 1)->get($cols)
                    ->map(fn ($l) => $shape($l, 'No owner · waiting', $l->created_at))->all(),
                'new' => $base()->whereNotIn('leads.stage', ['enrolled', 'lost'])->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('lead_activities as a')->whereColumn('a.lead_id', 'leads.id'))
                    ->orderByRaw('leads.assigned_to IS NULL DESC')->orderBy('leads.created_at')->offset($offset)->limit($limit + 1)->get($cols)
                    ->map(fn ($l) => $shape($l, ($l->owner ?: 'No owner') . ' · untouched', $l->created_at))->all(),
                'pending' => $base()->whereNotNull('leads.assigned_to')->where('leads.stage', 'new')->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('lead_activities as a')->whereColumn('a.lead_id', 'leads.id'))
                    ->orderBy('leads.created_at')->offset($offset)->limit($limit + 1)->get($cols)->map(fn ($l) => $shape($l, ($l->owner ?: '') . ' · not contacted', $l->created_at))->all(),
                'lost' => $base()->where('leads.stage', 'lost')->orderByDesc('leads.lost_at')->offset($offset)->limit($limit + 1)->get($cols)
                    ->map(fn ($l) => $shape($l, ($l->close_reason ?: 'No reason') . ' · ' . ($l->owner ?: ''), $l->lost_at))->all(),
                'converted' => $base()->where('leads.stage', 'enrolled')->orderByDesc('leads.enrolled_at')->offset($offset)->limit($limit + 1)->get($cols)
                    ->map(fn ($l) => $shape($l, 'Won · ' . ($l->owner ?: ''), $l->enrolled_at))->all(),
                'activity' => DB::table('lead_activities as a')->join('leads', 'leads.id', '=', 'a.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'leads.contact_id')->leftJoin('users as o', 'o.id', '=', 'a.user_id')
                    ->where('a.company_id', $cid)->where('a.happened_at', '>=', $todayS)->when($ids !== null, fn ($q) => $q->whereIn('a.user_id', $staffIds))
                    ->orderByDesc('a.happened_at')->offset($offset)->limit($limit + 1)->get(['leads.id', 'c.name', 'c.phone', 'a.kind', 'a.outcome', 'a.happened_at', 'o.name as owner', 'a.user_id'])
                    ->map(fn ($a) => ['id' => $a->id, 'lead_id' => $a->id, 'name' => $a->name ?: $a->phone, 'phone' => $a->phone, 'title' => $a->name ?: $a->phone,
                        'subtitle' => trim(ucfirst($a->kind) . ($a->outcome ? ' · ' . str_replace('_', ' ', $a->outcome) : '') . ' · ' . $a->owner, ' ·'), 'at' => $a->happened_at, 'owner_id' => $a->user_id, 'owner' => $a->owner])->all(),
                default => DB::table('crm_tasks as t')->leftJoin('leads as l', 'l.id', '=', 't.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->leftJoin('users as o', 'o.id', '=', 't.assigned_to')
                    ->where('t.company_id', $cid)->where('t.type', 'followup')->where('t.status', 'open')->when($ids !== null, fn ($q) => $q->whereIn('t.assigned_to', $staffIds))
                    ->when($kind === 'overdue', fn ($q) => $q->where('t.due_at', '<', $todayS), fn ($q) => $q->whereDate('t.due_at', Carbon::today()))
                    ->orderBy('t.due_at')->offset($offset)->limit($limit + 1)->get(['t.id', 't.lead_id', 't.title', 't.due_at', 't.assigned_to', 'c.name', 'c.phone', 'o.name as owner'])
                    ->map(fn ($t) => ['id' => $t->id, 'lead_id' => $t->lead_id, 'name' => $t->name ?: $t->phone, 'phone' => $t->phone, 'title' => $t->name ?: ($t->title ?: 'Follow-up'),
                        'subtitle' => trim(($t->title ?: 'Follow-up') . ' · ' . ($t->owner ?: 'No owner'), ' ·'), 'at' => $t->due_at, 'owner_id' => $t->assigned_to, 'owner' => $t->owner])->all(),
            };
        }, []);

        return response()->json(['kind' => $kind, 'items' => array_slice($rows, 0, $limit), 'has_more' => count($rows) > $limit]);
    }
}
