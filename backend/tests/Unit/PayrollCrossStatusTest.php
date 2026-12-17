<?php

namespace Tests\Unit;

use App\Modules\Hr\Support\PayrollCrossStatus;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The Accounts payroll and the HR payroll are separate records of the same month: each screen can now see the other's status. */
class PayrollCrossStatusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('acc_payroll_runs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('period', 7); $t->string('status')->default('draft'); $t->decimal('total_gross', 14, 2)->default(0);
            $t->decimal('total_deductions', 14, 2)->default(0); $t->decimal('total_net', 14, 2)->default(0); $t->decimal('total_provisions', 14, 2)->default(0);
            $t->unsignedBigInteger('voucher_id')->nullable(); $t->unsignedBigInteger('payment_voucher_id')->nullable(); $t->date('paid_on')->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
        Schema::create('hr_payroll_runs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('period', 7); $t->unsignedInteger('seq')->default(0); $t->string('label')->nullable(); $t->string('status')->default('draft');
            $t->json('totals')->nullable(); $t->text('notes')->nullable(); $t->unsignedBigInteger('generated_by')->nullable(); $t->unsignedBigInteger('released_by')->nullable();
            $t->timestamp('released_at')->nullable(); $t->unsignedBigInteger('accounting_voucher_id')->nullable(); $t->timestamp('reviewed_at')->nullable(); $t->unsignedBigInteger('reviewed_by')->nullable(); $t->timestamps();
        });
    }

    public function test_the_reported_case_accounts_paid_while_hr_is_still_a_draft(): void
    {
        DB::table('acc_payroll_runs')->insert(['company_id' => 1, 'period' => '2026-12', 'status' => 'paid', 'paid_on' => '2026-12-17', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_payroll_runs')->insert(['company_id' => 1, 'period' => '2026-12', 'seq' => 0, 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);

        $acc = PayrollCrossStatus::accounts(1, ['2026-12']);
        $hr = PayrollCrossStatus::hr(1, ['2026-12']);

        $this->assertSame('paid', $acc['2026-12']['status']);
        $this->assertSame('2026-12-17', $acc['2026-12']['paid_on']);
        $this->assertSame('draft', $hr['2026-12']['status']);
        $this->assertNull($hr['2026-12']['released_at']);   // so "no payslip released" is stated, not inferred
    }

    public function test_only_this_company_and_only_the_main_hr_run_are_compared(): void
    {
        DB::table('acc_payroll_runs')->insert(['company_id' => 2, 'period' => '2026-12', 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_payroll_runs')->insert([
            ['company_id' => 1, 'period' => '2026-12', 'seq' => 1, 'label' => 'Supplementary', 'status' => 'released', 'created_at' => now(), 'updated_at' => now()],   // a supplementary run is not "the month"
            ['company_id' => 2, 'period' => '2026-12', 'seq' => 0, 'label' => null, 'status' => 'released', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->assertSame([], PayrollCrossStatus::accounts(1, ['2026-12']));   // another company's Accounts run is never shown
        $this->assertSame([], PayrollCrossStatus::hr(1, ['2026-12']));
    }

    public function test_no_periods_or_missing_tables_give_nothing_to_compare(): void
    {
        $this->assertSame([], PayrollCrossStatus::accounts(1, []));
        Schema::drop('acc_payroll_runs');
        $this->assertSame([], PayrollCrossStatus::accounts(1, ['2026-12']));   // a company without the Accounts tables is not an error
    }
}
