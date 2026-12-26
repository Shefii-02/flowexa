<?php

namespace Tests\Feature\LeadHandover;

use App\Models\User;
use App\Modules\Lead\Models\LeadHandover;
use App\Modules\Lead\Services\LeadHandoverService;
use App\Modules\Lead\Services\LeadRules;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LeaveRecallRulesTest extends HandoverTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('hr_leave_requests', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->date('start_date'); $t->date('end_date'); $t->boolean('half_day')->default(false); $t->string('status')->default('approved'); $t->timestamps(); });
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); });
        Schema::table('users', fn (Blueprint $t) => $t->unsignedBigInteger('role_id')->nullable());
    }

    private function rules(array $r): void { DB::table('companies')->where('id', self::CO)->update(['settings' => json_encode(['lead_rules' => $r])]); }
    private function leave(int $user, string $from, string $to): int { return DB::table('hr_leave_requests')->insertGetId(['company_id' => self::CO, 'user_id' => $user, 'start_date' => $from, 'end_date' => $to, 'created_at' => now(), 'updated_at' => now()]); }
    private function due(LeadHandover $h): void { $h->update(['ends_at' => now()->subMinute()]); }

    public function test_admin_approval_mode_holds_a_due_cover_for_a_decision_instead_of_recalling_it(): void
    {
        $this->rules(['handover_recall' => 'approval']);
        $lead = $this->lead(self::A); $svc = app(LeadHandoverService::class);
        $h = $svc->temporary($lead, self::B, now()->addDay(), 'staff_on_leave', null, self::D); $this->due($h);
        $svc->recallDue();
        $this->assertSame('to_decide', $h->fresh()->status);
        $this->assertSame(self::B, (int) $lead->fresh()->assigned_to);
        $svc->returnDecision($h->fresh(), 'restore', self::D);
        $this->assertSame(self::A, (int) $lead->fresh()->assigned_to);
    }

    public function test_the_recall_time_holds_back_automatic_recall_until_that_time_of_day(): void
    {
        $lead = $this->lead(self::A); $svc = app(LeadHandoverService::class);
        $h = $svc->temporary($lead, self::B, now()->addDay(), 'staff_on_leave', null, self::D); $this->due($h);
        $this->rules(['recall_time' => '23:59']);
        $svc->recallDue();
        $this->assertSame('active', $h->fresh()->status);     // today's 23:59 has not come (this test is only wrong in the last minute of the day)
        $this->rules(['recall_time' => '00:00']);
        $svc->recallDue();
        $this->assertSame('recalled', $h->fresh()->status);
    }

    public function test_a_leave_that_continues_the_covered_one_extends_the_cover(): void
    {
        $lead = $this->lead(self::A); $svc = app(LeadHandoverService::class);
        $h = $svc->temporary($lead, self::B, now()->addDays(2), 'staff_on_leave', null, self::D);
        $this->leave(self::A, now()->addDays(3)->toDateString(), now()->addDays(6)->toDateString());   // the day after the cover ends
        $svc->extendForLeave(self::CO, self::A, now()->addDays(3), now()->addDays(6));
        $this->assertSame(now()->addDays(6)->toDateString(), $h->fresh()->ends_at->toDateString());
        $this->assertSame(self::A, (int) $lead->fresh()->original_owner_id);
    }

    public function test_extension_can_be_switched_off_and_never_shortens_a_cover(): void
    {
        $lead = $this->lead(self::A); $svc = app(LeadHandoverService::class);
        $h = $svc->temporary($lead, self::B, now()->addDays(5), 'staff_on_leave', null, self::D);
        $svc->extendForLeave(self::CO, self::A, now()->addDays(1), now()->addDays(3));                 // shorter than the cover: nothing
        $this->assertSame(now()->addDays(5)->toDateString(), $h->fresh()->ends_at->toDateString());
        $this->rules(['leave_extend_allowed' => false]);
        $svc->extendForLeave(self::CO, self::A, now()->addDays(5), now()->addDays(9));
        $this->assertSame(now()->addDays(5)->toDateString(), $h->fresh()->ends_at->toDateString());
    }

    public function test_when_the_cover_goes_on_leave_too_the_leads_move_to_someone_present_and_the_owner_is_untouched(): void
    {
        $lead = $this->lead(self::A); $svc = app(LeadHandoverService::class);
        $h = $svc->temporary($lead, self::B, now()->addDays(4), 'staff_on_leave', null, self::D);
        $this->leave(self::A, today()->toDateString(), now()->addDays(4)->toDateString());
        $this->leave(self::B, today()->toDateString(), now()->addDays(1)->toDateString());
        $n = $svc->handOnUnavailableCovers(self::CO, [self::C, self::D]);
        $this->assertSame(1, $n);
        $this->assertSame('handed_on', $h->fresh()->status);
        $this->assertContains((int) $lead->fresh()->assigned_to, [self::C, self::D]);
        $this->assertSame(self::A, (int) $lead->fresh()->original_owner_id);
        $this->assertSame(0, $svc->handOnUnavailableCovers(self::CO, [self::C, self::D]));            // second run: nothing left to do
    }

    public function test_new_leads_can_go_to_the_cover_of_someone_on_leave(): void
    {
        $lead = $this->lead(self::A); $svc = app(LeadHandoverService::class);
        $svc->temporary($lead, self::B, now()->addDays(4), 'staff_on_leave', null, self::D);
        $this->leave(self::A, today()->toDateString(), now()->addDays(4)->toDateString());
        $this->assertSame(self::A, $svc->redirectNewLead(self::CO, self::A));                          // default: normal rules, no change
        $this->rules(['leave_new_leads' => 'cover']);
        $this->assertSame(self::B, $svc->redirectNewLead(self::CO, self::A));
        $this->assertSame(self::C, $svc->redirectNewLead(self::CO, self::C));                          // someone present is left alone
    }

    public function test_who_may_reassign_follows_the_setting(): void
    {
        $plain = new User(); $plain->forceFill(['id' => self::D, 'company_id' => self::CO]);
        $this->assertTrue(LeadRules::canReassign($plain, self::CO));                                   // default: anyone who can manage leads
        $this->rules(['reassign_permission' => 'admin']);
        $this->assertFalse(LeadRules::canReassign($plain, self::CO));
        $rid = DB::table('roles')->insertGetId(['name' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->where('id', self::D)->update(['role_id' => $rid]);
        $this->assertTrue(LeadRules::canReassign(User::find(self::D), self::CO));
    }

    public function test_the_administrator_is_told_about_a_cover_unless_switched_off(): void
    {
        $rid = DB::table('roles')->insertGetId(['name' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->where('id', self::C)->update(['role_id' => $rid]);
        $svc = app(LeadHandoverService::class);
        $svc->temporary($this->lead(self::A), self::B, now()->addDay(), 'staff_on_leave', null, self::D);
        $this->assertTrue(DB::table('user_notifications')->where('user_id', self::C)->exists());
        DB::table('user_notifications')->delete();
        $this->rules(['handover_notify_admin' => false]);
        $svc->temporary($this->lead(self::A), self::B, now()->addDay(), 'staff_on_leave', null, self::D);
        $this->assertFalse(DB::table('user_notifications')->where('user_id', self::C)->exists());
        $this->assertTrue(DB::table('user_notifications')->where('user_id', self::B)->exists());       // the cover is still told
    }

    public function test_a_non_owner_gets_403_on_reassign_when_only_the_owner_may(): void
    {
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => self::D, 'company_id' => self::CO]); $this->actingAs($u);
        $lead = $this->lead(self::A);
        $this->rules(['reassign_permission' => 'admin']);
        $this->postJson("/api/v1/leads/{$lead->id}/handovers", ['type' => 'temporary', 'to_user_id' => self::B, 'ends_on' => now()->addDay()->toDateString(), 'reason' => 'staff_on_leave'])->assertStatus(403);
        $this->postJson('/api/v1/leads/handovers/cover-user', ['from_user_id' => self::A, 'to_user_id' => self::B, 'until' => now()->addDay()->toDateString()])->assertStatus(403);
        $this->assertSame(self::A, (int) $lead->fresh()->assigned_to);
    }
}
