<?php

namespace Tests\Feature\SalesTracker;

use App\Modules\SalesTracker\Support\EntryService;
use App\Modules\SalesTracker\Support\IncentiveReader;
use App\Modules\SalesTracker\Support\SheetService;
use Illuminate\Support\Facades\DB;

class EntryApiTest extends TrackerTestCase
{
    private const M = '/api/v1/sales-tracker/months/2027-01/entries';
    private const E = '/api/v1/sales-tracker/entries';

    private function row(int $userId, array $o = [], string $origin = 'manual', ?int $lead = null): int
    {
        $sheet = app(SheetService::class)->forMonth($this->companyId, '2027-01');
        return app(EntryService::class)->create($sheet, $userId, $o + ['date' => '2027-01-05', 'name' => "Cust $userId", 'mobile' => "900$userId", 'product' => 'IELTS', 'original_cost' => 10000, 'paid' => 2000], $origin, $lead)->id;
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->instance(IncentiveReader::class, new class extends IncentiveReader { public function for(int $c, float $a): float { return 0.0; } });
        DB::table('users')->insert([['id' => 1, 'name' => 'Asha', 'company_id' => 7], ['id' => 2, 'name' => 'Ben', 'company_id' => 7], ['id' => 3, 'name' => 'Hema HR', 'company_id' => 7]]);
    }

    public function test_employee_sees_only_own_rows_and_own_totals(): void
    {
        $this->row(1); $this->row(2);
        $this->actAs(['sales_tracker.view'], 1);
        $r = $this->getJson(self::M)->assertOk();
        $this->assertSame([1], array_unique(array_column($r->json('entries'), 'user_id')));
        $this->assertEquals(10000, $r->json('totals.grand.sales'));
    }

    public function test_view_all_sees_everyone_and_can_filter_by_staff(): void
    {
        $this->row(1); $this->row(2);
        $this->actAs(['sales_tracker.view_all'], 3);
        $this->assertCount(2, $this->getJson(self::M)->json('entries'));
        $r = $this->getJson(self::M . '?user_id=2');
        $this->assertSame([2], array_unique(array_column($r->json('entries'), 'user_id')));
        $this->assertEquals(10000, $r->json('totals.grand.sales'));
    }

    public function test_employee_adds_an_entry_for_themself_even_if_they_name_someone_else(): void
    {
        $this->actAs(['sales_tracker.view'], 1);
        $r = $this->postJson(self::M, ['user_id' => 2, 'data' => ['name' => 'New', 'mobile' => '1', 'product' => 'P', 'original_cost' => 100, 'paid' => 10]])->assertCreated();
        $this->assertSame(1, $r->json('entry.user_id'));
        $this->assertEquals(90, $r->json('entry.data.balance'));
        $this->assertEquals(100, $r->json('totals.grand.sales'));
    }

    public function test_a_manager_can_add_for_another_staff_member(): void
    {
        $this->actAs(['sales_tracker.manage', 'sales_tracker.view_all'], 3);
        $r = $this->postJson(self::M, ['user_id' => 2, 'data' => ['name' => 'New', 'mobile' => '1', 'product' => 'P', 'original_cost' => 100]])->assertCreated();
        $this->assertSame(2, $r->json('entry.user_id'));
    }

    public function test_duplicate_is_422_naming_the_original_and_only_a_manager_may_add_anyway(): void
    {
        $this->row(1);
        $payload = ['data' => ['name' => 'Cust 1', 'mobile' => '9001', 'product' => 'IELTS', 'original_cost' => 10000]];
        $this->actAs(['sales_tracker.view'], 2);
        $r = $this->postJson(self::M, $payload + ['allow_duplicate' => true])->assertStatus(422);
        $this->assertSame('Asha', $r->json('duplicate.staff'));
        $this->assertNotNull($r->json('duplicate.original_id'));
        $this->actAs(['sales_tracker.view', 'sales_tracker.manage'], 2);
        $this->postJson(self::M, $payload + ['allow_duplicate' => true])->assertCreated();
    }

    public function test_employee_cannot_verify_own_entry_403(): void
    {
        $id = $this->row(1);
        $this->actAs(['sales_tracker.view', 'sales_tracker.verify'], 1);
        $this->postJson(self::E . "/$id/verify", ['decision' => 'verified'])->assertForbidden();
    }

    public function test_hr_verifies_another_employees_entry_and_the_row_records_who(): void
    {
        $id = $this->row(1);
        $this->actAs(['sales_tracker.view_all', 'sales_tracker.verify'], 3);
        $r = $this->postJson(self::E . "/$id/verify", ['decision' => 'verified', 'note' => 'receipt seen'])->assertOk();
        $this->assertSame('verified', $r->json('entry.verification'));
        $this->assertSame(3, $r->json('entry.verified_by'));
    }

    public function test_verify_requires_the_verify_permission(): void
    {
        $id = $this->row(1);
        $this->actAs(['sales_tracker.view_all', 'sales_tracker.manage'], 3);
        $this->postJson(self::E . "/$id/verify", ['decision' => 'verified'])->assertForbidden();
    }

    public function test_employee_cannot_edit_a_verified_row(): void
    {
        $id = $this->row(1);
        DB::table('sales_tracker_entries')->where('id', $id)->update(['verification' => 'verified']);
        $this->actAs(['sales_tracker.view'], 1);
        $this->putJson(self::E . "/$id", ['data' => ['paid' => 5000]])->assertForbidden();
    }

    public function test_a_verifier_who_is_not_the_owner_keeps_the_verified_state_when_editing(): void
    {
        $id = $this->row(1);
        DB::table('sales_tracker_entries')->where('id', $id)->update(['verification' => 'verified']);
        $this->actAs(['sales_tracker.view_all', 'sales_tracker.manage', 'sales_tracker.verify'], 3);
        $r = $this->putJson(self::E . "/$id", ['data' => ['paid' => 5000]])->assertOk();
        $this->assertSame('verified', $r->json('entry.verification'));
    }

    public function test_editing_a_verified_row_without_verify_rights_sends_it_back_to_pending(): void
    {
        $id = $this->row(1);
        DB::table('sales_tracker_entries')->where('id', $id)->update(['verification' => 'verified', 'verified_by' => 3]);
        $this->actAs(['sales_tracker.view_all', 'sales_tracker.manage'], 2);
        $r = $this->putJson(self::E . "/$id", ['data' => ['original_cost' => 50000]])->assertOk();
        $this->assertSame('pending', $r->json('entry.verification'));
        $this->assertNull($r->json('entry.verified_by'));
    }

    public function test_a_manager_who_owns_a_verified_row_cannot_keep_it_verified_by_editing_it(): void
    {
        $id = $this->row(3);   // the manager's own sale, verified by someone else
        DB::table('sales_tracker_entries')->where('id', $id)->update(['verification' => 'verified', 'verified_by' => 2]);
        $this->actAs(['sales_tracker.view_all', 'sales_tracker.manage', 'sales_tracker.verify'], 3);
        $r = $this->putJson(self::E . "/$id", ['data' => ['original_cost' => 50000]])->assertOk();
        $this->assertSame('pending', $r->json('entry.verification'));
    }

    public function test_a_manager_cannot_verify_a_row_they_created_for_someone_else(): void
    {
        $this->actAs(['sales_tracker.view_all', 'sales_tracker.manage', 'sales_tracker.verify'], 3);
        $id = $this->postJson(self::M, ['user_id' => 2, 'data' => ['name' => 'Made Up', 'mobile' => '1', 'product' => 'P', 'original_cost' => 9000]])->assertCreated()->json('entry.id');
        $this->postJson(self::E . "/$id/verify", ['decision' => 'verified'])->assertForbidden();
    }

    public function test_a_row_converted_in_a_later_month_cannot_be_flipped_back_to_converted_by_an_edit(): void
    {
        $id = $this->row(1);
        DB::table('sales_tracker_entries')->where('id', $id)->update(['status' => 'Converted in Feb 2027']);
        $this->actAs(['sales_tracker.view_all', 'sales_tracker.manage'], 3);
        $r = $this->putJson(self::E . "/$id", ['data' => ['mobile' => '9999999999'], 'status' => 'Converted'])->assertOk();
        $this->assertSame('Converted in Feb 2027', $r->json('entry.status'));
        $this->assertSame('9999999999', $r->json('entry.data.mobile'));
    }

    public function test_employee_cannot_edit_or_delete_another_employees_row(): void
    {
        $id = $this->row(2);
        $this->actAs(['sales_tracker.view'], 1);
        $this->putJson(self::E . "/$id", ['data' => ['paid' => 1]])->assertStatus(403);
        $this->deleteJson(self::E . "/$id")->assertStatus(403);
    }

    public function test_employee_edits_and_deletes_their_own_pending_row(): void
    {
        $id = $this->row(1);
        $this->actAs(['sales_tracker.view'], 1);
        $r = $this->putJson(self::E . "/$id", ['data' => ['paid' => 7000]])->assertOk();
        $this->assertEquals(3000, $r->json('entry.data.balance'));
        $this->deleteJson(self::E . "/$id")->assertOk();
        $this->assertCount(0, $this->getJson(self::M)->json('entries'));
    }

    public function test_filters_narrow_rows_and_the_totals_follow(): void
    {
        $this->row(1, ['payment_method' => 'Installment', 'original_cost' => 3000, 'product' => 'Gold Course']);
        $this->row(2, ['payment_method' => 'On time', 'original_cost' => 7000]);
        $lead = $this->row(1, ['name' => 'Just A Lead'], 'lead', 5);
        $this->actAs(['sales_tracker.view_all'], 3);
        $by = fn (string $qs) => $this->getJson(self::M . '?' . $qs)->json();
        $this->assertCount(1, $by('payment_method=Installment')['entries']);
        $this->assertEquals(3000, $by('payment_method=Installment')['totals']['grand']['sales']);
        $this->assertCount(1, $by('status=Lead')['entries']);
        $this->assertCount(1, $by('product=gold')['entries']);
        $this->assertCount(1, $by('q=' . urlencode('Just A'))['entries']);
        $this->assertCount(3, $by('from=2027-01-01&to=2027-01-31')['entries']);
        $this->assertCount(0, $by('from=2027-02-01')['entries']);
        $this->assertCount(0, $by('duplicates=1')['entries']);
        $this->assertNotNull($lead);
    }

    public function test_not_a_duplicate_clears_the_flag_for_a_manager(): void
    {
        $this->row(1);
        $dup = $this->row(2, ['name' => 'Cust 1', 'mobile' => '9001'], 'lead', 8);
        $this->actAs(['sales_tracker.view_all', 'sales_tracker.manage'], 3);
        $this->assertCount(1, $this->getJson(self::M . '?duplicates=1')->json('entries'));
        $this->postJson(self::E . "/$dup/not-duplicate")->assertOk();
        $this->assertCount(0, $this->getJson(self::M . '?duplicates=1')->json('entries'));
    }

    public function test_a_user_with_no_tracker_permission_gets_403(): void
    {
        $this->actAs(['leads.view'], 1);
        $this->getJson(self::M)->assertForbidden();
        $this->postJson(self::M, ['data' => ['name' => 'x']])->assertForbidden();
    }
}
