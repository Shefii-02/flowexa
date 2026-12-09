<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A month can have more than one HR payroll run: the regular one (seq 0) and supplementary runs (seq 1, 2 …) for new joiners and arrears after release.
 * Safe to re-run: MySQL cannot roll a failed DDL back, so every step checks what is already there. The new unique index is added BEFORE the old one is
 * dropped — the company_id foreign key needs an index that starts with company_id at all times.
 */
return new class extends Migration {
    private function hasIndex(string $name): bool
    {
        return collect(DB::select('SHOW INDEX FROM hr_payroll_runs'))->contains(fn ($i) => $i->Key_name === $name);
    }

    public function up(): void
    {
        if (!Schema::hasColumn('hr_payroll_runs', 'seq')) {
            Schema::table('hr_payroll_runs', function (Blueprint $t) {
                $t->unsignedSmallInteger('seq')->default(0)->after('period');
            });
        }
        if (!Schema::hasColumn('hr_payroll_runs', 'label')) {
            Schema::table('hr_payroll_runs', function (Blueprint $t) {
                $t->string('label', 120)->nullable()->after('seq');
            });
        }
        if (!$this->hasIndex('hr_payroll_runs_company_id_period_seq_unique')) {
            Schema::table('hr_payroll_runs', fn (Blueprint $t) => $t->unique(['company_id', 'period', 'seq']));
        }
        if ($this->hasIndex('hr_payroll_runs_company_id_period_unique')) {
            Schema::table('hr_payroll_runs', fn (Blueprint $t) => $t->dropUnique(['company_id', 'period']));
        }
    }

    public function down(): void
    {
        DB::table('hr_payroll_runs')->where('seq', '>', 0)->delete();
        if (!$this->hasIndex('hr_payroll_runs_company_id_period_unique')) {
            Schema::table('hr_payroll_runs', fn (Blueprint $t) => $t->unique(['company_id', 'period']));
        }
        if ($this->hasIndex('hr_payroll_runs_company_id_period_seq_unique')) {
            Schema::table('hr_payroll_runs', fn (Blueprint $t) => $t->dropUnique(['company_id', 'period', 'seq']));
        }
        Schema::table('hr_payroll_runs', function (Blueprint $t) {
            if (Schema::hasColumn('hr_payroll_runs', 'label')) { $t->dropColumn('label'); }
            if (Schema::hasColumn('hr_payroll_runs', 'seq')) { $t->dropColumn('seq'); }
        });
    }
};
