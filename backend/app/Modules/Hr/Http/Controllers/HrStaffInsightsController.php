<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GET /hr/staff-insights?from=&to=&user_id= — the HR dashboard's "staff-wise" block: one row per person (attendance, late, overtime, hours, leave)
 * for the chosen dates, the team's day-by-day trend and status split, and — with user_id — that one person's own charts.
 * HR managers see everyone they are allowed to (a "my team only" manager sees their team); anyone else sees only themselves.
 * Entries marked as test are left out, like every other HR figure. A missing table leaves that block empty, never a 500.
 */
class HrStaffInsightsController extends Controller
{
    private const MAX_DAYS = 366;

    private function canManage(): bool
    {
        $u = auth()->user();

        return $u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.manage', 'hr.attendance.view_all', 'staff.view']);
    }

    private function safe(callable $f, mixed $fallback): mixed
    {
        try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; }
    }

    public function show(Request $request): JsonResponse
    {
        $u = auth()->user();
        $cid = (int) $u->company_id;
        $manage = $this->canManage();
        $scope = $manage ? $u->hrScopeIds() : [(int) $u->id];   // null = the whole company

        $to = $request->filled('to') ? Carbon::parse($request->string('to')->toString())->startOfDay() : today();
        $from = $request->filled('from') ? Carbon::parse($request->string('from')->toString())->startOfDay() : $to->copy()->subDays(29);
        if ($from->gt($to)) { [$from, $to] = [$to, $from]; }
        if ($from->diffInDays($to) >= self::MAX_DAYS) { $from = $to->copy()->subDays(self::MAX_DAYS - 1); }

        $att = fn () => DB::table('hr_attendance')->where('company_id', $cid)
            ->when($scope !== null, fn ($q) => $q->whereIn('user_id', $scope))
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->when(Schema::hasColumn('hr_attendance', 'is_test'), fn ($q) => $q->where('is_test', false));

        $people = DB::table('users')->where('company_id', $cid)->where('is_active', true)
            ->when($scope !== null, fn ($q) => $q->whereIn('id', $scope))->orderBy('name')->get(['id', 'name', 'department'])->keyBy('id');

        // one row per person: what their days looked like
        $sums = $this->safe(fn () => $att()->selectRaw(
            "user_id, SUM(status='present') present, SUM(status='half_day') half, SUM(status='absent') absent, SUM(status='on_leave') leave_days,
             SUM(late_minutes > 0) late_days, COALESCE(SUM(late_minutes),0) late_min, COALESCE(SUM(overtime_minutes),0) ot_min, COALESCE(SUM(worked_minutes),0) worked_min,
             SUM(clock_in_at IS NOT NULL) in_days"
        )->groupBy('user_id')->get()->keyBy('user_id'), collect());

        // a small daily series per person for the sparkline in the table (worked hours)
        $spark = $this->safe(fn () => $att()->selectRaw('user_id, work_date d, COALESCE(SUM(worked_minutes),0) m')->groupBy('user_id', 'd')->orderBy('d')->get()->groupBy('user_id'), collect());

        $team = $people->map(function ($p) use ($sums, $spark) {
            $s = $sums->get($p->id);
            $present = (int) ($s->present ?? 0); $half = (int) ($s->half ?? 0); $absent = (int) ($s->absent ?? 0);
            $counted = $present + $half + $absent;   // leave, weekly offs and holidays are not "working days they should have been in"
            $inDays = (int) ($s->in_days ?? 0);

            return [
                'id' => (int) $p->id, 'name' => $p->name, 'department' => $p->department,
                'present' => $present, 'half_day' => $half, 'absent' => $absent, 'leave' => (int) ($s->leave_days ?? 0),
                'late_days' => (int) ($s->late_days ?? 0), 'late_minutes' => (int) ($s->late_min ?? 0), 'overtime_minutes' => (int) ($s->ot_min ?? 0),
                'worked_minutes' => (int) ($s->worked_min ?? 0), 'avg_hours' => $inDays > 0 ? round(((int) $s->worked_min) / 60 / $inDays, 1) : null,
                'attendance_pct' => $counted > 0 ? (int) round(($present + 0.5 * $half) / $counted * 100) : null,
                'spark' => collect($spark->get($p->id, []))->take(-30)->map(fn ($r) => round($r->m / 60, 1))->values()->all(),
            ];
        })->values();

        // team trend + status split (for the scope shown)
        $days = $this->safe(fn () => $att()->selectRaw("work_date d, SUM(status IN ('present','half_day')) present, SUM(late_minutes > 0) late, SUM(status='absent') absent, SUM(status='on_leave') leave_n")
            ->groupBy('d')->orderBy('d')->get()->map(fn ($r) => ['date' => (string) $r->d, 'present' => (int) $r->present, 'late' => (int) $r->late, 'absent' => (int) $r->absent, 'leave' => (int) $r->leave_n])->all(), []);
        $split = [
            ['name' => 'Present', 'value' => (int) $team->sum('present'), 'color' => '#16a34a'],
            ['name' => 'Half day', 'value' => (int) $team->sum('half_day'), 'color' => '#84cc16'],
            ['name' => 'On leave', 'value' => (int) $team->sum('leave'), 'color' => '#3b82f6'],
            ['name' => 'Absent', 'value' => (int) $team->sum('absent'), 'color' => '#ef4444'],
        ];

        // leave taken by type (approved, starting in the period)
        $leaveByType = $this->safe(fn () => DB::table('hr_leave_requests as r')->join('hr_leave_types as t', 't.id', '=', 'r.leave_type_id')
            ->where('r.company_id', $cid)->where('r.status', 'approved')->whereBetween('r.start_date', [$from->toDateString(), $to->toDateString()])
            ->when($scope !== null, fn ($q) => $q->whereIn('r.user_id', $scope))
            ->when($request->filled('user_id'), fn ($q) => $q->where('r.user_id', $request->integer('user_id')))
            ->selectRaw('t.name, SUM(r.days) days')->groupBy('t.id', 't.name')->orderByDesc('days')->get()->map(fn ($r) => ['name' => $r->name, 'days' => (float) $r->days])->all(), []);

        // one person's own day-by-day
        $detail = null;
        if ($request->filled('user_id') && $people->has($request->integer('user_id'))) {
            $uid = $request->integer('user_id');
            $rows = $this->safe(fn () => $att()->where('user_id', $uid)->orderBy('work_date')->get(['work_date', 'status', 'clock_in_at', 'clock_out_at', 'late_minutes', 'overtime_minutes', 'worked_minutes']), collect());
            $detail = [
                'person' => $team->firstWhere('id', $uid),
                'daily' => $rows->map(fn ($r) => [
                    'date' => substr((string) $r->work_date, 0, 10), 'status' => $r->status, 'hours' => round(((int) $r->worked_minutes) / 60, 1),
                    'late' => (int) $r->late_minutes, 'overtime' => (int) $r->overtime_minutes,
                    'clock_in' => $r->clock_in_at ? Carbon::parse($r->clock_in_at)->format('H:i') : null, 'clock_out' => $r->clock_out_at ? Carbon::parse($r->clock_out_at)->format('H:i') : null,
                ])->values()->all(),
                'leave_by_type' => $leaveByType,
            ];
        }

        return response()->json([
            'scope' => $manage ? 'company' : 'mine', 'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'team' => $team, 'days' => $days, 'split' => $split, 'leave_by_type' => $request->filled('user_id') ? [] : $leaveByType, 'detail' => $detail,
        ]);
    }
}
