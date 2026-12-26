<?php

namespace Tests\Feature\ApprovedAdmissions;

use App\Models\Lead;
use App\Models\User;
use App\Modules\Lead\Http\Controllers\AdmissionSummaryController;
use App\Modules\Lead\Services\AdmissionApprovalService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AdmissionSummaryTest extends ApprovalTestCase
{
    private const OTHER = 12;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('users')->insert(['id' => self::OTHER, 'company_id' => self::CO, 'name' => 'Other', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_staff_targets')->insert(['company_id' => self::CO, 'user_id' => self::STAFF, 'month' => null, 'monthly_target' => 100000, 'created_at' => now(), 'updated_at' => now()]);
        $this->countApprovedOnly(true);
        // STAFF: 2 approved (one outside the month), 1 awaiting, 1 rejected; OTHER: 1 awaiting
        $this->lead(true);
        $old = $this->lead(true); $old->forceFill(['enrolled_at' => now()->subMonths(2)])->save();
        $this->lead(false);
        $rej = $this->lead(false, 'follow_up'); $rej->forceFill(['verification_rejected_at' => now(), 'verification_reject_reason' => 'No payment'])->save();
        $o = $this->lead(false); $o->forceFill(['assigned_to' => self::OTHER])->save();
        foreach (Lead::where('assigned_to', self::STAFF)->where('verified_at', '!=', null)->where('enrolled_at', '>', now()->subMonth())->get() as $l) { $this->sale($l, 30000); }
        foreach (Lead::where('assigned_to', self::STAFF)->whereNull('verified_at')->where('stage', 'enrolled')->get() as $l) { $this->sale($l, 20000); }
    }

    public function test_a_staff_members_month_in_approved_awaiting_and_rejected_with_what_is_waiting_to_be_earned(): void
    {
        $row = app(AdmissionApprovalService::class)->forUsers(self::CO, [self::STAFF, self::OTHER], now()->startOfMonth(), now()->endOfMonth());
        $this->assertSame([1, 1, 1, 2000.0], [$row[self::STAFF]['approved'], $row[self::STAFF]['awaiting'], $row[self::STAFF]['rejected'], $row[self::STAFF]['incentive_waiting']]);
        $this->assertSame([0, 1, 0], [$row[self::OTHER]['approved'], $row[self::OTHER]['awaiting'], $row[self::OTHER]['rejected']]);
    }

    private function actAs(bool $all, array $team = [self::STAFF]): void
    {
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => self::LEAD_BOSS, 'company_id' => self::CO]); $this->actingAs($u);
        $this->app->bind(AdmissionSummaryController::class, fn () => new class($all, $team) extends AdmissionSummaryController {
            public function __construct(private bool $all, private array $team) {}
            protected function canViewAll(): bool { return $this->all; }
            protected function teamIds(): array { return $this->team; }
        });
    }

    public function test_the_team_view_for_an_admin_covers_everyone_with_target_progress(): void
    {
        $this->actAs(true);
        $r = $this->getJson('/api/v1/leads/admissions/team?month=' . now()->format('Y-m'))->assertOk();
        $rows = collect($r->json('rows'))->keyBy('user_id');
        $this->assertSame([1, 1, 1, 100000.0, 30000.0, 30.0], [$rows[self::STAFF]['approved'], $rows[self::STAFF]['awaiting'], $rows[self::STAFF]['rejected'], (float) $rows[self::STAFF]['target'], (float) $rows[self::STAFF]['achieved'], (float) $rows[self::STAFF]['progress']]);
        $this->assertSame(1, $rows[self::OTHER]['awaiting']);
        $this->assertSame(2, $r->json('totals.awaiting'));
        $this->assertTrue($r->json('counting_approved_only'));
    }

    public function test_a_team_lead_sees_only_the_people_they_manage(): void
    {
        $this->actAs(false, [self::OTHER]);
        $rows = $this->getJson('/api/v1/leads/admissions/team')->assertOk()->json('rows');
        $this->assertSame([self::OTHER], array_column($rows, 'user_id'));
    }

    public function test_awaiting_admissions_can_be_listed_per_person_for_the_approver(): void
    {
        $this->actAs(true);
        $r = $this->getJson('/api/v1/leads/admissions/team?month=' . now()->format('Y-m'))->assertOk();
        $this->assertSame(2, $r->json('totals.awaiting'));
        $this->assertSame(['approved', 'awaiting', 'rejected'], array_values(array_intersect(['approved', 'awaiting', 'rejected'], array_keys($r->json('totals')))));
    }
}
