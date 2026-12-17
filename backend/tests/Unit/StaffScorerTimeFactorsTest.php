<?php

namespace Tests\Unit;

use App\Models\LeadAssignmentRule;
use App\Models\StaffAvailability;
use App\Models\User;
use App\Services\LeadAssignment\StaffScorer;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The Weighted algorithm's two time factors (reply speed, idle time): each counts only when its box is ticked (weight above 0). */
class StaffScorerTimeFactorsTest extends TestCase
{
    private function person(): User
    {
        return (new User())->forceFill(['id' => 1, 'max_leads' => 50, 'lead_weight' => 1]);
    }

    private function availability(float $avgResponseMinutes = 0): StaffAvailability
    {
        return (new StaffAvailability())->forceFill([
            'status' => 'online', 'is_available' => true, 'current_leads_count' => 5, 'conversion_rate' => 40,
            'today_conversions' => 0, 'avg_response_time_minutes' => $avgResponseMinutes,
        ]);
    }

    private function rule(array $weights): LeadAssignmentRule
    {
        return (new LeadAssignmentRule())->forceFill($weights + ['weight_availability' => 0, 'weight_max_leads' => 0, 'weight_performance' => 0, 'weight_workload' => 0]);
    }

    public function test_reply_speed_ranks_the_faster_responder_higher_when_ticked(): void
    {
        $rule = $this->rule(['weight_response' => 100]);
        $scorer = new StaffScorer();

        $fast = $scorer->score($this->person(), $this->availability(2), $rule);
        $slow = $scorer->score($this->person(), $this->availability(45), $rule);

        $this->assertSame(100.0, $fast);
        $this->assertSame(20.0, $slow);
        $this->assertGreaterThan($slow, $fast);
    }

    public function test_idle_time_gives_the_longer_waiting_person_the_turn(): void
    {
        $rule = $this->rule(['weight_idle' => 100]);
        $scorer = new StaffScorer();
        $now = Carbon::now();

        $justHad = $scorer->score($this->person(), $this->availability(), $rule, null, false, $now->copy()->subMinutes(5));
        $waited = $scorer->score($this->person(), $this->availability(), $rule, null, false, $now->copy()->subHours(5));
        $never = $scorer->score($this->person(), $this->availability(), $rule, null, false, null);

        $this->assertSame(5.0, $justHad);
        $this->assertSame(100.0, $waited);
        $this->assertSame(100.0, $never);
        $this->assertGreaterThan($justHad, $waited);
    }

    public function test_an_unticked_time_factor_does_not_count_at_all(): void
    {
        $scorer = new StaffScorer();
        $base = ['weight_availability' => 100];
        $a = $scorer->score($this->person(), $this->availability(2), $this->rule($base), null, false, Carbon::now()->subMinutes(1));
        $b = $scorer->score($this->person(), $this->availability(90), $this->rule($base), null, false, Carbon::now()->subDays(2));

        $this->assertSame($a, $b);   // weight 0 = ignored, whatever the person's reply speed or idle time
    }

    public function test_time_factors_blend_with_the_others_by_their_weights(): void
    {
        $scorer = new StaffScorer();
        $rule = $this->rule(['weight_availability' => 50, 'weight_response' => 50]);   // online = 100, fast reply = 100
        $this->assertSame(100.0, $scorer->score($this->person(), $this->availability(1), $rule));

        $slowRule = $scorer->score($this->person(), $this->availability(45), $rule);   // (100 * 50 + 20 * 50) / 100
        $this->assertSame(60.0, $slowRule);
    }

    public function test_a_rule_without_the_new_columns_still_scores(): void
    {
        $old = (new LeadAssignmentRule())->forceFill(['weight_availability' => 30, 'weight_max_leads' => 25, 'weight_performance' => 25, 'weight_workload' => 20]);   // no weight_response / weight_idle yet

        $this->assertGreaterThan(0, (new StaffScorer())->score($this->person(), $this->availability(5), $old));
    }

    public function test_staff_weightage_counts_only_when_its_box_is_ticked(): void
    {
        $scorer = new StaffScorer();
        $light = (new User())->forceFill(['id' => 1, 'max_leads' => 50, 'lead_weight' => 1]);
        $heavy = (new User())->forceFill(['id' => 2, 'max_leads' => 50, 'lead_weight' => 5]);

        $away = $this->availability()->forceFill(['status' => 'away']);   // an "away" person scores 50, well under the 100 cap, so the weightage shows

        $on = $this->rule(['weight_availability' => 50]);                                // default: weightage counts (a weight-5 person ranks well above a weight-1 colleague)
        $this->assertGreaterThan($scorer->score($light, $away, $on), $scorer->score($heavy, $away, $on));

        $off = $this->rule(['weight_availability' => 50, 'use_staff_weightage' => false]);   // unticked: equal people score equally
        $this->assertSame($scorer->score($light, $away, $off), $scorer->score($heavy, $away, $off));
    }
}
