<?php

namespace Tests\Feature\ApprovedAdmissions;

use App\Models\Lead;
use App\Models\ListingSale;
use App\Models\User;
use App\Modules\Hr\Models\HrIncentive;

class ApprovalScreenTest extends ApprovalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => self::LEAD_BOSS, 'company_id' => self::CO]); $this->actingAs($u);
        $this->countApprovedOnly(true);
    }

    public function test_approving_issues_the_incentive_counts_the_sale_and_tells_the_owner(): void
    {
        $lead = $this->lead(false); $this->sale($lead);
        $this->assertSame(0, HrIncentive::count());

        $this->postJson('/api/v1/leads/verification/approve', ['lead_ids' => [$lead->id]])->assertOk();

        $this->assertNotNull($lead->fresh()->verified_at);
        $this->assertSame([1, 2000.0], [HrIncentive::count(), (float) HrIncentive::value('amount')]);
        $this->assertSame(1, ListingSale::counted(self::CO)->count());
        $n = \App\Models\UserNotification::where('user_id', self::STAFF)->first();
        $this->assertSame('lead_verified', $n->type);
        $this->assertStringContainsString('2,000', $n->body);          // "approved — counts toward your target, incentive ₹2,000 pending"
    }

    public function test_approving_a_second_time_does_not_pay_twice(): void
    {
        $lead = $this->lead(false); $this->sale($lead);
        $this->postJson('/api/v1/leads/verification/approve', ['lead_ids' => [$lead->id]])->assertOk();
        $this->postJson('/api/v1/leads/verification/approve', ['lead_ids' => [$lead->id]])->assertOk();
        $this->assertSame(1, HrIncentive::count());
    }

    public function test_taking_the_approval_back_withdraws_the_pending_incentive_and_the_count(): void
    {
        $lead = $this->lead(false); $this->sale($lead);
        $this->postJson('/api/v1/leads/verification/approve', ['lead_ids' => [$lead->id]])->assertOk();
        $this->postJson('/api/v1/leads/verification/revoke', ['lead_ids' => [$lead->id]])->assertOk();

        $this->assertSame([0, 0], [HrIncentive::count(), ListingSale::counted(self::CO)->count()]);
        $this->assertNull(ListingSale::first()->incentive_id);
    }

    public function test_taking_back_an_approval_whose_incentive_was_already_paid_says_so(): void
    {
        $lead = $this->lead(false); $this->sale($lead);
        $this->postJson('/api/v1/leads/verification/approve', ['lead_ids' => [$lead->id]])->assertOk();
        HrIncentive::query()->update(['status' => 'paid']);
        $r = $this->postJson('/api/v1/leads/verification/revoke', ['lead_ids' => [$lead->id]])->assertOk();
        $this->assertSame(1, HrIncentive::count());
        $this->assertStringContainsString('already paid', $r->json('message'));
    }

    public function test_the_approval_list_shows_what_each_admission_would_do_to_the_targets(): void
    {
        \Illuminate\Support\Facades\DB::table('hr_staff_targets')->insert(['company_id' => self::CO, 'user_id' => self::STAFF, 'month' => null, 'monthly_target' => 100000, 'created_at' => now(), 'updated_at' => now()]);
        $done = $this->lead(true); $this->sale($done, 30000);            // approved earlier this month: counts
        $waiting = $this->lead(false); $this->sale($waiting, 20000);

        $rows = collect($this->getJson('/api/v1/leads/verification?status=pending')->assertOk()->json('data'));
        $impact = $rows->firstWhere('id', $waiting->id)['impact'];
        $this->assertSame([100000.0, 30000.0, 50000.0, 2000.0], [(float) $impact['target'], (float) $impact['achieved'], (float) $impact['after'], (float) $impact['incentive']]);
    }

    public function test_rejecting_an_admission_withdraws_its_pending_incentive_and_it_stops_counting(): void
    {
        $lead = $this->lead(true); $this->sale($lead);                 // approved: incentive issued, counted
        $lead->forceFill(['verified_at' => null])->save();             // back to awaiting
        \Illuminate\Support\Facades\DB::table('lead_events')->insert(['lead_id' => $lead->id, 'company_id' => self::CO, 'event' => 'stage_changed', 'payload' => json_encode(['from' => 'follow_up', 'to' => 'enrolled']), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, HrIncentive::count());

        $this->postJson('/api/v1/leads/verification/reject', ['lead_ids' => [$lead->id], 'reason' => 'Payment not received'])->assertOk();

        $this->assertSame(0, HrIncentive::count());
        $this->assertSame(0, ListingSale::counted(self::CO)->count());
        $this->assertNotNull($lead->fresh()->verification_rejected_at);
    }

    public function test_the_setting_is_saved_from_lead_rules_and_defaults_to_off(): void
    {
        \App\Models\Company::flushEventListeners();   // CompanyObserver wants the roles tables
        $this->countApprovedOnly(false);
        $this->putJson('/api/v1/leads/rules', ['count_approved_only' => 'yes'])->assertStatus(422);
        $this->putJson('/api/v1/leads/rules', ['count_approved_only' => true])->assertOk()->assertJsonPath('data.count_approved_only', true);
        $this->assertTrue(\App\Modules\Lead\Services\LeadRules::countApprovedOnly(self::CO));
    }
}
