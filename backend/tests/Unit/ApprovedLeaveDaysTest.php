<?php

namespace Tests\Unit;

use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrStaffProfile;
use App\Modules\Hr\Support\AttendanceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Approved leave decides the day in My attendance and the register (as payroll and the Leave Calendar already do), clock-in or not. */
class ApprovedLeaveDaysTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $cache = new \ReflectionProperty(AttendanceService::class, 'holidayCache');   // isHoliday keeps a 60 s static cache: start every test clean
        $cache->setAccessible(true);
        $cache->setValue(null, []);
        Schema::create('company_holidays', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->date('date'); $t->string('name')->nullable(); $t->timestamps(); });
        Schema::create('hr_leave_requests', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('leave_type_id')->nullable();
            $t->date('start_date'); $t->date('end_date'); $t->decimal('days', 5, 1)->default(1); $t->boolean('half_day')->default(false); $t->string('half_day_session')->nullable();
            $t->text('reason')->nullable(); $t->string('status')->default('approved'); $t->unsignedBigInteger('reviewed_by')->nullable(); $t->timestamp('reviewed_at')->nullable(); $t->text('review_note')->nullable();
            $t->timestamps(); $t->softDeletes();
        });
    }

    private function leave(string $from, string $to, string $status = 'approved', bool $half = false): void
    {
        DB::table('hr_leave_requests')->insert(['company_id' => 1, 'user_id' => 7, 'start_date' => $from, 'end_date' => $to, 'status' => $status, 'half_day' => $half, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function days(string $from = '2026-12-01', string $to = '2026-12-31'): array
    {
        $profile = (new HrStaffProfile())->forceFill(['company_id' => 1, 'weekly_off' => [0, 6]]);   // Saturday and Sunday off

        return app(AttendanceService::class)->approvedLeaveDays(1, 7, Carbon::parse($from), Carbon::parse($to), $profile);
    }

    public function test_the_reported_case_14_and_15_december_are_leave_days(): void
    {
        $this->leave('2026-12-14', '2026-12-15');   // Mon + Tue, approved Casual Leave (the person also clocked in on both)

        $this->assertSame(['2026-12-14' => 'on_leave', '2026-12-15' => 'on_leave'], $this->days());
    }

    public function test_a_weekend_inside_the_leave_is_not_a_leave_day(): void
    {
        $this->leave('2026-12-18', '2026-12-21');   // Fri to Mon

        $this->assertSame(['2026-12-18' => 'on_leave', '2026-12-21' => 'on_leave'], $this->days());
    }

    public function test_a_company_holiday_inside_the_leave_is_not_a_leave_day(): void
    {
        DB::table('company_holidays')->insert(['company_id' => 1, 'date' => '2026-12-25', 'created_at' => now(), 'updated_at' => now()]);
        $this->leave('2026-12-24', '2026-12-28');   // Thu, Fri (holiday), Sat, Sun, Mon

        $this->assertSame(['2026-12-24' => 'on_leave', '2026-12-28' => 'on_leave'], $this->days());
    }

    public function test_pending_and_rejected_leave_do_not_count(): void
    {
        $this->leave('2026-12-14', '2026-12-14', 'pending');
        $this->leave('2026-12-15', '2026-12-15', 'rejected');

        $this->assertSame([], $this->days());
    }

    public function test_a_half_day_is_a_half_day_and_a_full_day_wins_on_the_same_date(): void
    {
        $this->leave('2026-12-16', '2026-12-16', 'approved', true);
        $this->leave('2026-12-17', '2026-12-17', 'approved', true);
        $this->leave('2026-12-17', '2026-12-17');

        $this->assertSame(['2026-12-16' => 'half_day', '2026-12-17' => 'on_leave'], $this->days());
    }

    public function test_a_leave_that_starts_before_the_month_is_cut_to_the_month(): void
    {
        $this->leave('2026-11-30', '2026-12-02');   // Mon 30 Nov to Wed 2 Dec

        $this->assertSame(['2026-12-01' => 'on_leave', '2026-12-02' => 'on_leave'], $this->days());
    }

    private function row(string $date, string $status, int $late = 0): HrAttendance
    {
        return (new HrAttendance())->forceFill(['work_date' => $date, 'status' => $status, 'late_minutes' => $late]);
    }

    public function test_the_dashboard_card_counts_leave_days_as_leave_not_present_and_not_late(): void
    {
        // the reported month: 14 and 15 Dec are approved leave but the person clocked in on both, and was 4h 9m late on the 15th
        $rows = collect([
            $this->row('2026-12-14', 'present'), $this->row('2026-12-15', 'present', 249), $this->row('2026-12-16', 'present'), $this->row('2026-12-17', 'present', 10),
        ]);
        $leave = ['2026-12-14' => 'on_leave', '2026-12-15' => 'on_leave'];

        $c = app(AttendanceService::class)->countDays($rows, $leave);

        $this->assertSame(['present' => 2, 'late' => 1, 'leave' => 2, 'half_day' => 0], $c);   // not "4 present, 2 late, 0 leave"
    }

    public function test_a_leave_day_with_no_attendance_row_still_counts_as_leave(): void
    {
        $c = app(AttendanceService::class)->countDays(collect(), ['2026-12-14' => 'on_leave', '2026-12-15' => 'half_day']);

        $this->assertSame(['present' => 0, 'late' => 0, 'leave' => 1, 'half_day' => 1], $c);
    }

    public function test_an_on_leave_row_no_approved_leave_covers_is_still_counted_and_never_twice(): void
    {
        $rows = collect([$this->row('2026-12-10', 'on_leave'), $this->row('2026-12-14', 'on_leave')]);   // the 14th is also covered by an approved leave

        $c = app(AttendanceService::class)->countDays($rows, ['2026-12-14' => 'on_leave']);

        $this->assertSame(2, $c['leave']);   // one from the leave, one unlinked row: the 14th is not counted a second time
    }

    public function test_leave_days_without_a_clock_in_change_nothing_for_everyone_else(): void
    {
        $rows = collect([$this->row('2026-12-16', 'present'), $this->row('2026-12-17', 'present', 5), $this->row('2026-12-18', 'half_day')]);

        $c = app(AttendanceService::class)->countDays($rows, []);

        $this->assertSame(['present' => 2, 'late' => 1, 'leave' => 0, 'half_day' => 1], $c);
    }

    public function test_the_hr_overview_sql_treats_a_leave_day_clock_in_as_leave_not_present_or_late(): void
    {
        Schema::create('hr_attendance', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->date('work_date'); $t->string('status'); $t->integer('late_minutes')->default(0); $t->timestamps();
        });
        foreach ([['2026-12-14', 'present', 0], ['2026-12-15', 'present', 249], ['2026-12-16', 'present', 0], ['2026-12-17', 'present', 12]] as [$d, $st, $late]) {
            DB::table('hr_attendance')->insert(['company_id' => 1, 'user_id' => 7, 'work_date' => $d, 'status' => $st, 'late_minutes' => $late, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->leave('2026-12-14', '2026-12-15');   // approved leave over the 14th and 15th

        $frag = (new \ReflectionClassConstant(\App\Modules\Hr\Http\Controllers\HrOverviewController::class, 'ON_APPROVED_LEAVE'))->getValue();
        $r = DB::table('hr_attendance')->selectRaw("SUM(status='present' AND late_minutes = 0 AND NOT {$frag}) present, SUM(status='present' AND late_minutes > 0 AND NOT {$frag}) late, SUM(status IN ('present','absent') AND {$frag}) leave_n")->first();

        $this->assertSame([1, 1, 2], [(int) $r->present, (int) $r->late, (int) $r->leave_n]);   // 16th present, 17th late, 14th and 15th leave (the 4h 9m "late" is gone)
    }
}
