<?php

namespace Tests\Feature\SalesTracker;

use App\Modules\SalesTracker\Models\TrackerEntry;
use App\Modules\SalesTracker\Support\SheetService;
use App\Modules\SalesTracker\Support\TemplateService;
use Illuminate\Support\Facades\DB;

class SheetServiceTest extends TrackerTestCase
{
    private const BASE = '/api/v1/sales-tracker';

    private function sheets(): SheetService { return app(SheetService::class); }
    private function templates(): TemplateService { return app(TemplateService::class); }

    private function addEntry(int $sheetId, array $data = ['name' => 'Asha']): TrackerEntry
    {
        return TrackerEntry::create(['sheet_id' => $sheetId, 'company_id' => $this->companyId, 'user_id' => 1, 'data' => $data]);
    }

    public function test_month_uses_default_template_when_none_chosen(): void
    {
        $sheet = $this->sheets()->forMonth($this->companyId, '2027-01');
        $default = $this->templates()->default($this->companyId);
        $this->assertSame($default->id, $sheet->template_id);
        $this->assertSame($default->columns, $sheet->columns);
        $this->assertSame($sheet->id, $this->sheets()->forMonth($this->companyId, '2027-01')->id, 'asking twice must not create a second sheet');
    }

    public function test_changing_template_after_entries_exist_is_rejected(): void
    {
        $this->actAs(['sales_tracker.templates']);
        $sheet = $this->sheets()->forMonth($this->companyId, '2027-01');
        $other = $this->templates()->create($this->companyId, 'B', [['key' => 'name', 'dup_key' => true]], null, [], 1);
        $this->putJson(self::BASE . '/months/2027-01/template', ['template_id' => $other->id])->assertOk();   // still empty: allowed
        $this->addEntry($sheet->id);
        $this->putJson(self::BASE . '/months/2027-01/template', ['template_id' => $this->templates()->default($this->companyId)->id])->assertStatus(422);
    }

    public function test_old_month_keeps_its_snapshot_when_template_changes(): void
    {
        $default = $this->templates()->default($this->companyId);
        $jan = $this->sheets()->forMonth($this->companyId, '2027-01');
        $keys = array_map(fn ($c) => ['key' => $c['key'], 'dup_key' => $c['dup_key']], $default->columns);
        $this->templates()->update($default, 'Default', array_merge($keys, [['key' => 'destination']]), 'travels', []);
        $this->assertNotContains('destination', array_column($this->sheets()->forMonth($this->companyId, '2027-01')->columns, 'key'));
        $this->assertContains('destination', array_column($this->sheets()->forMonth($this->companyId, '2027-02')->columns, 'key'));
        $this->assertSame($jan->columns, $this->sheets()->forMonth($this->companyId, '2027-01')->columns);
    }

    public function test_update_to_latest_adds_columns_and_keeps_data(): void
    {
        $default = $this->templates()->default($this->companyId);
        $sheet = $this->sheets()->forMonth($this->companyId, '2027-01');
        $entry = $this->addEntry($sheet->id, ['name' => 'Asha', 'product' => 'IELTS']);
        $keys = array_map(fn ($c) => ['key' => $c['key'], 'dup_key' => $c['dup_key']], $default->columns);
        $this->templates()->update($default, 'Default', array_merge($keys, [['key' => 'destination']]), null, []);

        $updated = $this->sheets()->updateToLatest($sheet->fresh());
        $cols = array_column($updated->columns, 'key');
        $this->assertSame('destination', end($cols));
        $this->assertSame(['name' => 'Asha', 'product' => 'IELTS'], $entry->fresh()->data);
    }

    public function test_update_to_latest_never_drops_a_column_the_template_lost(): void
    {
        $default = $this->templates()->default($this->companyId);
        $sheet = $this->sheets()->forMonth($this->companyId, '2027-01');
        $this->templates()->update($default, 'Default', [['key' => 'name', 'dup_key' => true]], null, []);
        $cols = array_column($this->sheets()->updateToLatest($sheet->fresh())->columns, 'key');
        $this->assertContains('incentive', $cols);
        $this->assertContains('name', $cols);
    }

    public function test_month_specific_target_beats_the_common_target(): void
    {
        $this->sheets()->setTarget($this->companyId, 5, null, 100000);
        $this->assertSame([5 => 100000.0], $this->sheets()->targets($this->companyId, '2027-01'));
        $this->sheets()->setTarget($this->companyId, 5, '2027-01', 150000);
        $this->assertSame([5 => 150000.0], $this->sheets()->targets($this->companyId, '2027-01'));
        $this->assertSame([5 => 100000.0], $this->sheets()->targets($this->companyId, '2027-02'));
    }

    public function test_set_target_twice_updates_the_same_row(): void
    {
        $this->sheets()->setTarget($this->companyId, 5, '2027-01', 1);
        $this->sheets()->setTarget($this->companyId, 5, '2027-01', 2);
        $this->assertSame(1, DB::table('hr_staff_targets')->where('user_id', 5)->where('month', '2027-01')->count());
    }

    public function test_an_empty_month_loads_with_no_entries_and_no_error(): void
    {
        $this->actAs(['sales_tracker.view']);
        $r = $this->getJson(self::BASE . '/months/2027-03')->assertOk();
        $this->assertSame('2027-03', $r->json('sheet.month'));
    }

    public function test_invalid_month_is_rejected(): void
    {
        $this->actAs(['sales_tracker.view']);
        $this->getJson(self::BASE . '/months/2027-13')->assertStatus(422);
        $this->getJson(self::BASE . '/months/january')->assertStatus(422);
    }

    public function test_an_employee_sees_only_their_own_target_but_view_all_sees_everyones(): void
    {
        $this->sheets()->setTarget($this->companyId, 1, '2027-01', 10);
        $this->sheets()->setTarget($this->companyId, 2, '2027-01', 20);
        $this->actAs(['sales_tracker.view'], 1);
        $this->assertSame([1 => 10], array_map('intval', $this->getJson(self::BASE . '/months/2027-01')->json('targets')));
        $this->actAs(['sales_tracker.view_all'], 3);
        $this->assertCount(2, $this->getJson(self::BASE . '/months/2027-01')->json('targets'));
    }

    public function test_template_choice_and_targets_need_the_templates_permission(): void
    {
        $this->actAs(['sales_tracker.view', 'sales_tracker.manage', 'sales_tracker.verify']);
        $this->putJson(self::BASE . '/months/2027-01/template', ['template_id' => 1])->assertForbidden();
        $this->postJson(self::BASE . '/months/2027-01/update-template')->assertForbidden();
        $this->putJson(self::BASE . '/months/2027-01/targets/1', ['amount' => 5])->assertForbidden();
    }

    public function test_admin_sets_a_month_target_and_a_common_target(): void
    {
        DB::table('users')->insert(['id' => 4, 'name' => 'Ravi', 'company_id' => $this->companyId]);
        $this->actAs(['sales_tracker.templates', 'sales_tracker.view_all']);
        $this->putJson(self::BASE . '/months/2027-01/targets/4', ['amount' => 90000])->assertOk();
        $this->putJson(self::BASE . '/months/common/targets/4', ['amount' => 50000])->assertOk();
        $this->assertSame(90000.0, $this->sheets()->targets($this->companyId, '2027-01')[4]);
        $this->assertSame(50000.0, $this->sheets()->targets($this->companyId, '2027-05')[4]);
    }

    public function test_a_target_cannot_be_set_for_another_companys_staff(): void
    {
        DB::table('users')->insert(['id' => 9, 'name' => 'Other', 'company_id' => 99]);
        $this->actAs(['sales_tracker.templates']);
        $this->putJson(self::BASE . '/months/2027-01/targets/9', ['amount' => 1])->assertNotFound();
    }
}
