<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Leave balances (yearly / monthly accrual, carry-forward, encashment), half-day sessions and comp-off credits. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('hr_leave_types', function (Blueprint $t) {
            $t->string('accrual', 8)->default('yearly')->after('max_days_per_year');        // yearly = the whole allowance from 1 Jan · monthly = 1/12 earned each month
            $t->unsignedSmallInteger('carry_forward_days')->default(0)->after('accrual');   // the most unused days that roll into next year (0 = none)
            $t->boolean('encashable')->default(false)->after('carry_forward_days');         // unused days can be paid out
            $t->boolean('is_comp_off')->default(false)->after('encashable');                // the system "Comp Off" type — its balance is the approved comp-off credits
            $t->unsignedSmallInteger('comp_off_valid_days')->default(60)->after('is_comp_off');
        });

        Schema::table('hr_leave_requests', function (Blueprint $t) {
            $t->string('half_day_session', 12)->nullable()->after('half_day');              // first_half | second_half
        });

        Schema::create('hr_leave_encashments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('leave_type_id');
            $t->unsignedSmallInteger('year');
            $t->decimal('days', 5, 1);
            $t->decimal('amount', 12, 2)->nullable();                                         // fixed when approved: days × the day rate
            $t->string('status', 10)->default('pending');                                     // pending | approved | rejected | paid
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable();
            $t->unsignedBigInteger('payroll_item_id')->nullable();
            $t->timestamps();
        });

        Schema::create('hr_comp_offs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->date('worked_on');                                                            // the weekly off / holiday that was worked
            $t->decimal('days', 3, 1)->default(1);                                            // 0.5 or 1
            $t->date('expires_on')->nullable();                                               // set when approved
            $t->string('status', 10)->default('pending');                                     // pending | approved | rejected
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'worked_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_comp_offs');
        Schema::dropIfExists('hr_leave_encashments');
        Schema::table('hr_leave_requests', fn (Blueprint $t) => $t->dropColumn('half_day_session'));
        Schema::table('hr_leave_types', fn (Blueprint $t) => $t->dropColumn(['accrual', 'carry_forward_days', 'encashable', 'is_comp_off', 'comp_off_valid_days']));
    }
};
