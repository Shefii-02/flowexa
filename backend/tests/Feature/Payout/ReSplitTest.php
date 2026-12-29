<?php

namespace Tests\Feature\Payout;

use App\Modules\Lead\Models\StaffLedger;
use App\Modules\Lead\Services\LeadRoleService;
use App\Modules\Lead\Services\PayoutPolicy;
use App\Modules\Lead\Services\PayoutService;
use App\Modules\Lead\Services\SplitApprovalService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

/** Changing who gets how much of an enrolled lead AFTER credits were posted: the old credits are reversed and posted again, so the earlier holder's target goes down. */
class ReSplitTest extends ApprovalTestCase
{
    private const B = 12, C = 13;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::B, self::C] as $id) { DB::table('users')->insert(['id' => $id, 'company_id' => self::CO, 'name' => "U$id", 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]); }
        Schema::create('crm_tasks', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->string('type')->default('followup'); $t->string('status')->default('open'); $t->string('title')->default('x'); $t->dateTime('due_at')->nullable(); $t->dateTime('completed_at')->nullable(); $t->timestamps(); });
        Schema::create('lead_installment_payments', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('lead_id'); $t->decimal('amount', 12, 2); $t->dateTime('reversed_at')->nullable(); });
        foreach (['2027_01_20_000001_create_lead_roles', '2027_01_21_000001_create_admission_snapshots', '2027_01_22_000001_create_payout_tables', '2027_01_23_000001_create_admission_splits'] as $m) { (require base_path("database/migrations/{$m}.php"))->up(); }
        (new PayoutPolicy())->publish(self::CO, ['points_enabled' => true, 'commission_enabled' => true, 'points' => ['per_admission' => 100], 'commission' => ['percent' => 10, 'basis' => 'course_fee'], 'contribution' => ['split_approval_required' => false]], 1);
    }

    private function net(string $column, int $user): float
    {
        return round((float) StaffLedger::where('user_id', $user)->where('lead_id', $this->leadId)->sum($column), 2);
    }
    private int $leadId = 0;

    public function test_a_new_split_reverses_what_was_posted_and_re_posts_it_so_the_first_persons_target_goes_down(): void
    {
        $lead = $this->lead(true, 'enrolled', 20000); $this->leadId = $lead->id;
        $r = app(LeadRoleService::class);
        $r->add($lead, 'owner', self::STAFF, null, null); $r->add($lead, 'follow_up', self::B, null, null); $r->add($lead, 'closer', self::C, null, null);
        app(PayoutService::class)->onAdmission($lead);                                                       // posted under the default split
        $before = $this->net('target_credit', self::STAFF);
        $this->assertGreaterThan(0, $before);
        $this->assertEqualsWithDelta(20000, StaffLedger::where('lead_id', $lead->id)->sum('target_credit'), 0.05);   // the whole sale is credited across the three

        $rows = [['user_id' => self::STAFF, 'role' => 'owner', 'target' => 20, 'points' => 20, 'commission' => 20],
                 ['user_id' => self::B, 'role' => 'follow_up', 'target' => 30, 'points' => 30, 'commission' => 30],
                 ['user_id' => self::C, 'role' => 'closer', 'target' => 50, 'points' => 50, 'commission' => 50]];
        app(SplitApprovalService::class)->apply($lead->fresh(), $rows, 'closer did most of the work', 1);

        $this->assertEqualsWithDelta(4000, $this->net('target_credit', self::STAFF), 0.05);                 // 20% of ₹20,000 — down from the first split
        $this->assertLessThan($before, $this->net('target_credit', self::STAFF));
        $this->assertEqualsWithDelta(6000, $this->net('target_credit', self::B), 0.05);
        $this->assertEqualsWithDelta(10000, $this->net('target_credit', self::C), 0.05);
        $this->assertEqualsWithDelta(20000, StaffLedger::where('lead_id', $lead->id)->sum('target_credit'), 0.05);   // still exactly the sale, no double count
        $this->assertSame('approved', DB::table('admission_splits')->where('lead_id', $lead->id)->orderByDesc('id')->value('status'));
    }

    public function test_a_split_that_does_not_add_up_changes_nothing(): void
    {
        $lead = $this->lead(true, 'enrolled', 20000); $this->leadId = $lead->id;
        app(LeadRoleService::class)->add($lead, 'owner', self::STAFF, null, null);
        app(PayoutService::class)->onAdmission($lead);
        $before = StaffLedger::count();
        try { app(SplitApprovalService::class)->apply($lead->fresh(), [['user_id' => self::STAFF, 'role' => 'owner', 'target' => 60, 'points' => 100, 'commission' => 100]], null, 1); $this->fail('should have been refused'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('target', $e->errors()); }
        $this->assertSame($before, StaffLedger::count());                                                    // the refused split rolled back with the reversals
    }
}
