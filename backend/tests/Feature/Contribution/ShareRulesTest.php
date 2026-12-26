<?php

namespace Tests\Feature\Contribution;

use App\Modules\Lead\Services\ContributionShares;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ShareRulesTest extends TestCase
{
    public function test_defaults_are_60_20_20_and_the_receiver_gets_nothing(): void
    {
        $s = ContributionShares::normalize([]);
        $this->assertSame(['owner' => 60.0, 'follow_up' => 20.0, 'closer' => 20.0, 'receiver' => 0.0], $s['shares']);
        $this->assertSame('by_followups_done', $s['follow_up_rule']);
    }

    public function test_a_total_other_than_100_is_refused(): void
    {
        foreach ([['owner' => 60, 'follow_up' => 20, 'closer' => 19], ['owner' => 60, 'follow_up' => 20, 'closer' => 20.01]] as $in) {
            try { ContributionShares::validate(['shares' => $in]); $this->fail('should be refused'); }
            catch (ValidationException $e) { $this->assertArrayHasKey('shares', $e->errors()); }
        }
    }

    public function test_exactly_100_passes_and_negative_values_do_not(): void
    {
        $this->assertSame(100.0, array_sum(ContributionShares::validate(['shares' => ['owner' => 50, 'follow_up' => 25, 'closer' => 15, 'receiver' => 10]])['shares']));
        $this->expectException(ValidationException::class);
        ContributionShares::validate(['shares' => ['owner' => 110, 'follow_up' => -10, 'closer' => 0]]);
    }

    public function test_an_unknown_follow_up_rule_falls_back_to_the_default_and_is_refused_on_save(): void
    {
        $this->assertSame('by_followups_done', ContributionShares::normalize(['follow_up_rule' => 'bogus'])['follow_up_rule']);
        $this->expectException(ValidationException::class);
        ContributionShares::validate(['follow_up_rule' => 'bogus']);
    }
}
