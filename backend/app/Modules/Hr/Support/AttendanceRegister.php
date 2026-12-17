<?php

namespace App\Modules\Hr\Support;

use App\Models\CompanyHoliday;
use App\Models\User;
use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrLeaveRequest;
use Illuminate\Support\Carbon;

/**
 * The monthly attendance register (muster roll): one row per staff member, one cell per day.
 *   P present · A absent · HD half day · L approved leave · WO weekly off · H holiday · — not joined yet / not over yet
 */
class AttendanceRegister
{
    public const LEGEND = ['P' => 'Present', 'A' => 'Absent', 'HD' => 'Half day', 'L' => 'Leave', 'WO' => 'Weekly off', 'H' => 'Holiday', '—' => 'Not applicable'];

    public function __construct(private readonly AttendanceService $svc) {}

    /** @return array{month:string, days:array<int,array{date:string,day:int,dow:string}>, holidays:array<string,string>, rows:array<int,array<string,mixed>>} */
    public function build(int $companyId, string $month, ?int $onlyUserId = null): array
    {
        $first = Carbon::createFromFormat('!Y-m', $month)->startOfMonth();
        $last = $first->copy()->endOfMonth()->startOfDay();
        $days = []; for ($d = $first->copy(); $d->lte($last); $d->addDay()) { $days[] = ['date' => $d->toDateString(), 'day' => (int) $d->day, 'dow' => $d->format('D')]; }
        $holidays = CompanyHoliday::where('company_id', $companyId)->whereBetween('date', [$first->toDateString(), $last->toDateString()])->get()
            ->mapWithKeys(fn ($h) => [$h->date->toDateString() => $h->name])->all();

        $people = User::where('company_id', $companyId)->where('is_active', true)->when($onlyUserId, fn ($q) => $q->whereKey($onlyUserId))->orderBy('name')->get(['id', 'name', 'department', 'joined_on', 'created_at']);
        $att = HrAttendance::where('company_id', $companyId)->whereBetween('work_date', [$first->toDateString(), $last->toDateString()])->whereIn('user_id', $people->pluck('id'))
            ->get(['user_id', 'work_date', 'status', 'clock_in_at', 'late_minutes'])->groupBy('user_id');
        $leaves = HrLeaveRequest::where('company_id', $companyId)->where('status', 'approved')->whereIn('user_id', $people->pluck('id'))
            ->whereDate('start_date', '<=', $last)->whereDate('end_date', '>=', $first)->get()->groupBy('user_id');

        $rows = [];
        foreach ($people as $p) {
            $profile = $this->svc->profileFor($companyId, (int) $p->id);
            $joined = ($p->joined_on ?? $p->created_at)?->copy()->startOfDay();
            $byDate = ($att[$p->id] ?? collect())->keyBy(fn ($r) => $r->work_date->toDateString());
            $leaveDates = [];
            foreach ($leaves[$p->id] ?? [] as $lv) { for ($d = $lv->start_date->copy(); $d->lte($lv->end_date); $d->addDay()) { $leaveDates[$d->toDateString()] = $lv->half_day ? 'HD' : 'L'; } }
            $cells = []; $t = ['P' => 0, 'A' => 0, 'HD' => 0, 'L' => 0, 'WO' => 0, 'H' => 0]; $late = 0;
            foreach ($days as $dd) {
                $k = $dd['date']; $d = Carbon::parse($k);
                $row = $byDate->get($k);
                if ($joined && $d->lt($joined)) { $cells[$k] = '—'; continue; }
                if (isset($leaveDates[$k]) && !isset($holidays[$k]) && $this->svc->isWorkingDay($profile, $d)) { $c = $leaveDates[$k]; }   // approved leave decides the day, even with a clock-in: payroll and the Leave Calendar count it the same way
                elseif ($row && $row->clock_in_at && in_array($row->status, ['present', 'half_day'], true)) { $c = $row->status === 'half_day' ? 'HD' : 'P'; if ($row->late_minutes > 0) { $late++; } }
                elseif ($row && $row->status === 'half_day') { $c = 'HD'; }
                elseif (isset($leaveDates[$k]) || ($row && $row->status === 'on_leave')) { $c = $leaveDates[$k] ?? 'L'; }
                elseif ($row && $row->clock_in_at) { $c = 'P'; }
                elseif (isset($holidays[$k])) { $c = 'H'; }
                elseif (!$this->svc->isWorkingDay($profile, $d) || ($row && $row->status === 'weekly_off')) { $c = 'WO'; }
                elseif ($row && $row->status === 'absent') { $c = 'A'; }
                elseif ($d->gte(today())) { $c = '—'; }   // a day with no record is "absent" only once it is over
                else { $c = 'A'; }
                $cells[$k] = $c; if (isset($t[$c])) { $t[$c]++; }
            }
            $rows[] = ['user_id' => (int) $p->id, 'name' => $p->name, 'department' => $p->department, 'cells' => $cells, 'totals' => $t + ['late' => $late]];
        }
        return ['month' => $month, 'days' => $days, 'holidays' => $holidays, 'legend' => self::LEGEND, 'rows' => $rows];
    }
}
