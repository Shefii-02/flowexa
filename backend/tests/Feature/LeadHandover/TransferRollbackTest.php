<?php

namespace Tests\Feature\LeadHandover;

use App\Modules\Lead\Exceptions\LeadHandoverException;
use App\Modules\Lead\Models\LeadHandover;
use App\Modules\Lead\Services\LeadHandoverService;
use Illuminate\Support\Facades\DB;

/** Rolling a permanent transfer back, and the original owner staying fixed through every move. */
class TransferRollbackTest extends HandoverTestCase
{
    private function svc(): LeadHandoverService { return app(LeadHandoverService::class); }

    public function test_a_transfer_can_be_rolled_back_and_the_follow_ups_go_with_it(): void
    {
        $lead = $this->lead(self::A); $task = $this->task($lead, self::A);
        $h = $this->svc()->permanent($lead, self::B, 'workload', null, self::C);
        $this->assertSame(self::B, (int) $lead->fresh()->assigned_to);

        $this->svc()->rollback($h, self::C, 'sent by mistake');

        $this->assertSame(self::A, (int) $lead->fresh()->assigned_to);
        $this->assertSame(self::A, (int) $task->fresh()->assigned_to);
        $this->assertSame('rolled_back', $h->fresh()->status);
        $e = DB::table('lead_events')->where('lead_id', $lead->id)->where('event', 'handover_rolled_back')->first();
        $p = json_decode($e->payload, true);
        $this->assertSame(['Staff B', 'Staff A', 'sent by mistake'], [$p['from_name'], $p['to_name'], $p['reason']]);   // the timeline reads "from → to — why"
    }

    public function test_a_transfer_cannot_be_rolled_back_once_the_lead_moved_again_or_closed(): void
    {
        $lead = $this->lead(self::A);
        $first = $this->svc()->permanent($lead, self::B, 'workload', null, self::C);
        $this->svc()->permanent($lead->fresh(), self::D, 'workload', null, self::C);   // B → D afterwards
        $this->expectException(LeadHandoverException::class);
        $this->svc()->rollback($first->fresh(), self::C);
    }

    public function test_the_original_owner_never_changes_through_several_transfers(): void
    {
        $lead = $this->lead(self::A);
        $this->svc()->permanent($lead, self::B, 'workload', null, self::C);
        $this->svc()->permanent($lead->fresh(), self::D, 'admin_decision', null, self::C);
        $this->assertSame(self::A, (int) $lead->fresh()->original_owner_id);
        $this->assertSame(self::D, (int) $lead->fresh()->assigned_to);
        $this->assertSame(2, LeadHandover::where('lead_id', $lead->id)->count());
    }

    public function test_sending_it_back_to_the_original_owner_is_one_more_transfer_that_keeps_the_history(): void
    {
        $lead = $this->lead(self::A);
        $this->svc()->permanent($lead, self::B, 'workload', null, self::C);
        $this->svc()->permanent($lead->fresh(), self::A, 'admin_decision', 'Rolled back to the original owner', self::C);   // what "Back to original owner" does
        $this->assertSame(self::A, (int) $lead->fresh()->assigned_to);
        $this->assertSame(self::A, (int) $lead->fresh()->original_owner_id);
        $this->assertSame(2, LeadHandover::where('lead_id', $lead->id)->count());
    }

    public function test_someone_holding_the_follow_up_or_the_original_ownership_can_open_the_lead_but_a_stranger_cannot(): void
    {
        $lead = $this->lead(self::A); $this->task($lead, self::B);                       // B holds the follow-up, the lead stays with A
        $this->assertTrue($lead->involves([self::B]));                                   // the follow-up holder
        $this->assertFalse($lead->involves([self::D]));                                  // a stranger

        $moved = $this->lead(self::A); $this->svc()->permanent($moved, self::C, 'workload', null, self::C);   // A had it first, C holds it now
        $this->assertTrue($moved->fresh()->involves([self::A]));                         // the original owner can still open it
        $this->assertFalse($moved->fresh()->involves([self::D]));
    }

    public function test_a_plain_reassignment_takes_the_open_follow_ups_with_it(): void
    {
        $lead = $this->lead(self::A); $open = $this->task($lead, self::A); $done = $this->task($lead, self::A, 'done');
        $lead->forceFill(['assigned_to' => self::B])->save();                              // any route that only changes the owner
        $this->assertSame(self::B, (int) $open->fresh()->assigned_to);                     // no longer overdue in A's My Day
        $this->assertSame(self::A, (int) $done->fresh()->assigned_to);                     // finished work stays where it was done
    }

    public function test_the_cleanup_command_moves_old_stale_follow_ups_but_leaves_a_running_cover_alone(): void
    {
        $stale = $this->lead(self::A); $t1 = $this->task($stale, self::A);
        DB::table('leads')->where('id', $stale->id)->update(['assigned_to' => self::B]);   // moved long ago without its follow-up
        $covered = $this->lead(self::A); $t2 = $this->task($covered, self::A);
        $this->svc()->temporary($covered, self::D, now()->addDays(2), 'staff_on_leave', null, self::C, false);   // follow-ups only: the lead stays with A, D covers

        $this->artisan('leads:move-stale-followups')->assertSuccessful();
        $this->assertSame(self::A, (int) $t1->fresh()->assigned_to);                        // dry run changes nothing
        $this->artisan('leads:move-stale-followups', ['--apply' => true])->assertSuccessful();
        $this->assertSame(self::B, (int) $t1->fresh()->assigned_to);
        $this->assertSame(self::D, (int) $t2->fresh()->assigned_to);                        // the cover keeps what it was given
    }

    public function test_a_rejected_leads_rejection_date_is_a_date_not_a_string(): void
    {
        \Illuminate\Support\Facades\Schema::table('leads', fn ($t) => $t->dateTime('verification_rejected_at')->nullable());
        $lead = $this->lead(self::A, 'follow_up');
        $lead->forceFill(['verification_rejected_at' => now()])->save();
        $this->assertInstanceOf(\Illuminate\Support\Carbon::class, \App\Models\Lead::find($lead->id)->verification_rejected_at);   // the verification list calls ->toIso8601String() on it
    }

    public function test_the_original_owner_is_recorded_at_the_first_assignment_whichever_path_makes_it(): void
    {
        $fresh = new \App\Models\Lead(); $fresh->forceFill(['company_id' => self::CO, 'assigned_to' => self::A, 'stage' => 'new'])->save();   // created already assigned
        $this->assertSame(self::A, (int) $fresh->fresh()->original_owner_id);

        $unowned = new \App\Models\Lead(); $unowned->forceFill(['company_id' => self::CO, 'stage' => 'new'])->save();
        $unowned->forceFill(['assigned_to' => self::A])->save();                                      // first given to A …
        $unowned->forceFill(['assigned_to' => self::B])->save();                                      // … and moved to B a second later by a path that never asks about owners
        $this->assertSame(self::A, (int) $unowned->fresh()->original_owner_id);                         // A had it first — not B

        $legacy = new \App\Models\Lead(); $legacy->forceFill(['company_id' => self::CO, 'assigned_to' => self::C, 'stage' => 'new'])->save();
        DB::table('leads')->where('id', $legacy->id)->update(['original_owner_id' => null]);
        $legacy->refresh()->forceFill(['assigned_to' => self::D])->save();                            // an older lead with none recorded, moved C → D
        $this->assertSame(self::C, (int) $legacy->fresh()->original_owner_id);
    }
}
