<?php

namespace Tests\Unit;

use App\Modules\Hr\Support\AttendanceService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AttendanceRulesTest extends TestCase
{
    private function sched(): array
    {
        return ['start' => Carbon::parse('2026-12-08 09:00'), 'end' => Carbon::parse('2026-12-08 18:00')];
    }

    private function svc(): AttendanceService
    {
        return app(AttendanceService::class);
    }

    public function test_a_punch_after_closing_time_is_not_overtime_and_not_present(): void
    {
        $in = Carbon::parse('2026-12-08 23:00'); $out = Carbon::parse('2026-12-08 23:59');
        $this->assertSame(0, $this->svc()->overtimeMinutes($in, $out, $this->sched(), 0, 0));   // was 59
        $this->assertSame('absent', $this->svc()->dayVerdict(59, $this->sched()));               // was "present"
    }

    public function test_a_late_arrival_who_misses_the_full_shift_gets_no_overtime(): void
    {
        // in 10:30 (90 late), out 18:10 → 7h40 worked of a 9h shift: the 10 minutes past 18:00 are not overtime
        $this->assertSame(0, $this->svc()->overtimeMinutes(Carbon::parse('2026-12-05 10:30'), Carbon::parse('2026-12-05 18:10'), $this->sched(), 0, 0));
    }

    public function test_overtime_counts_past_the_shift_end_after_a_full_day(): void
    {
        $this->assertSame(60, $this->svc()->overtimeMinutes(Carbon::parse('2026-12-08 08:30'), Carbon::parse('2026-12-08 19:00'), $this->sched(), 0, 0));   // 10.5h worked, 60 past end
        $this->assertSame(0, $this->svc()->overtimeMinutes(Carbon::parse('2026-12-08 09:00'), Carbon::parse('2026-12-08 18:20'), $this->sched(), 0, 30));   // under the 30-min minimum
    }

    public function test_day_verdict_thresholds(): void
    {
        $this->assertSame('present', $this->svc()->dayVerdict(270, $this->sched()));    // exactly half of 9h
        $this->assertSame('half_day', $this->svc()->dayVerdict(200, $this->sched()));
        $this->assertSame('absent', $this->svc()->dayVerdict(100, $this->sched()));
    }

    public function test_team_only_hr_scope_limits_a_manager_to_their_own_people(): void
    {
        $role = new \App\Models\Role(['name' => 'hr_manager', 'hr_scope' => 'team']);
        $u = new \App\Models\User(); $u->id = 7; $u->accessible_user_ids = [8, 9];
        $u->setRelation('role', $role);
        $this->assertSame([7, 8, 9], $u->hrScopeIds());

        $u->setRelation('role', new \App\Models\Role(['name' => 'hr_manager', 'hr_scope' => 'company']));
        $this->assertNull($u->hrScopeIds());   // company-wide HR sees everyone

        $u->setRelation('role', new \App\Models\Role(['name' => 'owner', 'hr_scope' => 'team']));
        $this->assertNull($u->hrScopeIds());   // the owner is never narrowed
    }

    public function test_next_payday_rolls_to_next_month_and_clamps_to_month_end(): void
    {
        $call = function (int $dom) {
            $c = new \App\Modules\Hr\Http\Controllers\HrOverviewController($this->svc());
            $m = new \ReflectionMethod($c, 'nextPayday'); $m->setAccessible(true);
            return $m->invoke($c, (object) ['payday_dom' => $dom]);
        };
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00'));
        $this->assertSame('2026-12-28', $call(28)['date']);               // later this month
        $this->assertSame('2027-01-05', $call(5)['date']);                // already passed → next month
        Carbon::setTestNow(Carbon::parse('2027-02-10 10:00'));
        $this->assertSame('2027-02-28', $call(31)['date']);               // 31 in February = the last day
        $this->assertSame(0, $call(10)['days']);                           // today is payday
        $this->assertNull($call(0));                                       // not set
        Carbon::setTestNow();
    }

    public function test_own_attendance_and_leave_are_outside_the_hr_plan_gate_but_admin_routes_are_not(): void
    {
        foreach (['api/v1/hr/attendance/me', 'api/v1/hr/attendance/me/history', 'api/v1/hr/attendance/clock-in', 'api/v1/hr/attendance/clock-out', 'api/v1/hr/attendance/break/start',
            'api/v1/hr/attendance/regularize', 'api/v1/hr/leave', 'api/v1/hr/leave/types', 'api/v1/hr/leave/12/cancel'] as $open) {
            $this->assertNull(\App\Support\Modules::forPath($open), "$open should not need the HR module");
        }
        foreach (['api/v1/hr/attendance', 'api/v1/hr/attendance/register', 'api/v1/hr/attendance/export', 'api/v1/hr/attendance/overtime', 'api/v1/hr/leave/12/review',
            'api/v1/hr/leave/encashments', 'api/v1/hr/payroll/runs', 'api/v1/hr/admin/anything', 'api/v1/hr/leave-balances'] as $gated) {
            $this->assertSame('hr', \App\Support\Modules::forPath($gated), "$gated should still need the HR module");
        }
    }
}
