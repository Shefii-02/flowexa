<?php

namespace Tests\Feature\ApprovedAdmissions;

use App\Models\Lead;
use App\Models\ListingSale;
use App\Models\User;
use App\Modules\Hr\Models\HrIncentive;
use App\Modules\Hr\Support\SalesService;
use App\Modules\Lead\Services\AdmissionApprovalService;
use App\Modules\Lead\Services\LeadRules;
use Illuminate\Support\Facades\DB;

class ApprovedAdmissionsReviewFixesTest extends ApprovalTestCase
{
    private function svc(): SalesService { return app(SalesService::class); }

    private function http(): void
    {
        \App\Models\Company::flushEventListeners();   // CompanyObserver wants the roles tables
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => self::LEAD_BOSS, 'company_id' => self::CO]); $this->actingAs($u);
    }

    public function test_approving_only_pays_sales_whose_incentive_was_held_back_for_approval(): void
    {
        $lead = $this->lead(true);
        // an instalment-style sale: no incentive on the sale itself (it earns through its payments), and one whose incentive HR deleted
        foreach ([1, 2] as $_) { ListingSale::create(['company_id' => self::CO, 'lead_id' => $lead->id, 'listing_id' => 1, 'staff_id' => self::STAFF, 'amount' => 10000, 'sold_at' => now()->toDateString()]); }
        $this->svc()->onLeadApproved($lead);
        $this->assertSame(0, HrIncentive::count());
    }

    public function test_a_held_back_sale_is_paid_on_approval_and_goes_back_on_hold_when_the_approval_is_withdrawn(): void
    {
        $this->countApprovedOnly(true);
        $lead = $this->lead(false); $sale = $this->sale($lead);
        $this->assertTrue((bool) $sale->incentive_deferred);

        $lead->forceFill(['verified_at' => now()])->save();
        $this->svc()->onLeadApproved($lead->fresh());
        $this->assertSame([1, false], [HrIncentive::count(), (bool) $sale->fresh()->incentive_deferred]);

        $lead->forceFill(['verified_at' => null])->save();
        $this->svc()->onLeadUnapproved($lead->fresh());
        $this->assertSame([0, true], [HrIncentive::count(), (bool) $sale->fresh()->incentive_deferred]);

        $lead->forceFill(['verified_at' => now()])->save();
        $this->svc()->onLeadApproved($lead->fresh());
        $this->assertSame(1, HrIncentive::count());                     // approved again: paid once
    }

    public function test_a_lost_admission_is_neither_paid_nor_counted(): void
    {
        $this->countApprovedOnly(true);
        $lead = $this->lead(false); $this->sale($lead);
        $lead->forceFill(['stage' => 'lost', 'verified_at' => now()])->save();   // moved to Lost, then the closed outcome is approved
        $this->svc()->onLeadApproved($lead->fresh());
        $this->assertSame(0, HrIncentive::count());
        $this->assertSame(0, ListingSale::counted(self::CO)->count());
    }

    public function test_an_incentive_already_in_a_payroll_run_is_kept_when_the_approval_is_withdrawn(): void
    {
        $this->countApprovedOnly(true);
        $lead = $this->lead(true); $this->sale($lead);
        HrIncentive::query()->update(['status' => 'approved', 'payroll_item_id' => 7]);
        $lead->forceFill(['verified_at' => null])->save();
        $this->assertTrue($this->svc()->onLeadUnapproved($lead->fresh()));
        $this->assertSame(1, HrIncentive::count());
    }

    public function test_switching_verification_off_pays_the_admissions_it_approves_automatically(): void
    {
        $this->http(); $this->countApprovedOnly(true);
        $lead = $this->lead(false); $this->sale($lead);
        $this->putJson('/api/v1/leads/rules', ['verify_converted' => false])->assertOk();
        $this->assertNotNull($lead->fresh()->verified_at);
        $this->assertSame(1, HrIncentive::count());
    }

    public function test_a_lead_approved_automatically_when_it_is_enrolled_earns_its_held_back_incentive(): void
    {
        $this->countApprovedOnly(true, null, ['verify_converted' => false]);
        $lead = $this->lead(false, 'follow_up'); $lead->forceFill(['enrolled_at' => null])->save();
        ListingSale::create(['company_id' => self::CO, 'lead_id' => $lead->id, 'listing_id' => 1, 'staff_id' => self::STAFF, 'amount' => 20000, 'sold_at' => now()->toDateString(), 'incentive_deferred' => true]);
        app(\App\Modules\Lead\Repositories\LeadRepository::class)->update($lead, new \App\Modules\Lead\DTOs\UpdateLeadDTO(stage: 'enrolled'));
        $this->assertNotNull($lead->fresh()->verified_at);
        $this->assertSame(1, HrIncentive::count());
    }

    public function test_switching_the_setting_off_releases_every_held_back_incentive(): void
    {
        $this->http(); $this->countApprovedOnly(true);
        $a = $this->lead(false); $this->sale($a); $b = $this->lead(false); $this->sale($b);
        $this->assertSame(0, HrIncentive::count());
        $this->putJson('/api/v1/leads/rules', ['count_approved_only' => false])->assertOk();
        $this->assertSame(2, HrIncentive::count());                     // nobody is left waiting for an approval that no longer matters
    }

    public function test_turning_the_setting_on_leaves_the_past_alone_and_stamps_the_day(): void
    {
        $this->http(); $this->countApprovedOnly(false);
        $old = $this->lead(false); $old->forceFill(['enrolled_at' => now()->subDays(3)])->save();
        $oldSale = $this->sale($old); $oldSale->forceFill(['sold_at' => now()->subDays(3)->toDateString()])->save();

        $this->putJson('/api/v1/leads/rules', ['count_approved_only' => true])->assertOk();
        $this->assertSame(now()->toDateString(), LeadRules::get(self::CO)['count_approved_since']);

        $new = $this->lead(false); $this->sale($new);
        $this->assertSame([1, 1], [ListingSale::counted(self::CO)->count(), Lead::countedAdmissions(self::CO)->count()]);   // the old one still counts, today's waits
        $this->assertSame($oldSale->id, ListingSale::counted(self::CO)->value('id'));
    }

    public function test_approving_again_repairs_leads_that_were_approved_but_never_paid(): void
    {
        $this->http(); $this->countApprovedOnly(true);
        $lead = $this->lead(true);
        ListingSale::create(['company_id' => self::CO, 'lead_id' => $lead->id, 'listing_id' => 1, 'staff_id' => self::STAFF, 'amount' => 20000, 'sold_at' => now()->toDateString(), 'incentive_deferred' => true]);
        $this->postJson('/api/v1/leads/verification/approve', ['lead_ids' => [$lead->id]])->assertOk();
        $this->assertSame(1, HrIncentive::count());
    }

    public function test_a_re_enrolled_lead_that_was_once_rejected_shows_as_awaiting_again(): void
    {
        $this->countApprovedOnly(true);
        $back = $this->lead(false); $back->forceFill(['verification_rejected_at' => now()->subDay()])->save();     // rejected, then closed again
        $sentBack = $this->lead(false, 'follow_up'); $sentBack->forceFill(['verification_rejected_at' => now()])->save();   // rejected and still open
        $row = app(AdmissionApprovalService::class)->forUsers(self::CO, [self::STAFF], now()->startOfMonth(), now()->endOfMonth())[self::STAFF];
        $this->assertSame([1, 1], [$row['awaiting'], $row['rejected']]);
    }

    public function test_the_owner_hears_about_it_with_indian_digit_grouping_and_only_when_the_setting_is_on(): void
    {
        $this->http(); $this->countApprovedOnly(true);
        $lead = $this->lead(false, 'enrolled', 1500000); $this->sale($lead, 1500000);
        $this->postJson('/api/v1/leads/verification/approve', ['lead_ids' => [$lead->id]])->assertOk();
        $this->assertStringContainsString('₹1,50,000', \App\Models\UserNotification::where('user_id', self::STAFF)->value('body'));

        $this->countApprovedOnly(false);
        $other = $this->lead(false); $this->sale($other);
        \App\Models\UserNotification::query()->delete();
        $this->postJson('/api/v1/leads/verification/approve', ['lead_ids' => [$other->id]])->assertOk();
        $this->assertStringNotContainsString('counts toward your target', (string) \App\Models\UserNotification::where('user_id', self::STAFF)->value('body'));
    }

    public function test_the_rules_endpoint_needs_company_wide_access_and_the_staff_screens_use_the_counted_scopes(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => in_array('PUT', $r->methods(), true) && $r->uri() === 'api/v1/leads/rules');
        $this->assertContains('company.wide', $route->gatherMiddleware());

        // every screen that counts sales / conversions toward a target or leaderboard must use the counted scopes
        foreach (['app/Modules/Hr/Http/Controllers/DashboardController.php', 'app/Http/Controllers/SalesTeamHomeController.php', 'app/Modules/Staff/Http/Controllers/StaffExtrasController.php',
                  'app/Modules/Hr/Support/StaffCompensation.php', 'app/Modules/Hr/Http/Controllers/SalesStaffDashboardController.php'] as $f) {
            $src = file_get_contents(base_path($f));
            $this->assertStringNotContainsString("ListingSale::where('company_id'", $src, "$f counts every sale, approved or not");
        }
    }
}
