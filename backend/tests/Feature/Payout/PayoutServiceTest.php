<?php

namespace Tests\Feature\Payout;

use App\Modules\Lead\Models\StaffLedger;
use App\Modules\Lead\Services\ContributionService;
use App\Modules\Lead\Services\LeadRoleService;
use App\Modules\Lead\Services\PayoutPolicy;
use App\Modules\Lead\Services\PayoutService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

class PayoutServiceTest extends ApprovalTestCase
{
    private const B = 12, C = 13, D = 14;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::B, self::C, self::D] as $id) { DB::table('users')->insert(['id' => $id, 'company_id' => self::CO, 'name' => "U$id", 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]); }
        Schema::create('crm_tasks', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->string('type')->default('followup'); $t->string('status')->default('open'); $t->string('title')->default('x'); $t->dateTime('due_at')->nullable(); $t->dateTime('completed_at')->nullable(); $t->timestamps(); });
        foreach (['2027_01_20_000001_create_lead_roles', '2027_01_21_000001_create_admission_snapshots', '2027_01_22_000001_create_payout_tables'] as $m) { (require base_path("database/migrations/{$m}.php"))->up(); }
    }

    private function policy(array $o = []): array
    {
        return (new PayoutPolicy())->publish(self::CO, array_replace_recursive(['commission_enabled' => true, 'commission' => ['percent' => 10, 'basis' => 'collected']], $o), 1);
    }

    /** Staff A owns and closes a ₹20,000 admission. */
    private function admission(array $roles = []): \App\Models\Lead
    {
        $lead = $this->lead(true, 'enrolled', 20000);
        $svc = app(LeadRoleService::class);
        foreach ($roles ?: ['owner' => [self::STAFF], 'closer' => [self::STAFF]] as $role => $users) { foreach ($users as $u) { $svc->add($lead, $role, $u, null, null); } }
        return $lead;
    }

    private function money(string $ref = null): array
    {
        $rows = StaffLedger::when($ref, fn ($q) => $q->where('payment_ref', $ref))->where('amount', '!=', 0)->get()->map(fn ($r) => [(int) $r->user_id, $r->role, (float) $r->amount])->all();
        usort($rows, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);   // by person, then role
        return $rows;
    }

    private function snap($lead): void { app(ContributionService::class)->snapshot($lead); }

    public function test_instalments_each_make_their_own_pool_split_by_the_saved_allocation(): void
    {
        $this->policy();
        $lead = $this->admission(); $this->snap($lead);
        $svc = app(PayoutService::class);
        foreach ([['inst:1', 10000], ['inst:2', 5000], ['inst:3', 5000]] as [$ref, $amt]) { $svc->onPayment($lead, $ref, $amt, self::LEAD_BOSS); }
        $this->assertEqualsWithDelta(2000, StaffLedger::where('lead_id', $lead->id)->sum('amount'), 0.001);   // 1000 + 500 + 500
        $this->assertEqualsWithDelta(1000, StaffLedger::where('payment_ref', 'inst:1')->sum('amount'), 0.001);
        $this->assertSame([[self::STAFF, 'closer', 200.0], [self::STAFF, 'owner', 800.0]], $this->money('inst:1'));   // 60 + folded 20 = 80%, closer 20%
    }

    public function test_several_contributors_share_each_pool(): void
    {
        $this->policy();
        $lead = $this->admission(['owner' => [self::STAFF], 'follow_up' => [self::B, self::C], 'closer' => [self::D]]);
        foreach ([self::B => 3, self::C => 1] as $u => $n) { for ($i = 0; $i < $n; $i++) { DB::table('crm_tasks')->insert(['company_id' => self::CO, 'lead_id' => $lead->id, 'assigned_to' => $u, 'type' => 'followup', 'status' => 'done', 'created_at' => now(), 'updated_at' => now()]); } }
        $this->snap($lead);
        app(PayoutService::class)->onPayment($lead, 'inst:1', 10000, 1);
        $this->assertSame([[self::STAFF, 'owner', 600.0], [self::B, 'follow_up', 150.0], [self::C, 'follow_up', 50.0], [self::D, 'closer', 200.0]], $this->money());
    }

    public function test_the_same_payment_is_never_paid_twice(): void
    {
        $this->policy();
        $lead = $this->admission(); $this->snap($lead);
        $svc = app(PayoutService::class);
        $svc->onPayment($lead, 'inst:1', 10000, 1); $svc->onPayment($lead, 'inst:1', 10000, 1);
        $this->assertSame(2, StaffLedger::count());
    }

    public function test_unpaid_money_and_small_payments_earn_nothing(): void
    {
        $this->policy(['commission' => ['min_payment_amount' => 500]]);
        $lead = $this->admission(); $this->snap($lead);
        $svc = app(PayoutService::class);
        $svc->onAdmission($lead);                       // collected basis: approval alone pays nothing
        $svc->onPayment($lead, 'inst:1', 499, 1);       // below the minimum
        $svc->onPayment($lead, 'inst:2', 0, 1);
        $this->assertSame(0, StaffLedger::where('amount', '!=', 0)->count());   // no commission (target credit is posted at the admission)
    }

    public function test_modes_are_independent_and_both_makes_separate_rows(): void
    {
        $this->policy(['points_enabled' => true, 'commission_enabled' => false, 'points' => ['per_admission' => 10]]);
        $lead = $this->admission(); $this->snap($lead);
        $svc = app(PayoutService::class);
        $svc->onAdmission($lead); $svc->onPayment($lead, 'inst:1', 10000, 1);
        $this->assertEqualsWithDelta(10, StaffLedger::sum('points'), 0.001);
        $this->assertEqualsWithDelta(0, StaffLedger::sum('amount'), 0.001);

        $this->policy(['points_enabled' => true, 'commission_enabled' => true]);   // switch to both: only future transactions
        $svc->onPayment($lead, 'inst:2', 5000, 1);
        $this->assertEqualsWithDelta(500, StaffLedger::where('payment_ref', 'inst:2')->sum('amount'), 0.001);
        $this->assertSame(['points', 'both'], StaffLedger::orderBy('id')->get()->pluck('mode')->unique()->values()->all());
        $this->assertSame(0, StaffLedger::where('points', '>', 0)->where('amount', '>', 0)->count());   // points and money live on separate rows
    }

    public function test_a_policy_change_applies_only_to_later_payments(): void
    {
        $this->policy();                                                     // 10%, version 1
        $lead = $this->admission(); $this->snap($lead);
        $svc = app(PayoutService::class);
        $svc->onPayment($lead, 'inst:1', 10000, 1);
        $this->policy(['commission' => ['percent' => 12]]);                  // version 2
        $svc->onPayment($lead, 'inst:2', 5000, 1);
        $this->assertEqualsWithDelta(1000, StaffLedger::where('payment_ref', 'inst:1')->sum('amount'), 0.001);   // untouched
        $this->assertEqualsWithDelta(600, StaffLedger::where('payment_ref', 'inst:2')->sum('amount'), 0.001);
        $this->assertSame([1, 2], [(int) StaffLedger::where('payment_ref', 'inst:1')->value('policy_version'), (int) StaffLedger::where('payment_ref', 'inst:2')->value('policy_version')]);
    }

    public function test_a_cancelled_payment_and_a_partial_refund_are_reversed_not_deleted(): void
    {
        $this->policy();
        $lead = $this->admission(); $this->snap($lead);
        $svc = app(PayoutService::class);
        $svc->onPayment($lead, 'inst:1', 10000, 1); $svc->onPayment($lead, 'inst:2', 5000, 1);
        $svc->onRefund('inst:2', 2000, 1);                                   // 40% of that payment given back
        $this->assertEqualsWithDelta(500 - 200, StaffLedger::where('payment_ref', 'inst:2')->sum('amount'), 0.001);
        $svc->onPaymentVoided('inst:1', 1);                                  // cancelled in full
        $this->assertEqualsWithDelta(0, StaffLedger::where('payment_ref', 'inst:1')->sum('amount'), 0.001);
        $this->assertSame(4 + 2 + 2, StaffLedger::count());                  // credits + refund reversals + voids, nothing removed
        $svc->onRefund('inst:2', 99999, 1);                                  // more than was paid: capped
        $this->assertEqualsWithDelta(0, StaffLedger::where('payment_ref', 'inst:2')->sum('amount'), 0.001);
    }

    public function test_course_fee_and_fixed_bases_pay_at_the_admission(): void
    {
        $this->policy(['commission' => ['basis' => 'course_fee', 'percent' => 10]]);
        $lead = $this->admission(); $this->snap($lead);
        app(PayoutService::class)->onAdmission($lead);
        $this->assertEqualsWithDelta(2000, StaffLedger::sum('amount'), 0.001);
        StaffLedger::query()->getConnection()->table('staff_ledger')->delete();
        $this->policy(['commission' => ['basis' => 'fixed', 'fixed_amount' => 750]]);
        $lead2 = $this->admission(); $this->snap($lead2);
        app(PayoutService::class)->onAdmission($lead2);
        $this->assertEqualsWithDelta(750, StaffLedger::sum('amount'), 0.001);
    }

    public function test_staff_rate_beats_course_rate_beats_the_default(): void
    {
        $this->policy(['commission' => ['percent' => 10, 'course_rules' => [1 => ['percent' => 15]], 'staff_rules' => [self::STAFF => ['percent' => 20]]]]);
        $lead = $this->admission(['owner' => [self::STAFF], 'closer' => [self::B]]); $this->snap($lead);
        app(PayoutService::class)->onPayment($lead, 'inst:1', 10000, 1);
        // base 10,000: owner (80%) at the staff rate 20% → 1,600; closer (20%) at the course rate 15% → 300
        $this->assertSame([[self::STAFF, 'owner', 1600.0], [self::B, 'closer', 300.0]], $this->money());
    }

    public function test_nothing_is_made_before_the_effective_date_or_when_automatic_generation_is_off(): void
    {
        $this->policy(['effective_from' => now()->addDays(5)->toDateString()]);
        $lead = $this->admission(); $this->snap($lead);
        app(PayoutService::class)->onPayment($lead, 'inst:1', 10000, 1);
        $this->assertSame(0, StaffLedger::count());
        $this->policy(['advanced' => ['auto_generate' => false]]);
        app(PayoutService::class)->onPayment($lead, 'inst:1', 10000, 1);
        $this->assertSame(0, StaffLedger::count());
    }

    public function test_commission_held_for_approval_is_released_even_when_the_lead_object_is_stale(): void
    {
        DB::table('companies')->where('id', self::CO)->update(['settings' => json_encode(['lead_rules' => ['count_approved_only' => true]])]);
        $this->policy(['commission' => ['basis' => 'course_fee', 'percent' => 10]]);
        $lead = $this->lead(false, 'enrolled', 20000);                       // not approved yet
        app(LeadRoleService::class)->add($lead, 'owner', self::STAFF, null, null);
        app(PayoutService::class)->onPayment($lead, 'inst:1', 5000, 1);       // basis is course_fee: payments earn nothing
        $this->assertSame(0, StaffLedger::count());
        $stale = $lead->replicate(); $stale->id = $lead->id; $stale->exists = true;   // what the bulk auto-approval holds: verified_at still empty
        DB::table('leads')->where('id', $lead->id)->update(['verified_at' => now()]);
        app(PayoutService::class)->onAdmission($stale);
        $this->assertEqualsWithDelta(2000, StaffLedger::sum('amount'), 0.001);
        $this->assertSame(['earned'], StaffLedger::where('amount', '>', 0)->pluck('status')->unique()->values()->all());   // not stuck as pending
    }
}
