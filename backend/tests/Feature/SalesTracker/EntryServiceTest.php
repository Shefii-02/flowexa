<?php

namespace Tests\Feature\SalesTracker;

use App\Modules\SalesTracker\Events\TrackerEntryChanged;
use App\Modules\SalesTracker\Models\TrackerSheet;
use App\Modules\SalesTracker\Support\DuplicateEntryException;
use App\Modules\SalesTracker\Support\EntryService;
use App\Modules\SalesTracker\Support\IncentiveReader;
use App\Modules\SalesTracker\Support\InstallmentReader;
use App\Modules\SalesTracker\Support\SheetService;
use App\Modules\SalesTracker\Support\TemplateService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

class EntryServiceTest extends TrackerTestCase
{
    private function svc(): EntryService { return app(EntryService::class); }

    private function sheet(string $month = '2027-01'): TrackerSheet { return app(SheetService::class)->forMonth($this->companyId, $month); }

    private function sale(array $o = []): array
    {
        return $o + ['date' => '2027-01-05', 'name' => 'Ravi Kumar', 'mobile' => '9876543210', 'product' => 'IELTS', 'original_cost' => 12000, 'paid' => 4000];
    }

    private function rows(TrackerSheet $sheet): array { return $this->svc()->withComputed($sheet)->values()->all(); }

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('users')->insert([['id' => 1, 'name' => 'Asha', 'company_id' => $this->companyId], ['id' => 2, 'name' => 'Ben', 'company_id' => $this->companyId]]);
    }

    public function test_same_name_product_price_by_another_staff_is_a_duplicate(): void
    {
        $sheet = $this->sheet();
        $this->svc()->create($sheet, 1, $this->sale());
        try { $this->svc()->create($sheet, 2, $this->sale()); $this->fail('expected a duplicate'); }
        catch (DuplicateEntryException $e) {
            $this->assertSame(1, $e->original->user_id);
            $this->assertSame('Asha', $e->staffName);
            $this->assertStringContainsString('Asha', $e->getMessage());   // the message names who entered the original
        }
    }

    public function test_case_spacing_and_number_format_do_not_hide_a_duplicate(): void
    {
        $sheet = $this->sheet();
        $this->svc()->create($sheet, 1, $this->sale());
        $this->expectException(DuplicateEntryException::class);
        $this->svc()->create($sheet, 2, $this->sale(['name' => '  ravi   KUMAR ', 'product' => 'ielts', 'original_cost' => '12000.00']));
    }

    public function test_phone_formats_match_when_mobile_is_a_duplicate_key(): void
    {
        $t = app(TemplateService::class)->create($this->companyId, 'By phone', [['key' => 'mobile', 'dup_key' => true], ['key' => 'product', 'dup_key' => true], ['key' => 'original_cost']], null, [], 1);
        $sheet = app(SheetService::class)->chooseTemplate($this->companyId, '2027-02', $t->id);
        $this->svc()->create($sheet, 1, $this->sale(['mobile' => '9876543210']));
        $this->expectException(DuplicateEntryException::class);
        $this->svc()->create($sheet, 2, $this->sale(['mobile' => '+91 98765-43210']));
    }

    public function test_admin_can_add_anyway_and_the_copy_points_at_the_original(): void
    {
        $sheet = $this->sheet();
        $first = $this->svc()->create($sheet, 1, $this->sale());
        $copy = $this->svc()->create($sheet, 2, $this->sale(), 'manual', null, true);
        $this->assertSame($first->id, $copy->duplicate_of);
    }

    public function test_lead_origin_duplicate_saves_flagged_not_dropped(): void
    {
        $sheet = $this->sheet();
        $first = $this->svc()->create($sheet, 1, $this->sale());
        $lead = $this->svc()->create($sheet, 2, $this->sale(), 'lead', 55);
        $this->assertNotNull($lead->id);
        $this->assertSame($first->id, $lead->duplicate_of);
        $this->assertSame('Lead', $lead->status);
    }

    public function test_rejected_or_deleted_original_is_not_a_duplicate(): void
    {
        $sheet = $this->sheet();
        $a = $this->svc()->create($sheet, 1, $this->sale());
        $a->update(['verification' => 'rejected']);
        $b = $this->svc()->create($sheet, 2, $this->sale());          // original was rejected: fine
        $this->assertNull($b->duplicate_of);
        $this->svc()->delete($b);
        $c = $this->svc()->create($sheet, 1, $this->sale(['product' => 'IELTS']), 'manual');   // b is deleted, a rejected: still fine
        $this->assertNull($c->duplicate_of);
    }

    public function test_a_row_missing_a_duplicate_key_value_is_never_judged_a_duplicate(): void
    {
        $sheet = $this->sheet();
        $this->svc()->create($sheet, 1, ['name' => 'Ravi Kumar', 'mobile' => '1']);
        $second = $this->svc()->create($sheet, 2, ['name' => 'Ravi Kumar', 'mobile' => '2']);   // two different leads that share a name and have no product / price yet
        $this->assertNull($second->duplicate_of);
        $this->assertNull($second->dup_hash);
    }

    public function test_same_sale_in_another_month_is_not_a_duplicate(): void
    {
        $this->svc()->create($this->sheet('2027-01'), 1, $this->sale());
        $feb = $this->svc()->create($this->sheet('2027-02'), 2, $this->sale());
        $this->assertNull($feb->duplicate_of);
    }

    public function test_balance_is_cost_minus_paid_and_blank_price_is_zero(): void
    {
        $sheet = $this->sheet();
        $this->svc()->create($sheet, 1, $this->sale());
        $this->svc()->create($sheet, 2, ['name' => 'No Price', 'mobile' => '5', 'product' => 'X']);
        [$a, $b] = $this->rows($sheet);
        $this->assertEquals(8000, $a['data']['balance']);
        $this->assertEquals(0, $b['data']['balance']);
        $this->assertSame([1, 2], [$a['data']['no'], $b['data']['no']]);
    }

    public function test_computed_columns_cannot_be_typed_in(): void
    {
        $sheet = $this->sheet();
        $e = $this->svc()->create($sheet, 1, $this->sale(['balance' => 999, 'incentive' => 5, 'no' => 77, 'not_a_column' => 'x']));
        $this->assertArrayNotHasKey('balance', $e->data);
        $this->assertArrayNotHasKey('incentive', $e->data);
        $this->assertArrayNotHasKey('no', $e->data);
        $this->assertArrayNotHasKey('not_a_column', $e->data);
    }

    public function test_total_due_sums_same_customer_and_product(): void
    {
        $sheet = $this->sheet();
        $this->svc()->create($sheet, 1, $this->sale(['original_cost' => 10000, 'paid' => 3000]));
        $this->svc()->create($sheet, 1, $this->sale(['original_cost' => 5000, 'paid' => 1000, 'date' => '2027-01-09']), 'manual', null, true);
        $this->svc()->create($sheet, 2, $this->sale(['name' => 'Someone Else', 'original_cost' => 999, 'paid' => 0]));
        $rows = $this->rows($sheet);
        $this->assertEquals(11000, $rows[0]['data']['total_due']);
        $this->assertEquals(11000, $rows[1]['data']['total_due']);
        $this->assertEquals(999, $rows[2]['data']['total_due']);
    }

    public function test_incentive_and_target_reduced_only_for_converted_rows(): void
    {
        app()->instance(IncentiveReader::class, new class extends IncentiveReader { public function for(int $companyId, float $amount): float { return round($amount * 0.05, 2); } });
        $sheet = $this->sheet();
        $this->svc()->create($sheet, 1, $this->sale());                                                  // manual = Converted
        $this->svc()->create($sheet, 2, $this->sale(['name' => 'Lead Person']), 'lead', 9);              // a lead: no sale yet
        [$sale, $lead] = $this->rows($sheet);
        $this->assertEquals(600, $sale['data']['incentive']);
        $this->assertEquals(12000, $sale['data']['target_reduced']);
        $this->assertEquals(0, $lead['data']['incentive']);
        $this->assertEquals(0, $lead['data']['target_reduced']);
    }

    public function test_a_rejected_sale_counts_for_nothing(): void
    {
        $sheet = $this->sheet();
        $e = $this->svc()->create($sheet, 1, $this->sale());
        $e->update(['verification' => 'rejected']);
        $row = $this->rows($sheet)[0];
        $this->assertEquals(0, $row['data']['target_reduced']);
        $this->assertEquals(0, $row['data']['total_due']);
    }

    public function test_installment_plan_values_replace_the_typed_next_payment(): void
    {
        app()->instance(InstallmentReader::class, new class extends InstallmentReader {
            public function forLead(int $companyId, int $leadId): ?array { return ['next_amount' => 2500.0, 'next_date' => '2027-02-10', 'balance' => 7500.0]; }
        });
        $sheet = $this->sheet();
        $this->svc()->create($sheet, 1, $this->sale(['payment_method' => 'Installment', 'next_amount' => 1, 'next_date' => '2020-01-01']), 'lead', 42);
        $row = $this->rows($sheet)[0];
        $this->assertEquals(2500, $row['data']['next_amount']);
        $this->assertSame('2027-02-10', $row['data']['next_date']);
        $this->assertEquals(7500, $row['data']['total_due']);
    }

    public function test_editing_into_a_duplicate_is_blocked_and_editing_away_clears_the_flag(): void
    {
        $sheet = $this->sheet();
        $this->svc()->create($sheet, 1, $this->sale());
        $other = $this->svc()->create($sheet, 2, $this->sale(['product' => 'PTE']));
        try { $this->svc()->update($other, ['product' => 'IELTS']); $this->fail('expected a duplicate'); } catch (DuplicateEntryException) {}
        $copy = $this->svc()->update($other, ['product' => 'IELTS'], true);
        $this->assertNotNull($copy->duplicate_of);
        $fixed = $this->svc()->update($copy, ['product' => 'TOEFL']);
        $this->assertNull($fixed->duplicate_of);
    }

    public function test_computed_rows_can_be_limited_to_given_ids_without_changing_the_numbers(): void
    {
        $sheet = $this->sheet();
        $this->svc()->create($sheet, 1, $this->sale());
        $second = $this->svc()->create($sheet, 2, $this->sale(['name' => 'Asha C']));
        $only = $this->svc()->withComputed($sheet, [$second->id]);
        $this->assertCount(1, $only);
        $this->assertSame(2, $only->first()['data']['no']);
        $this->assertEquals(8000, $only->first()['data']['balance']);
    }

    public function test_entries_fire_a_changed_event_for_the_google_sync(): void
    {
        Event::fake([TrackerEntryChanged::class]);
        $sheet = $this->sheet();
        $e = $this->svc()->create($sheet, 1, $this->sale());
        $this->svc()->update($e, ['paid' => 5000]);
        $this->svc()->delete($e);
        Event::assertDispatched(TrackerEntryChanged::class, 3);
    }
}
