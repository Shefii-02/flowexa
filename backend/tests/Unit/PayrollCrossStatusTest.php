<?php

namespace Tests\Unit;

use App\Modules\Accounts\Support\PayrollService as AccountsPayroll;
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
        Schema::create('hr_payroll_items', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('payroll_run_id'); $t->unsignedBigInteger('user_id')->nullable(); $t->timestamps(); });
        Schema::create('hr_payroll_runs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('period', 7); $t->unsignedInteger('seq')->default(0); $t->string('label')->nullable(); $t->string('status')->default('draft');
            $t->json('totals')->nullable(); $t->text('notes')->nullable(); $t->unsignedBigInteger('generated_by')->nullable(); $t->unsignedBigInteger('released_by')->nullable();
            $t->timestamp('released_at')->nullable(); $t->unsignedBigInteger('accounting_voucher_id')->nullable(); $t->timestamp('reviewed_at')->nullable(); $t->unsignedBigInteger('reviewed_by')->nullable(); $t->timestamps();
        });
    }

    public function test_the_reported_case_accounts_paid_while_hr_is_still_a_draft(): void
    {
        DB::table('acc_payroll_runs')->insert(['company_id' => 1, 'period' => '2026-12', 'status' => 'paid', 'paid_on' => '2026-12-17', 'created_at' => now(), 'updated_at' => now()]);
        $run = DB::table('hr_payroll_runs')->insertGetId(['company_id' => 1, 'period' => '2026-12', 'seq' => 0, 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_payroll_items')->insert(['payroll_run_id' => $run, 'user_id' => 7, 'created_at' => now(), 'updated_at' => now()]);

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

    private function guard(string $period): void
    {
        $svc = new AccountsPayroll(app(\App\Modules\Accounts\Support\AccountsService::class));
        $m = new \ReflectionMethod($svc, 'requireHrReleased');
        $m->setAccessible(true);
        $m->invoke($svc, 1, $period);
    }

    public function test_accounts_cannot_post_or_pay_a_month_while_its_hr_payroll_is_a_draft(): void
    {
        $run = DB::table('hr_payroll_runs')->insertGetId(['company_id' => 1, 'period' => '2026-12', 'seq' => 0, 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_payroll_items')->insert(['payroll_run_id' => $run, 'user_id' => 7, 'created_at' => now(), 'updated_at' => now()]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->expectExceptionMessage('Release the HR payroll for 2026-12 first');
        $this->guard('2026-12');
    }

    public function test_the_guard_lets_a_released_hr_payroll_and_a_month_without_one_through(): void
    {
        DB::table('hr_payroll_runs')->insert(['company_id' => 1, 'period' => '2026-11', 'seq' => 0, 'label' => null, 'status' => 'released', 'created_at' => now(), 'updated_at' => now()]);

        $this->guard('2026-11');   // released: fine
        $this->guard('2026-10');   // no HR payroll at all for that month: Accounts payroll works as it always did
        $this->assertTrue(true);
    }

    public function test_the_net_amounts_of_both_records_are_given_so_a_difference_can_be_seen(): void
    {
        DB::table('acc_payroll_runs')->insert(['company_id' => 1, 'period' => '2026-12', 'status' => 'paid', 'total_net' => 118500.5, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_payroll_runs')->insert(['company_id' => 1, 'period' => '2026-12', 'seq' => 0, 'status' => 'draft', 'totals' => json_encode(['net_pay' => 121000]), 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(118500.5, PayrollCrossStatus::accounts(1, ['2026-12'])['2026-12']['net']);
        $this->assertSame(121000.0, PayrollCrossStatus::hr(1, ['2026-12'])['2026-12']['net']);
    }

    public function test_an_empty_hr_draft_with_no_pay_lines_never_blocks_accounts(): void
    {
        DB::table('hr_payroll_runs')->insert(['company_id' => 1, 'period' => '2026-11', 'seq' => 0, 'label' => null, 'status' => 'draft', 'totals' => json_encode(['net_pay' => 0]), 'created_at' => now(), 'updated_at' => now()]);   // November: a draft, net 0, nobody on it

        $this->assertSame(0, PayrollCrossStatus::hr(1, ['2026-11'])['2026-11']['items']);
        $this->guard('2026-11');   // nothing to release, so the books are free to post
        $this->assertTrue(true);
    }
}
