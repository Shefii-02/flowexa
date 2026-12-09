<?php

namespace App\Console\Commands;

use App\Models\DailyReport;
use App\Models\User;
use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Support\DailyReportService;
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
        foreach (User::whereIn('id', $workedIds)->where('is_active', true)->get() as $u) {
            if (DailyReport::where('user_id', $u->id)->whereDate('report_date', today())->whereNotNull('sent_at')->exists()) { continue; }
            try { $svc->submit($u, today(), null, true); $n++; } catch (\Throwable $e) { \Log::warning('Auto day report failed: ' . $e->getMessage(), ['user' => $u->id]); }
        }
        $this->info("Sent {$n} day report(s).");
        return self::SUCCESS;
    }
}
