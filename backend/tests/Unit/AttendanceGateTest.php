<?php

namespace Tests\Unit;

use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Support\AttendanceGate;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** What a person sees instead of the page they opened: the clock-in screen, the end-break screen, or (once) the clock-in screen after a clock-out. */
class AttendanceGateTest extends TestCase
{
    private function day(array $o = []): HrAttendance { return (new HrAttendance())->forceFill($o); }

    private function state(?HrAttendance $today, bool $onBreak = false, array $ctx = []): ?string
    {
        return AttendanceGate::state($ctx['enabled'] ?? true, $ctx['attendanceOn'] ?? true, $ctx['workingDay'] ?? true, $ctx['onLeave'] ?? false, $today, $onBreak);
    }

    public function test_nobody_is_gated_when_hr_switched_the_gate_off_or_attendance_is_not_used(): void
    {
        $this->assertNull($this->state(null, false, ['enabled' => false]));
        $this->assertNull($this->state(null, false, ['attendanceOn' => false]), 'attendance switched off for this person');
    }

    public function test_a_day_off_or_a_full_day_of_leave_never_forces_a_clock_in(): void
    {
        $this->assertNull($this->state(null, false, ['workingDay' => false]), 'weekly off / holiday');
        $this->assertNull($this->state(null, false, ['onLeave' => true]), 'approved leave');
    }

    public function test_not_clocked_in_today_needs_the_clock_in_screen(): void
    {
        $this->assertSame('clock_in', $this->state(null));
        $this->assertSame('clock_in', $this->state($this->day(['clock_in_at' => null])));
    }

    public function test_an_open_break_needs_the_end_break_screen(): void
    {
        $this->assertSame('end_break', $this->state($this->day(['clock_in_at' => Carbon::parse('2027-01-04 09:00')]), true));
    }

    public function test_clocked_in_and_working_is_never_gated_by_visiting_pages(): void
    {
        $this->assertNull($this->state($this->day(['clock_in_at' => Carbon::parse('2027-01-04 09:00'), 'clock_out_at' => null])));
    }

    public function test_after_a_clock_out_the_clock_in_screen_shows_once_then_not_again(): void
    {
        $out = Carbon::parse('2027-01-04 13:00');
        $today = $this->day(['clock_in_at' => Carbon::parse('2027-01-04 09:00'), 'clock_out_at' => $out]);
        $this->assertSame('after_clock_out', $this->state($today));
        $today->clockin_prompt_dismissed_for = $out->copy();
        $this->assertNull($this->state($today), 'dismissed for this clock-out');
    }

    public function test_a_second_clock_out_shows_it_again(): void
    {
        $today = $this->day(['clock_in_at' => Carbon::parse('2027-01-04 09:00'), 'clock_out_at' => Carbon::parse('2027-01-04 17:30'),
            'clockin_prompt_dismissed_for' => Carbon::parse('2027-01-04 13:00')]);   // dismissed for the lunch clock-out, not this one
        $this->assertSame('after_clock_out', $this->state($today));
    }

    public function test_the_channel_picks_the_web_or_app_switch(): void
    {
        $s = (new HrSetting())->forceFill(['clockin_gate_web' => false, 'clockin_gate_app' => true]);
        $this->assertFalse(AttendanceGate::enabledFor($s, 'web'));
        $this->assertTrue(AttendanceGate::enabledFor($s, 'mobile'));
        $this->assertFalse(AttendanceGate::enabledFor(new HrSetting(), 'web'), 'a company that never set it: off on the web');
        $this->assertTrue(AttendanceGate::enabledFor(new HrSetting(), 'mobile'), 'the phone app already gates today');
    }
}
