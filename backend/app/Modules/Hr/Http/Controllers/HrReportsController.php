<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HR → Reports: the reports an HR team needs to know, each a table (+ totals, + a chart) for a date range, optionally one person or department.
 *   GET /hr/reports                 → the catalog (grouped)
 *   GET /hr/reports/{key}?from&to&user_id&department
 * HR managers see everyone they may (a "my team only" manager: their team); anyone else only their own figures. Test entries are left out, like every
 * other HR figure. Columns carry a `type` (text | int | hours | money | pct | date) so the screen formats and exports them the same way.
 */
class HrReportsController extends Controller
{
    private const MAX_DAYS = 366;

    public const CATALOG = [
        ['group' => 'Attendance', 'key' => 'attendance-summary', 'title' => 'Attendance summary', 'desc' => 'Per person: days present, absent, on leave, late, working time, overtime and breaks.'],
        ['group' => 'Attendance', 'key' => 'daily-attendance', 'title' => 'Day-by-day attendance', 'desc' => 'How many were in, late, on leave and absent each day, and the average hours.'],
        ['group' => 'Attendance', 'key' => 'late-arrivals', 'title' => 'Late arrivals', 'desc' => 'Who comes in late, how often, and by how much.'],
        ['group' => 'Attendance', 'key' => 'absenteeism', 'title' => 'Absenteeism', 'desc' => 'Absent days and absence rate per person, with the dates.'],
        ['group' => 'Time', 'key' => 'overtime', 'title' => 'Overtime', 'desc' => 'Overtime hours per person: approved, waiting and rejected.'],
        ['group' => 'Time', 'key' => 'breaks', 'title' => 'Breaks', 'desc' => 'Break count and time per person, and breaks that ran over the limit.'],
        ['group' => 'Leave', 'key' => 'leave-summary', 'title' => 'Leave taken', 'desc' => 'Approved leave per person and leave type.'],
        ['group' => 'Tasks', 'key' => 'task-summary', 'title' => 'Task completion', 'desc' => 'Per person: tasks due in the period, done, still open, overdue and the completion rate, routine and one-off.'],
        ['group' => 'Tasks', 'key' => 'routine-tasks', 'title' => 'Routine tasks', 'desc' => 'Each routine task (daily reports, attendance sheet…): how many were due, done on time, late or missed.'],
        ['group' => 'Payroll', 'key' => 'payroll-summary', 'title' => 'Payroll by month', 'desc' => 'Gross, deductions, overtime, incentive and net pay per payroll run.'],
    ];

    private function canManage(): bool
    {
        $u = auth()->user();

        return $u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.manage', 'hr.attendance.view_all', 'staff.view']);
    }

    public function catalog(): JsonResponse
    {
        $manage = $this->canManage();

        return response()->json(['reports' => collect(self::CATALOG)->when(!$manage, fn ($c) => $c->reject(fn ($r) => $r['key'] === 'payroll-summary'))->values()]);
    }

    public function show(Request $request, string $key): JsonResponse
    {
        abort_unless(collect(self::CATALOG)->contains('key', $key), 404, 'Unknown report.');
        $u = auth()->user();
        $cid = (int) $u->company_id;
        $manage = $this->canManage();
        abort_if($key === 'payroll-summary' && !$manage, 403, 'Payroll reports are for HR managers.');
        $scope = $manage ? $u->hrScopeIds() : [(int) $u->id];   // null = the whole company

        $to = $request->filled('to') ? Carbon::parse($request->string('to')->toString())->startOfDay() : today();
        $from = $request->filled('from') ? Carbon::parse($request->string('from')->toString())->startOfDay() : $to->copy()->subDays(29);
        if ($from->gt($to)) { [$from, $to] = [$to, $from]; }
        if ($from->diffInDays($to) >= self::MAX_DAYS) { $from = $to->copy()->subDays(self::MAX_DAYS - 1); }

        // who the report is about
        $people = DB::table('users')->where('company_id', $cid)->where('is_active', true)
            ->when($scope !== null, fn ($q) => $q->whereIn('id', $scope))
            ->when($request->filled('user_id'), fn ($q) => $q->where('id', $request->integer('user_id')))
            ->when($request->filled('department'), fn ($q) => $q->where('department', $request->string('department')->toString()))
            ->orderBy('name')->get(['id', 'name', 'department'])->keyBy('id');
        $ids = $people->keys()->all();

        $ctx = (object) ['cid' => $cid, 'from' => $from, 'to' => $to, 'people' => $people, 'ids' => $ids];
        $out = match ($key) {
            'attendance-summary' => $this->attendanceSummary($ctx),
            'daily-attendance' => $this->dailyAttendance($ctx),
            'late-arrivals' => $this->lateArrivals($ctx),
            'absenteeism' => $this->absenteeism($ctx),
            'overtime' => $this->overtime($ctx),
            'breaks' => $this->breaks($ctx),
            'leave-summary' => $this->leaveSummary($ctx),
            'payroll-summary' => $this->payrollSummary($ctx),
            'task-summary' => $this->taskSummary($ctx),
            'routine-tasks' => $this->routineTasks($ctx),
        };

        return response()->json(['key' => $key, 'title' => collect(self::CATALOG)->firstWhere('key', $key)['title'], 'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'scope' => $manage ? 'company' : 'mine'] + $out);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function att(object $c)
    {
        return DB::table('hr_attendance')->where('company_id', $c->cid)->whereIn('user_id', $c->ids ?: [0])
            ->whereBetween('work_date', [$c->from->toDateString(), $c->to->toDateString()])
            ->when(Schema::hasColumn('hr_attendance', 'is_test'), fn ($q) => $q->where('is_test', false));
    }

    private function col(string $key, string $label, string $type = 'text'): array { return ['key' => $key, 'label' => $label, 'type' => $type]; }

    private function hours(int|float|null $min): float { return round(((float) $min) / 60, 1); }

    /** one total row: sums of the numeric columns named in $sum. */
    private function totals(array $rows, array $sum, string $label = 'Total'): array
    {
        $t = ['name' => $label];
        foreach ($sum as $k) { $t[$k] = round(array_sum(array_map(fn ($r) => (float) ($r[$k] ?? 0), $rows)), 1); }

        return $t;
    }

    // ── attendance ───────────────────────────────────────────────────────────

    private function perStaff(object $c)
    {
        return $this->att($c)->selectRaw(
            "user_id, SUM(status='present') present, SUM(status='half_day') half, SUM(status='absent') absent, SUM(status='on_leave') leave_days, SUM(status='weekly_off') off_days,
             SUM(late_minutes > 0) late_days, COALESCE(SUM(late_minutes),0) late_min, COALESCE(MAX(late_minutes),0) late_max, COALESCE(SUM(early_leave_minutes),0) early_min,
             COALESCE(SUM(worked_minutes),0) worked_min, COALESCE(SUM(overtime_minutes),0) ot_min, COALESCE(SUM(break_minutes),0) break_min, SUM(clock_in_at IS NOT NULL) in_days"
        )->groupBy('user_id')->get()->keyBy('user_id');
    }

    private function pct(float $present, float $half, float $absent): ?int
    {
        $d = $present + $half + $absent;

        return $d > 0 ? (int) round(($present + 0.5 * $half) / $d * 100) : null;
    }

    private function attendanceSummary(object $c): array
    {
        $s = $this->perStaff($c);
        $rows = $c->people->map(function ($p) use ($s) {
            $r = $s->get($p->id);

            return ['name' => $p->name, 'department' => $p->department, 'present' => (int) ($r->present ?? 0), 'half' => (int) ($r->half ?? 0), 'absent' => (int) ($r->absent ?? 0), 'leave' => (int) ($r->leave_days ?? 0),
                'late_days' => (int) ($r->late_days ?? 0), 'late_hours' => $this->hours($r->late_min ?? 0), 'worked' => $this->hours($r->worked_min ?? 0), 'overtime' => $this->hours($r->ot_min ?? 0), 'breaks' => $this->hours($r->break_min ?? 0),
                'pct' => $this->pct((float) ($r->present ?? 0), (float) ($r->half ?? 0), (float) ($r->absent ?? 0))];
        })->values()->all();

        return ['columns' => [$this->col('name', 'Staff'), $this->col('department', 'Department'), $this->col('present', 'Present', 'int'), $this->col('half', 'Half days', 'int'), $this->col('absent', 'Absent', 'int'), $this->col('leave', 'On leave', 'int'),
            $this->col('late_days', 'Late days', 'int'), $this->col('late_hours', 'Time late (h)', 'hours'), $this->col('worked', 'Working time (h)', 'hours'), $this->col('overtime', 'Overtime (h)', 'hours'), $this->col('breaks', 'Breaks (h)', 'hours'), $this->col('pct', 'Attendance %', 'pct')],
            'rows' => $rows, 'totals' => $this->totals($rows, ['present', 'half', 'absent', 'leave', 'late_days', 'late_hours', 'worked', 'overtime', 'breaks']),
            'chart' => ['x' => 'name', 'series' => [['key' => 'worked', 'label' => 'Working time (h)', 'color' => '#6366f1'], ['key' => 'overtime', 'label' => 'Overtime (h)', 'color' => '#a855f7']]]];
    }

    private function dailyAttendance(object $c): array
    {
        $rows = $this->att($c)->selectRaw("work_date d, SUM(status IN ('present','half_day')) present, SUM(late_minutes > 0) late, SUM(status='absent') absent, SUM(status='on_leave') leave_n, COALESCE(SUM(worked_minutes),0) w, SUM(worked_minutes > 0) wn")
            ->groupBy('d')->orderBy('d')->get()->map(fn ($r) => ['date' => substr((string) $r->d, 0, 10), 'present' => (int) $r->present, 'late' => (int) $r->late, 'absent' => (int) $r->absent, 'leave' => (int) $r->leave_n,
                'avg_hours' => $r->wn ? round($r->w / 60 / $r->wn, 1) : null])->all();

        return ['columns' => [$this->col('date', 'Date', 'date'), $this->col('present', 'In', 'int'), $this->col('late', 'Late', 'int'), $this->col('absent', 'Absent', 'int'), $this->col('leave', 'On leave', 'int'), $this->col('avg_hours', 'Avg hours worked', 'hours')],
            'rows' => $rows, 'totals' => $this->totals($rows, ['present', 'late', 'absent', 'leave']) + ['date' => 'Total'],
            'chart' => ['x' => 'date', 'series' => [['key' => 'present', 'label' => 'In', 'color' => '#16a34a'], ['key' => 'late', 'label' => 'Late', 'color' => '#f59e0b'], ['key' => 'absent', 'label' => 'Absent', 'color' => '#ef4444']]]];
    }

    private function lateArrivals(object $c): array
    {
        $s = $this->perStaff($c);
        $last = $this->att($c)->where('late_minutes', '>', 0)->selectRaw('user_id, MAX(work_date) d')->groupBy('user_id')->pluck('d', 'user_id');
        $rows = $c->people->map(function ($p) use ($s, $last) {
            $r = $s->get($p->id); $n = (int) ($r->late_days ?? 0);

            return ['name' => $p->name, 'department' => $p->department, 'late_days' => $n, 'late_min' => (int) ($r->late_min ?? 0), 'avg_min' => $n ? (int) round(($r->late_min ?? 0) / $n) : 0, 'worst_min' => (int) ($r->late_max ?? 0),
                'last' => isset($last[$p->id]) ? substr((string) $last[$p->id], 0, 10) : null, 'in_days' => (int) ($r->in_days ?? 0)];
        })->filter(fn ($r) => $r['late_days'] > 0)->sortByDesc('late_days')->values()->all();

        return ['columns' => [$this->col('name', 'Staff'), $this->col('department', 'Department'), $this->col('late_days', 'Late days', 'int'), $this->col('in_days', 'Days in', 'int'), $this->col('late_min', 'Total minutes late', 'int'),
            $this->col('avg_min', 'Average (min)', 'int'), $this->col('worst_min', 'Worst (min)', 'int'), $this->col('last', 'Last late', 'date')],
            'rows' => $rows, 'totals' => $this->totals($rows, ['late_days', 'in_days', 'late_min']),
            'chart' => ['x' => 'name', 'series' => [['key' => 'late_days', 'label' => 'Late days', 'color' => '#f59e0b']]]];
    }

    private function absenteeism(object $c): array
    {
        $s = $this->perStaff($c);
        $dates = $this->att($c)->where('status', 'absent')->orderBy('work_date')->get(['user_id', 'work_date'])->groupBy('user_id');
        $rows = $c->people->map(function ($p) use ($s, $dates) {
            $r = $s->get($p->id); $abs = (int) ($r->absent ?? 0); $counted = $abs + (int) ($r->present ?? 0) + (int) ($r->half ?? 0);
            $list = collect($dates->get($p->id, []))->map(fn ($x) => Carbon::parse($x->work_date)->format('d M'))->all();

            return ['name' => $p->name, 'department' => $p->department, 'absent' => $abs, 'days' => $counted, 'rate' => $counted ? (int) round($abs / $counted * 100) : null, 'leave' => (int) ($r->leave_days ?? 0),
                'dates' => implode(', ', array_slice($list, 0, 8)) . (count($list) > 8 ? ' +' . (count($list) - 8) . ' more' : '')];
        })->filter(fn ($r) => $r['absent'] > 0)->sortByDesc('absent')->values()->all();

        return ['columns' => [$this->col('name', 'Staff'), $this->col('department', 'Department'), $this->col('absent', 'Absent days', 'int'), $this->col('days', 'Working days', 'int'), $this->col('rate', 'Absence rate', 'pct'), $this->col('leave', 'Leave days', 'int'), $this->col('dates', 'Dates absent')],
            'rows' => $rows, 'totals' => $this->totals($rows, ['absent', 'days', 'leave']),
            'chart' => ['x' => 'name', 'series' => [['key' => 'absent', 'label' => 'Absent days', 'color' => '#ef4444']]]];
    }

    private function overtime(object $c): array
    {
        $by = $this->att($c)->where('overtime_minutes', '>', 0)->selectRaw("user_id, COUNT(*) days, SUM(overtime_minutes) m, SUM(CASE WHEN overtime_status='approved' THEN overtime_minutes ELSE 0 END) ap, SUM(CASE WHEN overtime_status='pending' THEN overtime_minutes ELSE 0 END) pe, SUM(CASE WHEN overtime_status='rejected' THEN overtime_minutes ELSE 0 END) rj")
            ->groupBy('user_id')->get()->keyBy('user_id');
        $rows = $c->people->map(function ($p) use ($by) {
            $r = $by->get($p->id);

            return ['name' => $p->name, 'department' => $p->department, 'days' => (int) ($r->days ?? 0), 'total' => $this->hours($r->m ?? 0), 'approved' => $this->hours($r->ap ?? 0), 'pending' => $this->hours($r->pe ?? 0), 'rejected' => $this->hours($r->rj ?? 0)];
        })->filter(fn ($r) => $r['days'] > 0)->sortByDesc('total')->values()->all();

        return ['columns' => [$this->col('name', 'Staff'), $this->col('department', 'Department'), $this->col('days', 'Days with overtime', 'int'), $this->col('total', 'Overtime (h)', 'hours'), $this->col('approved', 'Approved (h)', 'hours'), $this->col('pending', 'Waiting (h)', 'hours'), $this->col('rejected', 'Rejected (h)', 'hours')],
            'rows' => $rows, 'totals' => $this->totals($rows, ['days', 'total', 'approved', 'pending', 'rejected']),
            'chart' => ['x' => 'name', 'series' => [['key' => 'approved', 'label' => 'Approved (h)', 'color' => '#16a34a'], ['key' => 'pending', 'label' => 'Waiting (h)', 'color' => '#f59e0b'], ['key' => 'rejected', 'label' => 'Rejected (h)', 'color' => '#ef4444']]]];
    }

    private function breaks(object $c): array
    {
        $by = DB::table('hr_break_sessions as b')->where('b.company_id', $c->cid)->whereIn('b.user_id', $c->ids ?: [0])
            ->whereBetween(DB::raw('DATE(b.start_at)'), [$c->from->toDateString(), $c->to->toDateString()])
            ->selectRaw('b.user_id, COUNT(*) n, COALESCE(SUM(b.minutes),0) m, SUM(b.over_limit) over_n, COALESCE(SUM(b.over_by_minutes),0) over_m, COALESCE(MAX(b.minutes),0) longest')
            ->groupBy('b.user_id')->get()->keyBy('user_id');
        $rows = $c->people->map(function ($p) use ($by) {
            $r = $by->get($p->id); $n = (int) ($r->n ?? 0);

            return ['name' => $p->name, 'department' => $p->department, 'count' => $n, 'hours' => $this->hours($r->m ?? 0), 'avg_min' => $n ? (int) round(($r->m ?? 0) / $n) : 0, 'longest' => (int) ($r->longest ?? 0), 'over_n' => (int) ($r->over_n ?? 0), 'over_min' => (int) ($r->over_m ?? 0)];
        })->filter(fn ($r) => $r['count'] > 0)->sortByDesc('hours')->values()->all();

        return ['columns' => [$this->col('name', 'Staff'), $this->col('department', 'Department'), $this->col('count', 'Breaks', 'int'), $this->col('hours', 'Break time (h)', 'hours'), $this->col('avg_min', 'Average (min)', 'int'), $this->col('longest', 'Longest (min)', 'int'),
            $this->col('over_n', 'Over the limit', 'int'), $this->col('over_min', 'Minutes over', 'int')],
            'rows' => $rows, 'totals' => $this->totals($rows, ['count', 'hours', 'over_n', 'over_min']),
            'chart' => ['x' => 'name', 'series' => [['key' => 'hours', 'label' => 'Break time (h)', 'color' => '#0ea5e9']]]];
    }

    // ── leave / payroll ──────────────────────────────────────────────────────

    private function leaveSummary(object $c): array
    {
        $rows = DB::table('hr_leave_requests as r')->join('hr_leave_types as t', 't.id', '=', 'r.leave_type_id')->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.company_id', $c->cid)->whereIn('r.user_id', $c->ids ?: [0])->where('r.status', 'approved')
            ->whereBetween('r.start_date', [$c->from->toDateString(), $c->to->toDateString()])
            ->selectRaw('u.name, u.department, t.name type, COUNT(*) requests, COALESCE(SUM(r.days),0) days')->groupBy('u.id', 'u.name', 'u.department', 't.id', 't.name')->orderBy('u.name')->orderByDesc('days')->get()
            ->map(fn ($r) => ['name' => $r->name, 'department' => $r->department, 'type' => $r->type, 'requests' => (int) $r->requests, 'days' => (float) $r->days])->all();
        $byType = collect($rows)->groupBy('type')->map(fn ($g, $t) => ['type' => $t, 'days' => round($g->sum('days'), 1)])->values()->all();

        return ['columns' => [$this->col('name', 'Staff'), $this->col('department', 'Department'), $this->col('type', 'Leave type'), $this->col('requests', 'Requests', 'int'), $this->col('days', 'Days', 'hours')],
            'rows' => $rows, 'totals' => $this->totals($rows, ['requests', 'days']),
            'chart' => ['x' => 'type', 'data' => $byType, 'series' => [['key' => 'days', 'label' => 'Days', 'color' => '#3b82f6']]]];
    }

    // ── tasks ────────────────────────────────────────────────────────────────

    /** tasks (not follow-ups' cancelled ones) due in the period for these people */
    private function taskRows(object $c)
    {
        return DB::table('crm_tasks')->where('company_id', $c->cid)->whereIn('assigned_to', $c->ids ?: [0])->where('status', '!=', 'cancelled')
            ->whereBetween(DB::raw('DATE(due_at)'), [$c->from->toDateString(), $c->to->toDateString()]);
    }

    private function taskSummary(object $c): array
    {
        $by = $this->taskRows($c)->selectRaw("assigned_to u, COUNT(*) total, SUM(status='done') done, SUM(status='open') open_n,
            SUM(status='open' AND due_at < NOW()) overdue, SUM(template_id IS NOT NULL) routine, SUM(template_id IS NOT NULL AND status='done') routine_done,
            SUM(status='done' AND completed_at > due_at) late_done")->groupBy('u')->get()->keyBy('u');
        $rows = $c->people->map(function ($p) use ($by) {
            $r = $by->get($p->id);
            $t = (int) ($r->total ?? 0);

            return ['name' => $p->name, 'department' => $p->department, 'total' => $t, 'done' => (int) ($r->done ?? 0), 'late_done' => (int) ($r->late_done ?? 0), 'open' => (int) ($r->open_n ?? 0),
                'overdue' => (int) ($r->overdue ?? 0), 'routine' => (int) ($r->routine ?? 0), 'routine_done' => (int) ($r->routine_done ?? 0), 'pct' => $t ? (int) round(($r->done ?? 0) / $t * 100) : null];
        })->values()->all();

        return ['columns' => [$this->col('name', 'Staff'), $this->col('department', 'Department'), $this->col('total', 'Tasks', 'int'), $this->col('done', 'Done', 'int'), $this->col('late_done', 'Done late', 'int'),
            $this->col('open', 'Open', 'int'), $this->col('overdue', 'Overdue', 'int'), $this->col('routine', 'Routine tasks', 'int'), $this->col('routine_done', 'Routine done', 'int'), $this->col('pct', 'Completion %', 'pct')],
            'rows' => $rows, 'totals' => $this->totals($rows, ['total', 'done', 'late_done', 'open', 'overdue', 'routine', 'routine_done']),
            'chart' => ['x' => 'name', 'series' => [['key' => 'done', 'label' => 'Done', 'color' => '#22c55e'], ['key' => 'overdue', 'label' => 'Overdue', 'color' => '#ef4444']]]];
    }

    private function routineTasks(object $c): array
    {
        $rows = $this->taskRows($c)->whereNotNull('template_id')->selectRaw("title, MAX(category) category, COUNT(*) total, SUM(status='done') done,
            SUM(status='done' AND completed_at <= due_at) on_time, SUM(status='done' AND completed_at > due_at) late, SUM(status='open' AND due_at < NOW()) missed")
            ->groupBy('template_id', 'title')->orderBy('title')->get()->map(fn ($r) => ['name' => $r->title, 'category' => $r->category, 'total' => (int) $r->total, 'done' => (int) $r->done,
                'on_time' => (int) $r->on_time, 'late' => (int) $r->late, 'missed' => (int) $r->missed, 'pct' => $r->total ? (int) round($r->done / $r->total * 100) : null])->all();

        return ['columns' => [$this->col('name', 'Routine task'), $this->col('category', 'Category'), $this->col('total', 'Due', 'int'), $this->col('done', 'Done', 'int'), $this->col('on_time', 'On time', 'int'),
            $this->col('late', 'Late', 'int'), $this->col('missed', 'Missed', 'int'), $this->col('pct', 'Completion %', 'pct')],
            'rows' => $rows, 'totals' => $this->totals($rows, ['total', 'done', 'on_time', 'late', 'missed']),
            'chart' => ['x' => 'name', 'series' => [['key' => 'on_time', 'label' => 'On time', 'color' => '#22c55e'], ['key' => 'late', 'label' => 'Late', 'color' => '#f59e0b'], ['key' => 'missed', 'label' => 'Missed', 'color' => '#ef4444']]]];
    }

    private function payrollSummary(object $c): array
    {
        if (!Schema::hasTable('hr_payroll_runs')) { return ['columns' => [], 'rows' => [], 'totals' => null, 'chart' => null]; }
        $rows = DB::table('hr_payroll_runs as run')->join('hr_payroll_items as i', 'i.payroll_run_id', '=', 'run.id')->where('run.company_id', $c->cid)
            ->whereBetween('run.period', [$c->from->format('Y-m'), $c->to->format('Y-m')])->when($c->people->isNotEmpty(), fn ($q) => $q->whereIn('i.user_id', $c->ids))
            ->selectRaw('run.period, run.status, COUNT(i.id) staff, COALESCE(SUM(i.base_pay),0) base, COALESCE(SUM(i.overtime_pay),0) ot, COALESCE(SUM(i.incentive_pay),0) inc, COALESCE(SUM(i.allowances),0) allow, COALESCE(SUM(i.deductions),0) ded, COALESCE(SUM(i.gross_pay),0) gross, COALESCE(SUM(i.net_pay),0) net')
            ->groupBy('run.id', 'run.period', 'run.status')->orderBy('run.period')->get()
            ->map(fn ($r) => ['period' => $r->period, 'status' => $r->status, 'staff' => (int) $r->staff, 'base' => (float) $r->base, 'ot' => (float) $r->ot, 'inc' => (float) $r->inc, 'allow' => (float) $r->allow, 'ded' => (float) $r->ded, 'gross' => (float) $r->gross, 'net' => (float) $r->net])->all();

        return ['columns' => [$this->col('period', 'Month'), $this->col('status', 'Status'), $this->col('staff', 'Staff', 'int'), $this->col('base', 'Base pay', 'money'), $this->col('ot', 'Overtime pay', 'money'), $this->col('inc', 'Incentive', 'money'), $this->col('allow', 'Allowances', 'money'),
            $this->col('ded', 'Deductions', 'money'), $this->col('gross', 'Gross', 'money'), $this->col('net', 'Net pay', 'money')],
            'rows' => $rows, 'totals' => $this->totals($rows, ['base', 'ot', 'inc', 'allow', 'ded', 'gross', 'net']) + ['period' => 'Total'],
            'chart' => ['x' => 'period', 'series' => [['key' => 'gross', 'label' => 'Gross', 'color' => '#6366f1'], ['key' => 'net', 'label' => 'Net pay', 'color' => '#16a34a']]]];
    }
}
