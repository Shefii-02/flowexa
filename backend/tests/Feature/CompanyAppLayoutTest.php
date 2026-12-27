<?php

namespace Tests\Feature;

use App\Http\Controllers\MobileAppConfigController as M;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CompanyAppLayoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('platform_settings', function (Blueprint $t) { $t->string('key')->primary(); $t->text('value')->nullable(); $t->timestamps(); });
        Schema::create('companies', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->json('settings')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->timestamps(); $t->softDeletes(); });
        $this->company = Company::unguarded(fn () => Company::create(['name' => 'Acme', 'settings' => null]));
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 1]); $this->actingAs($u);
    }
    private Company $company;

    private function layout(array $o = []): array
    {
        return array_replace(['tabs' => ['chats' => false], 'profile_items' => ['documents' => false], 'hidden_modules' => [], 'hidden_sections' => []], $o);
    }

    public function test_show_lists_the_two_defaults_and_every_workspace_unset_with_everything_shown(): void
    {
        $r = $this->getJson("/api/v1/superadmin/companies/{$this->company->id}/app-layout")->assertOk();
        $keys = collect($r->json('targets'))->pluck('key')->all();
        $this->assertEqualsCanonicalizing(['staff', 'team_head', 'company_admin', 'administrators', 'sales', 'marketing', 'hr', 'accounts'], $keys);
        $sales = collect($r->json('targets'))->firstWhere('key', 'sales');
        $this->assertFalse($sales['is_custom']); $this->assertTrue($sales['layout']['tabs']['chats']);
    }

    public function test_saving_a_workspace_layout_stores_it_and_marks_it_custom(): void
    {
        $r = $this->putJson("/api/v1/superadmin/companies/{$this->company->id}/app-layout/hr", $this->layout())->assertOk();
        $hr = collect($r->json('targets'))->firstWhere('key', 'hr');
        $this->assertTrue($hr['is_custom']); $this->assertFalse($hr['layout']['tabs']['chats']); $this->assertFalse($hr['layout']['profile_items']['documents']);
        $this->assertFalse($this->company->fresh()->settings['mobile_app']['workspaces']['hr']['tabs']['chats']);
        $this->assertFalse(collect($r->json('targets'))->firstWhere('key', 'sales')['is_custom']);
    }

    public function test_reset_removes_the_workspace_layout_and_unknown_targets_404(): void
    {
        $this->putJson("/api/v1/superadmin/companies/{$this->company->id}/app-layout/hr", $this->layout())->assertOk();
        $r = $this->deleteJson("/api/v1/superadmin/companies/{$this->company->id}/app-layout/hr")->assertOk();
        $this->assertFalse(collect($r->json('targets'))->firstWhere('key', 'hr')['is_custom']);
        $this->assertArrayNotHasKey('workspaces', $this->company->fresh()->settings['mobile_app']);
        $this->putJson("/api/v1/superadmin/companies/{$this->company->id}/app-layout/nope", $this->layout())->assertNotFound();
    }

    public function test_the_staff_default_keeps_working_and_an_old_flat_config_is_kept_for_both_audiences(): void
    {
        Company::withoutEvents(fn () => $this->company->update(['settings' => ['mobile_app' => ['tabs' => ['todo' => false], 'profile_items' => [], 'hidden_modules' => ['x'], 'hidden_sections' => []]]]));
        $this->putJson("/api/v1/superadmin/companies/{$this->company->id}/app-layout/staff", $this->layout(['tabs' => ['chats' => false]]))->assertOk();
        $app = $this->company->fresh()->settings['mobile_app'];
        $this->assertFalse($app['staff']['tabs']['chats']);
        $this->assertFalse($app['team_head']['tabs']['todo']);   // the old flat setting survived for team heads
    }

    public function test_validation_rejects_a_missing_part(): void
    {
        $this->putJson("/api/v1/superadmin/companies/{$this->company->id}/app-layout/hr", ['tabs' => []])->assertStatus(422);
    }

    public function test_several_workspaces_combine_a_tab_shows_if_any_shows_it_and_a_tile_hides_only_if_all_hide_it(): void
    {
        $a = M::fromOwn(['tabs' => ['chats' => false, 'todo' => true], 'hidden_modules' => ['m1', 'm2'], 'hidden_sections' => ['s1']]);
        $b = M::fromOwn(['tabs' => ['chats' => true, 'todo' => false], 'hidden_modules' => ['m2', 'm3'], 'hidden_sections' => ['s2']]);
        $c = M::combine([$a, $b]);
        $this->assertTrue($c['tabs']['chats']); $this->assertTrue($c['tabs']['todo']);
        $this->assertSame(['m2'], $c['hidden_modules']); $this->assertSame([], $c['hidden_sections']);
        $this->assertSame($a, M::combine([$a]));
    }
}
