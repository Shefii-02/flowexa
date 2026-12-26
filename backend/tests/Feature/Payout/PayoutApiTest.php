<?php

namespace Tests\Feature\Payout;

use App\Models\User;
use App\Modules\Lead\Http\Controllers\PayoutController;
use App\Modules\Lead\Services\ContributionService;
use App\Modules\Lead\Services\LeadRoleService;
use App\Modules\Lead\Services\LedgerService;
use App\Modules\Lead\Services\PayoutPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

class PayoutApiTest extends ApprovalTestCase
{
    private bool $admin = true;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('crm_tasks', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->string('type')->default('followup'); $t->string('status')->default('open'); $t->string('title')->default('x'); $t->dateTime('due_at')->nullable(); $t->dateTime('completed_at')->nullable(); $t->timestamps(); });
        foreach (['2027_01_20_000001_create_lead_roles', '2027_01_21_000001_create_admission_snapshots', '2027_01_22_000001_create_payout_tables'] as $m) { (require base_path("database/migrations/{$m}.php"))->up(); }
        $this->withoutMiddleware();
        $this->app->bind(PayoutController::class, fn ($app) => new class($app->make(PayoutPolicy::class), $app->make(LedgerService::class), $app->make(\App\Modules\Lead\Services\PayoutPerformance::class), $app->make(ContributionService::class), fn () => $this->admin) extends PayoutController {
            public function __construct($a, $b, $c, $d, private \Closure $is) { parent::__construct($a, $b, $c, $d); }
            protected function isAdmin(): bool { return ($this->is)(); }
        });
        $u = new User(); $u->forceFill(['id' => self::STAFF, 'company_id' => self::CO]); $this->actingAs($u);
    }

    private function entry(int $user, float $amount = 100)
    {
        return app(LedgerService::class)->post(['company_id' => self::CO, 'user_id' => $user, 'lead_id' => 1, 'role' => 'owner', 'txn_type' => 'credit', 'amount' => $amount, 'txn_date' => today()->toDateString(), 'status' => 'approved']);
    }

    public function test_publishing_a_policy_is_validated_and_versioned(): void
    {
        $this->postJson('/api/v1/leads/payout/policy', ['config' => ['commission_enabled' => true, 'shares' => ['owner' => 50, 'follow_up' => 20, 'closer' => 20]]])->assertStatus(422);
        $this->postJson('/api/v1/leads/payout/policy', ['config' => ['commission_enabled' => true]])->assertCreated()->assertJsonPath('policy.version', 1);
        $this->getJson('/api/v1/leads/payout/policy')->assertOk()->assertJsonPath('current.mode', 'commission')->assertJsonCount(1, 'history');
    }

    public function test_staff_see_only_their_own_numbers_and_ledger(): void
    {
        $this->admin = false;
        $this->entry(self::STAFF); $this->entry(self::LEAD_BOSS, 999);
        $this->getJson('/api/v1/leads/payout/staff/' . self::LEAD_BOSS)->assertStatus(403);
        $this->getJson('/api/v1/leads/payout/me')->assertOk()->assertJsonPath('user_id', self::STAFF);
        $this->assertSame([self::STAFF], collect($this->getJson('/api/v1/leads/payout/ledger')->assertOk()->json('rows'))->pluck('user_id')->unique()->all());
    }

    public function test_commission_is_hidden_from_staff_when_the_policy_says_so(): void
    {
        (new PayoutPolicy())->publish(self::CO, ['commission_enabled' => true, 'advanced' => ['staff_sees_commission' => false]], 1);
        $this->entry(self::STAFF);
        $this->admin = false;
        $this->getJson('/api/v1/leads/payout/me')->assertOk()->assertJsonPath('commission', null);
        $this->assertNull($this->getJson('/api/v1/leads/payout/ledger')->json('rows.0.amount'));
        $this->admin = true;
        $this->assertNotNull($this->getJson('/api/v1/leads/payout/ledger')->json('rows.0.amount'));
    }

    public function test_an_admission_override_needs_a_reason_and_100_percent(): void
    {
        $lead = $this->lead(true, 'enrolled');
        app(LeadRoleService::class)->add($lead, 'owner', self::STAFF, null, null);
        $url = "/api/v1/leads/{$lead->id}/contribution/override";
        $this->postJson($url, ['reason' => '', 'rows' => [['user_id' => self::STAFF, 'role' => 'owner', 'percent' => 100]]])->assertStatus(422);
        $this->postJson($url, ['reason' => 'agreed', 'rows' => [['user_id' => self::STAFF, 'role' => 'owner', 'percent' => 90]]])->assertStatus(422);
        $this->postJson($url, ['reason' => 'agreed', 'rows' => [['user_id' => self::STAFF, 'role' => 'owner', 'percent' => 100]]])->assertCreated()->assertJsonPath('version', 2);
        $this->getJson("/api/v1/leads/{$lead->id}/contribution")->assertOk()->assertJsonCount(2, 'versions');
    }

    public function test_status_moves_reversals_adjustments_and_payouts_work_over_http(): void
    {
        $e = $this->entry(self::STAFF, 1000);
        $this->postJson("/api/v1/leads/payout/ledger/{$e->id}/reverse", ['reason' => 'refund', 'amount' => 400])->assertCreated();
        $this->postJson('/api/v1/leads/payout/adjust', ['user_id' => self::STAFF, 'amount' => 50, 'reason' => 'bonus'])->assertCreated();
        $this->postJson('/api/v1/leads/payout/adjust', ['user_id' => self::STAFF, 'amount' => 50, 'reason' => ''])->assertStatus(422);
        $p = $this->postJson('/api/v1/leads/payout/payouts', ['entry_ids' => [$e->id]])->assertCreated()->json('payout.id');
        $this->postJson("/api/v1/leads/payout/payouts/{$p}/paid")->assertStatus(422);   // not authorised yet (policy default)
        $this->postJson("/api/v1/leads/payout/payouts/{$p}/authorize")->assertOk();
        $this->postJson("/api/v1/leads/payout/payouts/{$p}/paid")->assertOk();
        $this->getJson("/api/v1/leads/payout/ledger/{$e->id}/history")->assertOk();
        $this->assertSame('paid', $e->fresh()->status);
    }

    public function test_audit_history_lists_converted_leads_with_their_status(): void
    {
        $a = $this->lead(true, 'enrolled'); $b = $this->lead(false, 'enrolled'); $this->lead(false, 'new');
        $r = $this->getJson('/api/v1/leads/payout/audit-history')->assertOk();
        $this->assertEqualsCanonicalizing(['approved', 'awaiting'], collect($r->json('rows'))->pluck('status')->all());
        $this->assertSame([$b->id], collect($this->getJson('/api/v1/leads/payout/audit-history?status=awaiting')->json('rows'))->pluck('lead_id')->all());
    }
}
