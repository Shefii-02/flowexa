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
        ]);
    }

    private function sales(int $cid, int $uid, Carbon $ms, Carbon $me): array
    {
        $profile = HrStaffProfile::forUser($cid, $uid);
        $target = app(StaffCompensation::class)->monthlyTarget($cid, $uid, $ms->format('Y-m'), $profile);
        $q = fn () => ListingSale::where('company_id', $cid)->where('staff_id', $uid);
        $achieved = (float) $q()->whereBetween('sold_at', [$ms->toDateString(), $me->toDateString()])->sum('amount');
        $count = $q()->whereBetween('sold_at', [$ms->toDateString(), $me->toDateString()])->count();

        $series = [];
        for ($i = 5; $i >= 0; $i--) {
            $a = now()->subMonths($i)->startOfMonth(); $b = $a->copy()->endOfMonth();
            $series[] = ['label' => $a->format('M'), 'amount' => round((float) $q()->whereBetween('sold_at', [$a->toDateString(), $b->toDateString()])->sum('amount'), 2)];
        }
        // rank among active staff by this month's sales
        $totals = ListingSale::where('company_id', $cid)->whereBetween('sold_at', [$ms->toDateString(), $me->toDateString()])->selectRaw('staff_id, SUM(amount) t')->groupBy('staff_id')->pluck('t', 'staff_id');
        $ids = HrStaffProfile::where('company_id', $cid)->where('is_active', true)->pluck('user_id');
        $ranked = $ids->mapWithKeys(fn ($i) => [$i => (float) ($totals[$i] ?? 0)])->sortByDesc(fn ($t) => $t)->keys()->values();
        $pos = $ranked->search($uid);

        $inc = HrIncentive::where('company_id', $cid)->where('user_id', $uid)->whereBetween('earned_on', [$ms->toDateString(), $me->toDateString()]);
        return [
            'target' => $target, 'achieved' => round($achieved, 2), 'count' => $count, 'progress' => $target > 0 ? round(min($achieved / $target * 100, 999), 1) : null,
            'rank' => $pos === false ? null : $pos + 1, 'rank_of' => $ranked->count(), 'series' => $series,
            'incentive_month' => round((float) (clone $inc)->sum('amount'), 2),
            'recent' => $q()->orderByDesc('sold_at')->orderByDesc('id')->limit(6)->get(['id', 'item_label', 'amount', 'sold_at'])
                ->map(fn ($s) => ['id' => $s->id, 'item' => $s->item_label ?: 'Sale', 'amount' => (float) $s->amount, 'date' => $s->sold_at?->toDateString() ?? (string) $s->sold_at])->values(),
        ];
    }

    private function attendance(int $cid, int $uid, Carbon $ms, Carbon $me): array
    {
        $todayRow = HrAttendance::where('company_id', $cid)->where('user_id', $uid)->whereDate('work_date', today())->first();
        $status = 'not_clocked_in';
        if ($todayRow?->clock_in_at && !$todayRow->clock_out_at) { $status = 'clocked_in'; }
        elseif ($todayRow?->clock_out_at) { $status = 'clocked_out'; }
        $rows = HrAttendance::where('company_id', $cid)->where('user_id', $uid)->whereBetween('work_date', [$ms->toDateString(), $me->toDateString()])->get();
        $last14 = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = today()->subDays($i); $r = $rows->first(fn ($x) => $x->work_date->isSameDay($d)) ?? HrAttendance::where('company_id', $cid)->where('user_id', $uid)->whereDate('work_date', $d)->first();
            $last14[] = ['label' => $d->format('d'), 'hours' => $r ? round($this->att->workedMinutesFor($r) / 60, 1) : 0, 'late' => (bool) ($r && $r->late_minutes > 0)];
        }
        return [
            'status' => $status, 'clock_in_at' => $todayRow?->clock_in_at?->toIso8601String(), 'worked_minutes_today' => $todayRow ? $this->att->workedMinutesFor($todayRow) : 0,
            'present' => $rows->where('status', 'present')->count(), 'late' => $rows->where('late_minutes', '>', 0)->count(), 'leave' => $rows->whereIn('status', ['on_leave', 'half_day'])->count(),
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
        $won = $mine()->whereBetween('enrolled_at', [$ms, $me])->count();
        $series = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = today()->subDays($i);
            $series[] = ['label' => $d->format('d M'), 'leads' => $mine()->whereDate('assigned_at', $d)->count()];
        }
        return [
            'open' => $mine()->whereNotIn('stage', $closed)->count(), 'new_today' => $mine()->whereDate('assigned_at', today())->count(), 'untouched' => $mine()->where('stage', 'new')->count(),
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
