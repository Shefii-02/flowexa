<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('hr_settings', function (Blueprint $t) {
            $t->unsignedSmallInteger('wfh_days_per_month')->nullable();   // null = no limit, 0 = work from home is not offered, N = at most N days a month per person
        });
    }

    public function down(): void
    {
        Schema::table('hr_settings', fn (Blueprint $t) => $t->dropColumn('wfh_days_per_month'));
    }
};
