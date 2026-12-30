<?php

namespace Tests\Feature\LeadHandover;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** HR dashboard → staff-wise block: one row per person, the team trend, and one person's own charts. */
class HrStaffInsightsTest extends HandoverTestCase
{
    private function tables(): void
    {
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name'); $t->timestamps(); });
        Schema::table('users', function (Blueprint $t) { $t->unsignedBigInteger('role_id')->nullable(); $t->string('department')->nullable(); $t->string('designation')->nullable(); $t->json('extra_permissions')->nullable(); $t->json('accessible_user_ids')->nullable(); });
        (require base_path('database/migrations/2026_10_23_000001_create_staff_access_sections.php'))->up();
        Schema::create('hr_attendance', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->date('work_date'); $t->boolean('is_test')->default(false);
            $t->dateTime('clock_in_at')->nullable(); $t->dateTime('clock_out_at')->nullable(); $t->string('status')->nullable();
            foreach (['late_minutes', 'overtime_minutes', 'worked_minutes'] as $c) { $t->integer($c)->default(0); }
            $t->timestamps();
        });
        Schema::create('hr_leave_types', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->timestamps(); });
        Schema::create('hr_leave_requests', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('leave_type_id'); $t->date('start_date'); $t->date('end_date');
            $t->decimal('days', 4, 1)->default(1); $t->string('status')->default('pending'); $t->timestamps();
        });
    }

    private function day(int $user, string $date, string $status, int $late = 0, int $worked = 0, bool $test = false): void
    {
        DB::table('hr_attendance')->insert(['company_id' => self::CO, 'user_id' => $user, 'work_date' => $date, 'status' => $status, 'late_minutes' => $late, 'worked_minutes' => $worked,
            'clock_in_at' => $worked ? $date . ' 09:00:00' : null, 'is_test' => $test, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_each_person_gets_their_own_counts_and_test_entries_and_other_dates_are_left_out(): void
    {
        $this->tables();
        $owner = DB::table('roles')->insertGetId(['company_id' => self::CO, 'name' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->where('id', self::C)->update(['role_id' => $owner]);
        $d1 = today()->subDays(2)->toDateString(); $d2 = today()->subDay()->toDateString();
        $this->day(self::A, $d1, 'present', 0, 480);
        $this->day(self::A, $d2, 'present', 20, 450);      // late
        $this->day(self::A, $d2, 'absent', 0, 0, true);    // a TEST entry: ignored
        $this->day(self::B, $d1, 'absent');
        $this->day(self::B, $d2, 'on_leave');
        $this->day(self::A, today()->subDays(60)->toDateString(), 'absent');   // outside the dates asked for
        $type = DB::table('hr_leave_types')->insertGetId(['company_id' => self::CO, 'name' => 'Casual leave', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_leave_requests')->insert(['company_id' => self::CO, 'user_id' => self::B, 'leave_type_id' => $type, 'start_date' => $d2, 'end_date' => $d2, 'days' => 1, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        $this->withoutMiddleware(); $this->actingAs(User::find(self::C));

        $res = $this->getJson("/api/v1/hr/staff-insights?from={$d1}&to={$d2}")->assertOk()->json();
        $by = collect($res['team'])->keyBy('name');

        $this->assertSame('company', $res['scope']);
        $this->assertSame([2, 0, 1, 20, 930], [$by['Staff A']['present'], $by['Staff A']['absent'], $by['Staff A']['late_days'], $by['Staff A']['late_minutes'], $by['Staff A']['worked_minutes']]);
        $this->assertSame(100, $by['Staff A']['attendance_pct']);
        $this->assertSame(7.8, $by['Staff A']['avg_hours']);                         // 930 min over 2 days in
        $this->assertSame([1, 1, 0], [$by['Staff B']['absent'], $by['Staff B']['leave'], $by['Staff B']['present']]);
        $this->assertSame(0, $by['Staff B']['attendance_pct']);
        $this->assertEquals(['Casual leave', 1.0], [$res['leave_by_type'][0]['name'], $res['leave_by_type'][0]['days']]);
        $this->assertSame([2, 1, 1], [collect($res['split'])->firstWhere('name', 'Present')['value'], collect($res['split'])->firstWhere('name', 'On leave')['value'], collect($res['split'])->firstWhere('name', 'Absent')['value']]);
        $this->assertCount(2, $res['days']);
    }

    public function test_one_persons_own_charts_and_a_normal_staff_member_sees_only_themselves(): void
    {
        $this->tables();
        $d1 = today()->subDay()->toDateString();
        $this->day(self::A, $d1, 'present', 10, 420);
        $this->day(self::B, $d1, 'present', 0, 480);
        $this->withoutMiddleware(); $this->actingAs(User::find(self::A));

        $res = $this->getJson("/api/v1/hr/staff-insights?from={$d1}&to={$d1}&user_id=" . self::B)->assertOk()->json();
        $this->assertSame('mine', $res['scope']);
        $this->assertCount(1, $res['team']);                       // only A
        $this->assertSame('Staff A', $res['team'][0]['name']);
        $this->assertNull($res['detail']);                         // B is not theirs to open

        $mine = $this->getJson("/api/v1/hr/staff-insights?from={$d1}&to={$d1}&user_id=" . self::A)->assertOk()->json();
        $this->assertEquals([[ 'date' => $d1, 'status' => 'present', 'hours' => 7.0, 'late' => 10, 'overtime' => 0, 'clock_in' => '09:00', 'clock_out' => null ]], $mine['detail']['daily']);
    }
}
