<?php

namespace Tests\Feature\Payout;

use App\Models\User;
use App\Modules\Lead\Services\LedgerService;
use App\Modules\Lead\Services\PayoutPerformance;
use App\Modules\Lead\Services\PayoutPolicy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

class PayoutPerformanceTest extends ApprovalTestCase
{
    private const B = 12;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('users')->insert(['id' => self::B, 'company_id' => self::CO, 'name' => 'B', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('crm_tasks', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->string('type')->default('followup'); $t->string('status')->default('open'); $t->string('title')->default('x'); $t->dateTime('due_at')->nullable(); $t->dateTime('completed_at')->nullable(); $t->timestamps(); });
        foreach (['2027_01_20_000001_create_lead_roles', '2027_01_21_000001_create_admission_snapshots', '2027_01_22_000001_create_payout_tables'] as $m) { (require base_path("database/migrations/{$m}.php"))->up(); }
        (new PayoutPolicy())->publish(self::CO, ['points_enabled' => true, 'commission_enabled' => true, 'points' => ['targets' => ['monthly' => 20]]], 1);
    }

    private function entry(int $user, float $points, float $amount, string $status = 'earned', ?string $date = null, int $lead = 1)
    {
        return app(LedgerService::class)->post(['company_id' => self::CO, 'user_id' => $user, 'lead_id' => $lead, 'role' => 'owner', 'txn_type' => 'credit', 'points' => $points, 'amount' => $amount, 'txn_date' => $date ?? today()->toDateString(), 'status' => $status]);
    }

    public function test_the_leaderboard_ranks_by_points_in_the_period_and_keeps_money_apart(): void
    {
        $this->entry(self::STAFF, 10, 0); $this->entry(self::B, 25, 0); $this->entry(self::STAFF, 10, 0);
        $this->entry(self::B, 0, 700, 'paid'); $this->entry(self::B, 100, 0, 'approved', now()->subYear()->toDateString());   // last year: not this month
        $rows = (new PayoutPerformance())->leaderboard(self::CO, 'monthly');
        $this->assertSame([self::B, self::STAFF], array_column($rows, 'user_id'));
        $this->assertSame([25.0, 20.0], array_column($rows, 'points'));
        $this->assertSame(700.0, $rows[0]['commission']['paid']);
    }

    public function test_a_reversal_takes_back_from_the_status_of_the_entry_it_reverses(): void
    {
        $e = $this->entry(self::STAFF, 0, 1000, 'approved');
        app(LedgerService::class)->reverse($e, 1, 'refund', 300);
        $me = (new PayoutPerformance())->staff(self::CO, self::STAFF, 'monthly');
        $this->assertSame(700.0, $me['commission']['approved']);
        $this->assertSame(0.0, $me['commission']['pending']);
    }

    public function test_target_achievement_follows_the_policy(): void
    {
        $this->entry(self::STAFF, 15, 0);
        $this->assertSame(75.0, (new PayoutPerformance())->staff(self::CO, self::STAFF, 'monthly')['target_percent']);
    }

    public function test_the_staff_dashboard_counts_leads_followups_and_admissions_by_role(): void
    {
        $l1 = $this->lead(true, 'new'); $l2 = $this->lead(true, 'enrolled');
        DB::table('crm_tasks')->insert(['company_id' => self::CO, 'lead_id' => $l1->id, 'assigned_to' => self::STAFF, 'status' => 'done', 'created_at' => now(), 'updated_at' => now()]);
        $this->entry(self::STAFF, 10, 0, 'approved', null, $l2->id);
        $s = (new PayoutPerformance())->staff(self::CO, self::STAFF, 'monthly');
        $this->assertSame([2, 1, 1, 1], [$s['assigned_leads'], $s['active_leads'], $s['follow_ups_done'], $s['admissions']['owner']]);
    }

    public function test_commission_is_hidden_from_staff_when_the_policy_says_so(): void
    {
        (new PayoutPolicy())->publish(self::CO, ['points_enabled' => true, 'advanced' => ['staff_sees_commission' => false]], 1);
        $this->entry(self::STAFF, 5, 100);
        $me = (new PayoutPerformance())->staff(self::CO, self::STAFF, 'monthly', false);
        $this->assertNull($me['commission']);
        $this->assertSame(5.0, $me['points']);
    }
}
