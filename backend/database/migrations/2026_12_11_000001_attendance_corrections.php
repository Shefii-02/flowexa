<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Missed punches: auto clock-out, regularisation requests a manager approves. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('hr_attendance', function (Blueprint $t) {
            $t->boolean('clock_out_auto')->default(false);   // the system closed the day at the scheduled end because nobody clocked out
        });
        Schema::table('hr_settings', function (Blueprint $t) {
            $t->boolean('auto_clock_out_enabled')->default(false);
            $t->unsignedSmallInteger('auto_clock_out_after_minutes')->default(120);   // how long after the scheduled end before a still-open day is closed
        });
        Schema::create('hr_regularizations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->date('work_date');
            $t->time('clock_in_time')->nullable();    // the corrected punches (either may be left as it was)
            $t->time('clock_out_time')->nullable();
            $t->string('reason', 500);
            $t->string('status', 10)->default('pending');   // pending | approved | rejected
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable();
            $t->unsignedBigInteger('attendance_id')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_regularizations');
        Schema::table('hr_settings', fn (Blueprint $t) => $t->dropColumn(['auto_clock_out_enabled', 'auto_clock_out_after_minutes']));
        Schema::table('hr_attendance', fn (Blueprint $t) => $t->dropColumn('clock_out_auto'));
    }
};
