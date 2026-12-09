<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A clock-in inside the grace minutes used to be saved as "slightly late" (status warning, late minutes > 0). It is on time now — fix the days already saved
 * that way, so late counts (dashboard, register, payroll) stop counting them. Real late days (status danger) are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('hr_attendance') || !Schema::hasColumn('hr_attendance', 'clock_in_status')) { return; }
        DB::table('hr_attendance')->where('clock_in_status', 'warning')->where('late_minutes', '>', 0)->update(['late_minutes' => 0, 'clock_in_status' => 'success']);

        // days saved as late although the person's shift grace covers them (e.g. 5 min late on a shift with 10 min grace)
        if (DB::getDriverName() === 'mysql' && Schema::hasTable('hr_shifts') && Schema::hasTable('hr_staff_profiles')) {
            DB::statement("UPDATE hr_attendance a JOIN hr_staff_profiles p ON p.user_id = a.user_id AND p.company_id = a.company_id JOIN hr_shifts s ON s.id = p.shift_id
                SET a.late_minutes = 0, a.clock_in_status = 'success'
                WHERE s.is_active = 1 AND s.grace_minutes IS NOT NULL AND a.late_minutes > 0 AND a.late_minutes <= s.grace_minutes AND a.clock_in_status IN ('warning', 'danger')");
        }
    }

    public function down(): void {}
};
