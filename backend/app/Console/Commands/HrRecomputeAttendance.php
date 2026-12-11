<?php

namespace App\Console\Commands;

use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Models\HrStaffProfile;
use App\Modules\Hr\Support\AttendanceService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Re-applies today's overtime / half-day / absent rules to finished days saved before they were fixed (e.g. a 23:00–23:59 punch recorded as
 * "present" with 840 late minutes and 59 overtime). Run with --dry-run first.
 */
class HrRecomputeAttendance extends Command
{
    protected $signature = 'hr:recompute-attendance {--company= : company id} {--from= : first date (default: 60 days ago)} {--to= : last date (default: yesterday)} {--dry-run}';
    protected $description = 'Re-apply the overtime / half-day / absent rules to finished attendance days';

    public function handle(AttendanceService $svc): int
    {
        $from = $this->option('from') ? Carbon::parse($this->option('from'))->startOfDay() : today()->subDays(60);
        $to = $this->option('to') ? Carbon::parse($this->option('to'))->startOfDay() : today()->subDay();
        $changed = 0;

        HrAttendance::when($this->option('company'), fn ($q, $c) => $q->where('company_id', $c))
            ->whereNotNull('clock_in_at')->whereNotNull('clock_out_at')->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->chunkById(200, function ($rows) use ($svc, &$changed) {
                foreach ($rows as $att) {
                    $settings = HrSetting::forCompany($att->company_id);
                    $profile = HrStaffProfile::forUser($att->company_id, $att->user_id);
                    $sched = $svc->schedule($settings, $profile, Carbon::parse($att->work_date));
                    $breaks = (int) $att->breaks()->whereNotNull('end_at')->sum('minutes');
                    $ot = $svc->overtimeMinutes($att->clock_in_at, $att->clock_out_at, $sched, $breaks, (int) $settings->overtime_min_minutes);
                    $worked = max(0, (int) round($att->clock_in_at->diffInSeconds($att->clock_out_at) / 60) - $breaks);
                    $status = in_array($att->status, ['present', 'half_day', 'absent'], true) ? $svc->dayVerdict($worked, $sched) : $att->status;
                    $late = $status === 'absent' ? 0 : (int) $att->late_minutes;
                    $otStatus = $ot === 0 && $att->overtime_status === 'pending' ? 'none' : $att->overtime_status;
                    if ($ot === (int) $att->overtime_minutes && $status === $att->status && $late === (int) $att->late_minutes) continue;

                    $changed++;
                    $this->line(sprintf('#%d user %d %s: status %s→%s, late %d→%d, overtime %d→%d', $att->id, $att->user_id, Carbon::parse($att->work_date)->toDateString(),
                        $att->status, $status, $att->late_minutes, $late, $att->overtime_minutes, $ot));
                    if (!$this->option('dry-run')) {
                        // an overtime row that was already approved / paid keeps its approval record; only the minutes are corrected
                        $att->update(['status' => $status, 'late_minutes' => $late, 'overtime_minutes' => $ot, 'overtime_status' => $otStatus]);
                    }
                }
            });

        $this->info(($this->option('dry-run') ? 'Would change ' : 'Changed ') . "$changed day(s).");
        return self::SUCCESS;
    }
}
