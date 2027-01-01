<?php

namespace App\Modules\Hr\Support;

use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrSetting;

/**
 * What stands between a person and the page they opened. The SERVER decides (GET /hr/attendance/me → `gate.state`), so the web app and the phone
 * app behave the same:
 *   clock_in         not clocked in today            → full-screen Clock in; nothing else works until they do
 *   end_break        an open break                   → full-screen End break; nothing else works until it ends
 *   after_clock_out  clocked out                     → the Clock-in screen once ("Not now" allowed), then not again until the next clock-out
 *   null             anything else — visiting pages while working never brings a screen back
 * Never applied when HR switched the gate off for that channel, when attendance is not used for this person, on a weekly off / holiday, or on a
 * day of approved leave.
 */
class AttendanceGate
{
    /** $channel is 'mobile' (the phone app, which already gated before this setting existed → on by default) or 'web' (off until HR enables it). */
    public static function enabledFor(HrSetting $settings, string $channel): bool
    {
        return $channel === 'mobile'
            ? ($settings->clockin_gate_app ?? true) !== false
            : (bool) $settings->clockin_gate_web;
    }

    public static function state(bool $enabled, bool $attendanceOn, bool $workingDay, bool $onLeave, ?HrAttendance $today, bool $onBreak): ?string
    {
        if (!$enabled || !$attendanceOn || !$workingDay || $onLeave) { return null; }
        if ($onBreak) { return 'end_break'; }
        if (!$today || !$today->clock_in_at) { return 'clock_in'; }
        if ($today->clock_out_at) {
            $seen = $today->clockin_prompt_dismissed_for;
            return $seen && $seen->eq($today->clock_out_at) ? null : 'after_clock_out';
        }

        return null;
    }
}
