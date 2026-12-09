<?php

namespace App\Modules\Hr\Support;

use App\Models\CrmTask;
use App\Models\DailyReport;
use App\Models\Lead;
use App\Models\ListingSale;
use App\Models\User;
use App\Modules\Hr\Models\HrAttendance;
use App\Services\StaffPush;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** End-of-day report: the day's numbers for one person, saving the report, and telling the people they report to. */
class DailyReportService
{
    public function __construct(private readonly AttendanceService $att) {}

    /** @return array<string,int|float> */
    public function stats(int $cid, int $uid, Carbon $day): array
    {
        $acts = fn () => DB::table('lead_activities')->where('company_id', $cid)->where('user_id', $uid)->whereDate('happened_at', $day);
        $mine = fn () => Lead::where('company_id', $cid)->where('assigned_to', $uid);
        $row = HrAttendance::where('company_id', $cid)->where('user_id', $uid)->whereDate('work_date', $day)->first();
        return [
            'calls' => (int) $acts()->where('kind', 'call')->count(),
            'connected' => (int) $acts()->where('kind', 'call')->where('outcome', 'connected')->count(),
            'other_contacts' => (int) $acts()->whereNotIn('kind', ['call', 'note'])->count(),
            'leads_touched' => (int) $acts()->distinct()->count('lead_id'),
            'followups_done' => (int) CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('type', 'followup')->where('status', 'done')->whereDate('completed_at', $day)->count(),
            'followups_pending' => (int) CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('type', 'followup')->where('status', 'open')->where('due_at', '<=', $day->copy()->endOfDay())->count(),
            'tasks_done' => (int) CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('type', '!=', 'followup')->where('status', 'done')->whereDate('completed_at', $day)->count(),
            'new_leads' => (int) $mine()->whereDate('assigned_at', $day)->count(),
            'conversions' => (int) $mine()->whereDate('enrolled_at', $day)->count(),
            'lost' => (int) $mine()->whereDate('lost_at', $day)->count(),
            'sales_amount' => round((float) ListingSale::where('company_id', $cid)->where('staff_id', $uid)->whereDate('sold_at', $day)->sum('amount'), 2),
            'worked_minutes' => $row ? $this->att->workedMinutesFor($row) : 0,
        ];
    }

    /** Saves and "sends" the report (stats frozen as of now) and pushes it to the people this person reports to. */
    public function submit(User $u, Carbon $day, ?string $note, bool $auto = false): DailyReport
    {
        $r = DailyReport::updateOrCreate(['user_id' => $u->id, 'report_date' => $day->toDateString()],
            ['company_id' => $u->company_id, 'stats' => $this->stats((int) $u->company_id, (int) $u->id, $day), 'note' => $note !== null ? trim($note) : null, 'auto' => $auto, 'sent_at' => now()]);
        $s = $r->stats;
        foreach ($this->managers($u) as $mid) {
            StaffPush::toStaff($mid, 'task_reminders', 'day_report', "📝 {$u->name}'s day report" . ($auto ? ' (auto)' : ''),
                "{$s['calls']} calls · {$s['followups_done']} follow-ups done · {$s['conversions']} converted" . ($s['sales_amount'] > 0 ? ' · ₹' . number_format($s['sales_amount']) : ''), ['action' => 'open_day_reports']);
        }
        return $r;
    }

    /** Who reads it: people who list this person under "Accessible users"; with nobody, the company owners. @return int[] */
    public function managers(User $u): array
    {
        $ids = User::where('company_id', $u->company_id)->where('is_active', true)->where('id', '!=', $u->id)->get(['id', 'accessible_user_ids'])
            ->filter(fn ($m) => in_array((int) $u->id, array_map('intval', (array) $m->accessible_user_ids), true))->pluck('id')->map(fn ($i) => (int) $i)->all();
        if ($ids) { return $ids; }
        return User::where('company_id', $u->company_id)->where('is_active', true)->where('id', '!=', $u->id)->whereHas('role', fn ($r) => $r->where('name', 'owner'))->pluck('id')->map(fn ($i) => (int) $i)->all();
    }
}
