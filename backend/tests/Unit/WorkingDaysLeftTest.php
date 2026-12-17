<?php

namespace Tests\Unit;

use App\Modules\Hr\Models\HrStaffProfile;
use App\Modules\Hr\Support\AttendanceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** "Days left" in a month counts today and every later working day: one rule shared by My Target and the sales dashboard. */
class WorkingDaysLeftTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $cache = new \ReflectionProperty(AttendanceService::class, 'holidayCache');   // isHoliday keeps a 60 s static cache: start every test clean
        $cache->setAccessible(true);
        $cache->setValue(null, []);
        Schema::create('company_holidays', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->date('date'); $t->string('name')->nullable(); $t->timestamps(); });
    }

    private function profile(): HrStaffProfile
    {
        return (new HrStaffProfile())->forceFill(['company_id' => 1, 'weekly_off' => [0, 6]]);   // Saturday and Sunday off
    }

    private function left(string $today, string $month = '2026-12'): int
    {
        $ms = Carbon::parse($month . '-01')->startOfMonth();

        return app(AttendanceService::class)->workingDaysLeft($this->profile(), Carbon::parse($today), $ms, $ms->copy()->endOfMonth());
    }

    public function test_today_counts_as_a_day_left(): void
    {
        // Thu 17 Dec 2026: 17, 18 | 21-25 | 28-31 = 2 + 5 + 4
        $this->assertSame(11, $this->left('2026-12-17'));
        $this->assertSame(10, $this->left('2026-12-18'));   // the next morning: one fewer, never skipping a day
    }

    public function test_a_weekend_today_is_not_a_working_day_left(): void
    {
        $this->assertSame(9, $this->left('2026-12-19'));   // Saturday 19: 21-25 | 28-31
    }

    public function test_a_holiday_is_not_a_day_left(): void
    {
        DB::table('company_holidays')->insert(['company_id' => 1, 'date' => '2026-12-25', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(10, $this->left('2026-12-17'));
    }

    public function test_the_last_working_day_still_counts_and_a_past_month_has_none(): void
    {
        $this->assertSame(1, $this->left('2026-12-31'));
        $this->assertSame(0, $this->left('2027-01-04', '2026-12'));
    }

    public function test_a_future_month_has_all_its_working_days_left(): void
    {
        $this->assertSame(21, $this->left('2026-12-17', '2027-01'));   // Jan 2027 has 21 weekdays (no holiday set)
    }
}
