<?php

namespace Tests\Feature\SalesTracker;

use App\Modules\SalesTracker\Support\ColumnCatalogue;

class TemplateApiTest extends TrackerTestCase
{
    private const BASE = '/api/v1/sales-tracker';

    public function test_admin_creates_template_from_industry_pack(): void
    {
        $this->actAs(['sales_tracker.templates']);
        $cols = array_map(fn ($k) => ['key' => $k], ['date', 'name', 'mobile', 'product', 'original_cost', 'destination', 'travel_date']);
        $r = $this->postJson(self::BASE . '/templates', ['name' => 'Travel desk', 'industry' => 'travels', 'columns' => $cols])->assertCreated();
        $this->assertSame(['date', 'name', 'mobile', 'product', 'original_cost', 'destination', 'travel_date'], array_column($r->json('template.columns'), 'key'));
        $this->assertSame('travels', $r->json('template.industry'));
    }

    public function test_template_without_a_duplicate_key_column_is_rejected_422(): void
    {
        $this->actAs(['sales_tracker.templates']);
        $cols = array_map(fn ($k) => ['key' => $k, 'dup_key' => false], ['date', 'name', 'product']);
        $this->postJson(self::BASE . '/templates', ['name' => 'No key', 'columns' => $cols])->assertStatus(422);
    }

    public function test_admin_can_choose_which_columns_decide_a_duplicate(): void
    {
        $this->actAs(['sales_tracker.templates']);
        $cols = [['key' => 'name', 'dup_key' => true], ['key' => 'mobile', 'dup_key' => true], ['key' => 'product']];
        $r = $this->postJson(self::BASE . '/templates', ['name' => 'By phone', 'columns' => $cols])->assertCreated();
        $dup = collect($r->json('template.columns'))->where('dup_key', true)->pluck('key')->all();
        $this->assertSame(['name', 'mobile'], $dup);
    }

    public function test_unknown_column_key_is_rejected(): void
    {
        $this->actAs(['sales_tracker.templates']);
        $this->postJson(self::BASE . '/templates', ['name' => 'Bad', 'columns' => [['key' => 'name'], ['key' => 'nope']]])->assertStatus(422);
    }

    public function test_custom_field_gets_a_cf_key_and_a_total(): void
    {
        $this->actAs(['sales_tracker.templates']);
        $r = $this->postJson(self::BASE . '/templates', ['name' => 'Custom', 'columns' => [['key' => 'name']],
            'custom' => [['label' => 'Referral bonus', 'type' => 'money', 'total' => 'sum']]])->assertCreated();
        $c = collect($r->json('template.columns'))->firstWhere('key', 'cf_referral_bonus');
        $this->assertSame('sum', $c['total']);
        $this->assertFalse($c['preset']);
    }

    public function test_default_template_is_created_lazily_with_all_presets(): void
    {
        $this->actAs(['sales_tracker.templates']);
        $r = $this->getJson(self::BASE . '/templates')->assertOk();
        $this->assertCount(1, $r->json('templates'));
        $this->assertTrue($r->json('templates.0.is_default'));
        $this->assertSame(array_column(ColumnCatalogue::presets(), 'key'), array_column($r->json('templates.0.columns'), 'key'));
    }

    public function test_staff_without_templates_permission_gets_403(): void
    {
        $this->actAs(['sales_tracker.view', 'sales_tracker.manage']);
        $this->getJson(self::BASE . '/templates')->assertForbidden();
        $this->postJson(self::BASE . '/templates', ['name' => 'x', 'columns' => [['key' => 'name']]])->assertForbidden();
    }

    public function test_default_and_in_use_templates_cannot_be_deleted(): void
    {
        $this->actAs(['sales_tracker.templates']);
        $id = $this->getJson(self::BASE . '/templates')->json('templates.0.id');
        $this->deleteJson(self::BASE . "/templates/$id")->assertStatus(422);
    }

    public function test_setting_another_template_as_default_moves_the_flag(): void
    {
        $this->actAs(['sales_tracker.templates']);
        $this->getJson(self::BASE . '/templates');
        $new = $this->postJson(self::BASE . '/templates', ['name' => 'B', 'columns' => [['key' => 'name', 'dup_key' => true]]])->json('template.id');
        $this->postJson(self::BASE . "/templates/$new/default")->assertOk();
        $list = $this->getJson(self::BASE . '/templates')->json('templates');
        $this->assertSame([$new], array_column(array_filter($list, fn ($t) => $t['is_default']), 'id'));
    }

    public function test_catalogue_lists_presets_and_industries(): void
    {
        $this->actAs(['sales_tracker.templates']);
        $r = $this->getJson(self::BASE . '/catalogue')->assertOk();
        $this->assertCount(16, $r->json('presets'));
        $this->assertArrayHasKey('real_estate', $r->json('industries'));
    }
}
