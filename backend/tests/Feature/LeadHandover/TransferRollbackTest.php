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
}
