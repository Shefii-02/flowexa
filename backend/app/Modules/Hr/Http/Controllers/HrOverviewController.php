<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Analytics\Http\Controllers\TeamMembersController;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Models\HrStaffProfile;
use App\Modules\Hr\Support\AttendanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GET /hr/overview?range=today|week|month — the HR Home in one call: today's attendance strip, what needs action, a 30-day trend, the live board,
 * leave, the payroll cycle, latecomers, headcount and reminders. HR managers see the whole company; anyone else only their own row.
 * Each block runs on its own — a missing table leaves that block empty, never a 500. "Absent" is only said after the shift's end plus grace.
 */
class HrOverviewController extends Controller
{
    /**
     * SQL: "an approved leave covers this attendance row's day". Approved leave decides the day (as payroll and the Leave Calendar do), so a clock-in on
     * such a day is not "present" and not "late". (Weekends / holidays inside a leave rarely carry a clock-in, so they are not told apart here.)
     */
    private const ON_APPROVED_LEAVE = "EXISTS (SELECT 1 FROM hr_leave_requests lr WHERE lr.user_id = hr_attendance.user_id AND lr.company_id = hr_attendance.company_id AND lr.status = 'approved' AND hr_attendance.work_date BETWEEN lr.start_date AND lr.end_date)";

    public function __construct(private readonly AttendanceService $svc) {}

    private function safe(callable $f, mixed $fallback = null): mixed
    {
        try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; }
    }

    private function has(string $table, ?string $col = null): bool
    {
        try { return Schema::hasTable($table) && (!$col || Schema::hasColumn($table, $col)); } catch (\Throwable) { return false; }
    }

    /** The next date salaries are paid, from HR settings → payday (a day of the month; 31 means the month's last day). Null until a payday is set. */
    private function nextPayday(?object $settings): ?array
    {
        $dom = (int) ($settings->payday_dom ?? 0);
        if ($dom < 1) { return null; }
        $on = fn (Carbon $m) => $m->copy()->startOfMonth()->day(min($dom, $m->daysInMonth));
        $d = $on(today());
        if ($d->lt(today())) { $d = $on(today()->addMonthNoOverflow()); }
        return ['date' => $d->toDateString(), 'days' => (int) today()->diffInDays($d)];
    }

    /** Generate (1) → Review (2) → Approve (3, every pay line approved) → Release (4). A run with no approved lines is still at Generate / Review. */
    private function payrollStep(object $run): int
    {
        if ($run->status === 'released') { return 4; }
        $q = fn () => DB::table('hr_payroll_items')->where('payroll_run_id', $run->id);
        $total = (int) $this->safe(fn () => $q()->count(), 0);
        if ($total === 0) { return 0; }
        $approved = (int) $this->safe(fn () => $q()->where('status', 'approved')->count(), 0);
        if ($approved === $total) { return 3; }
        return ($approved > 0 || !empty($run->reviewed_at)) ? 2 : 1;
    }

    public function show(Request $request): JsonResponse
    {
        $u = auth()->user()->loadMissing('role');
        $cid = (int) $u->company_id;
        $team = TeamMembersController::canSeeTeam($u);
        $range = in_array($request->query('range'), ['today', 'week', 'month'], true) ? $request->query('range') : 'today';
        $dept = (string) $request->query('department', '');
        $loc = (string) $request->query('location', '');
        $now = now(); $today = Carbon::today();
        $from = ['today' => $today->copy(), 'week' => $today->copy()->startOfWeek(), 'month' => $today->copy()->startOfMonth()][$range];

        $hasDept = $this->has('users', 'department');
        // the owner is the account holder, not an employee — left out of headcount, attendance and every HR list
        $ownerRoleIds = $this->safe(fn () => DB::table('roles')->where('company_id', $cid)->where('name', 'owner')->pluck('id')->all(), []);
        $people = DB::table('users')->where('company_id', $cid)->where('is_active', true)
            ->when($ownerRoleIds, fn ($q) => $q->where(fn ($w) => $w->whereNull('role_id')->orWhereNotIn('role_id', $ownerRoleIds)))
            ->when(!$team, fn ($q) => $q->where('id', $u->id))
            ->when($team && $u->hrScopeIds() !== null, fn ($q) => $q->whereIn('id', $u->hrScopeIds()))
            ->when($dept !== '' && $hasDept, fn ($q) => $q->where('department', $dept))
            ->get(array_merge(['id', 'name', 'created_at'], $hasDept ? ['department'] : [], $this->has('users', 'joined_on') ? ['joined_on'] : []));
        $hasLoc = $this->has('hr_staff_profiles', 'work_location');
        $locations = $hasLoc ? $this->safe(fn () => DB::table('hr_staff_profiles')->where('company_id', $cid)->whereNotNull('work_location')->where('work_location', '!=', '')->distinct()->orderBy('work_location')->pluck('work_location')->all(), []) : [];
        if ($loc !== '' && $hasLoc) {
            $inLoc = $this->safe(fn () => DB::table('hr_staff_profiles')->where('company_id', $cid)->where('work_location', $loc)->pluck('user_id')->all(), []);
            $people = $people->filter(fn ($p) => in_array($p->id, $inLoc, true))->values();
        }
        $ids = $people->pluck('id')->all();

        $settings = $this->safe(fn () => HrSetting::forCompany($cid), null);
        $att = $this->has('hr_attendance') ? DB::table('hr_attendance')->where('hr_attendance.company_id', $cid)->whereIn('hr_attendance.user_id', $ids ?: [0])   // table-qualified: the latecomers query joins users, which also has company_id
            ->when($this->has('hr_attendance', 'is_test'), fn ($q) => $q->where('hr_attendance.is_test', false)) : null;   // entries marked as tests count nowhere — chart, table and strip use the same rows
        $leaveToday = $this->has('hr_leave_requests') ? $this->safe(fn () => DB::table('hr_leave_requests')->where('company_id', $cid)->where('status', 'approved')
            ->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)->pluck('user_id')->all(), []) : [];
        $todayRows = $att ? $this->safe(fn () => (clone $att)->whereDate('work_date', $today)->get()->keyBy('user_id'), collect()) : collect();
        $onBreak = ($this->has('hr_break_sessions') && $todayRows->isNotEmpty()) ? $this->safe(fn () => DB::table('hr_break_sessions')->whereIn('attendance_id', $todayRows->pluck('id'))->whereNull('end_at')->pluck('attendance_id')->all(), []) : [];

        // ── today strip + live board ──
        $strip = ['headcount' => $people->count(), 'present' => 0, 'late' => 0, 'on_leave' => 0, 'absent' => 0, 'not_in' => 0, 'wfh' => 0];
        $board = [];
        foreach ($people as $p) {
            $row = $todayRows[$p->id] ?? null;
            $profile = $this->safe(fn () => HrStaffProfile::forUser($cid, (int) $p->id), null);
            $sched = $profile && $settings ? $this->safe(fn () => $this->svc->schedule($settings, $profile, $now->copy()), null) : null;
            $off = $profile && in_array((int) $now->dayOfWeek, array_map('intval', (array) ($profile->weekly_off ?? [])), true);
            $status = 'not_in';
            if (in_array($p->id, $leaveToday, true)) { $status = 'on_leave'; }
            elseif ($row && $row->clock_in_at && !$row->clock_out_at && in_array($row->id, $onBreak, true)) { $status = 'on_break'; }
            elseif ($row && $row->clock_in_at) { $status = ((int) $row->late_minutes > 0) ? 'late' : 'present'; }
            elseif ($off) { $status = 'weekly_off'; }
            elseif ($sched && $now->gt($sched['end']->copy()->addMinutes((int) ($settings->grace_minutes ?? 0)))) { $status = 'absent'; }   // only once the shift (and grace) is over
            if (in_array($status, ['late', 'present', 'on_break'], true)) { $strip['present']++; }
            if ($status === 'late') { $strip['late']++; }
            if ($status === 'on_leave') { $strip['on_leave']++; }
            if ($status === 'absent') { $strip['absent']++; }
            if ($status === 'not_in') { $strip['not_in']++; }
            if ($row && ($row->work_mode ?? null) === 'wfh') { $strip['wfh']++; }
            $board[] = ['id' => $p->id, 'name' => $p->name, 'shift' => $sched ? $sched['start']->format('H:i') . '–' . $sched['end']->format('H:i') : null,
                'clock_in' => $row?->clock_in_at ? Carbon::parse($row->clock_in_at)->format('H:i') : null, 'status' => $status, 'late_minutes' => (int) ($row->late_minutes ?? 0),
                'wfh' => ($row->work_mode ?? null) === 'wfh'];
        }
        $rank = ['absent' => 0, 'late' => 1, 'not_in' => 2, 'on_break' => 3, 'on_leave' => 4, 'present' => 5, 'weekly_off' => 6];
        usort($board, fn ($a, $b) => [$rank[$a['status']] ?? 9, $a['name']] <=> [$rank[$b['status']] ?? 9, $b['name']]);

        $monthStart = $today->copy()->startOfMonth();
        $strip['joiners_month'] = $people->filter(fn ($p) => Carbon::parse($p->created_at)->gte($monthStart))->count();
        $strip['present_pct'] = $strip['headcount'] ? round($strip['present'] / $strip['headcount'] * 100) : null;

        // ── needs action ──
        $needs = [
            'leave_pending' => $this->has('hr_leave_requests') ? (int) $this->safe(fn () => DB::table('hr_leave_requests')->where('company_id', $cid)->where('status', 'pending')->count(), 0) : 0,
            'corrections' => $this->has('hr_regularizations') ? (int) $this->safe(fn () => DB::table('hr_regularizations')->where('company_id', $cid)->where('status', 'pending')->count(), 0) : 0,
            'overtime' => $att ? (int) $this->safe(fn () => DB::table('hr_attendance')->where('company_id', $cid)->where('overtime_status', 'pending')->count(), 0) : 0,
            'missed_clock_outs' => $att ? (int) $this->safe(fn () => DB::table('hr_attendance')->where('company_id', $cid)->whereNotNull('clock_in_at')->whereNull('clock_out_at')->whereDate('work_date', '<', $today)->count(), 0) : 0,
            'expenses' => $this->has('hr_expense_claims') ? (int) $this->safe(fn () => DB::table('hr_expense_claims')->where('company_id', $cid)->where('status', 'pending')->count(), 0) : 0,
        ];
        $run = $this->has('hr_payroll_runs') ? $this->safe(fn () => DB::table('hr_payroll_runs')->where('company_id', $cid)->orderByDesc('period')->first(), null) : null;
        $prevRun = $run ? $this->safe(fn () => DB::table('hr_payroll_runs')->where('company_id', $cid)->where('period', '<', $run->period)->orderByDesc('period')->first(), null) : null;
        $net = fn ($r) => $r ? (float) (json_decode($r->totals ?? '{}', true)['net'] ?? json_decode($r->totals ?? '{}', true)['net_pay'] ?? json_decode($r->totals ?? '{}', true)['total_net'] ?? 0) : null;
        $payroll = $run ? ['period' => $run->period, 'status' => $run->status, 'net' => $net($run), 'prev_net' => $net($prevRun), 'step' => $this->payrollStep($run)] : null;
        $needs['payroll_draft'] = ($run && $run->status === 'draft') ? ['period' => $run->period, 'net' => $net($run)] : null;

        // ── 30-day trend: present / late / leave / absent per day + average hours ──
        $trend = [];
        if ($att) {
            $rows = $this->safe(fn () => (clone $att)->whereDate('work_date', '>=', $today->copy()->subDays(29))->selectRaw("work_date d, SUM(status='present' AND late_minutes = 0 AND NOT " . self::ON_APPROVED_LEAVE . ") present, SUM(status='present' AND late_minutes > 0 AND NOT " . self::ON_APPROVED_LEAVE . ") late, SUM(status='on_leave' OR (status IN ('present','absent') AND " . self::ON_APPROVED_LEAVE . ")) leave_n, SUM((status='absent' AND NOT " . self::ON_APPROVED_LEAVE . ") OR status='half_day') absent, AVG(NULLIF(worked_minutes,0)) avg_m")
                ->groupBy('d')->get()->keyBy(fn ($r) => Carbon::parse($r->d)->toDateString()), collect());
            for ($i = 29; $i >= 0; $i--) {
                $d = $today->copy()->subDays($i)->toDateString(); $r = $rows[$d] ?? null;
                $trend[] = ['date' => $d, 'present' => (int) ($r->present ?? 0), 'late' => (int) ($r->late ?? 0), 'leave' => (int) ($r->leave_n ?? 0), 'absent' => (int) ($r->absent ?? 0), 'avg_hours' => $r && $r->avg_m ? round($r->avg_m / 60, 1) : null];
            }
        }

        // ── leave: who's off this week, type split ──
        $leaveWeek = $this->has('hr_leave_requests') ? $this->safe(fn () => DB::table('hr_leave_requests as l')->join('users as u', 'u.id', '=', 'l.user_id')->join('hr_leave_types as t', 't.id', '=', 'l.leave_type_id')
            ->where('l.company_id', $cid)->where('l.status', 'approved')->whereIn('l.user_id', $ids ?: [0])->whereDate('l.end_date', '>=', $today->copy()->startOfWeek())->whereDate('l.start_date', '<=', $today->copy()->endOfWeek())
            ->get(['u.name', 't.name as type', 'l.start_date', 'l.end_date'])->map(fn ($r) => ['name' => $r->name, 'type' => $r->type, 'from' => Carbon::parse($r->start_date)->toDateString(), 'to' => Carbon::parse($r->end_date)->toDateString()])->all(), []) : [];
        $leaveSplit = $this->has('hr_leave_requests') ? $this->safe(fn () => DB::table('hr_leave_requests as l')->join('hr_leave_types as t', 't.id', '=', 'l.leave_type_id')->where('l.company_id', $cid)->where('l.status', 'approved')
            ->whereIn('l.user_id', $ids ?: [0])->whereDate('l.start_date', '>=', $from)->selectRaw('t.name n, SUM(l.days) d')->groupBy('t.name')->orderByDesc('d')->get()->map(fn ($r) => ['name' => $r->n, 'days' => (float) $r->d])->all(), []) : [];

        // ── latecomers this month (admin test corrections ignored) ──
        $late = $att ? $this->safe(fn () => (clone $att)->join('users as u', 'u.id', '=', 'hr_attendance.user_id')->whereDate('work_date', '>=', $monthStart)->where('late_minutes', '>', 0)->where('hr_attendance.status', 'present')->whereRaw('NOT ' . self::ON_APPROVED_LEAVE)
            ->selectRaw('u.name n, COUNT(*) days, ROUND(AVG(late_minutes)) avg_m')->groupBy('u.id', 'u.name')->orderByDesc('days')->limit(6)->get()->map(fn ($r) => ['name' => $r->n, 'days' => (int) $r->days, 'avg_minutes' => (int) $r->avg_m])->all(), []) : [];

        // ── headcount mix + reminders ──
        $mix = $hasDept ? $people->groupBy(fn ($p) => $p->department ?: 'Unassigned')->map(fn ($g, $k) => ['name' => $k, 'count' => $g->count()])->values()->sortByDesc('count')->values()->all() : [];
        $departments = $hasDept ? DB::table('users')->where('company_id', $cid)->where('is_active', true)->whereNotNull('department')->distinct()->pluck('department')->all() : [];
        $joined = fn ($p) => Carbon::parse($p->joined_on ?? $p->created_at);
        $anniv = $people->filter(fn ($p) => $joined($p)->year < $today->year && $joined($p)->copy()->year($today->year)->between($today, $today->copy()->addDays(14)))
            ->map(fn ($p) => ['name' => $p->name, 'on' => $joined($p)->format('d M'), 'years' => $today->year - $joined($p)->year])->values()->all();

        // ── people with no birth date / joining date on file (nothing can be celebrated without them) ──
        $withDob = $this->has('staff_personal_details', 'dob') ? $this->safe(fn () => DB::table('staff_personal_details')->whereIn('user_id', $ids ?: [0])->whereNotNull('dob')->pluck('user_id')->all(), []) : [];
        $missing = ['dob' => $this->has('staff_personal_details', 'dob') ? $people->filter(fn ($p) => !in_array($p->id, $withDob, true))->count() : 0,
            'joined' => $this->has('users', 'joined_on') ? $people->filter(fn ($p) => empty($p->joined_on))->count() : 0];

        // ── reminders: birthdays, probation endings, documents expiring (next 30 days) ──
        $horizon = $today->copy()->addDays(30);
        $birthdays = $this->has('staff_personal_details', 'dob') ? $this->safe(fn () => DB::table('staff_personal_details as d')->join('users as u', 'u.id', '=', 'd.user_id')->whereIn('d.user_id', $ids ?: [0])->whereNotNull('d.dob')->get(['u.name', 'd.dob'])
            ->map(fn ($r) => ['name' => $r->name, 'date' => Carbon::parse($r->dob)->year($today->year)])->filter(fn ($r) => $r['date']->between($today, $today->copy()->addDays(14)))
            ->sortBy('date')->map(fn ($r) => ['name' => $r['name'], 'on' => $r['date']->format('d M')])->values()->all(), []) : [];
        $probMonths = (int) ($settings->probation_months ?? 0);
        $probation = $this->has('hr_staff_profiles', 'probation_ends_on') ? $this->safe(fn () => DB::table('hr_staff_profiles as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('p.company_id', $cid)->whereIn('p.user_id', $ids ?: [0])
            ->whereBetween('p.probation_ends_on', [$today->toDateString(), $horizon->toDateString()])->orderBy('p.probation_ends_on')->get(['u.name', 'p.probation_ends_on'])
            ->map(fn ($r) => ['name' => $r->name, 'on' => Carbon::parse($r->probation_ends_on)->format('d M')])->all(), []) : [];
        if ($probMonths > 0) {   // people with no date of their own: joining date + the company's default probation
            $own = $this->safe(fn () => DB::table('hr_staff_profiles')->where('company_id', $cid)->whereNotNull('probation_ends_on')->pluck('user_id')->all(), []);
            foreach ($people as $p) {
                if (in_array($p->id, $own, true) || empty($p->joined_on)) { continue; }
                $end = Carbon::parse($p->joined_on)->addMonthsNoOverflow($probMonths);
                if ($end->between($today, $horizon)) { $probation[] = ['name' => $p->name, 'on' => $end->format('d M')]; }
            }
        }
        $docs = $this->has('hr_staff_documents') ? $this->safe(fn () => DB::table('hr_staff_documents as d')->join('users as u', 'u.id', '=', 'd.user_id')->where('d.company_id', $cid)->whereIn('d.user_id', $ids ?: [0])
            ->whereBetween('d.expires_on', [$today->toDateString(), $horizon->toDateString()])->orderBy('d.expires_on')->get(['u.name', 'd.title', 'd.expires_on'])
            ->map(fn ($r) => ['name' => $r->name, 'title' => $r->title, 'on' => Carbon::parse($r->expires_on)->format('d M')])->all(), []) : [];

        // ── deactivated people per month (last 6) — the closest thing to attrition the data holds ──
        $attrition = $this->safe(function () use ($cid, $today) {
            $rows = DB::table('users')->where('company_id', $cid)->where('is_active', false)->where('updated_at', '>=', $today->copy()->subMonths(5)->startOfMonth())
                ->selectRaw("DATE_FORMAT(updated_at, '%Y-%m') m, COUNT(*) n")->groupBy('m')->pluck('n', 'm')->all();
            return collect(range(5, 0))->map(fn ($i) => $today->copy()->subMonths($i))->map(fn ($d) => ['month' => $d->format('M'), 'count' => (int) ($rows[$d->format('Y-m')] ?? 0)])->all();
        }, []);

        return response()->json(['range' => $range, 'scope' => $team ? 'company' : 'mine', 'departments' => $departments, 'locations' => $locations, 'next_payday' => $this->nextPayday($settings), 'strip' => $strip, 'needs' => $needs, 'trend' => $trend, 'board' => $board,
            'leave_week' => $leaveWeek, 'leave_split' => $leaveSplit, 'payroll' => $payroll, 'latecomers' => $late, 'headcount_mix' => $mix, 'anniversaries' => $anniv, 'birthdays' => $birthdays, 'probation' => $probation, 'documents_expiring' => $docs, 'attrition' => $attrition, 'missing_dates' => $missing]);
    }
}
