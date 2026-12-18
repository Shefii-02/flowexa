<?php

namespace Tests\Unit;

use App\Modules\Hr\Models\HrPayrollRun;
use App\Modules\Hr\Support\PayrollCompare;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** HR payroll vs Accounts payroll of the same month, person by person, with the part that differs named. */
class PayrollCompareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); $t->softDeletes(); });
        Schema::create('hr_payroll_runs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('period', 7); $t->unsignedInteger('seq')->default(0); $t->string('label')->nullable(); $t->string('status')->default('draft');
            $t->json('totals')->nullable(); $t->text('notes')->nullable(); $t->unsignedBigInteger('generated_by')->nullable(); $t->unsignedBigInteger('released_by')->nullable();
            $t->timestamp('released_at')->nullable(); $t->unsignedBigInteger('accounting_voucher_id')->nullable(); $t->timestamp('reviewed_at')->nullable(); $t->unsignedBigInteger('reviewed_by')->nullable(); $t->timestamps();
        });
        Schema::create('hr_payroll_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('payroll_run_id'); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('user_id');
            foreach (['present_days', 'paid_leave_days', 'unpaid_leave_days', 'absent_days', 'late_days', 'worked_hours', 'overtime_hours', 'base_pay', 'overtime_pay', 'incentive_pay', 'allowances', 'deductions', 'gross_pay', 'net_pay'] as $c) { $t->decimal($c, 12, 2)->default(0); }
            $t->json('adjustments')->nullable(); $t->json('computed')->nullable(); $t->timestamps();
        });
        Schema::create('acc_payroll_runs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('period', 7); $t->string('status')->default('draft'); $t->decimal('total_gross', 14, 2)->default(0); $t->decimal('total_deductions', 14, 2)->default(0);
            $t->decimal('total_net', 14, 2)->default(0); $t->decimal('total_provisions', 14, 2)->default(0); $t->unsignedBigInteger('voucher_id')->nullable(); $t->unsignedBigInteger('payment_voucher_id')->nullable();
            $t->date('paid_on')->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
        Schema::create('acc_employees', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id')->nullable(); $t->string('name'); $t->timestamps(); });
        Schema::create('acc_payroll_lines', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('run_id'); $t->unsignedBigInteger('employee_id');
            foreach (['basic', 'allowance', 'commission', 'unpaid_days', 'unpaid_deduction', 'other_deductions', 'net', 'leave_accrual', 'ticket_accrual', 'eos_accrual', 'pf_employee', 'pf_employer', 'esi_employee', 'esi_employer', 'professional_tax', 'tds', 'advance_recovery', 'gratuity_accrual'] as $c) { $t->decimal($c, 12, 2)->default(0); }
            $t->text('notes')->nullable(); $t->timestamps();
        });
    }

    private function user(int $id, string $name): void { DB::table('users')->insert(['id' => $id, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]); }

    private function hrItem(int $run, int $uid, array $a): void
    {
        DB::table('hr_payroll_items')->insert(array_merge(['payroll_run_id' => $run, 'company_id' => 1, 'user_id' => $uid, 'adjustments' => json_encode([]), 'created_at' => now(), 'updated_at' => now()], $a));
    }

    private function accLine(int $run, int $uid, string $name, array $a): void
    {
        $emp = DB::table('acc_employees')->insertGetId(['company_id' => 1, 'user_id' => $uid, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('acc_payroll_lines')->insert(array_merge(['run_id' => $run, 'employee_id' => $emp, 'created_at' => now(), 'updated_at' => now()], $a));
    }

    public function test_it_names_the_part_that_makes_each_persons_net_differ(): void
    {
        foreach ([[1, 'Priya'], [2, 'Arun'], [3, 'Meera'], [4, 'Divya']] as [$id, $n]) { $this->user($id, $n); }
        $hrRun = DB::table('hr_payroll_runs')->insertGetId(['company_id' => 1, 'period' => '2026-12', 'seq' => 0, 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        $accRun = DB::table('acc_payroll_runs')->insertGetId(['company_id' => 1, 'period' => '2026-12', 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);

        // Priya: HR adds a 5,000 incentive and a 2,000 expense reimbursement that Accounts did not have
        $this->hrItem($hrRun, 1, ['base_pay' => 30000, 'incentive_pay' => 5000, 'adjustments' => json_encode([['label' => 'Expense reimbursement', 'amount' => 2000]]), 'deductions' => 0, 'gross_pay' => 37000, 'net_pay' => 37000]);
        $this->accLine($accRun, 1, 'Priya', ['basic' => 25000, 'allowance' => 5000, 'commission' => 0, 'net' => 30000]);
        // Arun: the wages agree, but HR deducts a 1,500 late penalty plus a loan recovery, Accounts only a 500 PF
        $this->hrItem($hrRun, 2, ['base_pay' => 20000, 'deductions' => 2000, 'gross_pay' => 20000, 'net_pay' => 18000]);
        $this->accLine($accRun, 2, 'Arun', ['basic' => 20000, 'pf_employee' => 500, 'net' => 19500]);
        // Meera: identical
        $this->hrItem($hrRun, 3, ['base_pay' => 15000, 'gross_pay' => 15000, 'net_pay' => 15000]);
        $this->accLine($accRun, 3, 'Meera', ['basic' => 15000, 'net' => 15000]);
        // Divya: only in HR
        $this->hrItem($hrRun, 4, ['base_pay' => 10000, 'gross_pay' => 10000, 'net_pay' => 10000]);

        $r = PayrollCompare::forRun(HrPayrollRun::find($hrRun));

        $this->assertSame('paid', $r['accounts_status']);
        $this->assertSame(37000.0 + 18000 + 15000 + 10000, $r['hr_net']);
        $this->assertSame(30000.0 + 19500 + 15000, $r['accounts_net']);
        $by = collect($r['rows'])->keyBy('name');

        $this->assertSame(['Divya', 'Priya', 'Arun', 'Meera'], collect($r['rows'])->pluck('name')->all());   // biggest gap first
        $this->assertSame(10000.0 + 7000 - 1500, $r['difference']);

        // Priya: wages agree; the whole 7,000 is the HR incentive (5,000) and the reimbursement (2,000)
        $this->assertSame('differs', $by['Priya']['status']);
        $this->assertSame(['Incentive / commission' => 5000.0, 'Leave encashment, reimbursements, arrears (HR extras)' => 2000.0], collect($by['Priya']['parts'])->pluck('difference', 'label')->all());

        // Arun: wages agree; the -1,500 is deductions only
        $this->assertSame(['Deductions (late penalty, PF, ESI, tax, loans / advances)' => -1500.0], collect($by['Arun']['parts'])->pluck('difference', 'label')->all());

        // Meera matches, Divya has no Accounts line at all
        $this->assertSame('same', $by['Meera']['status']);
        $this->assertSame([], $by['Meera']['parts']);
        $this->assertSame('only_in_hr', $by['Divya']['status']);
        $this->assertNull($by['Divya']['accounts_net']);
    }
}
