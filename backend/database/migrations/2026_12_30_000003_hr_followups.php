<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('hr_staff_profiles', function (Blueprint $t) { $t->string('work_location', 80)->nullable(); });          // branch / office — the HR Home location filter

        Schema::table('hr_settings', function (Blueprint $t) {
            $t->unsignedTinyInteger('payday_dom')->nullable();                // day of the month salaries are paid (1–31); drives "next payday"
            $t->unsignedTinyInteger('probation_months')->default(0);          // 0 = no default probation; otherwise joined_on + N months for anyone without their own date
        });

        Schema::table('hr_payroll_runs', function (Blueprint $t) {
            $t->timestamp('reviewed_at')->nullable();                         // the Review step of Generate → Review → Approve → Release
            $t->unsignedBigInteger('reviewed_by')->nullable();
        });

        Schema::create('hr_arrears', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('period', 7);                                          // the already-paid month the difference belongs to (YYYY-MM)
            $t->decimal('amount', 12, 2);                                     // extra owed for that month after a salary revision
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('salary_history_id')->nullable();
            $t->unsignedBigInteger('payroll_item_id')->nullable();            // set when a payroll run picks it up
            $t->string('status', 10)->default('pending');                     // pending | paid
            $t->timestamps();
            $t->index(['company_id', 'user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_arrears');
        Schema::table('hr_payroll_runs', fn (Blueprint $t) => $t->dropColumn(['reviewed_at', 'reviewed_by']));
        Schema::table('hr_settings', fn (Blueprint $t) => $t->dropColumn(['payday_dom', 'probation_months']));
        Schema::table('hr_staff_profiles', fn (Blueprint $t) => $t->dropColumn('work_location'));
    }
};
