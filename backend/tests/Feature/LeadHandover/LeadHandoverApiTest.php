<?php

namespace Tests\Feature\LeadHandover;

use App\Models\Lead;
use App\Models\User;
use App\Modules\Lead\Http\Controllers\FollowUpCoverController;
use App\Modules\Lead\Http\Controllers\LeadHandoverController;
use App\Modules\Lead\Models\LeadHandover;

class LeadHandoverApiTest extends HandoverTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();   // routes, permission and company middleware are covered by their own tests
        $u = new User(); $u->forceFill(['id' => self::D, 'company_id' => self::CO]); $this->actingAs($u);
        // "can this person open leads" needs the role tables; say yes here
        $this->app->bind(LeadHandoverController::class, fn () => new class(app(\App\Modules\Lead\Services\LeadHandoverService::class)) extends LeadHandoverController { protected function canOpenLeads(int $userId): bool { return true; } });
        $this->app->bind(FollowUpCoverController::class, fn () => new class extends FollowUpCoverController { protected function canOpenLeads(int $userId): bool { return true; } });
    }

    private function end(int $days = 3): string { return now()->addDays($days)->toDateString(); }

    public function test_temporary_cover_over_http_then_history_extend_and_recall(): void
    {
        $lead = $this->lead(self::A); $t = $this->task($lead, self::A);
        $r = $this->postJson("/api/v1/leads/{$lead->id}/handovers", ['type' => 'temporary', 'to_user_id' => self::B, 'ends_on' => $this->end(), 'reason' => 'staff_on_leave', 'notes' => 'A is away'])->assertCreated();
        $id = $r->json('handover.id');
        $this->assertSame(self::B, $t->fresh()->assigned_to);

        $h = $this->getJson("/api/v1/leads/{$lead->id}/handovers")->assertOk();
        $h->assertJsonPath('original_owner.name', 'Staff A')->assertJsonPath('current_handler.name', 'Staff B')->assertJsonPath('active.status', 'active');

        $this->postJson("/api/v1/leads/handovers/$id/extend", ['ends_on' => $this->end(6)])->assertOk();
        $this->postJson("/api/v1/leads/handovers/$id/extend", ['ends_on' => $this->end(1)])->assertStatus(422);
        $this->postJson("/api/v1/leads/handovers/$id/recall")->assertOk();
        $this->assertSame([self::A, self::A], [$lead->fresh()->assigned_to, $t->fresh()->assigned_to]);
        $this->getJson("/api/v1/leads/{$lead->id}/handovers")->assertJsonPath('current_handler.name', 'Staff A')->assertJsonPath('active', null);
    }

    public function test_a_temporary_cover_needs_an_end_date_and_a_valid_person_and_says_why_when_refused(): void
    {
        $lead = $this->lead(self::A);
        $url = "/api/v1/leads/{$lead->id}/handovers";
        $this->postJson($url, ['type' => 'temporary', 'to_user_id' => self::B, 'reason' => 'staff_on_leave'])->assertStatus(422);            // no end date
        $this->postJson($url, ['type' => 'bogus', 'to_user_id' => self::B, 'ends_on' => $this->end()])->assertStatus(422);
        $this->postJson($url, ['type' => 'temporary', 'to_user_id' => self::A, 'ends_on' => $this->end(), 'reason' => 'staff_on_leave'])
            ->assertStatus(422)->assertJsonPath('message', 'That person already has this lead.');
        $this->assertSame(0, LeadHandover::count());
    }

    public function test_a_permanent_transfer_over_http(): void
    {
        $lead = $this->lead(self::A);
        $this->postJson("/api/v1/leads/{$lead->id}/handovers", ['type' => 'permanent', 'to_user_id' => self::C, 'reason' => 'left_company'])->assertCreated();
        $this->assertSame([self::C, self::A], [$lead->fresh()->assigned_to, (int) $lead->fresh()->original_owner_id]);
    }

    public function test_other_companies_leads_and_handovers_are_not_reachable(): void
    {
        $other = new Lead(); $other->forceFill(['company_id' => 99, 'assigned_to' => self::A, 'stage' => 'new'])->save();
        $h = LeadHandover::create(['company_id' => 99, 'lead_id' => $other->id, 'to_user_id' => self::B, 'type' => 'temporary', 'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addDay()]);
        $this->getJson("/api/v1/leads/{$other->id}/handovers")->assertNotFound();
        $this->postJson("/api/v1/leads/{$other->id}/handovers", ['type' => 'permanent', 'to_user_id' => self::C, 'reason' => 'x'])->assertNotFound();
        $this->postJson("/api/v1/leads/handovers/{$h->id}/recall")->assertNotFound();
        $this->postJson("/api/v1/leads/handovers/{$h->id}/extend", ['ends_on' => $this->end(5)])->assertNotFound();
    }

    public function test_the_active_list_shows_running_covers_with_a_due_flag(): void
    {
        $due = $this->lead(self::A); $later = $this->lead(self::A);
        $a = app(\App\Modules\Lead\Services\LeadHandoverService::class)->temporary($due, self::B, now()->addDay(), 'staff_on_leave', null, self::D);
        app(\App\Modules\Lead\Services\LeadHandoverService::class)->temporary($later, self::B, now()->addDays(9), 'staff_on_leave', null, self::D);
        $this->travelTo(now()->addDays(2));
        $rows = $this->getJson('/api/v1/leads/handovers/active')->assertOk()->json('handovers');
        $this->assertCount(2, $rows);
        $byLead = collect($rows)->keyBy('lead_id');
        $this->assertSame([true, false], [$byLead[$due->id]['due'], $byLead[$later->id]['due']]);
        $this->assertSame('Staff B', $byLead[$due->id]['to']['name']);
    }

    public function test_follow_up_cover_can_cover_until_a_date_instead_of_switching_for_good(): void
    {
        $lead = $this->lead(self::A);
        $t = $this->task($lead, self::A);
        $t->update(['due_at' => now()->setTime(18, 0)]);
        $r = $this->postJson('/api/v1/leads/follow-up-cover/switch', ['date' => now()->toDateString(), 'from_user_id' => self::A, 'to_user_id' => self::B, 'move_lead' => true, 'until' => $this->end()])->assertOk();
        $this->assertSame(self::B, $lead->fresh()->assigned_to);
        $h = LeadHandover::first();
        $this->assertSame(['temporary', 'active', self::A], [$h->type, $h->status, $h->original_owner_id]);
        $this->assertSame(1, $r->json('covered'));

        $this->app->make(\App\Modules\Lead\Services\LeadHandoverService::class)->recall($h);
        $this->assertSame(self::A, $lead->fresh()->assigned_to);   // and it can be handed back
    }

    public function test_the_recall_command_hands_back_covers_that_have_ended(): void
    {
        $lead = $this->lead(self::A);
        app(\App\Modules\Lead\Services\LeadHandoverService::class)->temporary($lead, self::B, now()->addDay(), 'staff_on_leave', null, self::D);
        $this->travelTo(now()->addDays(3));
        $this->artisan('leads:recall-handovers')->expectsOutputToContain('1')->assertExitCode(0);
        $this->assertSame(self::A, $lead->fresh()->assigned_to);
    }

    public function test_the_recall_mode_is_a_company_setting_saved_from_lead_rules(): void
    {
        \App\Models\Company::flushEventListeners();   // CompanyObserver wants the roles tables
        $this->assertSame('auto', \App\Modules\Lead\Services\LeadRules::get(self::CO)['handover_recall']);
        $this->putJson('/api/v1/leads/rules', ['handover_recall' => 'weekly'])->assertStatus(422);
        $this->putJson('/api/v1/leads/rules', ['handover_recall' => 'manual'])->assertOk()->assertJsonPath('data.handover_recall', 'manual');
        $this->assertSame('manual', \App\Modules\Lead\Services\LeadRules::get(self::CO)['handover_recall']);
    }
}
