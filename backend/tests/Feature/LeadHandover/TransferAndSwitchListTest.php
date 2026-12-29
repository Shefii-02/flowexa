<?php

namespace Tests\Feature\LeadHandover;

use App\Models\User;
use App\Modules\Lead\Http\Controllers\LeadHandoverController;
use App\Modules\Lead\Services\LeadHandoverService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The Transfer Leads list (+ filters, staff history) and the Switch Leads requests (approval setting, auto-approve, filters) over HTTP. */
class TransferAndSwitchListTest extends HandoverTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); });
        Schema::table('users', function (Blueprint $t) { $t->unsignedBigInteger('role_id')->nullable(); $t->json('extra_permissions')->nullable(); });
        $owner = DB::table('roles')->insertGetId(['name' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->where('id', self::C)->update(['role_id' => $owner]);
        DB::table('users')->update(['max_leads' => 10]);   // 0 would mean "takes no leads"
        DB::table('users')->whereIn('id', [self::A, self::B, self::D])->update(['extra_permissions' => json_encode(['leads.view'])]);   // staff can open leads, nothing more       // C is the company owner; A, B, D are staff
        (require base_path('database/migrations/2026_10_23_000001_create_staff_access_sections.php'))->up();
        Schema::table('contacts', fn (Blueprint $t) => $t->softDeletes());
        Schema::table('leads', function (Blueprint $t) { $t->decimal('sale_value', 12, 2)->nullable(); $t->timestamp('verified_at')->nullable(); $t->timestamp('verification_rejected_at')->nullable(); });   // enrolled_at is already there
        Schema::create('lead_assignments', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('staff_id')->nullable();
            $t->string('status')->default('assigned'); $t->unsignedBigInteger('transferred_from')->nullable(); $t->string('transfer_reason')->nullable(); $t->timestamps();
        });
        Schema::create('lead_switch_requests', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('requested_by'); $t->unsignedBigInteger('to_user_id'); $t->json('lead_ids'); $t->unsignedSmallInteger('lead_count');
            $t->string('reason', 500)->nullable(); $t->string('status', 10)->default('pending'); $t->unsignedBigInteger('reviewed_by')->nullable(); $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable(); $t->unsignedSmallInteger('moved_count')->nullable(); $t->timestamps();
        });
        $this->withoutMiddleware();
        $this->app->bind(LeadHandoverController::class, fn ($app) => new class($app->make(LeadHandoverService::class)) extends LeadHandoverController { protected function canOpenLeads(int $userId): bool { return true; } protected function assertCanTakeLead(int $userId, int $companyId): void {} });
    }

    private function as(int $id): void { $this->actingAs(User::find($id)); }
    private function rules(array $r): void { DB::table('companies')->where('id', self::CO)->update(['settings' => json_encode(['lead_rules' => $r])]); }
    private function named(string $name, int $owner = self::A)
    {
        $cid = DB::table('contacts')->insertGetId(['company_id' => self::CO, 'name' => $name, 'phone' => '9000' . crc32($name) % 100000, 'created_at' => now(), 'updated_at' => now()]);
        $l = $this->lead($owner); $l->forceFill(['contact_id' => $cid])->save();
        return $l;
    }

    public function test_the_list_shows_transfers_and_covers_with_original_and_current_owner_and_filters_work(): void
    {
        $svc = app(LeadHandoverService::class);
        $ravi = $this->named('Ravi'); $mina = $this->named('Mina');
        $svc->permanent($ravi, self::B, 'workload', null, self::C);
        $svc->temporary($mina, self::D, now()->addDays(2), 'staff_on_leave', null, self::C);
        $this->as(self::C);

        $all = $this->getJson('/api/v1/leads/handovers')->assertOk()->json('data');
        $this->assertCount(2, $all);
        $perm = collect($all)->firstWhere('lead_name', 'Ravi');
        $this->assertSame(['Staff A', 'Staff B', 'Staff A', 'Staff B'], [$perm['from']['name'], $perm['to']['name'], $perm['original_owner']['name'], $perm['current_owner']['name']]);
        $this->assertTrue($perm['can_rollback'] && $perm['can_return_original']);

        $this->assertCount(1, $this->getJson('/api/v1/leads/handovers?type=temporary')->json('data'));
        $this->assertSame('Mina', $this->getJson('/api/v1/leads/handovers?type=temporary')->json('data.0.lead_name'));
        $this->assertCount(1, $this->getJson('/api/v1/leads/handovers?q=rav')->json('data'));
        $this->assertCount(1, $this->getJson('/api/v1/leads/handovers?to_user=' . self::D)->json('data'));
        $this->assertCount(2, $this->getJson('/api/v1/leads/handovers?from_user=' . self::A)->json('data'));
        $this->assertCount(1, $this->getJson('/api/v1/leads/handovers?reason=workload')->json('data'));
        $this->assertCount(0, $this->getJson('/api/v1/leads/handovers?date_from=' . now()->addDay()->toDateString())->json('data'));

        $h = $this->getJson('/api/v1/leads/handovers?user=' . self::A)->json();   // staff history: A sent both away
        $this->assertSame(['sent_away' => 2, 'received' => 0, 'ordered' => 0], $h['summary']);
        $this->assertSame(['sent_away' => 0, 'received' => 1, 'ordered' => 0], $this->getJson('/api/v1/leads/handovers?user=' . self::B)->json('summary'));
    }

    public function test_a_staff_member_only_sees_and_cannot_roll_back_their_own_moves(): void
    {
        $svc = app(LeadHandoverService::class);
        $svc->permanent($this->named('Ravi'), self::B, 'workload', null, self::C);
        $svc->permanent($this->named('Other', self::C), self::D, 'workload', null, self::C);
        $this->as(self::B);
        $rows = $this->getJson('/api/v1/leads/handovers')->assertOk()->json('data');
        $this->assertSame(['Ravi'], array_column($rows, 'lead_name'));
        $this->assertFalse($rows[0]['can_rollback'] || $rows[0]['can_return_original']);
    }

    public function test_back_to_original_owner_and_rollback_over_http(): void
    {
        $svc = app(LeadHandoverService::class);
        $lead = $this->named('Ravi'); $svc->permanent($lead, self::B, 'workload', null, self::C);
        $this->as(self::C);
        $this->postJson('/api/v1/leads/handovers/return-to-original', ['lead_id' => $lead->id, 'reason' => 'wrong person'])->assertOk();
        $this->assertSame(self::A, (int) $lead->fresh()->assigned_to);
        $this->postJson('/api/v1/leads/handovers/return-to-original', ['lead_id' => $lead->id])->assertStatus(422);   // already with the original owner
    }

    public function test_switch_needing_approval_waits_then_a_manager_approves_and_the_lists_filter(): void
    {
        $a = $this->named('Ravi'); $this->as(self::A);
        $r = $this->postJson('/api/v1/leads/switch-requests', ['lead_ids' => [$a->id], 'to_user_id' => self::B, 'reason' => 'going on leave'])->assertCreated();
        $this->assertSame('pending', $r->json('data.status'));
        $this->assertSame(self::A, (int) $a->fresh()->assigned_to);

        $this->as(self::C);
        $id = $r->json('data.id');
        $list = $this->getJson('/api/v1/leads/switch-requests')->assertOk()->json();
        $this->assertSame(1, $list['counts']['pending']);
        $this->assertTrue($list['needs_approval']);
        $this->assertSame('Ravi', $list['data'][0]['leads'][0]['name']);
        $this->assertNotEmpty($list['data'][0]['leads'][0]['phone']);                                    // the switch list names the customer's mobile too
        $this->assertSame('follow_up', $list['data'][0]['leads'][0]['stage']);
        $this->postJson("/api/v1/leads/switch-requests/{$id}/review", ['decision' => 'approved', 'note' => 'ok'])->assertOk();
        $this->assertSame(self::B, (int) $a->fresh()->assigned_to);
        $this->assertSame(self::A, (int) $a->fresh()->original_owner_id);   // the original owner stays

        $after = $this->getJson('/api/v1/leads/switch-requests?status=approved&q=rav&from_user=' . self::A . '&to_user=' . self::B)->json();
        $this->assertCount(1, $after['data']);
        $this->assertSame(1, $after['counts']['approved']);
        $this->assertCount(0, $this->getJson('/api/v1/leads/switch-requests?q=nobody')->json('data'));
        $this->assertCount(0, $this->getJson('/api/v1/leads/switch-requests?status=rejected')->json('data'));
        $this->assertNotNull($after['data'][0]['reviewed_at']);   // "last switched"

        $this->as(self::D);
        $this->assertCount(0, $this->getJson('/api/v1/leads/switch-requests')->json('data'));   // staff see only their own requests
    }

    public function test_with_no_approval_needed_the_switch_happens_at_once_and_is_marked_auto(): void
    {
        $this->rules(['switch_approval' => 'none']);
        $a = $this->named('Ravi'); $this->as(self::A);
        $r = $this->postJson('/api/v1/leads/switch-requests', ['lead_ids' => [$a->id], 'to_user_id' => self::B, 'reason' => 'workload'])->assertCreated();
        $this->assertSame('approved', $r->json('data.status'));
        $this->assertSame(self::B, (int) $a->fresh()->assigned_to);
        $this->as(self::C);
        $row = $this->getJson('/api/v1/leads/switch-requests')->json('data.0');
        $this->assertTrue($row['auto']);
        $this->assertFalse($this->getJson('/api/v1/leads/switch-requests')->json('needs_approval'));
    }

    public function test_the_staff_pickers_need_only_lead_access_and_a_staff_member_gets_just_themselves(): void
    {
        $this->as(self::D);                                                                   // a sales agent: leads.view, no staff-list permission
        $mine = $this->getJson('/api/v1/leads/staff-options')->assertOk()->json('data');
        $this->assertSame(['Staff D'], array_column($mine, 'name'));
        $this->as(self::C);                                                                   // the owner picks from everyone
        $this->assertCount(4, $this->getJson('/api/v1/leads/staff-options')->json('data'));
    }

    private function todo($lead, int $to): \App\Models\CrmTask { $t = $this->task($lead, $to); $t->forceFill(['type' => 'todo', 'title' => 'Send brochure'])->save(); return $t; }

    public function test_hand_over_lists_the_leads_with_counts_and_filters_then_moves_the_chosen_ones_with_their_tasks(): void
    {
        $r = $this->named('Ravi'); $m = $this->named('Mina'); $n = $this->named('Nila');
        $m->forceFill(['stage' => 'contacted'])->save();
        $f1 = $this->task($r, self::A); $t1 = $this->todo($r, self::A); $f2 = $this->task($m, self::A);
        $this->as(self::C);

        $all = $this->getJson('/api/v1/leads/handover-candidates?from_user_id=' . self::A)->assertOk()->json();
        $this->assertSame(3, $all['count']);
        $this->assertSame(3, $all['open_tasks']);                                            // follow-ups and tasks both count
        $this->assertSame(2, $all['by_stage']['follow_up']);                                 // Ravi + Nila (lead() defaults to follow_up)
        $this->assertSame(1, $this->getJson('/api/v1/leads/handover-candidates?from_user_id=' . self::A . '&stage=contacted')->json('count'));
        $this->assertSame(['Ravi'], array_column($this->getJson('/api/v1/leads/handover-candidates?from_user_id=' . self::A . '&q=rav')->json('data'), 'name'));
        $this->assertSame(['Ravi', 'Nila', 'Mina'], array_column($this->getJson('/api/v1/leads/handover-candidates?from_user_id=' . self::A . '&sort=name&dir=desc')->json('data'), 'name'));

        $res = $this->postJson('/api/v1/leads/handover-bulk', ['lead_ids' => [$r->id, $m->id], 'to_user_id' => self::B, 'type' => 'permanent', 'reason' => 'workload'])->assertOk()->json();
        $this->assertSame(2, $res['done']);
        $this->assertSame(3, $res['tasks']);
        $this->assertSame(self::B, (int) $r->fresh()->assigned_to);
        $this->assertSame(self::A, (int) $n->fresh()->assigned_to);                          // not picked: stays
        foreach ([$f1, $t1, $f2] as $t) { $this->assertSame(self::B, (int) $t->fresh()->assigned_to); }   // nothing left in A's My Day for these leads
        $this->assertSame(1, $this->getJson('/api/v1/leads/handover-candidates?from_user_id=' . self::A)->json('count'));

        $again = $this->postJson('/api/v1/leads/handover-bulk', ['lead_ids' => [$r->id], 'to_user_id' => self::B, 'type' => 'permanent', 'reason' => 'workload'])->json();
        $this->assertSame(0, $again['done']);
        $this->assertCount(1, $again['skipped']);                                            // already with B
    }

    public function test_covers_and_transfers_handed_over_in_bulk_can_be_undone_in_bulk(): void
    {
        $a = $this->named('Ravi'); $b = $this->named('Mina'); $c = $this->named('Nila');
        $ta = $this->task($a, self::A); $tb = $this->todo($b, self::A); $tc = $this->task($c, self::A);
        $this->as(self::C);
        $this->postJson('/api/v1/leads/handover-bulk', ['lead_ids' => [$a->id, $b->id], 'to_user_id' => self::D, 'type' => 'temporary', 'ends_on' => now()->addDays(3)->toDateString(), 'reason' => 'staff_on_leave'])->assertOk();
        $this->postJson('/api/v1/leads/handover-bulk', ['lead_ids' => [$c->id], 'to_user_id' => self::B, 'type' => 'permanent', 'reason' => 'workload'])->assertOk();
        $this->assertSame(self::D, (int) $ta->fresh()->assigned_to);

        $rows = $this->getJson('/api/v1/leads/handovers')->json('data');
        $ids = array_column(array_filter($rows, fn ($r) => $r['can_recall'] || $r['can_rollback']), 'id');
        $this->assertCount(3, $ids);
        $res = $this->postJson('/api/v1/leads/handovers/bulk-undo', ['ids' => $ids])->assertOk()->json();
        $this->assertSame(3, $res['undone']);
        foreach ([$a, $b, $c] as $l) { $this->assertSame(self::A, (int) $l->fresh()->assigned_to); }
        foreach ([$ta, $tb, $tc] as $t) { $this->assertSame(self::A, (int) $t->fresh()->assigned_to); }   // follow-ups and tasks come back too
    }

    public function test_the_new_conversion_rules_default_on_and_can_be_switched_off_in_the_rules(): void
    {
        $r = \App\Modules\Lead\Services\LeadRules::get(self::CO);
        $this->assertTrue($r['show_lead_cost'] && $r['require_item_on_enroll'] && $r['show_deal_value'] && $r['show_purchase_amount']);
        $this->rules(['show_lead_cost' => false, 'require_item_on_enroll' => false, 'show_deal_value' => false, 'show_purchase_amount' => false]);
        $r = \App\Modules\Lead\Services\LeadRules::get(self::CO);
        $this->assertFalse($r['show_lead_cost'] || $r['require_item_on_enroll'] || $r['show_deal_value'] || $r['show_purchase_amount']);
        $this->as(self::C);
        $this->putJson('/api/v1/leads/rules', ['show_lead_cost' => true])->assertOk()->assertJsonPath('data.show_lead_cost', true);
        $this->assertFalse(\App\Modules\Lead\Services\LeadRules::get(self::CO)['require_item_on_enroll']);   // only what was sent changes
    }

    public function test_reassignments_show_the_lead_status_and_selected_leads_go_back_to_their_original_owner_together(): void
    {
        $a = $this->named('Ravi'); $b = $this->named('Mina'); $c = $this->named('Nila');
        $b->forceFill(['stage' => 'contacted'])->save();
        $svc = app(LeadHandoverService::class);
        foreach ([$a, $b, $c] as $l) { $svc->permanent($l, self::B, 'workload', null, self::C); }
        $this->as(self::C);

        $rows = collect($this->getJson('/api/v1/leads/handovers')->json('data'));
        $this->assertSame('contacted', $rows->firstWhere('lead_name', 'Mina')['lead_stage']);          // where each lead stands now
        $this->task($a, self::B);                                                                       // an open follow-up for Ravi
        $r = collect($this->getJson('/api/v1/leads/handovers')->json('data'))->firstWhere('lead_name', 'Ravi');
        $this->assertNotEmpty($r['lead_phone']);                                                        // the customer's mobile
        $this->assertNotNull($r['next_follow_up_at']);                                                  // when the next follow-up is due
        $this->assertNotNull($r['lead_created_at']);
        $this->assertNotNull($r['last_active_at']);                                                     // the transfer itself is activity on the lead

        $res = $this->postJson('/api/v1/leads/handovers/return-to-original-bulk', ['lead_ids' => [$a->id, $b->id]])->assertOk()->json();
        $this->assertSame(2, $res['done']);
        $this->assertSame(self::A, (int) $a->fresh()->assigned_to);
        $this->assertSame(self::A, (int) $b->fresh()->assigned_to);
        $this->assertSame(self::B, (int) $c->fresh()->assigned_to);                                     // not selected: stays
        $again = $this->postJson('/api/v1/leads/handovers/return-to-original-bulk', ['lead_ids' => [$a->id]])->json();
        $this->assertSame(0, $again['done']);
        $this->assertCount(1, $again['skipped']);                                                       // already home
    }

    public function test_an_older_reassigned_lead_with_no_recorded_original_owner_can_still_go_back_but_an_enrolled_one_cannot(): void
    {
        $old = $this->named('Ravi'); $enr = $this->named('Mina'); $enr->forceFill(['stage' => 'enrolled'])->save();
        foreach ([$old, $enr] as $l) {                                                                  // moved by hand before the original owner was recorded
            DB::table('lead_events')->insert(['lead_id' => $l->id, 'company_id' => self::CO, 'user_id' => self::C, 'event' => 'assigned', 'payload' => json_encode(['from' => self::A, 'to' => self::B]), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('leads')->where('id', $l->id)->update(['assigned_to' => self::B, 'original_owner_id' => null]);
        }
        $this->as(self::C);

        $rows = collect($this->getJson('/api/v1/leads/handovers')->json('data'));
        $r = $rows->firstWhere('lead_name', 'Ravi');
        $this->assertSame('Staff A', $r['original_owner']['name']);                                      // worked out from who it first came from
        $this->assertTrue($r['can_return_original']);
        $this->assertFalse($rows->firstWhere('lead_name', 'Mina')['can_return_original']);               // enrolled: stays with whoever converted it
        $this->assertSame(1, collect($this->getJson('/api/v1/leads/handovers?lead_stage=enrolled')->json('data'))->count());   // the lead-status filter

        $res = $this->postJson('/api/v1/leads/handovers/return-to-original-bulk', ['lead_ids' => [$old->id, $enr->id]])->assertOk()->json();
        $this->assertSame(1, $res['done']);
        $this->assertSame(self::A, (int) $old->fresh()->assigned_to);
        $this->assertSame(self::A, (int) $old->fresh()->original_owner_id);                              // written for next time
        $this->assertSame(self::B, (int) $enr->fresh()->assigned_to);
    }

    public function test_the_backfill_command_reports_then_writes_the_original_owner_of_older_leads(): void
    {
        $l = $this->named('Ravi');
        DB::table('lead_events')->insert(['lead_id' => $l->id, 'company_id' => self::CO, 'user_id' => self::C, 'event' => 'assigned', 'payload' => json_encode(['from' => self::A, 'to' => self::B]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('leads')->where('id', $l->id)->update(['assigned_to' => self::B, 'original_owner_id' => null]);
        $this->artisan('leads:backfill-original-owner')->assertSuccessful();
        $this->assertNull($l->fresh()->original_owner_id);
        $this->artisan('leads:backfill-original-owner', ['--apply' => true])->assertSuccessful();
        $this->assertSame(self::A, (int) $l->fresh()->original_owner_id);
    }

    public function test_the_history_pickers_can_include_people_who_have_left_for_managers_only(): void
    {
        DB::table('users')->where('id', self::D)->update(['is_active' => false]);
        $this->as(self::C);
        $this->assertCount(3, $this->getJson('/api/v1/leads/staff-options')->json('data'));                       // active people only by default
        $all = $this->getJson('/api/v1/leads/staff-options?with_inactive=1')->json('data');
        $this->assertCount(4, $all);
        $this->assertContains('Staff D (inactive)', array_column($all, 'name'));
        $this->as(self::B);                                                                                      // a staff member never gets more than themselves
        $this->assertSame(['Staff B'], array_column($this->getJson('/api/v1/leads/staff-options?with_inactive=1')->json('data'), 'name'));
    }

    public function test_a_manager_can_switch_anyones_leads_at_once_but_a_staff_member_only_their_own(): void
    {
        $a = $this->named('Ravi');                                                                       // with Staff A
        $this->as(self::C);                                                                              // the owner picks A as the "from"
        $r = $this->postJson('/api/v1/leads/switch-requests', ['lead_ids' => [$a->id], 'from_user_id' => self::A, 'to_user_id' => self::B, 'reason' => 'balancing'])->assertCreated();
        $this->assertSame('approved', $r->json('data.status'));
        $this->assertSame(self::B, (int) $a->fresh()->assigned_to);                                       // moved now — the manager is the approver
        $this->assertSame(self::A, (int) $r->json('data.requested_by'));                                  // recorded as A's leads that moved
        $this->assertStringContainsString('manager', $r->json('data.review_note'));

        $b = $this->named('Mina');
        $this->as(self::D);                                                                              // a staff member cannot do that for someone else
        $this->postJson('/api/v1/leads/switch-requests', ['lead_ids' => [$b->id], 'from_user_id' => self::A, 'to_user_id' => self::B, 'reason' => 'x'])->assertStatus(403);
    }

    public function test_the_converted_and_transferred_list_gets_the_admission_details(): void
    {
        $l = $this->named('Ravi');
        app(LeadHandoverService::class)->permanent($l, self::B, 'workload', null, self::C);
        DB::table('leads')->where('id', $l->id)->update(['stage' => 'enrolled', 'sale_value' => 4999, 'enrolled_at' => now()]);
        $this->as(self::C);
        $rows = $this->getJson('/api/v1/leads/handovers?lead_stage=enrolled')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('pending', $rows[0]['admission_status']);                                       // confirmation pending
        $this->assertEquals(4999, $rows[0]['sale_value']);
        $this->assertNotNull($rows[0]['enrolled_at']);
        $this->assertFalse($rows[0]['can_return_original']);                                              // an enrolled lead stays with who converted it
        DB::table('leads')->where('id', $l->id)->update(['verified_at' => now()]);
        $this->assertSame('approved', $this->getJson('/api/v1/leads/handovers?lead_stage=enrolled')->json('data.0.admission_status'));
    }

    public function test_the_converted_split_list_names_everyone_who_handled_the_lead(): void
    {
        $l = $this->named('Ravi');
        $svc = app(LeadHandoverService::class);
        $svc->permanent($l, self::B, 'workload', null, self::C);                                         // A → B
        $svc->permanent($l->fresh(), self::D, 'workload', null, self::C);                                // B → D
        DB::table('leads')->where('id', $l->id)->update(['stage' => 'enrolled', 'sale_value' => 12000, 'enrolled_at' => now()]);
        $this->as(self::C);
        $res = $this->getJson('/api/v1/leads/transferred-converted')->assertOk()->json();
        $this->assertTrue($res['can_split']);
        $this->assertCount(1, $res['data']);
        $row = $res['data'][0];
        $this->assertSame(3, $row['handled_count']);                                                      // A, B and D all handled it
        $this->assertEqualsCanonicalizing(['Staff A', 'Staff B', 'Staff D'], array_column($row['handled'], 'name'));
        $this->assertEquals(12000, $row['sale_value']);
        $this->assertSame('suggested', $row['split']['status']);                                          // nothing approved yet
    }
}
