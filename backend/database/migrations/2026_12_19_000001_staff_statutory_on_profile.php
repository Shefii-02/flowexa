<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One salary master: the staff member's HR pay record also carries PF / ESI / professional tax and the basic-pay share.
 * HR payroll deducts them, and a linked Accounts payroll employee reads salary and these settings from here instead of keeping its own copy.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('hr_staff_profiles', function (Blueprint $t) {
            $t->boolean('pf_applicable')->default(false);
            $t->boolean('pf_cap_wage')->default(true);
            $t->boolean('esi_applicable')->default(false);
            $t->decimal('professional_tax', 8, 2)->default(0);
            $t->unsignedTinyInteger('basic_percent')->default(50);   // the part of the monthly salary that is "basic" (PF is on basic)
        });
        // people already linked to an Accounts employee keep the settings they have there
        if (Schema::hasTable('acc_employees')) {
            foreach (DB::table('acc_employees')->whereNotNull('user_id')->get(['company_id', 'user_id', 'basic', 'allowance', 'pf_applicable', 'pf_cap_wage', 'esi_applicable', 'professional_tax']) as $e) {
                $gross = (float) $e->basic + (float) $e->allowance;
                DB::table('hr_staff_profiles')->where('company_id', $e->company_id)->where('user_id', $e->user_id)->update([
                    'pf_applicable' => (bool) $e->pf_applicable, 'pf_cap_wage' => (bool) $e->pf_cap_wage, 'esi_applicable' => (bool) $e->esi_applicable,
                    'professional_tax' => (float) $e->professional_tax, 'basic_percent' => $gross > 0 ? max(1, min(100, (int) round($e->basic / $gross * 100))) : 50,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('hr_staff_profiles', fn (Blueprint $t) => $t->dropColumn(['pf_applicable', 'pf_cap_wage', 'esi_applicable', 'professional_tax', 'basic_percent']));
    }
};
