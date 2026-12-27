<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\WorkspacePermissions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WorkspacePermissionsApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_28_000001_create_workspace_permission_tables.php'))->up();
        Schema::create('permissions', function (Blueprint $t) { $t->id(); $t->string('key')->unique(); $t->string('label'); $t->string('group')->nullable(); $t->string('type')->default('viewer'); $t->integer('sort_order')->default(0); $t->timestamps(); });
        Schema::create('companies', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name')->nullable(); $t->timestamps(); $t->softDeletes(); });
        foreach (['dashboard.view', 'leads.view', 'leads.manage', 'hr.manage', 'hr.view', 'accounts.manage', 'staff.view'] as $i => $k) {
            DB::table('permissions')->insert(['key' => $k, 'label' => $k, 'group' => 'g', 'type' => str_ends_with($k, '.manage') ? 'manage' : 'viewer', 'sort_order' => $i]);
        }
        WorkspacePermissions::forget();
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 1]); $this->actingAs($u);
    }

    public function test_show_lists_every_workspace_with_its_built_in_permissions_and_a_catalogue(): void
    {
        $r = $this->getJson('/api/v1/superadmin/workspaces')->assertOk();
        $keys = collect($r->json('sections'))->pluck('key')->all();
        $this->assertEqualsCanonicalizing(['company_admin', 'administrators', 'sales', 'marketing', 'hr', 'accounts'], $keys);
        $sales = collect($r->json('sections'))->firstWhere('key', 'sales');
        $this->assertFalse($sales['is_custom']); $this->assertContains('leads.manage', $sales['permissions']);
        $this->assertTrue(collect($r->json('sections'))->firstWhere('key', 'company_admin')['all_permissions']);
        $this->assertNotEmpty($r->json('catalogue'));
    }

    public function test_saving_a_section_replaces_its_list_and_it_reaches_the_config_everyone_reads(): void
    {
        $this->putJson('/api/v1/superadmin/workspaces/sections/sales', ['permissions' => ['dashboard.view', 'leads.view']])->assertOk()->assertJsonPath('saved', 2);
        WorkspacePermissions::apply();
        $this->assertSame(['dashboard.view', 'leads.view'], config('access_sections.sales.permissions'));
        $this->assertTrue(collect($this->getJson('/api/v1/superadmin/workspaces')->json('sections'))->firstWhere('key', 'sales')['is_custom']);
    }

    public function test_reset_goes_back_to_the_built_in_list(): void
    {
        $this->putJson('/api/v1/superadmin/workspaces/sections/hr', ['permissions' => ['hr.view']])->assertOk();
        $this->deleteJson('/api/v1/superadmin/workspaces/sections/hr')->assertOk();
        $this->assertSame(0, DB::table('access_section_overrides')->count());
        $this->assertFalse(collect($this->getJson('/api/v1/superadmin/workspaces')->json('sections'))->firstWhere('key', 'hr')['is_custom']);
    }

    public function test_company_admin_cannot_be_edited_unknown_sections_404_and_unknown_permissions_422(): void
    {
        $this->putJson('/api/v1/superadmin/workspaces/sections/company_admin', ['permissions' => ['leads.view']])->assertStatus(422);
        $this->putJson('/api/v1/superadmin/workspaces/sections/nope', ['permissions' => []])->assertNotFound();
        $this->putJson('/api/v1/superadmin/workspaces/sections/sales', ['permissions' => ['leads.view', 'made.up']])->assertStatus(422);
        $this->putJson('/api/v1/superadmin/workspaces/sections/sales', [])->assertStatus(422);
        $this->assertSame(0, DB::table('access_section_overrides')->count());
    }

    public function test_a_default_role_preset_is_saved_and_used_by_the_role_definitions(): void
    {
        $this->putJson('/api/v1/superadmin/workspaces/roles/Sales%20Agent', ['permissions' => ['leads.view', 'staff.view', 'ghost.key']])->assertStatus(422);
        $this->putJson('/api/v1/superadmin/workspaces/roles/Sales%20Agent', ['permissions' => ['leads.view', 'staff.view']])->assertOk();
        $this->assertSame(['leads.view', 'staff.view'], app(\App\Services\CompanySetupService::class)->roleDefs()['Sales Agent']['permissions']);
        $this->putJson('/api/v1/superadmin/workspaces/roles/Nobody', ['permissions' => []])->assertNotFound();
        $this->deleteJson('/api/v1/superadmin/workspaces/roles/Sales%20Agent')->assertOk();
        $this->assertNotSame(['leads.view', 'staff.view'], app(\App\Services\CompanySetupService::class)->roleDefs()['Sales Agent']['permissions']);
    }
}
