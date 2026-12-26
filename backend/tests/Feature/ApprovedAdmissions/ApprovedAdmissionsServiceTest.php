<?php

namespace Tests\Feature\ApprovedAdmissions;

use App\Models\Lead;
use App\Models\ListingSale;
use App\Modules\Hr\Models\HrIncentive;
use App\Modules\Hr\Support\SalesService;
use App\Modules\Lead\Services\LeadRules;

class ApprovedAdmissionsServiceTest extends ApprovalTestCase
{
    private function svc(): SalesService { return app(SalesService::class); }

    public function test_the_setting_is_off_by_default_so_nothing_changes_for_existing_companies(): void
    {
        $this->assertFalse(LeadRules::get(self::CO)['count_approved_only']);
        $this->assertFalse(LeadRules::countApprovedOnly(self::CO));
        $sale = $this->sale($this->lead(false));
        $this->assertNotNull($sale->incentive_id);                                   // an incentive straight away, as before
        $this->assertSame(1, ListingSale::counted(self::CO)->count());               // and the sale counts
    }

    public function test_with_the_setting_on_a_sale_for_an_unapproved_admission_has_no_incentive_and_does_not_count(): void
    {
        $this->countApprovedOnly(true);
        $lead = $this->lead(false);
        $sale = $this->sale($lead);

        $this->assertNull($sale->incentive_id);
        $this->assertSame(0, HrIncentive::count());
        $this->assertSame([1, 0], [ListingSale::count(), ListingSale::counted(self::CO)->count()]);   // recorded, not counted
        $this->assertSame(0.0, (float) ListingSale::counted(self::CO)->sum('amount'));
    }

    public function test_a_sale_with_no_lead_behind_it_always_counts_and_earns_at_once(): void
    {
        $this->countApprovedOnly(true);
        $sale = $this->svc()->record(self::CO, ['listing_id' => 1, 'staff_id' => self::STAFF, 'amount' => 5000, 'sold_at' => now()->toDateString()]);
        $this->assertNotNull($sale->incentive_id);
        $this->assertSame(1, ListingSale::counted(self::CO)->count());
    }

    public function test_approving_the_admission_issues_the_incentive_once_and_makes_the_sale_count(): void
    {
        $this->countApprovedOnly(true);
        $lead = $this->lead(false);
        $sale = $this->sale($lead);

        $lead->forceFill(['verified_at' => now()])->save();
        $this->svc()->onLeadApproved($lead->fresh());
        $this->svc()->onLeadApproved($lead->fresh());                                  // pressing approve twice must not pay twice

        $inc = HrIncentive::first();
        $this->assertSame(1, HrIncentive::count());
        $this->assertSame([2000.0, 'pending', 'listing_sale', $sale->id, self::STAFF], [(float) $inc->amount, $inc->status, $inc->source_type, $inc->source_id, $inc->user_id]);
        $this->assertSame($inc->id, $sale->fresh()->incentive_id);
        $this->assertSame(20000.0, (float) ListingSale::counted(self::CO)->sum('amount'));
    }

    public function test_taking_the_approval_back_removes_a_pending_incentive_but_never_one_already_paid(): void
    {
        $this->countApprovedOnly(true);
        $a = $this->lead(true); $this->sale($a);                                       // approved at the time: incentive issued by record()
        $b = $this->lead(true); $this->sale($b);
        $this->assertSame(2, HrIncentive::count());
        HrIncentive::where('source_id', ListingSale::where('lead_id', $b->id)->value('id'))->update(['status' => 'paid']);

        $a->forceFill(['verified_at' => null])->save(); $b->forceFill(['verified_at' => null])->save();
        $this->assertFalse($this->svc()->onLeadUnapproved($a->fresh()));               // nothing was paid
        $this->assertTrue($this->svc()->onLeadUnapproved($b->fresh()));                // this one was: it stays, the caller is told

        $this->assertSame(1, HrIncentive::count());
        $this->assertSame('paid', HrIncentive::first()->status);
        $this->assertNull(ListingSale::where('lead_id', $a->id)->first()->incentive_id);
        $this->assertSame(0, ListingSale::counted(self::CO)->count());                 // neither counts any more
    }

    public function test_with_the_setting_off_taking_an_approval_back_changes_nothing_about_incentives(): void
    {
        $lead = $this->lead(true); $this->sale($lead);
        $lead->forceFill(['verified_at' => null])->save();
        $this->assertFalse($this->svc()->onLeadUnapproved($lead->fresh()));
        $this->assertSame(1, HrIncentive::count());                                     // the old behaviour: rejecting never undid the incentive
    }

    public function test_conversions_are_counted_only_when_approved_if_the_setting_is_on(): void
    {
        $this->lead(true); $this->lead(false);
        $this->assertSame(2, Lead::countedAdmissions(self::CO)->count());              // off: both
        $this->countApprovedOnly(true);
        $this->assertSame(1, Lead::countedAdmissions(self::CO)->count());              // on: the approved one
    }

    public function test_the_incentive_an_approval_would_create_can_be_estimated_beforehand(): void
    {
        $this->assertSame(2000.0, $this->svc()->estimateIncentive(self::CO, 1, 20000.0));
        $this->assertSame(0.0, $this->svc()->estimateIncentive(self::CO, 1, 0.0));
    }
}
