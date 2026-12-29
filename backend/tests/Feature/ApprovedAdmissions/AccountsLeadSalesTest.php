<?php

namespace Tests\Feature\ApprovedAdmissions;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Accounts → Lead sales & customer dues: what was converted, collected, still owed, and whether it is confirmed. */
class AccountsLeadSalesTest extends ApprovalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('crm_tasks', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->string('type')->default('followup'); $t->string('status')->default('open'); $t->dateTime('due_at')->nullable(); $t->timestamps(); });
        Schema::create('lead_activities', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id'); $t->dateTime('happened_at')->nullable(); $t->timestamps(); });
        Schema::table('leads', function (Blueprint $t) { if (! Schema::hasColumn('leads', 'cost')) { $t->decimal('cost', 12, 2)->nullable(); } });
        (require base_path('database/migrations/2026_11_26_000005_create_lead_installments.php'))->up();
        $this->withoutMiddleware();
        $this->actingAs(User::find(self::LEAD_BOSS));
    }

    public function test_the_report_totals_collections_dues_and_confirmation_per_staff(): void
    {
        $full = $this->lead(true, 'enrolled', 20000); $this->sale($full, 20000);                              // paid in one go, confirmed
        $inst = $this->lead(false, 'enrolled', 3000);                                                         // 3 × 1000, waiting for confirmation
        $plan = DB::table('lead_installment_plans')->insertGetId(['company_id' => self::CO, 'lead_id' => $inst->id, 'total_amount' => 3000, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[1, now()->subDays(40), 'paid'], [2, now()->subDays(10), 'pending'], [3, now()->addDays(20), 'pending']] as [$seq, $due, $st]) {
            $id = DB::table('lead_installments')->insertGetId(['company_id' => self::CO, 'plan_id' => $plan, 'lead_id' => $inst->id, 'seq' => $seq, 'due_date' => $due->toDateString(), 'amount' => 1000, 'status' => $st, 'created_at' => now(), 'updated_at' => now()]);
            if ($st === 'paid') { DB::table('lead_installment_payments')->insert(['company_id' => self::CO, 'installment_id' => $id, 'lead_id' => $inst->id, 'amount' => 1000, 'paid_on' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]); }
        }
        DB::table('crm_tasks')->insert(['company_id' => self::CO, 'lead_id' => $inst->id, 'type' => 'followup', 'status' => 'open', 'due_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);

        $r = $this->getJson('/api/v1/accounts/lead-sales')->assertOk()->json();
        $this->assertSame(2, $r['totals']['admissions']);
        $this->assertEquals(23000, $r['totals']['deal_value']);
        $this->assertEquals(21000, $r['totals']['collected']);                                                // 20000 + the first instalment
        $this->assertEquals(2000, $r['totals']['balance']);
        $this->assertEquals(1000, $r['totals']['overdue']);                                                   // instalment 2 is past due
        $this->assertSame(1, $r['totals']['pending']); $this->assertSame(1, $r['totals']['approved']);
        $this->assertCount(1, $r['by_staff']);
        $this->assertSame('Staff', $r['by_staff'][0]['staff']);
        $row = collect($r['data'])->firstWhere('lead_id', $inst->id);
        $this->assertSame('installment', $row['mode']);
        $this->assertSame(2, $row['next_due']['seq']);                                                        // the overdue one comes first
        $this->assertNotNull($row['next_followup_at']);
        $this->assertCount(1, $this->getJson('/api/v1/accounts/lead-sales?status=pending')->json('data'));

        $d = $this->getJson('/api/v1/accounts/customer-dues?view=overdue')->assertOk()->json();
        $this->assertSame(1, $d['summary']['overdue_customers']);
        $this->assertEquals(1000, $d['summary']['overdue_amount']);
        $this->assertCount(1, $d['data']);
        $this->assertEquals(2000, $d['data'][0]['balance']);
        $this->assertGreaterThanOrEqual(10, $d['data'][0]['days_overdue']);
        $this->assertSame('pending', $d['data'][0]['confirmation']);
        $this->assertEquals(1000, $this->getJson('/api/v1/accounts/customer-dues?view=upcoming')->json('summary.upcoming_amount'));   // instalment 3, due in 20 days
    }

    public function test_the_purchase_amount_is_the_whole_price_for_one_time_and_the_first_payment_for_installments(): void
    {
        $one = $this->lead(true, 'enrolled', 20000); $this->sale($one, 20000);
        $this->assertEquals(20000, $one->purchaseAmount());

        $inst = $this->lead(true, 'enrolled', 3000);
        $this->assertNull($inst->purchaseAmount());                                                          // nothing paid yet
        $plan = DB::table('lead_installment_plans')->insertGetId(['company_id' => self::CO, 'lead_id' => $inst->id, 'total_amount' => 3000, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $i1 = DB::table('lead_installments')->insertGetId(['company_id' => self::CO, 'plan_id' => $plan, 'lead_id' => $inst->id, 'seq' => 1, 'due_date' => today()->toDateString(), 'amount' => 1000, 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lead_installment_payments')->insert(['company_id' => self::CO, 'installment_id' => $i1, 'lead_id' => $inst->id, 'amount' => 1000, 'paid_on' => today()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertEquals(1000, $inst->purchaseAmount());                                                  // the first payment, not the whole 3000
    }
}
