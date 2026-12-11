<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrLeaveRequest;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Models\HrStaffProfile;
use App\Modules\Hr\Support\AttendanceService;
use Illuminate\Console\Command;

/** At each person's shift end plus grace, anyone with no clock-in, no approved leave and no weekly off today is marked absent (once). */
class HrMarkAbsent extends Command
{
    protected $signature = 'hr:mark-absent {--company=}';
    protected $description = 'Mark staff with no clock-in absent once their shift end plus grace has passed';

    public function handle(AttendanceService $svc): int
    {
        $marked = 0;
        Company::whereNotIn('id', \App\Support\CompanyLock::lockedIds())->when($this->option('company'), fn ($q, $c) => $q->where('id', $c))->chunkById(50, function ($companies) use ($svc, &$marked) {
            foreach ($companies as $company) {
                $settings = HrSetting::forCompany($company->id);
                $onLeave = HrLeaveRequest::where('company_id', $company->id)->where('status', 'approved')->whereDate('start_date', '<=', today())->whereDate('end_date', '>=', today())->pluck('user_id')->all();
                $have = HrAttendance::where('company_id', $company->id)->whereDate('work_date', today())->pluck('user_id')->all();
                foreach (User::where('company_id', $company->id)->where('is_active', true)->whereNotIn('id', array_merge($onLeave, $have))->cursor() as $u) {
                    $profile = HrStaffProfile::where('company_id', $company->id)->where('user_id', $u->id)->where('is_active', true)->first();
                    if (!$profile) continue;   // only people set up for attendance
                    if (in_array((int) now()->dayOfWeek, array_map('intval', (array) ($profile->weekly_off ?? [])), true)) continue;
                    $sched = $svc->schedule($settings, $profile, now());
                    if (now()->lte($sched['end']->copy()->addMinutes((int) ($settings->grace_minutes ?? 0)))) continue;
                    HrAttendance::firstOrCreate(['company_id' => $company->id, 'user_id' => $u->id, 'work_date' => today()->toDateString()], ['status' => 'absent', 'source' => 'system']);
                    $marked++;
                }
            }
        });
        $this->info("Marked $marked absent.");
        return self::SUCCESS;
    }
}
