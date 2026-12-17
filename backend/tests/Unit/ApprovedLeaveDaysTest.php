<?php

namespace Tests\Unit;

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
}
