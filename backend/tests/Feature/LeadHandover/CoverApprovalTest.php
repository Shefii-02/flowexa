<?php

namespace Tests\Feature\LeadHandover;

use App\Models\User;
use App\Modules\Lead\Http\Controllers\LeadHandoverController;
use App\Modules\Lead\Services\LeadHandoverService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CoverApprovalTest extends HandoverTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); });
        Schema::table('users', fn (Blueprint $t) => $t->unsignedBigInteger('role_id')->nullable());
        (require base_path('database/migrations/2027_01_24_000001_create_lead_cover_requests.php'))->up();
        $owner = DB::table('roles')->insertGetId(['name' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->where('id', self::C)->update(['role_id' => $owner]);       // C is the company owner; D is a manager
        $this->withoutMiddleware();
        $this->app->bind(LeadHandoverController::class, fn ($app) => new class($app->make(LeadHandoverService::class)) extends LeadHandoverController { protected function canOpenLeads(int $userId): bool { return true; } });
    }

    private function as(int $id): void { $this->actingAs(User::find($id)); }
    private function rules(array $r): void { DB::table('companies')->where('id', self::CO)->update(['settings' => json_encode(['lead_rules' => $r])]); }
    private function body(int $to = self::B): array { return ['type' => 'temporary', 'to_user_id' => $to, 'ends_on' => now()->addDays(3)->toDateString(), 'reason' => 'staff_on_leave', 'notes' => 'A is away']; }

    public function test_with_approval_required_a_manager_only_asks_and_nothing_moves(): void
    {
        $this->rules(['cover_approval' => 'required']);
        $lead = $this->lead(self::A); $this->as(self::D);
        $r = $this->postJson("/api/v1/leads/{$lead->id}/handovers", $this->body())->assertStatus(202);
        $this->assertSame('pending', $r->json('request.status'));
        $this->assertSame(self::A, (int) $lead->fresh()->assigned_to);
        $this->assertSame(0, \App\Modules\Lead\Models\LeadHandover::count());
        $this->assertTrue(DB::table('user_notifications')->where('user_id', self::C)->exists());     // the owner is asked
        $this->postJson("/api/v1/leads/{$lead->id}/handovers", $this->body(self::C))->assertStatus(422);   // one open request per lead
    }

    public function test_the_company_owner_is_never_held_up_and_the_default_is_no_approval(): void
    {
        $this->rules(['cover_approval' => 'required']);
        $a = $this->lead(self::A); $this->as(self::C);
        $this->postJson("/api/v1/leads/{$a->id}/handovers", $this->body())->assertCreated();
        $this->assertSame(self::B, (int) $a->fresh()->assigned_to);

        $this->rules([]);                                                                              // not required: a manager applies it directly
        $b = $this->lead(self::A); $this->as(self::D);
        $this->postJson("/api/v1/leads/{$b->id}/handovers", $this->body())->assertCreated();
        $this->assertSame(self::B, (int) $b->fresh()->assigned_to);
    }

    public function test_approving_applies_the_cover_and_a_request_is_decided_once(): void
    {
        $this->rules(['cover_approval' => 'required']);
        $lead = $this->lead(self::A); $task = $this->task($lead, self::A);
        $this->as(self::D);
        $id = $this->postJson("/api/v1/leads/{$lead->id}/handovers", $this->body())->json('request.id');
        $this->as(self::C);
        $this->postJson("/api/v1/leads/cover-requests/{$id}/approve", ['note' => 'fine'])->assertOk()->assertJsonPath('request.status', 'approved');
        $this->assertSame([self::B, self::B, self::A], [(int) $lead->fresh()->assigned_to, (int) $task->fresh()->assigned_to, (int) $lead->fresh()->original_owner_id]);
        $this->assertNotNull(DB::table('lead_cover_requests')->where('id', $id)->value('handover_id'));
        $this->assertSame(self::D, (int) DB::table('lead_cover_requests')->where('id', $id)->value('requested_by'));   // who asked is kept
        $this->postJson("/api/v1/leads/cover-requests/{$id}/approve", [])->assertStatus(422);
        $this->postJson("/api/v1/leads/cover-requests/{$id}/reject", ['note' => 'late'])->assertStatus(422);
        $this->assertSame(1, \App\Modules\Lead\Models\LeadHandover::count());
    }

    public function test_a_rejection_needs_a_note_and_moves_nothing(): void
    {
        $this->rules(['cover_approval' => 'required']);
        $lead = $this->lead(self::A); $this->as(self::D);
        $id = $this->postJson("/api/v1/leads/{$lead->id}/handovers", $this->body())->json('request.id');
        $this->as(self::C);
        $this->postJson("/api/v1/leads/cover-requests/{$id}/reject", ['note' => ''])->assertStatus(422);
        $this->postJson("/api/v1/leads/cover-requests/{$id}/reject", ['note' => 'Use B instead'])->assertOk()->assertJsonPath('request.status', 'rejected');
        $this->assertSame(self::A, (int) $lead->fresh()->assigned_to);
    }

    public function test_only_the_owner_can_decide(): void
    {
        $this->rules(['cover_approval' => 'required']);
        $lead = $this->lead(self::A); $this->as(self::D);
        $id = $this->postJson("/api/v1/leads/{$lead->id}/handovers", $this->body())->json('request.id');
        $this->postJson("/api/v1/leads/cover-requests/{$id}/approve", [])->assertStatus(403);
        $this->assertSame('pending', DB::table('lead_cover_requests')->where('id', $id)->value('status'));
    }

    public function test_a_bulk_cover_for_a_whole_leave_also_waits_for_approval(): void
    {
        $this->rules(['cover_approval' => 'required']);
        $this->lead(self::A); $this->lead(self::A); $this->as(self::D);
        $this->postJson('/api/v1/leads/handovers/cover-user', ['from_user_id' => self::A, 'to_user_id' => self::B, 'until' => now()->addDays(3)->toDateString()])->assertOk()->assertJsonPath('requested', 2)->assertJsonPath('covered', 0);
        $this->assertSame(2, DB::table('lead_cover_requests')->where('status', 'pending')->count());
        $this->assertSame(0, \App\Modules\Lead\Models\LeadHandover::count());
    }

    public function test_the_lists_show_pending_active_and_history_separately(): void
    {
        $this->rules(['cover_approval' => 'required']);
        $pend = $this->lead(self::A); $act = $this->lead(self::A); $old = $this->lead(self::A);
        $svc = app(LeadHandoverService::class);
        $svc->temporary($act, self::B, now()->addDays(2), 'staff_on_leave', null, self::C);
        $h = $svc->temporary($old, self::B, now()->addDays(2), 'staff_on_leave', null, self::C); $svc->recall($h, self::C);
        $this->as(self::D);
        $this->postJson("/api/v1/leads/{$pend->id}/handovers", $this->body())->assertStatus(202);
        $this->as(self::C);
        $leads = fn (string $tab) => collect($this->getJson("/api/v1/leads/temporary-assignments?tab={$tab}")->assertOk()->json('rows'))->pluck('lead_id')->sort()->values()->all();
        $this->assertSame([$pend->id], $leads('pending'));
        $this->assertSame([$act->id], $leads('active'));
        $this->assertSame([$old->id], $leads('history'));
        $rows = collect($this->getJson('/api/v1/leads/temporary-assignments?tab=history')->json('rows'));
        $this->assertSame('recalled', $rows->first()['status']);
        $this->assertSame(self::A, $rows->first()['original_owner']['id']);
    }

    public function test_a_lead_history_list_covers_every_assignment_and_decision(): void
    {
        $this->rules(['cover_approval' => 'required']);
        $lead = $this->lead(self::A); $this->as(self::D);
        $id = $this->postJson("/api/v1/leads/{$lead->id}/handovers", $this->body())->json('request.id');
        $this->as(self::C);
        $this->postJson("/api/v1/leads/cover-requests/{$id}/reject", ['note' => 'no'])->assertOk();
        $rows = collect($this->getJson('/api/v1/leads/temporary-assignments?tab=history')->json('rows'));
        $this->assertSame(['request'], $rows->pluck('kind')->unique()->values()->all());
        $this->assertSame('rejected', $rows->first()['status']);
        $this->assertSame('no', $rows->first()['decision_note']);
    }
}
