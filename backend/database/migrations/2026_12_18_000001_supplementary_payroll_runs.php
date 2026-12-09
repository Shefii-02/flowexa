<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A month can have more than one HR payroll run: the regular one (seq 0) and supplementary runs (seq 1, 2 …) for new joiners and arrears after release. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('hr_payroll_runs', function (Blueprint $t) {
            $t->unsignedSmallInteger('seq')->default(0)->after('period');
            $t->string('label', 120)->nullable()->after('seq');
        });
        Schema::table('hr_payroll_runs', function (Blueprint $t) {
            $t->dropUnique(['company_id', 'period']);
            $t->unique(['company_id', 'period', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::table('hr_payroll_runs', function (Blueprint $t) { $t->dropUnique(['company_id', 'period', 'seq']); });
        \Illuminate\Support\Facades\DB::table('hr_payroll_runs')->where('seq', '>', 0)->delete();
        Schema::table('hr_payroll_runs', function (Blueprint $t) { $t->unique(['company_id', 'period']); $t->dropColumn(['seq', 'label']); });
    }
};
