<?php

namespace Tests\Feature\LeadRoles;

use App\Modules\Lead\Exceptions\LeadHandoverException;
use App\Modules\Lead\Services\LeadRoleService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

class LeadRoleServiceTest extends ApprovalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('users')->insert(['id' => 12, 'company_id' => self::CO, 'name' => 'Cover', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        (require base_path('database/migrations/2027_01_20_000001_create_lead_roles.php'))->up();
    }

    public function test_two_follow_up_holders_can_exist_on_one_lead(): void
    {
        $lead = $this->lead(false, 'new');
        $svc = app(LeadRoleService::class);
        $svc->add($lead, 'follow_up', self::STAFF, self::LEAD_BOSS, null);
        $svc->add($lead, 'follow_up', 12, self::LEAD_BOSS, null);
        $this->assertCount(2, $svc->holders($lead, 'follow_up'));
    }

    public function test_reassigning_a_follow_up_never_touches_the_original_owner(): void
    {
        $lead = $this->lead(false, 'new');
        $lead->forceFill(['original_owner_id' => self::STAFF])->save();
        $svc = app(LeadRoleService::class);
        $row = $svc->add($lead, 'follow_up', self::STAFF, self::LEAD_BOSS, null);
        $svc->reassign($row, 12, self::LEAD_BOSS, 'leave');
        $this->assertSame(self::STAFF, (int) $lead->fresh()->original_owner_id);
        $this->assertSame([12], $svc->holders($lead, 'follow_up')->pluck('user_id')->map(fn ($v) => (int) $v)->all());
        $this->assertTrue(DB::table('lead_events')->where('lead_id', $lead->id)->where('event', 'role_reassigned')->exists());
    }

    public function test_removing_the_only_owner_is_refused_and_a_reason_is_required(): void
    {
        $lead = $this->lead(false, 'new');
        $svc = app(LeadRoleService::class);
        $owner = $svc->add($lead, 'owner', self::STAFF, self::LEAD_BOSS, null);
        $this->expectException(LeadHandoverException::class);
        $svc->remove($owner, self::LEAD_BOSS, 'oops');
    }

    public function test_a_reason_is_required_to_remove(): void
    {
        $lead = $this->lead(false, 'new');
        $svc = app(LeadRoleService::class);
        $row = $svc->add($lead, 'follow_up', self::STAFF, self::LEAD_BOSS, null);
        $this->expectException(LeadHandoverException::class);
        $svc->remove($row, self::LEAD_BOSS, '  ');
    }

    public function test_reassigning_the_owner_role_never_rewrites_the_original_owner(): void
    {
        $lead = $this->lead(false, 'new');
        $lead->forceFill(['original_owner_id' => self::STAFF])->save();
        $svc = app(LeadRoleService::class);
        $owner = $svc->add($lead, 'owner', self::STAFF, self::LEAD_BOSS, null, true);
        $svc->reassign($owner, self::LEAD_BOSS, self::LEAD_BOSS, 'owner is leaving');
        $this->assertSame(self::STAFF, (int) $lead->fresh()->original_owner_id);                                  // who had it first stays on record
        $this->assertSame([self::LEAD_BOSS], $svc->holders($lead, 'owner')->pluck('user_id')->map(fn ($v) => (int) $v)->all());   // the role itself moved
    }

    public function test_making_someone_primary_moves_the_star_and_keeps_everyone_on_the_role(): void
    {
        $lead = $this->lead(false, 'new');
        $svc = app(LeadRoleService::class);
        $a = $svc->add($lead, 'follow_up', self::STAFF, self::LEAD_BOSS, null, true);
        $b = $svc->add($lead, 'follow_up', 12, self::LEAD_BOSS, null);
        $svc->makePrimary($b, self::LEAD_BOSS);
        $this->assertSame([12, self::STAFF], $svc->holders($lead, 'follow_up')->pluck('user_id')->map(fn ($v) => (int) $v)->all());   // the primary lists first
        $this->assertFalse((bool) $a->fresh()->is_primary);
        $this->assertTrue((bool) $b->fresh()->is_primary);
    }

    public function test_roles_fill_themselves_at_assign_time_and_the_follow_up_moves_with_the_lead_but_the_owner_stays(): void
    {
        $lead = new \App\Models\Lead(); $lead->forceFill(['company_id' => self::CO, 'stage' => 'new'])->save();           // no owner yet: nothing to fill
        $svc = app(LeadRoleService::class);
        $this->assertCount(0, $svc->holders($lead, 'owner'));

        $lead->forceFill(['assigned_to' => self::STAFF])->save();                                                          // first given to STAFF
        $this->assertSame([self::STAFF], $svc->holders($lead, 'owner')->pluck('user_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([self::STAFF], $svc->holders($lead, 'follow_up')->pluck('user_id')->map(fn ($v) => (int) $v)->all());

        $lead->forceFill(['assigned_to' => 12])->save();                                                                   // moved to 12 by any route
        $this->assertSame([self::STAFF], $svc->holders($lead, 'owner')->pluck('user_id')->map(fn ($v) => (int) $v)->all());   // the original owner stays
        $this->assertSame([12], $svc->holders($lead, 'follow_up')->pluck('user_id')->map(fn ($v) => (int) $v)->all());        // follow-up is the current holder
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('lead_roles')->where('lead_id', $lead->id)->where('role', 'follow_up')->whereNotNull('ended_at')->count());   // the old one is kept as history
        $this->assertCount(0, $svc->holders($lead, 'closer'));                                                              // closer / receiver come later, from the admission and the payment
        $this->assertCount(0, $svc->holders($lead, 'receiver'));
    }

    public function test_a_lead_created_already_assigned_gets_its_roles_at_once(): void
    {
        $lead = new \App\Models\Lead(); $lead->forceFill(['company_id' => self::CO, 'stage' => 'new', 'assigned_to' => self::STAFF])->save();
        $svc = app(LeadRoleService::class);
        $this->assertSame([self::STAFF], $svc->holders($lead, 'owner')->pluck('user_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([self::STAFF], $svc->holders($lead, 'follow_up')->pluck('user_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_someone_from_another_company_cannot_be_added(): void
    {
        DB::table('users')->insert(['id' => 99, 'company_id' => 2, 'name' => 'Other', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->expectException(LeadHandoverException::class);
        app(LeadRoleService::class)->add($this->lead(false, 'new'), 'closer', 99, self::LEAD_BOSS, null);
    }

    public function test_the_migration_gives_existing_leads_an_owner_and_a_follow_up_holder(): void
    {
        $lead = $this->lead(false, 'new');
        $lead->forceFill(['original_owner_id' => self::STAFF, 'assigned_to' => 12])->save();
        \Illuminate\Support\Facades\Schema::drop('lead_roles');
        (require base_path('database/migrations/2027_01_20_000001_create_lead_roles.php'))->up();
        $svc = app(LeadRoleService::class);
        $this->assertSame([self::STAFF], $svc->holders($lead, 'owner')->pluck('user_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([12], $svc->holders($lead, 'follow_up')->pluck('user_id')->map(fn ($v) => (int) $v)->all());
    }
}
