<?php

namespace Tests\Feature\LeadHandover;

use App\Models\CrmTask;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\UserNotification;
use App\Modules\Lead\Exceptions\LeadHandoverException;
use App\Modules\Lead\Models\LeadHandover;
use App\Modules\Lead\Services\LeadHandoverService;
use Illuminate\Support\Facades\DB;

class LeadHandoverServiceTest extends HandoverTestCase
{
    private function svc(): LeadHandoverService { return app(LeadHandoverService::class); }
    private function end(int $days = 3) { return now()->addDays($days)->endOfDay(); }

    public function test_temporary_cover_moves_the_lead_and_its_open_followups_and_keeps_the_original_owner(): void
    {
        $lead = $this->lead(self::A);
        $open = $this->task($lead, self::A); $done = $this->task($lead, self::A, 'done'); $other = $this->task($lead, self::D);

        $h = $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', 'A is away', self::D);

        $this->assertSame([self::B, self::A], [$lead->fresh()->assigned_to, (int) $lead->fresh()->original_owner_id]);
        $this->assertSame(self::B, $open->fresh()->assigned_to);
        $this->assertSame(self::A, $done->fresh()->assigned_to);     // finished work is never rewritten
        $this->assertSame(self::D, $other->fresh()->assigned_to);    // somebody else's task is not ours to move
        $this->assertSame(['temporary', 'active', self::A, self::A, self::B, true], [$h->type, $h->status, $h->original_owner_id, $h->from_user_id, $h->to_user_id, $h->moved_lead]);
        $this->assertSame([$open->id], $h->task_ids);
        $this->assertSame(1, LeadEvent::where('event', 'handover_temporary')->count());
        $this->assertEqualsCanonicalizing([self::B, self::A], UserNotification::pluck('user_id')->all());   // the cover and the owner are told
    }

    public function test_cover_for_the_followups_only_leaves_the_lead_with_its_owner(): void
    {
        $lead = $this->lead(self::A);
        $t = $this->task($lead, self::A);
        $h = $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D, false);

        $this->assertSame([self::A, self::B], [$lead->fresh()->assigned_to, $t->fresh()->assigned_to]);
        $this->assertFalse($h->moved_lead);
        $this->svc()->recall($h);
        $this->assertSame([self::A, self::A], [$lead->fresh()->assigned_to, $t->fresh()->assigned_to]);
    }

    public function test_it_refuses_a_cover_who_cannot_take_it(): void
    {
        $lead = $this->lead(self::A);
        DB::table('users')->where('id', self::C)->update(['is_active' => false]);
        $bad = [
            'inactive'    => fn () => $this->svc()->temporary($lead, self::C, $this->end(), 'x', null, self::D),
            'same person' => fn () => $this->svc()->temporary($lead, self::A, $this->end(), 'x', null, self::D),
            'past end'    => fn () => $this->svc()->temporary($lead, self::B, now()->subDay(), 'x', null, self::D),
            'no such user' => fn () => $this->svc()->temporary($lead, 999, $this->end(), 'x', null, self::D),
        ];
        foreach ($bad as $why => $call) {
            try { $call(); $this->fail("accepted: $why"); } catch (LeadHandoverException) { $this->assertTrue(true); }
        }
        $this->assertSame(0, LeadHandover::count());
        $lead->update(['stage' => 'enrolled']);   // a lead that is already won / lost needs no cover
        $this->expectException(LeadHandoverException::class);
        $this->svc()->temporary($lead, self::B, $this->end(), 'x', null, self::D);
    }

    public function test_handing_a_covered_lead_on_to_c_keeps_a_as_the_original_owner_and_closes_bs_handover(): void
    {
        $lead = $this->lead(self::A);
        $t = $this->task($lead, self::A);
        $first = $this->svc()->temporary($lead, self::B, $this->end(2), 'staff_on_leave', null, self::D);
        $second = $this->svc()->temporary($lead->fresh(), self::C, $this->end(3), 'staff_unavailable', 'B is away too', self::D);

        $this->assertSame('handed_on', $first->fresh()->status);
        $this->assertSame(['active', self::A, self::B, self::C, $first->id], [$second->status, $second->original_owner_id, $second->from_user_id, $second->to_user_id, $second->parent_id]);
        $this->assertSame([self::C, self::A], [$lead->fresh()->assigned_to, (int) $lead->fresh()->original_owner_id]);
        $this->assertSame(self::C, $t->fresh()->assigned_to);
        $this->assertSame(1, LeadHandover::where('lead_id', $lead->id)->where('status', 'active')->count());
    }

    public function test_recall_returns_only_open_followups_to_the_owner_and_keeps_finished_work_with_who_did_it(): void
    {
        $lead = $this->lead(self::A);
        $h = $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D);
        $doneByB = $this->task($lead, self::B, 'done');          // B finished this during the cover
        $newByB = $this->task($lead, self::B, 'open', 'Next call');   // and booked the next one

        $this->svc()->recall($h, self::D);

        $this->assertSame([self::A, self::B, self::A], [$lead->fresh()->assigned_to, $doneByB->fresh()->assigned_to, $newByB->fresh()->assigned_to]);
        $h = $h->fresh();
        $this->assertSame(['recalled', self::D], [$h->status, $h->ended_by]);
        $this->assertNotNull($h->ended_at);
        $this->assertSame(1, LeadEvent::where('event', 'handover_recalled')->count());
    }

    public function test_recall_leaves_a_lead_that_was_closed_or_moved_by_someone_else_alone(): void
    {
        $won = $this->lead(self::A);
        $h1 = $this->svc()->temporary($won, self::B, $this->end(), 'staff_on_leave', null, self::D);
        $won->fresh()->update(['stage' => 'enrolled']);          // B closed the admission during the cover
        $this->svc()->recall($h1);
        $this->assertSame(['completed', self::B], [$h1->fresh()->status, $won->fresh()->assigned_to]);   // not pulled back to A

        $moved = $this->lead(self::A);
        $h2 = $this->svc()->temporary($moved, self::B, $this->end(), 'staff_on_leave', null, self::D);
        $moved->fresh()->update(['assigned_to' => self::D]);     // a manager gave it to D meanwhile
        $this->svc()->recall($h2);
        $this->assertSame(['superseded', self::D], [$h2->fresh()->status, $moved->fresh()->assigned_to]);
    }

    public function test_recall_twice_does_nothing_the_second_time(): void
    {
        $lead = $this->lead(self::A);
        $h = $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D);
        $this->svc()->recall($h);
        $lead->fresh()->update(['assigned_to' => self::C]);
        $this->svc()->recall($h->fresh());
        $this->assertSame(self::C, $lead->fresh()->assigned_to);
        $this->assertSame(1, LeadEvent::where('event', 'handover_recalled')->count());
    }

    public function test_recall_is_refused_while_the_original_owner_cannot_take_it_back(): void
    {
        $lead = $this->lead(self::A);
        $h = $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D);
        DB::table('users')->where('id', self::A)->update(['is_active' => false]);
        try { $this->svc()->recall($h); $this->fail('recalled to an inactive owner'); } catch (LeadHandoverException) { $this->assertTrue(true); }
        $this->assertSame(['active', self::B], [$h->fresh()->status, $lead->fresh()->assigned_to]);
    }

    public function test_extend_only_moves_the_end_later_and_only_while_active(): void
    {
        $lead = $this->lead(self::A);
        $h = $this->svc()->temporary($lead, self::B, $this->end(2), 'staff_on_leave', null, self::D);
        $newEnd = $this->end(5);
        $this->svc()->extend($h, $newEnd, self::D);
        $this->assertSame($newEnd->toDateString(), $h->fresh()->ends_at->toDateString());
        $this->assertSame('23:59:59', $h->fresh()->ends_at->format('H:i:s'));
        $this->assertSame(1, LeadEvent::where('event', 'handover_extended')->count());

        try { $this->svc()->extend($h->fresh(), $this->end(1), self::D); $this->fail('shortened'); } catch (LeadHandoverException) { $this->assertTrue(true); }
        $this->svc()->recall($h->fresh());
        $this->expectException(LeadHandoverException::class);
        $this->svc()->extend($h->fresh(), $this->end(9), self::D);
    }

    public function test_a_permanent_transfer_ends_the_cover_moves_the_work_and_keeps_the_original_owner(): void
    {
        $lead = $this->lead(self::A);
        $t = $this->task($lead, self::A);
        $cover = $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D);
        $h = $this->svc()->permanent($lead->fresh(), self::C, 'left_company', 'A resigned', self::D);

        $this->assertSame('superseded', $cover->fresh()->status);
        $this->assertSame(['permanent', 'permanent', self::A, self::C], [$h->type, $h->status, $h->original_owner_id, $h->to_user_id]);
        $this->assertSame([self::C, self::C, self::A], [$lead->fresh()->assigned_to, $t->fresh()->assigned_to, (int) $lead->fresh()->original_owner_id]);
        $this->svc()->recallDue(true);   // nothing left to recall
        $this->assertSame(self::C, $lead->fresh()->assigned_to);
    }

    public function test_due_covers_are_recalled_automatically_unless_the_company_chose_manual(): void
    {
        $due = $this->lead(self::A); $later = $this->lead(self::A);
        $a = $this->svc()->temporary($due, self::B, $this->end(1), 'staff_on_leave', null, self::D);
        $b = $this->svc()->temporary($later, self::B, $this->end(9), 'staff_on_leave', null, self::D);
        $this->travelTo(now()->addDays(2));

        DB::table('companies')->where('id', self::CO)->update(['settings' => json_encode(['lead_rules' => ['handover_recall' => 'manual']])]);
        $this->assertSame(0, $this->svc()->recallDue());                 // manual: the admin presses Recall
        $this->assertSame('active', $a->fresh()->status);

        DB::table('companies')->where('id', self::CO)->update(['settings' => null]);   // default = auto
        $this->assertSame(1, $this->svc()->recallDue());
        $this->assertSame(['recalled', 'active'], [$a->fresh()->status, $b->fresh()->status]);
        $this->assertSame(self::A, $due->fresh()->assigned_to);
        $this->assertSame(self::B, $later->fresh()->assigned_to);
    }

    public function test_history_shows_original_owner_current_handler_the_active_cover_and_every_step(): void
    {
        $lead = $this->lead(self::A);
        $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D);
        $this->svc()->temporary($lead->fresh(), self::C, $this->end(), 'staff_unavailable', null, self::D);
        $h = $this->svc()->history($lead->fresh());

        $this->assertSame(['Staff A', 'Staff C', 'Staff C'], [$h['original_owner']['name'], $h['current_handler']['name'], $h['active']['to']['name']]);
        $this->assertSame(['handed_on', 'active'], array_column($h['history'], 'status'));
    }

    public function test_the_original_owner_is_recorded_when_the_lead_is_first_given_and_a_cover_does_not_change_it(): void
    {
        $lead = $this->lead(self::A);
        $this->assertSame(self::A, (int) $lead->fresh()->original_owner_id);   // set at the first assignment (it used to wait for the first hand-over)
        $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D);
        $this->assertSame(self::A, (int) $lead->fresh()->original_owner_id);
    }

    public function test_recall_goes_back_to_whoever_held_the_lead_when_the_cover_started_not_to_a_stale_original_owner(): void
    {
        $lead = $this->lead(self::A);                                   // A is the original owner of record …
        $lead->update(['assigned_to' => self::D]);                      // … but a manager gave it to D with the normal "Switch staff"
        $h = $this->svc()->temporary($lead->fresh(), self::B, $this->end(), 'staff_on_leave', null, self::C);
        $this->assertSame(self::D, $h->return_to_user_id);
        $this->svc()->recall($h);
        $this->assertSame(self::D, $lead->fresh()->assigned_to);        // back to D, not to A

        $perm = $this->lead(self::A);
        $this->svc()->permanent($perm, self::C, 'left_company', null, self::D);   // A gave it up for good, then C goes on leave
        $cover = $this->svc()->temporary($perm->fresh(), self::B, $this->end(), 'staff_on_leave', null, self::D);
        $this->svc()->recall($cover);
        $this->assertSame(self::C, $perm->fresh()->assigned_to);
    }

    public function test_a_chain_hands_back_to_who_held_it_at_the_start(): void
    {
        $lead = $this->lead(self::A);
        $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D);
        $second = $this->svc()->temporary($lead->fresh(), self::C, $this->end(), 'staff_unavailable', null, self::D);
        $this->assertSame(self::A, $second->return_to_user_id);
        $this->svc()->recall($second);
        $this->assertSame(self::A, $lead->fresh()->assigned_to);
    }

    public function test_a_lead_nobody_holds_cannot_be_covered(): void
    {
        $lead = $this->lead(self::A);
        $lead->forceFill(['assigned_to' => null])->save();
        try { $this->svc()->temporary($lead, self::B, $this->end(), 'x', null, self::D); $this->fail('covered an unassigned lead'); }
        catch (LeadHandoverException $e) { $this->assertStringContainsString('Assign', $e->getMessage()); }
        $this->assertSame(0, LeadHandover::count());
    }

    public function test_giving_the_lead_to_someone_by_another_route_ends_the_cover(): void
    {
        $lead = $this->lead(self::A);
        $h = $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D);
        $lead->fresh()->update(['assigned_to' => self::C]);               // the normal assign / bulk reassign / switch-request path
        $this->assertSame('superseded', $h->fresh()->status);
        $this->assertSame(self::C, $this->svc()->history($lead->fresh())['current_handler']['id']);
        $this->assertSame(0, $this->svc()->recallDue(true));              // nothing to hand back later
        $this->assertSame(self::C, $lead->fresh()->assigned_to);
    }

    public function test_the_cover_survives_the_changes_it_makes_itself(): void
    {
        $lead = $this->lead(self::A);
        $a = $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D);
        $this->assertSame('active', $a->fresh()->status);                 // moving the lead to B did not look like "someone else moved it"
        $b = $this->svc()->temporary($lead->fresh(), self::C, $this->end(), 'staff_unavailable', null, self::D);
        $this->assertSame(['handed_on', 'active'], [$a->fresh()->status, $b->fresh()->status]);
    }

    public function test_a_follow_up_only_cover_ends_too_when_the_lead_is_given_to_someone_else(): void
    {
        $lead = $this->lead(self::A);
        $t = $this->task($lead, self::A);
        $h = $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D, false);
        $lead->fresh()->update(['assigned_to' => self::D]);
        $this->assertSame('superseded', $h->fresh()->status);
        $this->svc()->recall($h->fresh());
        $this->assertSame([self::D, self::B], [$lead->fresh()->assigned_to, $t->fresh()->assigned_to]);   // B's follow-up is not dragged back to A
    }

    public function test_recalling_a_follow_up_only_cover_after_a_move_to_a_cover_in_the_chain_brings_the_lead_home_too(): void
    {
        $lead = $this->lead(self::A);
        $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D);               // lead goes to B
        $second = $this->svc()->temporary($lead->fresh(), self::C, $this->end(), 'staff_unavailable', null, self::D, false);   // C only gets the follow-ups
        $this->assertSame(self::B, $lead->fresh()->assigned_to);
        $this->svc()->recall($second);
        $this->assertSame(self::A, $lead->fresh()->assigned_to);          // the lead does not stay with B for good
    }

    public function test_one_failing_cover_does_not_stop_the_others_being_recalled(): void
    {
        $a = $this->lead(self::A); $b = $this->lead(self::A);
        $first = $this->svc()->temporary($a, self::B, $this->end(1), 'staff_on_leave', null, self::D);
        $second = $this->svc()->temporary($b, self::B, $this->end(1), 'staff_on_leave', null, self::D);
        $this->travelTo(now()->addDays(3));
        $svc = new class extends LeadHandoverService {
            public int $boom = 0;
            public function recall(LeadHandover $h, ?int $by = null, bool $auto = false): LeadHandover { if ($h->id === $this->boom) { throw new \RuntimeException('deadlock'); } return parent::recall($h, $by, $auto); }
        };
        $svc->boom = $first->id;
        $this->assertSame(1, $svc->recallDue(true));
        $this->assertSame(['active', 'recalled'], [$first->fresh()->status, $second->fresh()->status]);
    }

    public function test_handing_a_covered_lead_on_to_the_person_it_will_return_to_just_hands_it_back(): void
    {
        $lead = $this->lead(self::A);
        $first = $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D);
        $h = $this->svc()->temporary($lead->fresh(), self::A, $this->end(), 'staff_unavailable', null, self::D);
        $this->assertSame(['recalled', self::A, 0], [$first->fresh()->status, $lead->fresh()->assigned_to, LeadHandover::where('from_user_id', self::B)->where('to_user_id', self::A)->count()]);
        $this->assertSame($first->id, $h->id);
    }

    public function test_a_deleted_lead_is_not_handed_back(): void
    {
        $lead = $this->lead(self::A);
        $h = $this->svc()->temporary($lead, self::B, $this->end(), 'staff_on_leave', null, self::D);
        $lead->fresh()->delete();
        $this->svc()->recall($h);
        $this->assertSame('completed', $h->fresh()->status);
        $this->assertSame(self::B, Lead::withTrashed()->find($lead->id)->assigned_to);
    }
}
