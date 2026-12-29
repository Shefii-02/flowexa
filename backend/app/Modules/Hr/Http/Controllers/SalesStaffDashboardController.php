<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CrmTask;
use App\Models\Lead;
use App\Models\ListingSale;
use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrIncentive;
use App\Modules\Hr\Models\HrStaffProfile;
use App\Modules\Hr\Support\AttendanceService;
use App\Modules\Hr\Support\StaffCompensation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GET /hr/dashboard/sales-me — one sales person's own overview: sales vs target, attendance, leads, follow-ups, tasks and calls.
 * Everything is the signed-in person's own (nobody else's numbers), in one round trip for the Sales Team home.
 */
class SalesStaffDashboardController extends Controller
{
    public function __construct(private readonly AttendanceService $att) {}

    public function me(): JsonResponse
    {
        $u = auth()->user(); $cid = (int) $u->company_id; $uid = (int) $u->id;
        $monthStart = now()->startOfMonth(); $monthEnd = now()->endOfMonth(); $today = today();

        return response()->json([
            'name' => $u->name, 'month' => $monthStart->format('F Y'),
            'sales' => $this->sales($cid, $uid, $monthStart, $monthEnd),
            'attendance' => $this->attendance($cid, $uid, $monthStart, $monthEnd),
            'leads' => $this->leads($cid, $uid, $monthStart, $monthEnd),
            'followups' => $this->followups($cid, $uid, $today),
            'tasks' => $this->tasks($cid, $uid, $today),
            'calls' => $this->calls($cid, $uid),
            'target_plan' => $this->targetPlan($cid, $uid, $monthStart, $monthEnd),
            'focus' => $this->focus($cid, $uid, $today),
        ]);
    }

    /** GET /hr/earnings/me?from&to — my incentives: each sale / payment, the rule applied, the amount, its status and the payroll month it is paid in. Read-only, mine only. */
    public function earnings(\Illuminate\Http\Request $r): JsonResponse
    {
        $u = auth()->user(); $cid = (int) $u->company_id; $uid = (int) $u->id;
        $from = $r->filled('from') ? Carbon::parse($r->query('from'))->startOfDay() : now()->subMonths(5)->startOfMonth();
        $to = $r->filled('to') ? Carbon::parse($r->query('to'))->endOfDay() : now()->endOfMonth();
        $rows = DB::table('hr_incentives as i')->leftJoin('hr_incentive_rules as ru', 'ru.id', '=', 'i.incentive_rule_id')
            ->leftJoin('hr_payroll_items as pi', 'pi.id', '=', 'i.payroll_item_id')->leftJoin('hr_payroll_runs as pr', 'pr.id', '=', 'pi.payroll_run_id')
            ->where('i.company_id', $cid)->where('i.user_id', $uid)->whereBetween('i.earned_on', [$from->toDateString(), $to->toDateString()])->where('i.amount', '>', 0)
            ->orderByDesc('i.earned_on')->orderByDesc('i.id')->limit(500)
            ->get(['i.id', 'i.title', 'i.base_amount', 'i.amount', 'i.status', 'i.earned_on', 'i.source_type', 'ru.name as rule', 'ru.kind as rule_kind', 'ru.percent', 'ru.fixed_amount', 'pr.period as payout_month']);
        $by = fn (string $s) => round((float) $rows->where('status', $s)->sum('amount'), 2);
        $months = $rows->groupBy(fn ($x) => substr((string) $x->earned_on, 0, 7))->map(fn ($g, $m) => ['month' => $m, 'amount' => round((float) $g->sum('amount'), 2), 'count' => $g->count()])->sortKeys()->values();
        return response()->json(['rows' => $rows->map(fn ($x) => (array) $x)->values(), 'totals' => ['pending' => $by('pending'), 'approved' => $by('approved'), 'paid' => $by('paid'), 'all' => round((float) $rows->sum('amount'), 2)], 'months' => $months]);
    }

    /** GET /hr/my-day — everything I have to do: overdue first, then today, then tomorrow — follow-ups, tasks and bookings in one time-ordered list. */
    public function myDay(): JsonResponse
    {
        $u = auth()->user(); $cid = (int) $u->company_id; $uid = (int) $u->id;
        $todayStart = today()->startOfDay(); $tomorrowEnd = today()->addDay()->endOfDay();
        $rows = [];
        $tasks = CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('status', 'open')->whereNotNull('due_at')->where('due_at', '<=', $tomorrowEnd)
            ->where(fn ($q) => $q->whereNull('lead_id')->orWhereNotExists(fn ($c) => $c->selectRaw('1')->from('leads as cl')->whereColumn('cl.id', 'crm_tasks.lead_id')->whereIn('cl.stage', \App\Modules\Lead\Services\LeadFollowUpService::closedStages($cid))))   // nothing left to do on an enrolled / lost lead
            ->with(['lead:id,stage,priority', 'lead.contact:id,name,phone', 'contact:id,name,phone'])->orderBy('due_at')->limit(200)->get();
        foreach ($tasks as $t) {
            $c = $t->lead?->contact ?? $t->contact;
            $rows[] = ['kind' => $t->type === 'followup' ? 'followup' : 'task', 'task_id' => $t->id, 'lead_id' => $t->lead_id, 'title' => $t->type === 'followup' ? ($c?->name ?: ($c?->phone ?: $t->title)) : $t->title,
                'sub' => $t->type === 'followup' ? ($t->description ?: $t->title) : ($c?->name ?: null), 'phone' => $c?->phone, 'at' => $t->due_at->toIso8601String(), 'priority' => $t->priority, 'stage' => $t->lead?->stage,
                'link' => $t->lead_id ? "/crm/leads/{$t->lead_id}" : '/tasks'];
        }
        foreach (\App\Models\CalendarEvent::where('company_id', $cid)->where('assigned_to', $uid)->where('status', 'scheduled')->whereBetween('starts_at', [$todayStart, $tomorrowEnd])->with('contact:id,name,phone')->orderBy('starts_at')->get() as $e) {
            $rows[] = ['kind' => 'event', 'task_id' => null, 'lead_id' => $e->lead_id, 'title' => $e->title, 'sub' => $e->location ?: ($e->contact?->name ?: null), 'phone' => $e->contact?->phone, 'at' => $e->starts_at->toIso8601String(), 'priority' => null, 'stage' => null, 'link' => '/tasks/calendar'];
        }
        usort($rows, fn ($a, $b) => strcmp($a['at'], $b['at']));
        $day = fn ($r) => substr($r['at'], 0, 10);
        $t0 = today()->toDateString(); $t1 = today()->addDay()->toDateString();
        return response()->json([
            'overdue' => array_values(array_filter($rows, fn ($r) => $day($r) < $t0)),
            'today' => array_values(array_filter($rows, fn ($r) => $day($r) === $t0)),
            'tomorrow' => array_values(array_filter($rows, fn ($r) => $day($r) === $t1)),
        ]);
    }

    private function sales(int $cid, int $uid, Carbon $ms, Carbon $me): array
    {
        $profile = HrStaffProfile::forUser($cid, $uid);
        $target = app(StaffCompensation::class)->monthlyTarget($cid, $uid, $ms->format('Y-m'), $profile);
        $q = fn () => ListingSale::counted($cid)->where('staff_id', $uid);   // approved admissions only, when the company counts them that way
        $achieved = (float) $q()->whereBetween('sold_at', [$ms->toDateString(), $me->toDateString()])->sum('amount');
        $count = $q()->whereBetween('sold_at', [$ms->toDateString(), $me->toDateString()])->count();

        $series = [];
        for ($i = 5; $i >= 0; $i--) {
            $a = now()->subMonths($i)->startOfMonth(); $b = $a->copy()->endOfMonth();
            $series[] = ['label' => $a->format('M'), 'amount' => round((float) $q()->whereBetween('sold_at', [$a->toDateString(), $b->toDateString()])->sum('amount'), 2)];
        }
        // rank among active staff by this month's sales
        $totals = ListingSale::counted($cid)->whereBetween('sold_at', [$ms->toDateString(), $me->toDateString()])->selectRaw('staff_id, SUM(amount) t')->groupBy('staff_id')->pluck('t', 'staff_id');
        $ids = HrStaffProfile::where('company_id', $cid)->where('is_active', true)->pluck('user_id');
        $ranked = $ids->mapWithKeys(fn ($i) => [$i => (float) ($totals[$i] ?? 0)])->sortByDesc(fn ($t) => $t)->keys()->values();
        $pos = $ranked->search($uid);

        $inc = HrIncentive::where('company_id', $cid)->where('user_id', $uid)->whereBetween('earned_on', [$ms->toDateString(), $me->toDateString()]);
        return [
            'target' => $target, 'achieved' => round($achieved, 2), 'count' => $count, 'progress' => $target > 0 ? round(min($achieved / $target * 100, 999), 1) : null,
            'rank' => $pos === false ? null : $pos + 1, 'rank_of' => $ranked->count(), 'series' => $series,
            'incentive_month' => round((float) (clone $inc)->sum('amount'), 2),
            'admissions' => (app(\App\Modules\Lead\Services\AdmissionApprovalService::class)->forUsers($cid, [$uid], $ms, $me)[$uid] ?? []) + ['counting_approved_only' => \App\Modules\Lead\Services\LeadRules::countApprovedOnly($cid)],
            'recent' => $q()->orderByDesc('sold_at')->orderByDesc('id')->limit(6)->get(['id', 'item_label', 'amount', 'sold_at'])
                ->map(fn ($s) => ['id' => $s->id, 'item' => $s->item_label ?: 'Sale', 'amount' => (float) $s->amount, 'date' => $s->sold_at?->toDateString() ?? (string) $s->sold_at])->values(),
        ];
    }

    private function attendance(int $cid, int $uid, Carbon $ms, Carbon $me): array
    {
        $todayRow = HrAttendance::where('company_id', $cid)->where('user_id', $uid)->whereDate('work_date', today())->with('breaks')->first();
        $status = 'not_clocked_in';
        if ($todayRow?->clock_in_at && !$todayRow->clock_out_at) { $status = $todayRow->openBreak() ? 'on_break' : 'clocked_in'; }
        elseif ($todayRow?->clock_out_at) { $status = 'clocked_out'; }
        $rows = HrAttendance::where('company_id', $cid)->where('user_id', $uid)->whereBetween('work_date', [$ms->toDateString(), $me->toDateString()])->get();
        $leaveDays = $this->att->approvedLeaveDays($cid, $uid, $ms, $me);   // approved leave decides the day, even with a clock-in
        $dayCounts = $this->att->countDays($rows, $leaveDays);
        $last14 = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = today()->subDays($i); $r = $rows->first(fn ($x) => $x->work_date->isSameDay($d)) ?? HrAttendance::where('company_id', $cid)->where('user_id', $uid)->whereDate('work_date', $d)->first();
            $last14[] = ['label' => $d->format('d'), 'hours' => $r ? round($this->att->workedMinutesFor($r) / 60, 1) : 0, 'late' => (bool) ($r && $r->late_minutes > 0 && !isset($leaveDays[$d->toDateString()]))];
        }
        return [
            'status' => $status, 'clock_in_at' => $todayRow?->clock_in_at?->toIso8601String(), 'worked_minutes_today' => $todayRow ? $this->att->liveWorkedMinutes($todayRow) : 0, 'break_minutes_today' => (int) ($todayRow?->break_minutes ?? 0),   // the same live figure the clock-in card shows
            'present' => $dayCounts['present'], 'late' => $dayCounts['late'], 'leave' => $dayCounts['leave'], 'half_day' => $dayCounts['half_day'],   // a half-day is its own thing, not a leave day
            'absent' => $this->att->absentDays($cid, $uid, $ms, $me), 'streak' => $this->att->dayStreak($cid, $uid), 'last14' => $last14,
            'worked_hours_month' => round($rows->sum(fn ($r) => $this->att->workedMinutesFor($r)) / 60, 1),
        ];
    }

    private function leads(int $cid, int $uid, Carbon $ms, Carbon $me): array
    {
        $mine = fn () => Lead::where('company_id', $cid)->where('assigned_to', $uid);
        $closed = ['enrolled', 'lost'];
        $byStage = $mine()->selectRaw('stage, COUNT(*) c')->groupBy('stage')->pluck('c', 'stage');
        $received = $mine()->whereBetween('assigned_at', [$ms, $me])->count();
        $won = Lead::countedAdmissions($cid)->where('assigned_to', $uid)->whereBetween('enrolled_at', [$ms, $me])->count();
        $series = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = today()->subDays($i);
            $series[] = ['label' => $d->format('d M'), 'leads' => $mine()->whereDate('assigned_at', $d)->count()];
        }
        return [
            'open' => $mine()->whereNotIn('stage', $closed)->count(), 'new_today' => $mine()->whereDate('assigned_at', today())->count(),
            'untouched' => $mine()->where('stage', 'new')->whereNotExists(fn ($x) => $x->select(DB::raw(1))->from('lead_activities')->whereColumn('lead_activities.lead_id', 'leads.id'))->count(),   // same definition as the Pending list
            'stages' => \App\Modules\Lead\Services\LeadStageService::all($cid)->map(fn ($st) => ['key' => $st->key, 'label' => $st->label, 'color' => $st->color])->values(),
            'received_month' => $received, 'won_month' => $won, 'lost_month' => $mine()->whereBetween('lost_at', [$ms, $me])->count(),
            'conversion' => $received > 0 ? round($won / $received * 100, 1) : null, 'by_stage' => $byStage, 'series' => $series,
            'recent' => $mine()->whereNotIn('stage', $closed)->with('contact:id,name,phone')->orderByDesc('assigned_at')->limit(7)->get()
                ->map(fn ($l) => ['id' => $l->id, 'name' => $l->contact?->name ?: ($l->contact?->phone ?: 'Lead #' . $l->id), 'phone' => $l->contact?->phone, 'stage' => $l->stage, 'priority' => $l->priority, 'assigned_at' => $l->assigned_at?->toIso8601String()])->values(),
        ];
    }

    private function followups(int $cid, int $uid, Carbon $today): array
    {
        $q = fn () => CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('type', 'followup')->where('status', 'open');
        return [
            'today' => $q()->whereDate('due_at', $today)->count(),
            'overdue' => $q()->where('due_at', '<', $today->copy()->startOfDay())->count(),
            'next7' => $q()->whereBetween('due_at', [$today->copy()->addDay()->startOfDay(), $today->copy()->addDays(7)->endOfDay()])->count(),
            'rows' => $q()->where('due_at', '<=', $today->copy()->addDays(3)->endOfDay())->with('lead.contact:id,name,phone')->orderBy('due_at')->limit(8)->get()
                ->map(fn ($t) => ['id' => $t->id, 'lead_id' => $t->lead_id, 'name' => $t->lead?->contact?->name ?: ($t->lead?->contact?->phone ?: $t->title), 'due_at' => $t->due_at?->toIso8601String(),
                    'overdue' => (bool) ($t->due_at && $t->due_at->lt($today->copy()->startOfDay())), 'priority' => $t->priority])->values(),
        ];
    }

    private function tasks(int $cid, int $uid, Carbon $today): array
    {
        $q = fn () => CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('type', '!=', 'followup')->where('status', 'open');
        return [
            'open' => $q()->count(), 'today' => $q()->whereDate('due_at', $today)->count(), 'overdue' => $q()->where('due_at', '<', $today->copy()->startOfDay())->count(),
            'done_week' => CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('status', 'done')->where('completed_at', '>=', now()->subDays(7))->count(),
            'rows' => $q()->orderByRaw('due_at IS NULL')->orderBy('due_at')->limit(6)->get(['id', 'title', 'type', 'priority', 'due_at'])
                ->map(fn ($t) => ['id' => $t->id, 'title' => $t->title, 'type' => $t->type, 'priority' => $t->priority, 'due_at' => $t->due_at?->toIso8601String()])->values(),
        ];
    }

    /** This month's target as a plan: working days left, what is needed per day, the pace so far, a projection, a cumulative line and weekly bars. */
    private function targetPlan(int $cid, int $uid, Carbon $ms, Carbon $me): array
    {
        $profile = $this->att->profileFor($cid, $uid);
        $target = app(StaffCompensation::class)->monthlyTarget($cid, $uid, $ms->format('Y-m'), $profile);
        $byDay = ListingSale::counted($cid)->where('staff_id', $uid)->whereBetween('sold_at', [$ms->toDateString(), $me->toDateString()])
            ->selectRaw('sold_at d, SUM(amount) a, COUNT(*) n')->groupBy('d')->get()->mapWithKeys(fn ($r) => [Carbon::parse($r->d)->toDateString() => ['a' => (float) $r->a, 'n' => (int) $r->n]])->all();

        $days = []; $total = 0; $elapsed = 0; $left = 0; $cum = 0.0; $cumBefore = 0.0; $today = today();
        for ($d = $ms->copy(); $d->lte($me); $d->addDay()) {
            $work = $this->att->isWorkingDay($profile, $d->copy());
            $key = $d->toDateString(); $amt = $byDay[$key]['a'] ?? 0.0;
            if ($work) { $total++; }
            // days before today are "done"; today and the days after are still to sell in
            if ($d->lt($today)) { if ($work) { $elapsed++; } $cumBefore += $amt; }
            $cum += $amt;
            $days[] = ['date' => $key, 'label' => $d->format('d'), 'work' => $work, 'amount' => round($amt, 2), 'cumulative' => $d->lte($today) ? round($cum, 2) : null,
                'ideal' => 0, 'today' => $d->isSameDay($today)];
        }
        $left = $this->att->workingDaysLeft($profile, $today, $ms, $me);   // the one shared rule (today included)
        $achieved = round($cum, 2); $remaining = max(0.0, round($target - $achieved, 2));
        $perDayIdeal = $total > 0 ? $target / $total : 0.0; $w = 0;
        foreach ($days as &$row) { if ($row['work']) { $w++; } $row['ideal'] = round($perDayIdeal * $w, 2); } unset($row);
        $expectedByNow = round($perDayIdeal * $elapsed, 2);   // what should have been sold by the end of yesterday
        $avg = $elapsed > 0 ? $cumBefore / $elapsed : 0.0;

        // weekly bars: each calendar week of the month gets its share of the target (by working days) next to what was sold
        $weeks = []; $wk = 1;
        for ($start = $ms->copy(); $start->lte($me); $start->addDays(7), $wk++) {
            $end = $start->copy()->addDays(6); if ($end->gt($me)) { $end = $me->copy(); }
            $wd = collect($days)->filter(fn ($r) => $r['work'] && $r['date'] >= $start->toDateString() && $r['date'] <= $end->toDateString())->count();
            $sold = collect($days)->filter(fn ($r) => $r['date'] >= $start->toDateString() && $r['date'] <= $end->toDateString())->sum('amount');
            $weeks[] = ['label' => 'Week ' . $wk, 'range' => $start->format('d M') . ' – ' . $end->format('d M'), 'target' => round($perDayIdeal * $wd, 2), 'achieved' => round((float) $sold, 2), 'current' => $today->between($start, $end)];
        }
        $todayAmt = $byDay[$today->toDateString()]['a'] ?? 0.0;
        $needPerDay = $left > 0 ? round($remaining / $left, 2) : $remaining;
        return [
            'target' => $target, 'achieved' => $achieved, 'remaining' => $remaining, 'progress' => $target > 0 ? round(min($achieved / $target * 100, 999), 1) : null,
            'working_days' => $total, 'days_done' => $elapsed, 'days_left' => $left, 'per_day_target' => round($perDayIdeal, 2), 'need_per_day' => $needPerDay,
            'avg_per_day' => round($avg, 2), 'expected_by_now' => $expectedByNow, 'pace_diff' => round($cumBefore - $expectedByNow, 2), 'projected' => round($avg * $total, 2),
            'today_sold' => round($todayAmt, 2), 'today_gap' => round(max(0.0, $needPerDay - $todayAmt), 2), 'days' => $days, 'weeks' => $weeks,
        ];
    }

    /** What needs attention now: today's work first, then the next 7 days; plus leads that were missed or are still waiting. */
    private function focus(int $cid, int $uid, Carbon $today): array
    {
        $mine = fn () => Lead::where('company_id', $cid)->where('assigned_to', $uid);
        $named = fn ($l) => $l->contact?->name ?: ($l->contact?->phone ?: 'Lead #' . $l->id);

        // overdue follow-ups: every open follow-up of mine whose day has passed — the same set (and count) the Follow-ups page shows for "assigned to me"
        $overdueQ = fn () => CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('type', 'followup')->where('status', 'open')->where('due_at', '<', $today->copy()->startOfDay());
        $missedCount = (int) $overdueQ()->count();
        $missed = $overdueQ()->with('lead.contact:id,name,phone')->orderBy('due_at')->limit(6)->get()->map(fn ($t) => ['id' => (int) ($t->lead_id ?: 0), 'task_id' => $t->id,
            'name' => $t->lead?->contact?->name ?: ($t->lead?->contact?->phone ?: $t->title), 'phone' => $t->lead?->contact?->phone, 'due_at' => $t->due_at->toIso8601String(),
            'days_late' => (int) $t->due_at->copy()->startOfDay()->diffInDays($today), 'stage' => $t->lead?->stage])->values();

        $assignedToday = $mine()->whereDate('assigned_at', $today)->whereNotIn('stage', ['enrolled', 'lost'])->with('contact:id,name,phone')->orderByDesc('assigned_at')->limit(8)->get()
            ->map(fn ($l) => ['id' => $l->id, 'name' => $named($l), 'phone' => $l->contact?->phone, 'stage' => $l->stage, 'priority' => $l->priority, 'at' => $l->assigned_at?->toIso8601String(), 'source' => $l->source])->values();
        $assignedTodayCount = $mine()->whereDate('assigned_at', $today)->count();

        // pending = still "New" with no call / note logged yet; oldest waiting first
        $pendingQ = fn () => $mine()->where('stage', 'new')->whereNotExists(fn ($x) => $x->select(DB::raw(1))->from('lead_activities')->whereColumn('lead_activities.lead_id', 'leads.id'));
        $pending = $pendingQ()->with('contact:id,name,phone')->orderBy('assigned_at')->limit(6)->get()
            ->map(fn ($l) => ['id' => $l->id, 'name' => $named($l), 'phone' => $l->contact?->phone, 'waiting_hours' => $l->assigned_at ? (int) $l->assigned_at->diffInHours(now()) : null, 'priority' => $l->priority])->values();

        // the next 7 days (today first): follow-ups, tasks and calendar bookings, grouped by day
        $from = $today->copy()->startOfDay(); $to = $today->copy()->addDays(6)->endOfDay();
        $items = [];
        foreach (CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('status', 'open')->whereBetween('due_at', [$from, $to])->with('lead.contact:id,name,phone')->orderBy('due_at')->limit(80)->get() as $t) {
            $items[] = ['task_id' => $t->id, 'lead_id' => $t->lead_id, 'phone' => $t->lead?->contact?->phone, 'kind' => $t->type === 'followup' ? 'followup' : 'task', 'title' => $t->type === 'followup' ? ($t->lead?->contact?->name ?: ($t->lead?->contact?->phone ?: $t->title)) : $t->title,
                'at' => $t->due_at->toIso8601String(), 'link' => $t->lead_id ? "/crm/leads/{$t->lead_id}" : ($t->type === 'followup' ? '/tasks/followups' : '/tasks')];
        }
        foreach (\App\Models\CalendarEvent::where('company_id', $cid)->where('assigned_to', $uid)->where('status', 'scheduled')->whereBetween('starts_at', [$from, $to])->orderBy('starts_at')->limit(40)->get() as $e) {
            $items[] = ['kind' => 'event', 'title' => $e->title, 'at' => $e->starts_at->toIso8601String(), 'link' => '/tasks/calendar'];
        }
        usort($items, fn ($a, $b) => strcmp($a['at'], $b['at']));
        $agenda = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $today->copy()->addDays($i)->toDateString();
            $rows = array_values(array_filter($items, fn ($x) => substr($x['at'], 0, 10) === $day));
            $agenda[] = ['date' => $day, 'count' => count($rows), 'followups' => count(array_filter($rows, fn ($x) => $x['kind'] === 'followup')), 'items' => array_slice($rows, 0, 5)];
        }
        // today's own list, highlighted at the top (timed items by hour; the ones with no time of day last)
        $todayItems = array_values(array_filter($items, fn ($x) => substr($x['at'], 0, 10) === $today->toDateString()));

        return ['missed_count' => $missedCount, 'missed' => $missed, 'assigned_today_count' => $assignedTodayCount, 'assigned_today' => $assignedToday,
            'pending_count' => (int) $pendingQ()->count(), 'pending' => $pending, 'agenda' => $agenda, 'today_items' => array_slice($todayItems, 0, 10)];
    }

    private function calls(int $cid, int $uid): array
    {
        $series = [];
        for ($i = 6; $i >= 0; $i--) {
            $d = today()->subDays($i);
            $r = DB::table('lead_activities')->where('company_id', $cid)->where('user_id', $uid)->where('kind', 'call')->whereDate('happened_at', $d)
                ->selectRaw("COUNT(*) calls, SUM(outcome = 'connected') connected")->first();
            $series[] = ['label' => $d->format('D'), 'calls' => (int) ($r->calls ?? 0), 'connected' => (int) ($r->connected ?? 0)];
        }
        return ['series' => $series, 'week_total' => array_sum(array_column($series, 'calls')), 'week_connected' => array_sum(array_column($series, 'connected'))];
    }
}
