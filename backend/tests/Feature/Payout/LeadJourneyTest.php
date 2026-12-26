<?php

namespace Tests\Feature\Payout;

use App\Models\User;
use App\Modules\Lead\Http\Controllers\LeadJourneyController;
use App\Modules\Lead\Services\LeadHandoverService;
use App\Modules\Lead\Services\LeadRoleService;
use App\Modules\Lead\Services\PayoutPolicy;
use App\Modules\Lead\Services\PayoutService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

class LeadJourneyTest extends ApprovalTestCase
{
    private const B = 12, C = 13;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::B, self::C] as $id) { DB::table('users')->insert(['id' => $id, 'company_id' => self::CO, 'name' => "U$id", 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]); }
        Schema::create('crm_tasks', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('synced_task_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->string('type')->default('followup'); $t->string('status')->default('open'); $t->string('title')->default('Follow up'); $t->dateTime('due_at')->nullable(); $t->dateTime('completed_at')->nullable(); $t->timestamps(); });
        Schema::create('lead_activities', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id'); $t->unsignedBigInteger('user_id')->nullable(); $t->string('kind')->nullable(); $t->string('direction')->nullable(); $t->string('outcome')->nullable(); $t->boolean('is_first_contact')->default(false); $t->integer('duration_seconds')->nullable(); $t->text('notes')->nullable(); $t->dateTime('next_follow_up_at')->nullable(); $t->dateTime('happened_at')->nullable(); $t->timestamps(); });
        foreach (['2027_01_17_000001_create_lead_handovers', '2027_01_18_000001_add_return_to_to_lead_handovers', '2027_01_20_000001_create_lead_roles', '2027_01_21_000001_create_admission_snapshots', '2027_01_22_000001_create_payout_tables', '2027_01_23_000001_create_admission_splits'] as $m) { (require base_path("database/migrations/{$m}.php"))->up(); }
        if (!Schema::hasColumn('leads', 'assigned_by')) { Schema::table('leads', fn (Blueprint $t) => $t->unsignedBigInteger('assigned_by')->nullable()); }
        $this->withoutMiddleware();
        $this->app->bind(LeadJourneyController::class, fn ($app) => new class($app->make(LeadHandoverService::class), $app->make(\App\Modules\Lead\Services\SplitApprovalService::class)) extends LeadJourneyController { protected function assertCanSee(\App\Models\Lead $lead): void {} });
        $u = new User(); $u->forceFill(['id' => self::LEAD_BOSS, 'company_id' => self::CO]); $this->actingAs($u);
    }

    private function activity(int $lead, int $user, string $when, string $kind = 'call', string $outcome = 'interested', ?string $next = null): void
    {
        DB::table('lead_activities')->insert(['company_id' => self::CO, 'lead_id' => $lead, 'user_id' => $user, 'kind' => $kind, 'outcome' => $outcome, 'notes' => "{$kind} by {$user}", 'next_follow_up_at' => $next, 'happened_at' => $when, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_journey_a_to_b_to_c_shows_everyone_and_keeps_the_owner(): void
    {
        $lead = $this->lead(false, 'follow_up');
        $lead->forceFill(['original_owner_id' => self::STAFF])->save();
        $svc = app(LeadHandoverService::class); $roles = app(LeadRoleService::class);
        $roles->add($lead, 'owner', self::STAFF, null, null);
        $this->activity($lead->id, self::STAFF, now()->subDays(3)->toDateTimeString(), 'call', 'callback');
        $h1 = $svc->temporary($lead, self::B, now()->addDays(5), 'staff_on_leave', 'A is away', self::LEAD_BOSS);
        $h1->update(['starts_at' => now()->subHours(2)]);                   // B's cover began two hours ago, so B's follow-up an hour ago falls inside it
        $this->activity($lead->id, self::B, now()->subHour()->toDateTimeString(), 'whatsapp', 'interested', now()->addDay()->toDateTimeString());
        $h2 = $svc->temporary($lead->fresh(), self::C, now()->addDays(5), 'staff_unavailable', 'B is off', self::LEAD_BOSS);
        $r = $this->getJson("/api/v1/leads/{$lead->id}/journey")->assertOk();
        $r->assertJsonPath('overview.original_owner.id', self::STAFF)->assertJsonPath('overview.current_handler.id', self::C)->assertJsonPath('overview.assignment_type', 'temporary')->assertJsonPath('overview.transfers', 2);
        $this->assertSame([[self::STAFF, self::B], [self::B, self::C]], collect($r->json('timeline'))->map(fn ($t) => [$t['from']['id'], $t['to']['id']])->all());
        $this->assertSame('A is away', $r->json('timeline.0.notes'));
        $fu = collect($r->json('followups'));
        $this->assertSame([self::STAFF, self::B], $fu->pluck('staff.id')->sort()->values()->all());     // each follow-up stays with the person who did it
        $this->assertSame($h1->id, $fu->firstWhere('staff.id', self::B)['handover_id']);                  // …and points at the cover it happened under
        $this->assertNull($fu->firstWhere('staff.id', self::STAFF)['handover_id']);
        $kinds = collect($r->json('contributors'))->keyBy('user_id');
        $this->assertContains('owner', $kinds[self::STAFF]['roles']);
        $this->assertContains('temporary', $kinds[self::B]['roles']);
        $this->assertContains('temporary', $kinds[self::C]['roles']);
        $this->assertSame(self::STAFF, (int) $lead->fresh()->original_owner_id);
    }

    public function test_the_overview_for_an_untouched_lead_is_original_with_no_transfers(): void
    {
        $lead = $this->lead(false, 'new');
        $r = $this->getJson("/api/v1/leads/{$lead->id}/journey")->assertOk();
        $r->assertJsonPath('overview.assignment_type', 'original')->assertJsonPath('overview.transfers', 0)->assertJsonPath('overview.admission_status', 'not_admitted')->assertJsonPath('timeline', []);
    }

    public function test_a_permanent_transfer_is_labelled_permanent(): void
    {
        $lead = $this->lead(false, 'follow_up');
        app(LeadHandoverService::class)->permanent($lead, self::B, 'left_company', null, self::LEAD_BOSS);
        $this->getJson("/api/v1/leads/{$lead->id}/journey")->assertJsonPath('overview.assignment_type', 'permanent')->assertJsonPath('overview.current_handler.id', self::B);
    }

    public function test_the_split_request_and_its_decision_show_on_the_journey(): void
    {
        (new PayoutPolicy())->publish(self::CO, ['points_enabled' => true, 'contribution' => ['split_approval_required' => true]], 1);
        $lead = $this->lead(true, 'enrolled', 20000);
        $roles = app(LeadRoleService::class);
        $roles->add($lead, 'owner', self::STAFF, null, null); $roles->add($lead, 'closer', self::B, null, null);
        app(PayoutService::class)->onAdmission($lead);
        $r = $this->getJson("/api/v1/leads/{$lead->id}/journey")->assertOk();
        $r->assertJsonPath('split.status', 'pending')->assertJsonPath('overview.admission_status', 'approved');
        $id = $r->json('split.id');
        $this->postJson("/api/v1/leads/{$lead->id}/split/approve", ['note' => 'ok', 'rows' => [['user_id' => self::STAFF, 'role' => 'owner', 'target' => 70, 'points' => 60, 'commission' => 50], ['user_id' => self::B, 'role' => 'closer', 'target' => 30, 'points' => 40, 'commission' => 50]]])->assertOk();
        $this->getJson("/api/v1/leads/{$lead->id}/journey")->assertJsonPath('split.status', 'approved')->assertJsonPath('split.rows.0.target', 70)->assertJsonCount(2, 'split.events');
        $this->postJson("/api/v1/leads/{$lead->id}/split/approve", ['rows' => []])->assertStatus(422);
    }

    public function test_a_split_with_a_bad_total_is_refused_and_a_rejection_needs_a_note(): void
    {
        (new PayoutPolicy())->publish(self::CO, ['points_enabled' => true, 'contribution' => ['split_approval_required' => true]], 1);
        $lead = $this->lead(true, 'enrolled', 20000);
        $roles = app(LeadRoleService::class);
        $roles->add($lead, 'owner', self::STAFF, null, null); $roles->add($lead, 'closer', self::B, null, null);
        app(PayoutService::class)->onAdmission($lead);
        $bad = [['user_id' => self::STAFF, 'role' => 'owner', 'target' => 60, 'points' => 60, 'commission' => 60], ['user_id' => self::B, 'role' => 'closer', 'target' => 39, 'points' => 40, 'commission' => 40]];
        $this->postJson("/api/v1/leads/{$lead->id}/split/approve", ['rows' => $bad])->assertStatus(422)->assertJsonValidationErrors(['target']);
        $this->postJson("/api/v1/leads/{$lead->id}/split/reject", ['note' => ''])->assertStatus(422);
        $this->postJson("/api/v1/leads/{$lead->id}/split/reject", ['note' => 'Needs a recount'])->assertOk();
        $this->getJson("/api/v1/leads/{$lead->id}/journey")->assertJsonPath('split.status', 'rejected')->assertJsonPath('split.note', 'Needs a recount');
        $this->postJson("/api/v1/leads/{$lead->id}/split/request")->assertCreated()->assertJsonPath('split.status', 'pending');
    }
}
