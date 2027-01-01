<?php

namespace Tests\Feature\SalesTracker;

use App\Models\Permission;
use App\Models\Plan;
use App\Models\Role;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** I-3: existing roles and plans must receive the new permissions, otherwise every non-owner gets 403 on a company whose plan has an explicit list. */
class PermissionsMigrationTest extends TestCase
{
    private const KEYS = ['sales_tracker.view', 'sales_tracker.view_all', 'sales_tracker.manage', 'sales_tracker.templates', 'sales_tracker.verify'];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('permissions', function (Blueprint $t) { $t->id(); $t->string('key')->unique(); $t->string('label'); $t->string('group')->nullable(); $t->string('type')->nullable(); $t->integer('sort_order')->default(0); $t->timestamps(); });
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name'); $t->string('label')->nullable(); $t->text('description')->nullable(); $t->json('permissions')->nullable(); $t->json('access_subs')->nullable(); $t->string('access_main')->nullable(); $t->string('color')->nullable(); $t->integer('sort_order')->default(0); $t->boolean('is_system')->default(false); $t->boolean('is_active')->default(true); $t->boolean('protected')->default(false); $t->timestamps(); });
        Schema::create('role_permissions', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('role_id'); $t->unsignedBigInteger('permission_id'); $t->timestamps(); });
        Schema::create('plans', function (Blueprint $t) { $t->id(); $t->string('name'); $t->json('modules')->nullable(); $t->json('permissions')->nullable(); $t->timestamps(); $t->softDeletes(); });
    }

    private function role(string $name, array $perms): Role { return Role::unguarded(fn () => Role::create(['company_id' => 7, 'name' => $name, 'permissions' => $perms])); }

    private function migrate(): void { (require database_path('migrations/2027_02_02_000002_add_sales_tracker_permissions.php'))->up(); }

    public function test_the_permission_rows_are_created_and_roles_get_what_they_need(): void
    {
        $admin = $this->role('Admin', ['leads.view']);
        $sales = $this->role('Sales Agent', ['leads.manage', 'contacts.view']);
        $hr = $this->role('HR Lead', ['hr.manage', 'staff.view']);
        $support = $this->role('Support Agent', ['contacts.view', 'inbox.view']);
        $this->migrate();

        $this->assertEqualsCanonicalizing(self::KEYS, Permission::whereIn('key', self::KEYS)->pluck('key')->all());
        $has = fn (Role $r) => array_values(array_intersect(self::KEYS, $r->fresh()->permissions));
        $this->assertEqualsCanonicalizing(self::KEYS, $has($admin));
        $this->assertSame(['sales_tracker.view'], $has($sales));
        $this->assertEqualsCanonicalizing(['sales_tracker.view', 'sales_tracker.view_all', 'sales_tracker.verify'], $has($hr));
        $this->assertSame([], $has($support));
        $this->assertSame(5, $admin->permissionRelations()->whereIn('key', self::KEYS)->count());   // the pivot too, not only the json list
    }

    public function test_plans_with_an_explicit_list_and_crm_get_the_keys_and_plans_without_a_list_are_untouched(): void
    {
        $explicit = Plan::unguarded(fn () => Plan::create(['name' => 'Pro', 'modules' => ['crm', 'leads'], 'permissions' => ['leads.view']]));
        $noCrm = Plan::unguarded(fn () => Plan::create(['name' => 'Chat only', 'modules' => ['wa_chat'], 'permissions' => ['wa_chat.chats.view']]));
        $open = Plan::unguarded(fn () => Plan::create(['name' => 'Everything', 'modules' => null, 'permissions' => null]));
        $this->migrate();
        foreach (self::KEYS as $k) { $this->assertContains($k, $explicit->fresh()->permissions); }
        $this->assertSame(['wa_chat.chats.view'], $noCrm->fresh()->permissions);
        $this->assertNull($open->fresh()->permissions);
    }

    public function test_running_it_twice_changes_nothing(): void
    {
        $r = $this->role('Admin', ['leads.view']);
        $this->migrate(); $this->migrate();
        $this->assertCount(count(array_unique($r->fresh()->permissions)), $r->fresh()->permissions);
        $this->assertSame(5, Permission::whereIn('key', self::KEYS)->count());
    }

    public function test_new_companies_get_the_tracker_on_their_sales_agent_role(): void
    {
        foreach (array_merge(['dashboard.view', 'leads.view'], self::KEYS) as $i => $k) { Permission::create(['key' => $k, 'label' => $k, 'type' => str_ends_with($k, 'view') ? 'viewer' : 'manage', 'sort_order' => $i]); }
        $defs = app(\App\Services\CompanySetupService::class)->builtInRoleDefs();
        $this->assertContains('sales_tracker.view', $defs['Sales Agent']['permissions']);
        $this->assertNotContains('sales_tracker.verify', $defs['Sales Agent']['permissions']);
        $this->assertContains('sales_tracker.verify', $defs['Admin']['permissions']);   // Admin is everything except billing / roles
    }
}
