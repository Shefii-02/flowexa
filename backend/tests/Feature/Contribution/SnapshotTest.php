<?php

namespace Tests\Feature\Contribution;

use App\Modules\Lead\Services\ContributionService;
use App\Modules\Lead\Services\LeadRoleService;
use App\Modules\Lead\Services\PayoutPolicy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

class SnapshotTest extends ApprovalTestCase
{
    private const B = 12, C = 13;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::B, self::C] as $id) { DB::table('users')->insert(['id' => $id, 'company_id' => self::CO, 'name' => "U$id", 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]); }
        Schema::create('crm_tasks', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->string('type')->default('followup'); $t->string('status')->default('open'); $t->string('title')->default('x'); $t->dateTime('due_at')->nullable(); $t->dateTime('completed_at')->nullable(); $t->timestamps(); });
        foreach (['2027_01_20_000001_create_lead_roles', '2027_01_21_000001_create_admission_snapshots', '2027_01_22_000001_create_payout_tables'] as $m) { (require base_path("database/migrations/{$m}.php"))->up(); }
    }

    private function done(int $leadId, int $user, int $n): void
    {
        for ($i = 0; $i < $n; $i++) { DB::table('crm_tasks')->insert(['company_id' => self::CO, 'lead_id' => $leadId, 'assigned_to' => $user, 'type' => 'followup', 'status' => 'done', 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]); }
    }

    private function roles($lead, array $map): void
    {
        $svc = app(LeadRoleService::class);
        foreach ($map as $role => $users) { foreach ((array) $users as $u) { $svc->add($lead, $role, $u, null, null); } }
    }

    private function pct($snap): array { return DB::table('admission_contributions')->where('snapshot_id', $snap->id)->get()->map(fn ($r) => [(int) $r->user_id, $r->role, (float) $r->share_percent])->all(); }

    public function test_one_person_in_two_roles_gets_both_shares_and_the_total_is_100(): void
    {
        $lead = $this->lead();
        $this->roles($lead, ['owner' => self::STAFF, 'closer' => self::STAFF]);
        $this->done($lead->id, self::B, 1);
        $snap = app(ContributionService::class)->snapshot($lead);
        $rows = $this->pct($snap);
        $this->assertEqualsWithDelta(100, array_sum(array_column($rows, 2)), 0.001);
        $this->assertContains([self::STAFF, 'owner', 60.0], $rows);
        $this->assertContains([self::STAFF, 'closer', 20.0], $rows);
        $this->assertContains([self::B, 'follow_up', 20.0], $rows);
    }

    public function test_two_follow_up_staff_split_the_pool_by_follow_ups_done(): void
    {
        $lead = $this->lead();
        $this->roles($lead, ['owner' => self::STAFF, 'closer' => self::STAFF]);
        $this->done($lead->id, self::B, 3); $this->done($lead->id, self::C, 1);
        $rows = $this->pct(app(ContributionService::class)->snapshot($lead));
        $this->assertContains([self::B, 'follow_up', 15.0], $rows);
        $this->assertContains([self::C, 'follow_up', 5.0], $rows);
    }

    public function test_with_no_follow_up_staff_the_pool_folds_into_the_owner(): void
    {
        $lead = $this->lead();
        $this->roles($lead, ['owner' => self::STAFF, 'closer' => self::B]);
        $rows = $this->pct(app(ContributionService::class)->snapshot($lead));
        $this->assertContains([self::STAFF, 'owner', 80.0], $rows);
        $this->assertContains([self::B, 'closer', 20.0], $rows);
    }

    public function test_an_override_needs_a_reason_and_a_total_of_100(): void
    {
        $lead = $this->lead();
        $this->roles($lead, ['owner' => self::STAFF, 'closer' => self::B]);
        $svc = app(ContributionService::class);
        $svc->snapshot($lead);
        $good = [['user_id' => self::STAFF, 'role' => 'owner', 'percent' => 50], ['user_id' => self::B, 'role' => 'closer', 'percent' => 50]];
        foreach ([[$good, ''], [[['user_id' => self::STAFF, 'role' => 'owner', 'percent' => 50], ['user_id' => self::B, 'role' => 'closer', 'percent' => 49.99]], 'why']] as [$rows, $why]) {
            try { $svc->override($lead, $rows, $why, self::LEAD_BOSS); $this->fail('accepted'); } catch (ValidationException $e) { $this->assertNotEmpty($e->errors()); }
        }
        $v2 = $svc->override($lead, $good, 'agreed with the team', self::LEAD_BOSS);
        $this->assertSame(2, (int) $v2->version);
        $this->assertSame(2, DB::table('admission_snapshots')->where('lead_id', $lead->id)->count());
        $this->assertSame($v2->id, $svc->current($lead)->id);
        $this->assertCount(2, DB::table('admission_contributions')->where('snapshot_id', 1)->get());   // version 1 untouched
    }

    public function test_override_can_be_switched_off_in_the_policy(): void
    {
        (new PayoutPolicy())->publish(self::CO, ['override_allowed' => false, 'points_enabled' => true], 1);
        $lead = $this->lead();
        $this->roles($lead, ['owner' => self::STAFF]);
        $svc = app(ContributionService::class);
        $svc->snapshot($lead);
        $this->expectException(ValidationException::class);
        $svc->override($lead, [['user_id' => self::STAFF, 'role' => 'owner', 'percent' => 100]], 'because', 1);
    }

    public function test_a_snapshot_cannot_be_changed_or_deleted(): void
    {
        $lead = $this->lead();
        $this->roles($lead, ['owner' => self::STAFF]);
        $snap = app(ContributionService::class)->snapshot($lead);
        try { $snap->update(['follow_up_rule' => 'equal']); $this->fail('updated'); } catch (\LogicException $e) { $this->assertStringContainsString('cannot be changed', $e->getMessage()); }
        $this->expectException(\LogicException::class);
        $snap->delete();
    }

    public function test_taking_a_second_snapshot_without_override_returns_the_first(): void
    {
        $lead = $this->lead();
        $this->roles($lead, ['owner' => self::STAFF]);
        $svc = app(ContributionService::class);
        $this->assertSame($svc->snapshot($lead)->id, $svc->snapshot($lead)->id);
    }

    public function test_a_disabled_role_folds_into_the_owner_and_same_as_closer_follows_the_closer(): void
    {
        (new PayoutPolicy())->publish(self::CO, ['points_enabled' => true, 'roles_enabled' => ['closer' => false]], 1);
        $lead = $this->lead();
        $this->roles($lead, ['owner' => self::STAFF, 'closer' => self::B]);
        $rows = $this->pct(app(ContributionService::class)->snapshot($lead));
        $this->assertSame([[self::STAFF, 'owner', 100.0]], $rows);
    }
}
