<?php

namespace Tests\Feature\Payout;

use App\Modules\Lead\Models\StaffLedger;
use App\Modules\Lead\Services\LeadRoleService;
use App\Modules\Lead\Services\LedgerService;
use App\Modules\Lead\Services\PayoutPolicy;
use App\Modules\Lead\Services\PayoutService;
use App\Modules\Lead\Services\SplitApprovalService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

class SplitApprovalTest extends ApprovalTestCase
{
    private const B = 12, C = 13;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::B, self::C] as $id) { DB::table('users')->insert(['id' => $id, 'company_id' => self::CO, 'name' => "U$id", 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]); }
        Schema::create('crm_tasks', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->string('type')->default('followup'); $t->string('status')->default('open'); $t->string('title')->default('x'); $t->dateTime('due_at')->nullable(); $t->dateTime('completed_at')->nullable(); $t->timestamps(); });
        Schema::create('lead_installment_payments', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('lead_id'); $t->decimal('amount', 12, 2); $t->dateTime('reversed_at')->nullable(); });
        foreach (['2027_01_20_000001_create_lead_roles', '2027_01_21_000001_create_admission_snapshots', '2027_01_22_000001_create_payout_tables', '2027_01_23_000001_create_admission_splits'] as $m) { (require base_path("database/migrations/{$m}.php"))->up(); }
    }

    private function policy(bool $required = true): void
    {
        (new PayoutPolicy())->publish(self::CO, ['points_enabled' => true, 'commission_enabled' => true, 'points' => ['per_admission' => 100], 'commission' => ['percent' => 10, 'basis' => 'collected'], 'contribution' => ['split_approval_required' => $required]], 1);
    }

    private function team(): \App\Models\Lead
    {
        $lead = $this->lead(true, 'enrolled', 20000);
        $r = app(LeadRoleService::class);
        $r->add($lead, 'owner', self::STAFF, null, null); $r->add($lead, 'follow_up', self::B, null, null); $r->add($lead, 'closer', self::C, null, null);
        return $lead;
    }

    private function rows(array $targets, array $points, array $commission): array
    {
        $out = [];
        foreach ([[self::STAFF, 'owner'], [self::B, 'follow_up'], [self::C, 'closer']] as $i => [$u, $role]) { $out[] = ['user_id' => $u, 'role' => $role, 'target' => $targets[$i], 'points' => $points[$i], 'commission' => $commission[$i]]; }
        return $out;
    }

    public function test_a_single_contributor_admission_needs_no_approval(): void
    {
        $this->policy();
        $lead = $this->lead(true, 'enrolled', 20000);
        app(LeadRoleService::class)->add($lead, 'owner', self::STAFF, null, null);
        app(PayoutService::class)->onAdmission($lead);
        $this->assertSame(0, DB::table('admission_splits')->count());
        $this->assertEqualsWithDelta(100, StaffLedger::sum('points'), 0.001);
    }

    public function test_a_multi_contributor_admission_waits_and_nothing_is_posted_until_it_is_approved(): void
    {
        $this->policy();
        $lead = $this->team(); $svc = app(PayoutService::class);
        $svc->onAdmission($lead); $svc->onAdmission($lead);                  // twice: still one request
        $svc->onPayment($lead, 'inst:1', 10000, 1);
        $this->assertSame(1, DB::table('admission_splits')->where('status', 'pending')->count());
        $this->assertSame(0, StaffLedger::count());
        $this->assertSame(['requested'], DB::table('admission_split_events')->pluck('event')->all());
    }

    public function test_approval_posts_each_category_by_its_own_percentages_and_catches_up_earlier_payments(): void
    {
        $this->policy();
        $lead = $this->team(); $svc = app(PayoutService::class); $splits = app(SplitApprovalService::class);
        $svc->onAdmission($lead);
        DB::table('lead_installment_payments')->insert(['lead_id' => $lead->id, 'amount' => 10000]);   // inst:1 is really in the books
        $svc->onPayment($lead, 'inst:1', 10000, 1);                          // collected before the decision: waits
        $split = DB::table('admission_splits')->first();
        $splits->approve($split->id, $this->rows([50, 25, 25], [60, 20, 20], [80, 10, 10]), 'B did most calls', 1);

        $by = fn (string $col, string $ref = null) => StaffLedger::where($col, '>', 0)->when($ref, fn ($q) => $q->where('payment_ref', $ref))->get()->mapWithKeys(fn ($e) => [(int) $e->user_id => (float) $e->$col])->sortKeys()->all();
        $this->assertSame([self::STAFF => 10000.0, self::B => 5000.0, self::C => 5000.0], $by('target_credit'));   // 50 / 25 / 25 of the ₹20,000 sale
        $this->assertSame([self::STAFF => 60.0, self::B => 20.0, self::C => 20.0], $by('points'));
        $this->assertSame([self::STAFF => 800.0, self::B => 100.0, self::C => 100.0], $by('amount', 'inst:1'));   // 80 / 10 / 10 of the ₹1,000 pool
        $this->assertSame('approved', DB::table('admission_splits')->value('status'));
        $this->assertSame(['requested', 'approved'], DB::table('admission_split_events')->orderBy('id')->pluck('event')->all());
        $this->assertSame('B did most calls', DB::table('admission_splits')->value('decision_note'));

        $svc->onPayment($lead, 'inst:2', 5000, 1);                           // later payments follow the approved split
        $this->assertSame([self::STAFF => 400.0, self::B => 50.0, self::C => 50.0], $by('amount', 'inst:2'));
    }

    public function test_every_category_must_add_up_to_100_and_a_bad_approval_changes_nothing(): void
    {
        $this->policy();
        $lead = $this->team(); app(PayoutService::class)->onAdmission($lead);
        $id = DB::table('admission_splits')->value('id'); $splits = app(SplitApprovalService::class);
        foreach ([$this->rows([50, 25, 24], [60, 20, 20], [80, 10, 10]), $this->rows([50, 25, 25], [60, 20, 21], [80, 10, 10]), $this->rows([50, 25, 25], [60, 20, 20], [80, 10, 9.99])] as $bad) {
            try { $splits->approve($id, $bad, 'x', 1); $this->fail('accepted'); } catch (ValidationException $e) { $this->assertNotEmpty($e->errors()); }
        }
        $this->assertSame('pending', DB::table('admission_splits')->where('id', $id)->value('status'));
        $this->assertSame(0, StaffLedger::count());
    }

    public function test_a_request_can_only_be_decided_once_and_nothing_is_paid_twice(): void
    {
        $this->policy();
        $lead = $this->team(); app(PayoutService::class)->onAdmission($lead);
        $id = DB::table('admission_splits')->value('id'); $splits = app(SplitApprovalService::class);
        $splits->approve($id, $this->rows([50, 25, 25], [50, 25, 25], [50, 25, 25]), null, 1);
        $count = StaffLedger::count();
        try { $splits->approve($id, $this->rows([50, 25, 25], [50, 25, 25], [50, 25, 25]), null, 1); $this->fail('approved twice'); } catch (ValidationException $e) { $this->assertTrue(true); }
        try { $splits->reject($id, 'late', 1); $this->fail('rejected after approval'); } catch (ValidationException $e) { $this->assertTrue(true); }
        $this->assertSame($count, StaffLedger::count());
    }

    public function test_a_rejection_needs_a_note_posts_nothing_and_can_be_asked_for_again(): void
    {
        $this->policy();
        $lead = $this->team(); app(PayoutService::class)->onAdmission($lead);
        $id = DB::table('admission_splits')->value('id'); $splits = app(SplitApprovalService::class);
        try { $splits->reject($id, ' ', 1); $this->fail('no note'); } catch (ValidationException $e) { $this->assertTrue(true); }
        $splits->reject($id, 'Please recheck the follow-ups', 1);
        $this->assertSame('rejected', DB::table('admission_splits')->where('id', $id)->value('status'));
        $this->assertSame(0, StaffLedger::count());
        $new = $splits->request($lead, 1);
        $this->assertSame('pending', $new->status);
        $this->assertSame(2, DB::table('admission_splits')->count());
        $this->assertSame(['requested', 'rejected', 'requested'], DB::table('admission_split_events')->orderBy('id')->pluck('event')->all());
    }

    public function test_a_refund_after_approval_reverses_by_the_approved_split(): void
    {
        $this->policy();
        $lead = $this->team(); $svc = app(PayoutService::class);
        $svc->onAdmission($lead);
        app(SplitApprovalService::class)->approve(DB::table('admission_splits')->value('id'), $this->rows([50, 25, 25], [50, 25, 25], [80, 10, 10]), null, 1);
        $svc->onPayment($lead, 'inst:1', 10000, 1);
        $svc->onRefund('inst:1', 10000, 1);
        $this->assertEqualsWithDelta(0, StaffLedger::where('payment_ref', 'inst:1')->sum('amount'), 0.001);
        $this->assertSame(1, StaffLedger::distinct()->pluck('snapshot_id')->count());          // everything still points at the approved allocation
        $svc->onAdmissionCancelled($lead, 1);
        $this->assertEqualsWithDelta(0, StaffLedger::sum('target_credit'), 0.001);              // target credit and points are taken back too
        $this->assertEqualsWithDelta(0, StaffLedger::sum('points'), 0.001);
    }

    public function test_the_switch_off_keeps_todays_automatic_behaviour(): void
    {
        $this->policy(false);
        $lead = $this->team(); app(PayoutService::class)->onAdmission($lead);
        $this->assertSame(0, DB::table('admission_splits')->count());
        $this->assertEqualsWithDelta(100, StaffLedger::sum('points'), 0.001);
    }
}
