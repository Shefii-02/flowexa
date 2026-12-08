<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * India payroll: PF, ESI, professional tax, TDS on salary and gratuity on the Accounts payroll; salary advances / loans with monthly recovery;
 * and the switch that lets HR payroll post its release to the books.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('acc_employees', function (Blueprint $t) {
            $t->boolean('pf_applicable')->default(false)->after('allowance');
            $t->boolean('pf_cap_wage')->default(true)->after('pf_applicable');          // PF on wages up to the ceiling only (the usual choice)
            $t->boolean('esi_applicable')->default(false)->after('pf_cap_wage');
            $t->decimal('professional_tax', 10, 2)->default(0)->after('esi_applicable');   // fixed monthly amount for the employee's state
            $t->decimal('tds_monthly', 12, 2)->default(0)->after('professional_tax');     // monthly TDS on salary (set from the tax projection)
            $t->boolean('gratuity_applicable')->default(false)->after('tds_monthly');
            $t->string('uan', 20)->nullable()->after('gratuity_applicable');
            $t->string('esic_no', 20)->nullable()->after('uan');
            $t->string('pan', 10)->nullable()->after('esic_no');
        });

        Schema::table('acc_payroll_lines', function (Blueprint $t) {
            $t->decimal('pf_employee', 15, 2)->default(0);
            $t->decimal('pf_employer', 15, 2)->default(0);
            $t->decimal('esi_employee', 15, 2)->default(0);
            $t->decimal('esi_employer', 15, 2)->default(0);
            $t->decimal('professional_tax', 15, 2)->default(0);
            $t->decimal('tds', 15, 2)->default(0);
            $t->decimal('advance_recovery', 15, 2)->default(0);
            $t->decimal('gratuity_accrual', 15, 2)->default(0);
        });

        Schema::create('acc_employee_advances', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('employee_id')->index();
            $t->string('kind', 8)->default('advance');                 // advance | loan
            $t->date('given_on');
            $t->decimal('amount', 15, 2);
            $t->decimal('monthly_recovery', 15, 2);                    // taken from salary each month until recovered
            $t->decimal('recovered', 15, 2)->default(0);
            $t->string('status', 8)->default('open');                  // open | closed
            $t->unsignedBigInteger('account_ledger_id')->nullable();   // the bank / cash it was paid from
            $t->unsignedBigInteger('voucher_id')->nullable();          // the payment entry
            $t->string('notes')->nullable();
            $t->timestamps();
        });

        Schema::create('acc_advance_recoveries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('advance_id')->index();
            $t->unsignedBigInteger('run_id')->index();
            $t->unsignedBigInteger('line_id')->index();
            $t->decimal('amount', 15, 2);
        });

        Schema::table('hr_settings', function (Blueprint $t) {
            $t->boolean('post_payroll_to_accounts')->default(false);   // releasing HR payroll books it in Accounts
        });
        Schema::table('hr_payroll_runs', function (Blueprint $t) {
            $t->unsignedBigInteger('accounting_voucher_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hr_payroll_runs', fn (Blueprint $t) => $t->dropColumn('accounting_voucher_id'));
        Schema::table('hr_settings', fn (Blueprint $t) => $t->dropColumn('post_payroll_to_accounts'));
        Schema::dropIfExists('acc_advance_recoveries');
        Schema::dropIfExists('acc_employee_advances');
        Schema::table('acc_payroll_lines', fn (Blueprint $t) => $t->dropColumn(['pf_employee', 'pf_employer', 'esi_employee', 'esi_employer', 'professional_tax', 'tds', 'advance_recovery', 'gratuity_accrual']));
        Schema::table('acc_employees', fn (Blueprint $t) => $t->dropColumn(['pf_applicable', 'pf_cap_wage', 'esi_applicable', 'professional_tax', 'tds_monthly', 'gratuity_applicable', 'uan', 'esic_no', 'pan']));
    }
};
