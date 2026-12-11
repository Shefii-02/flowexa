<?php

namespace App\Console\Commands;

use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Models\HrStaffProfile;
use App\Modules\Hr\Support\AttendanceService;
use App\Modules\Hr\Support\HrNotifier;
use Illuminate\Console\Command;

/** Closes days nobody clocked out of (for companies that turned auto clock-out on): at the scheduled end, flagged for a manager's correction. */
class AutoClockOutAttendance extends Command
{
    protected $signature = 'attendance:auto-clock-out';
    protected $description = 'Auto clock-out for days left open past the scheduled end';

    public function handle(AttendanceService $svc, HrNotifier $notifier): int
    {
        $closed = 0;
        foreach (HrSetting::where('auto_clock_out_enabled', true)->whereNotIn('company_id', \App\Support\CompanyLock::lockedIds())->get() as $settings) {
            $grace = max(15, (int) $settings->auto_clock_out_after_minutes);
            HrAttendance::where('company_id', $settings->company_id)->whereNotNull('clock_in_at')->whereNull('clock_out_at')
                ->whereDate('work_date', '>=', today()->subDays(120))->get()   // past days still open are closed too, however old (a 7-day window left earlier ones open forever)
                ->each(function (HrAttendance $att) use ($svc, $settings, $grace, $notifier, &$closed) {
                    $profile = HrStaffProfile::forUser((int) $att->company_id, (int) $att->user_id);
                    $end = $svc->schedule($settings, $profile, $att->work_date->copy())['end'];
                    if (now()->lt($end->copy()->addMinutes($grace))) { return; }   // not overdue yet
                    if ($svc->autoClockOut($att, $settings, $profile)) {
                        $closed++;
                        $notifier->notify([(int) $att->user_id], 'hr_missing_punch', '⏱️ Clocked out automatically',
                            'You did not clock out on ' . $att->work_date->format('d M') . ' — the day was closed at ' . $end->format('h:i A') . '. Ask for a correction if that is wrong.', ['attendance_id' => $att->id]);
                    }
                });
        }
        $this->info("Auto clock-out: {$closed} day(s) closed.");
        return self::SUCCESS;
    }
}
