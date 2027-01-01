<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('hr_settings', function (Blueprint $t) {
            $t->boolean('clockin_gate_web')->default(false);   // full-screen Clock in / End break instead of the pages, on the web (off until HR enables it)
            $t->boolean('clockin_gate_app')->default(true);    // …and in the phone app, which has always done this
        });
        Schema::table('hr_attendance', function (Blueprint $t) {
            $t->timestamp('clockin_prompt_dismissed_for')->nullable();   // the clock-out the "Not now" was pressed for (so it does not come back until the next clock-out)
        });
    }

    public function down(): void
    {
        Schema::table('hr_settings', fn (Blueprint $t) => $t->dropColumn(['clockin_gate_web', 'clockin_gate_app']));
        Schema::table('hr_attendance', fn (Blueprint $t) => $t->dropColumn('clockin_prompt_dismissed_for'));
    }
};
