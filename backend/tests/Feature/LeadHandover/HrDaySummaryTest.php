<?php

namespace Tests\Feature\LeadHandover;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** HR → Day Reports: how each person's day went on the attendance side, with the team counts. */
class HrDaySummaryTest extends HandoverTestCase
{
    public function test_it_counts_who_worked_who_was_late_who_is_on_leave_and_who_is_absent(): void
    {
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name'); $t->timestamps(); });
        Schema::table('users', function (Blueprint $t) { $t->unsignedBigInteger('role_id')->nullable(); $t->string('designation')->nullable(); $t->json('extra_permissions')->nullable(); $t->json('accessible_user_ids')->nullable(); });
        (require base_path('database/migrations/2026_10_23_000001_create_staff_access_sections.php'))->up();
        Schema::create('hr_attendance', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->date('work_date'); $t->boolean('is_test')->default(false); $t->dateTime('clock_in_at')->nullable(); $t->dateTime('clock_out_at')->nullable();
            foreach (['late_minutes', 'early_leave_minutes', 'overtime_minutes', 'break_minutes', 'worked_minutes'] as $c) { $t->integer($c)->default(0); }
            $t->string('work_mode')->nullable(); $t->boolean('clock_out_auto')->default(false); $t->string('reopen_status')->nullable(); $t->string('status')->nullable(); $t->timestamps();
        });
        Schema::create('hr_leave_types', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->timestamps(); });
        Schema::create('hr_leave_requests', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('leave_type_id'); $t->date('start_date'); $t->date('end_date'); $t->decimal('days', 5, 1)->default(1); $t->boolean('half_day')->default(false); $t->string('status')->default('approved'); $t->timestamps(); });
        Schema::create('daily_reports', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->date('report_date'); $t->json('stats')->nullable(); $t->text('note')->nullable(); $t->dateTime('sent_at')->nullable(); $t->boolean('auto')->default(false); $t->timestamps(); });
        $owner = DB::table('roles')->insertGetId(['company_id' => self::CO, 'name' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->where('id', self::C)->update(['role_id' => $owner]);
        $today = today()->toDateString();
        // A worked and was 15 min late; B is on approved leave; D never showed up
        DB::table('hr_attendance')->insert(['company_id' => self::CO, 'user_id' => self::A, 'work_date' => $today, 'clock_in_at' => now()->setTime(9, 15), 'clock_out_at' => now()->setTime(18, 0), 'late_minutes' => 15, 'worked_minutes' => 465, 'created_at' => now(), 'updated_at' => now()]);
        $type = DB::table('hr_leave_types')->insertGetId(['company_id' => self::CO, 'name' => 'Casual leave', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_leave_requests')->insert(['company_id' => self::CO, 'user_id' => self::B, 'leave_type_id' => $type, 'start_date' => $today, 'end_date' => $today, 'created_at' => now(), 'updated_at' => now()]);
        $this->withoutMiddleware();
        $this->actingAs(User::find(self::C));

        $res = $this->getJson('/api/v1/hr/day-summary')->assertOk()->json();
        $this->assertSame(['total' => 3, 'present' => 1, 'working' => 0, 'absent' => 1, 'on_leave' => 1, 'late' => 1, 'early_leave' => 0, 'overtime' => 0, 'avg_worked_minutes' => 465, 'reports_sent' => 0], $res['summary']);
        $by = collect($res['rows'])->keyBy('name');
        $this->assertSame('done', $by['Staff A']['state']);
        $this->assertSame(15, $by['Staff A']['late_minutes']);
        $this->assertSame('leave', $by['Staff B']['state']);
        $this->assertSame('Casual leave', $by['Staff B']['leave']);
        $this->assertSame('absent', $by['Staff D']['state']);
    }
}
