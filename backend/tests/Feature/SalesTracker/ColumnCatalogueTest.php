<?php

namespace Tests\Feature\SalesTracker;

use App\Modules\SalesTracker\Support\ColumnCatalogue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ColumnCatalogueTest extends TestCase
{
    public function test_presets_have_the_sixteen_keys_in_order(): void
    {
        $this->assertSame(
            ['no', 'date', 'name', 'mobile', 'product', 'original_cost', 'paid', 'payment_type', 'payment_mode', 'payment_method', 'balance', 'next_amount', 'next_date', 'total_due', 'incentive', 'target_reduced'],
            array_column(ColumnCatalogue::presets(), 'key'),
        );
    }

    public function test_payment_method_options_are_on_time_and_installment(): void
    {
        $m = collect(ColumnCatalogue::presets())->firstWhere('key', 'payment_method');
        $this->assertSame(['On time', 'Installment'], $m['options']);
        $t = collect(ColumnCatalogue::presets())->firstWhere('key', 'payment_type');
        $this->assertSame(['Advance', 'Part', 'Full'], $t['options']);
    }

    public function test_computed_columns_are_flagged_read_only(): void
    {
        $computed = collect(ColumnCatalogue::presets())->where('computed', true)->pluck('key')->all();
        $this->assertEqualsCanonicalizing(['no', 'balance', 'total_due', 'incentive', 'target_reduced'], $computed);
    }

    public function test_every_industry_pack_has_unique_keys_not_clashing_with_presets(): void
    {
        $presetKeys = array_column(ColumnCatalogue::presets(), 'key');
        $this->assertEqualsCanonicalizing(['real_estate', 'travels', 'edu_tech', 'health_clinic', 'ecommerce', 'construction', 'marketing'], array_keys(ColumnCatalogue::industries()));
        $seen = [];
        foreach (ColumnCatalogue::industries() as $id => $pack) {
            $keys = array_column($pack['columns'], 'key');
            $this->assertSame($keys, array_values(array_unique($keys)), "$id repeats a key");
            $this->assertSame([], array_intersect($keys, $presetKeys), "$id clashes with a preset");
            $this->assertSame([], array_intersect($keys, $seen), "$id clashes with another pack");
            $seen = array_merge($seen, $keys);
        }
    }

    public function test_default_dup_keys_are_name_product_original_cost(): void
    {
        $dup = collect(ColumnCatalogue::presets())->where('dup_key', true)->pluck('key')->all();
        $this->assertSame(['name', 'product', 'original_cost'], $dup);
    }

    public function test_money_columns_total_as_sum(): void
    {
        $by = ColumnCatalogue::all();
        foreach (['original_cost', 'paid', 'balance', 'incentive'] as $k) { $this->assertSame('sum', $by[$k]['total'], $k); }
    }

    public function test_migration_creates_the_four_tables(): void
    {
        $m = require database_path('migrations/2027_02_02_000001_create_sales_tracker_tables.php');
        $m->up();
        foreach (['sales_tracker_settings', 'sales_tracker_templates', 'sales_tracker_sheets', 'sales_tracker_entries'] as $t) { $this->assertTrue(Schema::hasTable($t), $t); }
    }
}
