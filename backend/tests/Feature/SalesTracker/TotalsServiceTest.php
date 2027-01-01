<?php

namespace Tests\Feature\SalesTracker;

use App\Modules\SalesTracker\Models\TrackerSheet;
use App\Modules\SalesTracker\Support\EntryService;
use App\Modules\SalesTracker\Support\IncentiveReader;
use App\Modules\SalesTracker\Support\SheetService;
use App\Modules\SalesTracker\Support\TemplateService;
use App\Modules\SalesTracker\Support\TotalsService;

class TotalsServiceTest extends TrackerTestCase
{
    private function sheet(): TrackerSheet { return app(SheetService::class)->forMonth($this->companyId, '2027-01'); }
    private function entries(): EntryService { return app(EntryService::class); }

    private function sale(array $o = []): array
    {
        return $o + ['date' => '2027-01-05', 'name' => 'Ravi', 'mobile' => '9', 'product' => 'IELTS', 'original_cost' => 10000, 'paid' => 4000];
    }

    private function totals(TrackerSheet $sheet, array $targets = []): array
    {
        return app(TotalsService::class)->for($sheet, $this->entries()->withComputed($sheet), $targets);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->instance(IncentiveReader::class, new class extends IncentiveReader { public function for(int $companyId, float $amount): float { return round($amount * 0.1, 2); } });
    }

    public function test_grand_figures_count_converted_sales_and_open_leads(): void
    {
        $s = $this->sheet();
        $this->entries()->create($s, 1, $this->sale());                                                          // converted, 10000, paid 4000
        $this->entries()->create($s, 2, $this->sale(['name' => 'Asha', 'original_cost' => 5000, 'paid' => 5000]));   // converted, fully paid
        $this->entries()->create($s, 2, ['name' => 'Lead Only', 'mobile' => '7'], 'lead', 3);                     // open lead
        $g = $this->totals($s, [1 => 20000.0, 2 => 10000.0])['grand'];
        $this->assertEquals(15000, $g['sales']);
        $this->assertEquals(9000, $g['collected']);
        $this->assertEquals(6000, $g['balance']);
        $this->assertEquals(6000, $g['total_due']);
        $this->assertEquals(1500, $g['incentive']);
        $this->assertSame(2, $g['converted']);
        $this->assertSame(1, $g['leads']);
        $this->assertSame(3, $g['pending_verification']);
        $this->assertEquals(30000, $g['target']);
        $this->assertEquals(50.0, $g['achieved_pct']);
        $this->assertEquals(15000, $g['remaining_target']);
    }

    public function test_achieved_pct_is_zero_when_target_is_zero_and_an_empty_sheet_is_all_zero(): void
    {
        $empty = $this->totals($this->sheet())['grand'];
        foreach (['sales', 'collected', 'balance', 'total_due', 'incentive', 'target', 'achieved_pct', 'remaining_target', 'converted', 'leads', 'pending_verification'] as $k) { $this->assertEquals(0, $empty[$k], $k); }
        $s = $this->sheet();
        $this->entries()->create($s, 1, $this->sale());
        $g = $this->totals($s, [])['grand'];
        $this->assertEquals(0, $g['achieved_pct']);
        $this->assertEquals(-10000, $g['remaining_target']);
    }

    public function test_rejected_rows_count_for_nothing(): void
    {
        $s = $this->sheet();
        $e = $this->entries()->create($s, 1, $this->sale());
        $e->update(['verification' => 'rejected']);
        $g = $this->totals($s)['grand'];
        $this->assertEquals(0, $g['sales']);
        $this->assertSame(0, $g['converted']);
        $this->assertSame(0, $g['pending_verification']);
    }

    public function test_a_flagged_duplicate_does_not_count_until_someone_says_it_is_not_one(): void
    {
        $s = $this->sheet();
        $this->entries()->create($s, 1, $this->sale());
        $dup = $this->entries()->create($s, 2, $this->sale(), 'lead', 9, false, 'Converted');   // the same sale arrives from a lead, already converted: saved, flagged
        $t = $this->totals($s, [1 => 1000.0, 2 => 1000.0]);
        $this->assertEquals(10000, $t['grand']['sales']);
        $this->assertEquals(4000, $t['grand']['collected']);
        $this->assertEquals(1000, $t['grand']['incentive']);
        $this->assertSame(1, $t['grand']['converted']);
        $this->assertSame(1, $t['grand']['duplicates']);
        $row = collect($this->entries()->withComputed($s))->firstWhere('id', $dup->id);
        $this->assertEquals(0, $row['data']['target_reduced']);
        $dup->update(['duplicate_of' => null]);                                        // HR: "not a duplicate"
        $this->assertEquals(20000, $this->totals($s)['grand']['sales']);
    }

    public function test_per_staff_rows_sum_to_the_grand_total_and_include_staff_with_only_a_target(): void
    {
        $s = $this->sheet();
        $this->entries()->create($s, 1, $this->sale());
        $this->entries()->create($s, 2, $this->sale(['name' => 'Asha', 'original_cost' => 5000]));
        $t = $this->totals($s, [1 => 1000.0, 2 => 2000.0, 3 => 500.0]);
        $this->assertEquals($t['grand']['sales'], array_sum(array_column($t['per_staff'], 'sales')));
        $this->assertEquals($t['grand']['target'], array_sum(array_column($t['per_staff'], 'target')));
        $this->assertContains(3, array_column($t['per_staff'], 'user_id'));
    }

    public function test_column_totals_follow_each_columns_total_setting(): void
    {
        $tpl = app(TemplateService::class)->create($this->companyId, 'Avg', [['key' => 'name', 'dup_key' => true], ['key' => 'paid', 'total' => 'sum'], ['key' => 'original_cost', 'total' => 'count']], null,
            [['label' => 'Score', 'type' => 'number', 'total' => 'avg']], 1);
        $s = app(SheetService::class)->chooseTemplate($this->companyId, '2027-04', $tpl->id);
        $this->entries()->create($s, 1, ['name' => 'A', 'paid' => 100, 'original_cost' => 5, 'cf_score' => 10]);
        $this->entries()->create($s, 1, ['name' => 'B', 'paid' => 50, 'cf_score' => 20]);
        $c = $this->totals($s)['columns'];
        $this->assertEquals(150, $c['paid']);
        $this->assertSame(1, $c['original_cost']);
        $this->assertEquals(15, $c['cf_score']);
        $this->assertArrayNotHasKey('name', $c);
    }
}
