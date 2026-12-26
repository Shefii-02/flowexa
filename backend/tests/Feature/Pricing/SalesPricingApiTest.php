<?php

namespace Tests\Feature\Pricing;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesPricingApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_25_000001_create_sales_pricing_versions.php'))->up();
        \Illuminate\Support\Facades\Schema::create('users', function (\Illuminate\Database\Schema\Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name')->nullable(); $t->timestamps(); });
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 1, 'company_id' => 1]); $this->actingAs($u);
    }

    private function list(array $o = []): array
    {
        return array_replace_recursive(['services' => [
            ['id' => 'crm', 'name' => 'CRM', 'list' => 1599, 'yearly' => 1099, 'included' => '5 users', 'addon' => 'Extra user ₹199', 'features' => [['name' => 'Leads', 'desc' => 'All leads']],
                ],
            ['id' => 'incentive', 'name' => 'Incentive & Commission', 'list' => 799, 'yearly' => 499, 'included' => 'Unlimited rules', 'addon' => '', 'features' => []],
        ], 'combos' => [['id' => 'pro', 'name' => 'Sales Pro', 'bestFor' => 'Sales teams', 'yearly' => 1399, 'services' => ['crm', 'incentive']]],
            'add_ons' => [['name' => 'Extra CRM user', 'price' => '₹199 /month']], 'included' => [['name' => 'Web and mobile app', 'desc' => 'Use Teamzo on a computer or phone.']]], $o);
    }

    public function test_nothing_saved_means_the_built_in_price_list(): void
    {
        $this->getJson('/api/v1/superadmin/pricing')->assertOk()->assertJsonPath('data', null)->assertJsonPath('version', 0);
    }

    public function test_saving_creates_a_version_and_the_latest_is_returned_with_who_and_why(): void
    {
        $this->putJson('/api/v1/superadmin/pricing', ['data' => $this->list(), 'note' => 'launch'])->assertCreated()->assertJsonPath('version', 1);
        $this->putJson('/api/v1/superadmin/pricing', ['data' => $this->list(['services' => [1 => ['yearly' => 549]]]), 'note' => 'raise'])->assertCreated()->assertJsonPath('version', 2);
        $r = $this->getJson('/api/v1/superadmin/pricing')->assertOk();
        $this->assertSame(549, $r->json('data.services.1.yearly'));
        $this->assertSame(2, $r->json('version'));
        $this->assertSame(['raise', 'launch'], collect($this->getJson('/api/v1/superadmin/pricing/history')->assertOk()->json('versions'))->pluck('note')->all());
        $this->assertSame(2, DB::table('sales_pricing_versions')->count());                       // the first version is still there
    }

    public function test_bad_prices_ids_and_combos_are_refused_and_nothing_is_saved(): void
    {
        $bad = [
            ['services' => [0 => ['list' => -1]]],                                                 // negative price
            ['services' => [1 => ['id' => 'crm']]],                                                // duplicate id
            ['services' => [0 => ['id' => 'Bad Id!']]],                                            // not a valid id
            ['combos' => [0 => ['services' => ['crm', 'ghost']]]],                                 // a combo with a service that does not exist
            ['add_ons' => [1 => ['name' => 'No price', 'price' => '']]],                          // an add-on with no price text
        ];
        foreach ($bad as $o) { $this->putJson('/api/v1/superadmin/pricing', ['data' => $this->list($o)])->assertStatus(422); }
        $this->putJson('/api/v1/superadmin/pricing', ['data' => ['services' => [], 'combos' => []]])->assertStatus(422);   // an empty list is not a price list
        $this->assertSame(0, DB::table('sales_pricing_versions')->count());
    }

    public function test_a_service_used_by_a_combo_cannot_be_deleted_until_the_combo_lets_go_of_it(): void
    {
        $noIncentive = $this->list(); array_pop($noIncentive['services']);                         // delete the service but keep the combo that uses it
        $this->putJson('/api/v1/superadmin/pricing', ['data' => $noIncentive])->assertStatus(422);
        $noIncentive['combos'][0]['services'] = ['crm'];
        $this->putJson('/api/v1/superadmin/pricing', ['data' => $noIncentive])->assertCreated();
    }

    public function test_an_old_version_can_be_restored_and_the_built_in_list_brought_back(): void
    {
        $this->putJson('/api/v1/superadmin/pricing', ['data' => $this->list(), 'note' => 'one']);
        $this->putJson('/api/v1/superadmin/pricing', ['data' => $this->list(['services' => [0 => ['yearly' => 999]]]), 'note' => 'two']);
        $this->postJson('/api/v1/superadmin/pricing/restore/1')->assertCreated()->assertJsonPath('version', 3);
        $this->assertSame(1099, $this->getJson('/api/v1/superadmin/pricing')->json('data.services.0.yearly'));
        $this->postJson('/api/v1/superadmin/pricing/reset')->assertCreated();
        $this->getJson('/api/v1/superadmin/pricing')->assertJsonPath('data', null);
        $this->assertSame(4, DB::table('sales_pricing_versions')->count());                        // reset is a version too: nothing is lost
        $this->postJson('/api/v1/superadmin/pricing/restore/999')->assertNotFound();
    }

    public function test_writes_are_superadmin_only_and_reads_are_for_the_superadmin_area(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'superadmin/pricing'));
        $this->assertGreaterThanOrEqual(5, $routes->count());
        foreach ($routes as $r) {
            $mw = $r->gatherMiddleware();
            $this->assertTrue(in_array('superadmin.only', $mw, true) || in_array('superadmin', $mw, true), $r->uri() . ' is not behind the superadmin middleware');
            if (in_array('PUT', $r->methods(), true) || in_array('POST', $r->methods(), true)) { $this->assertContains('superadmin.only', $mw, $r->uri() . ' can be changed by superadmin staff'); }
        }
    }

    public function test_add_ons_and_the_included_list_are_saved_edited_and_deleted_with_the_list(): void
    {
        $this->putJson('/api/v1/superadmin/pricing', ['data' => $this->list()])->assertCreated();
        $r = $this->getJson('/api/v1/superadmin/pricing');
        $this->assertSame('₹199 /month', $r->json('data.add_ons.0.price'));
        $this->assertSame('Web and mobile app', $r->json('data.included.0.name'));
        $edited = $this->list(['add_ons' => [0 => ['price' => '₹249 /month'], 1 => ['name' => 'Extra Finance user', 'price' => '₹149 /month']]]);
        $this->putJson('/api/v1/superadmin/pricing', ['data' => $edited])->assertCreated();
        $this->assertCount(2, $this->getJson('/api/v1/superadmin/pricing')->json('data.add_ons'));
        $edited['add_ons'] = []; $edited['included'] = [];                                           // delete every add-on and included line
        $this->putJson('/api/v1/superadmin/pricing', ['data' => $edited])->assertCreated();
        $this->assertSame([], $this->getJson('/api/v1/superadmin/pricing')->json('data.add_ons'));
    }
}
