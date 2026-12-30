<?php

namespace Tests\Feature\LeadHandover;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** HR → Reports: each report's numbers, who may see whose, and the payroll report being for HR managers only. */
class HrReportsTest extends HandoverTestCase
{
    private string $d1; private string $d2;

    private function tables(): void
    {
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name'); $t->timestamps(); });
        Schema::table('users', function (Blueprint $t) { $t->unsignedBigInteger('role_id')->nullable(); $t->string('department')->nullable(); $t->string('designation')->nullable(); $t->json('extra_permissions')->nullable(); $t->json('accessible_user_ids')->nullable(); });
        (require base_path('database/migrations/2026_10_23_000001_create_staff_access_sections.php'))->up();
        Schema::create('hr_attendance', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->date('work_date'); $t->boolean('is_test')->default(false);
            $t->dateTime('clock_in_at')->nullable(); $t->dateTime('clock_out_at')->nullable(); $t->string('status')->nullable(); $t->string('overtime_status')->nullable();
            foreach (['late_minutes', 'early_leave_minutes', 'overtime_minutes', 'break_minutes', 'worked_minutes'] as $c) { $t->integer($c)->default(0); }
            $t->timestamps();
        });
        Schema::create('hr_break_sessions', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->dateTime('start_at'); $t->integer('minutes')->nullable(); $t->boolean('over_limit')->default(false); $t->integer('over_by_minutes')->default(0); });
        Schema::create('hr_leave_types', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->timestamps(); });
        Schema::create('hr_leave_requests', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('leave_type_id'); $t->date('start_date'); $t->date('end_date'); $t->decimal('days', 4, 1)->default(1); $t->string('status')->default('pending'); $t->timestamps(); });
        $this->d1 = today()->subDays(2)->toDateString(); $this->d2 = today()->subDay()->toDateString();
    }

    private function day(int $u, string $date, string $status, array $x = []): void
    {
        DB::table('hr_attendance')->insert(['company_id' => self::CO, 'user_id' => $u, 'work_date' => $date, 'status' => $status, 'created_at' => now(), 'updated_at' => now()] + $x);
    }

    private function admin(): void
    {
        $owner = DB::table('roles')->insertGetId(['company_id' => self::CO, 'name' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->where('id', self::C)->update(['role_id' => $owner]);
        $this->withoutMiddleware(); $this->actingAs(User::find(self::C));
    }

    private function report(string $key, string $q = ''): array
    {
        return $this->getJson("/api/v1/hr/reports/{$key}?from={$this->d1}&to={$this->d2}{$q}")->assertOk()->json();
    }

    public function test_attendance_late_absent_overtime_break_and_leave_reports_add_up(): void
    {
        $this->tables(); $this->admin();
        $this->day(self::A, $this->d1, 'present', ['late_minutes' => 20, 'worked_minutes' => 480, 'clock_in_at' => $this->d1 . ' 09:20:00', 'overtime_minutes' => 60, 'overtime_status' => 'approved', 'break_minutes' => 45]);
        $this->day(self::A, $this->d2, 'present', ['late_minutes' => 10, 'worked_minutes' => 450, 'clock_in_at' => $this->d2 . ' 09:10:00', 'overtime_minutes' => 30, 'overtime_status' => 'pending']);
        $this->day(self::B, $this->d1, 'absent');
        $this->day(self::B, $this->d2, 'on_leave');
        $this->day(self::A, $this->d2, 'absent', ['is_test' => true]);   // a test entry: ignored everywhere
        DB::table('hr_break_sessions')->insert([
            ['company_id' => self::CO, 'user_id' => self::A, 'start_at' => $this->d1 . ' 13:00:00', 'minutes' => 30, 'over_limit' => false, 'over_by_minutes' => 0],
            ['company_id' => self::CO, 'user_id' => self::A, 'start_at' => $this->d1 . ' 16:00:00', 'minutes' => 25, 'over_limit' => true, 'over_by_minutes' => 10],
        ]);
        $type = DB::table('hr_leave_types')->insertGetId(['company_id' => self::CO, 'name' => 'Casual leave', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_leave_requests')->insert(['company_id' => self::CO, 'user_id' => self::B, 'leave_type_id' => $type, 'start_date' => $this->d2, 'end_date' => $this->d2, 'days' => 1, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);

        $sum = collect($this->report('attendance-summary')['rows'])->keyBy('name');
        $this->assertEquals([2, 0, 15.5, 1.5, 100], [$sum['Staff A']['present'], $sum['Staff A']['absent'], $sum['Staff A']['worked'], $sum['Staff A']['overtime'], $sum['Staff A']['pct']]);   // 480 + 450 min worked; 60 + 30 min overtime
        $this->assertEquals([1, 1, 0], [$sum['Staff B']['absent'], $sum['Staff B']['leave'], $sum['Staff B']['pct']]);

        $late = $this->report('late-arrivals');
        $this->assertSame(['Staff A'], array_column($late['rows'], 'name'));                              // only people who were late
        $this->assertEquals([2, 30, 15, 20], [$late['rows'][0]['late_days'], $late['rows'][0]['late_min'], $late['rows'][0]['avg_min'], $late['rows'][0]['worst_min']]);

        $abs = $this->report('absenteeism');
        $this->assertSame(['Staff B'], array_column($abs['rows'], 'name'));
        $this->assertEquals(1, $abs['rows'][0]['absent']);

        $ot = $this->report('overtime');
        $this->assertEquals([1.5, 1.0, 0.5], [$ot['rows'][0]['total'], $ot['rows'][0]['approved'], $ot['rows'][0]['pending']]);
        $this->assertEquals(1.5, $ot['totals']['total']);

        $br = $this->report('breaks')['rows'][0];
        $this->assertEquals(['Staff A', 2, 0.9, 1, 10], [$br['name'], $br['count'], $br['hours'], $br['over_n'], $br['over_min']]);

        $lv = $this->report('leave-summary');
        $this->assertEquals(['Staff B', 'Casual leave', 1.0], [$lv['rows'][0]['name'], $lv['rows'][0]['type'], $lv['rows'][0]['days']]);

        $day = $this->report('daily-attendance');
        $this->assertCount(2, $day['rows']);
        $this->assertSame(1, $day['rows'][0]['absent']);                                                  // d1: B absent (the test entry is not counted)
    }

    public function test_a_single_person_and_department_narrow_a_report_and_staff_see_only_themselves(): void
    {
        $this->tables();
        DB::table('users')->where('id', self::A)->update(['department' => 'Sales']);
        $this->day(self::A, $this->d1, 'present', ['late_minutes' => 5]); $this->day(self::B, $this->d1, 'present', ['late_minutes' => 9]);
        $this->admin();
        $this->assertSame(['Staff B'], array_column($this->report('late-arrivals', '&user_id=' . self::B)['rows'], 'name'));
        $this->assertSame(['Staff A'], array_column($this->report('late-arrivals', '&department=Sales')['rows'], 'name'));

        $this->actingAs(User::find(self::A));                                                              // a normal staff member
        $mine = $this->report('late-arrivals');
        $this->assertSame('mine', $mine['scope']);
        $this->assertSame(['Staff A'], array_column($mine['rows'], 'name'));
        $this->getJson('/api/v1/hr/reports/payroll-summary')->assertForbidden();                           // payroll is for HR managers
        $this->getJson('/api/v1/hr/reports/nothing-like-this')->assertNotFound();
        $this->assertNotContains('payroll-summary', array_column($this->getJson('/api/v1/hr/reports')->json('reports'), 'key'));
    }
}
