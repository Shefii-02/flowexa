<?php

namespace App\Console\Commands;

use App\Models\DailyReport;
use App\Models\User;
use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Support\DailyReportService;
use App\Services\StaffPush;
use Illuminate\Console\Command;

/** In the evening: anyone who worked today (clocked in or logged activity) and has not sent their day report gets one sent for them, marked "auto". */
class SendDailyReports extends Command
{
    protected $signature = 'reports:daily';
    protected $description = 'Auto-send the end-of-day report for staff who worked today and did not send one';

    public function handle(DailyReportService $svc): int
    {
        $n = 0;
        $workedIds = HrAttendance::whereDate('work_date', today())->whereNotNull('clock_in_at')->pluck('user_id')->unique();
        foreach (User::whereIn('id', $workedIds)->where('is_active', true)->whereNotIn('company_id', \App\Support\CompanyLock::lockedIds())->get() as $u) {
            if (DailyReport::where('user_id', $u->id)->whereDate('report_date', today())->whereNotNull('sent_at')->exists()) { continue; }
            try { $svc->submit($u, today(), null, true); $n++; } catch (\Throwable $e) { \Log::warning('Auto day report failed: ' . $e->getMessage(), ['user' => $u->id]); }
        }
        // then every manager (owner / admin / team leader) gets the day's lead status for the people they oversee
        $d = 0;
        foreach (User::where('is_active', true)->whereNotNull('company_id')->whereNotIn('company_id', \App\Support\CompanyLock::lockedIds())->cursor() as $m) {
            try {
                $oversees = $m->isOwner() || $m->hasAnyPermission(['hr.manage', 'leads.view_all']) || count(array_diff(array_map('intval', (array) $m->accessible_user_ids), [(int) $m->id])) > 0;
                if (!$oversees) { continue; }
                $dg = $svc->digestFor($m, today());
                if ($dg) { StaffPush::toStaff((int) $m->id, 'day_digest', 'day_digest', $dg['title'], $dg['body'], ['action' => 'open_team_day']); $d++; }
            } catch (\Throwable $e) { \Log::warning('Day digest failed: ' . $e->getMessage(), ['user' => $m->id]); }
        }
        $this->info("Sent {$n} day report(s) and {$d} manager digest(s).");
        return self::SUCCESS;
    }
}
