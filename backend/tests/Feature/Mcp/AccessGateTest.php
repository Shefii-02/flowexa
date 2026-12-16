<?php

namespace Tests\Feature\Mcp;

use App\Support\AccessGate;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The shared access rules the portal middleware and the MCP tools both use. */
class AccessGateTest extends TestCase
{
    use BuildsGateTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createGateTables();
    }

    // ── module ───────────────────────────────────────────────────────────────
    public function test_module_allowed_when_in_plan(): void
    {
        $u = $this->makeUser($this->makeCompany($this->makePlan(['leads'])));
        $this->assertNull(AccessGate::module($u, 'leads'));
    }

    public function test_module_refused_when_not_in_plan(): void
    {
        $u = $this->makeUser($this->makeCompany($this->makePlan(['contacts'])));
        $deny = AccessGate::module($u, 'leads');
        $this->assertSame('module_not_available', $deny['error_code']);
        $this->assertSame('Leads is not part of your plan. Upgrade your plan or buy the add-on to use it.', $deny['message']);
        $this->assertSame(['message', 'error_code', 'module', 'label'], array_keys($deny));
        $this->assertSame('leads', $deny['module']);
    }

    public function test_module_superadmin_bypass(): void
    {
        $u = $this->makeUser($this->makeCompany($this->makePlan(['contacts'])), 'superadmin');
        $this->assertNull(AccessGate::module($u, 'leads'));
    }

    public function test_module_owner_is_not_exempt_from_the_plan(): void
    {
        $u = $this->makeUser($this->makeCompany($this->makePlan(['contacts'])), 'owner');
        $this->assertNotNull(AccessGate::module($u, 'leads'), 'ModuleGate only exempts the superadmin');
    }

    // ── permission ───────────────────────────────────────────────────────────
    public function test_permission_allowed_with_any_of(): void
    {
        $u = $this->makeUser($this->makeCompany(), 'staff', ['leads.view']);
        $this->assertNull(AccessGate::permission($u, ['leads.manage', 'leads.view']));
    }

    public function test_permission_refused_without_it(): void
    {
        $u = $this->makeUser($this->makeCompany(), 'staff', ['contacts.view']);
        $deny = AccessGate::permission($u, ['leads.manage']);
        $this->assertSame('You do not have permission to perform this action.', $deny['message']);
        $this->assertSame('permission_denied', $deny['error_code']);
        $this->assertSame(['leads.manage'], $deny['required_permission']);
    }

    public function test_permission_owner_bypass(): void
    {
        $u = $this->makeUser($this->makeCompany(), 'owner', []);
        $this->assertNull(AccessGate::permission($u, ['leads.manage']));
        $this->assertNull(AccessGate::permission($u, ['leads.manage'], true));
    }

    public function test_permission_superadmin_bypass(): void
    {
        $u = $this->makeUser($this->makeCompany(), 'superadmin', []);
        $this->assertNull(AccessGate::permission($u, ['leads.manage'], true));
    }

    public function test_delete_maps_manage_to_delete(): void
    {
        $c = $this->makeCompany();
        $manager = $this->makeUser($c, 'staff', ['leads.manage']);
        $this->assertNull(AccessGate::permission($manager, ['leads.manage']));
        $deny = AccessGate::permission($manager, ['leads.manage'], true);
        $this->assertNotNull($deny, 'manage alone may not delete');
        $this->assertSame(['leads.delete'], $deny['required_permission']);

        $deleter = $this->makeUser($c, 'staff', ['leads.delete']);
        $this->assertNull(AccessGate::permission($deleter, ['leads.manage'], true));

        // an area with no delete permission keeps its manage check
        $settings = $this->makeUser($c, 'staff', ['settings.manage']);
        $this->assertNull(AccessGate::permission($settings, ['settings.manage'], true));
    }

    // ── plan limit ───────────────────────────────────────────────────────────
    public function test_plan_limit_allowed_under_cap(): void
    {
        $c = $this->makeCompany($this->makePlan(null, 2));
        $u = $this->makeUser($c);
        DB::table('contacts')->insert(['company_id' => $c, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(AccessGate::planLimit($u, 'contacts'));
    }

    public function test_plan_limit_refused_at_cap(): void
    {
        $c = $this->makeCompany($this->makePlan(null, 1));
        $u = $this->makeUser($c, 'owner');
        DB::table('contacts')->insert(['company_id' => $c, 'created_at' => now(), 'updated_at' => now()]);
        $deny = AccessGate::planLimit($u, 'contacts');
        $this->assertSame('plan_limit_reached', $deny['error_code']);
        $this->assertStringContainsString('Limit exceeded', $deny['message']);
    }

    public function test_plan_limit_superadmin_bypass_and_unknown_resource(): void
    {
        $c = $this->makeCompany($this->makePlan(null, 0));
        $this->assertNull(AccessGate::planLimit($this->makeUser($c, 'superadmin'), 'contacts'));
        $this->assertNull(AccessGate::planLimit($this->makeUser($c), 'not_a_resource'));
    }
}
