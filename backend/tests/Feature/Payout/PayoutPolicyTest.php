<?php

namespace Tests\Feature\Payout;

use App\Modules\Lead\Services\PayoutPolicy;
use Illuminate\Validation\ValidationException;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

class PayoutPolicyTest extends ApprovalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_22_000001_create_payout_tables.php'))->up();
    }

    private function cfg(array $o = []): array { return array_replace_recursive(['points_enabled' => true, 'commission_enabled' => true, 'effective_from' => '2026-01-01'], $o); }

    public function test_publishing_adds_a_version_and_never_edits_the_old_one(): void
    {
        $p = new PayoutPolicy();
        $v1 = $p->publish(self::CO, $this->cfg(), self::LEAD_BOSS);
        $v2 = $p->publish(self::CO, $this->cfg(['commission_enabled' => false]), self::LEAD_BOSS);
        $this->assertSame([1, 2], [$v1['version'], $v2['version']]);
        $this->assertTrue((bool) \DB::table('payout_policies')->where('version', 1)->value('config') && json_decode(\DB::table('payout_policies')->where('version', 1)->value('config'), true)['commission_enabled']);
        $this->assertSame('points', $v2['mode']);
        $this->assertSame('both', $v1['mode']);
    }

    public function test_everything_off_means_the_engine_is_off(): void
    {
        $this->assertSame('off', (new PayoutPolicy())->publish(self::CO, $this->cfg(['points_enabled' => false, 'commission_enabled' => false]), 1)['mode']);
    }

    public function test_a_policy_is_not_in_force_before_its_effective_date(): void
    {
        $p = new PayoutPolicy();
        $p->publish(self::CO, $this->cfg(['effective_from' => '2026-06-01']), 1);
        $this->assertNull($p->current(self::CO, '2026-05-31'));
        $this->assertSame(1, $p->current(self::CO, '2026-06-01')['version']);
    }

    public function test_the_policy_in_force_on_a_date_is_the_latest_effective_by_then(): void
    {
        $p = new PayoutPolicy();
        $p->publish(self::CO, $this->cfg(['effective_from' => '2026-01-01']), 1);
        $p->publish(self::CO, $this->cfg(['effective_from' => '2026-07-01', 'points_enabled' => false]), 1);
        $this->assertSame(1, $p->current(self::CO, '2026-06-30')['version']);
        $this->assertSame(2, $p->current(self::CO, '2026-07-01')['version']);
    }

    public function test_bad_values_are_refused(): void
    {
        foreach ([['commission' => ['basis' => 'weird']], ['commission' => ['percent' => 101]], ['period' => 'daily'], ['shares' => ['owner' => 50, 'follow_up' => 20, 'closer' => 20]]] as $bad) {
            try { (new PayoutPolicy())->publish(self::CO, $this->cfg($bad), 1); $this->fail('accepted ' . json_encode($bad)); }
            catch (ValidationException $e) { $this->assertNotEmpty($e->errors()); }
        }
    }

    public function test_ownership_points_and_advanced_settings_have_the_agreed_defaults(): void
    {
        $c = (new PayoutPolicy())->publish(self::CO, $this->cfg(), 1);
        $this->assertTrue($c['ownership']['owner_permanent']);
        $this->assertSame(['auto', 'separate', true], [$c['ownership']['closer_mode'], $c['ownership']['receiver_mode'], $c['ownership']['follow_up_multiple']]);
        $this->assertSame(['owner' => true, 'follow_up' => true, 'closer' => true, 'receiver' => true], $c['roles_enabled']);
        $this->assertSame([true, true, true, false, true], [$c['advanced']['staff_sees_commission'], $c['advanced']['manual_adjustment'], $c['advanced']['auto_generate'], $c['advanced']['monthly_settlement'], $c['advanced']['exports']]);
        $this->assertTrue($c['points']['reverse_on_refund']);
    }

    public function test_bad_ownership_values_are_refused(): void
    {
        foreach ([['ownership' => ['closer_mode' => 'random']], ['ownership' => ['receiver_mode' => 'both']], ['points' => ['targets' => ['monthly' => -1]]]] as $bad) {
            try { (new PayoutPolicy())->publish(self::CO, $this->cfg($bad), 1); $this->fail('accepted ' . json_encode($bad)); }
            catch (ValidationException $e) { $this->assertNotEmpty($e->errors()); }
        }
    }
}
