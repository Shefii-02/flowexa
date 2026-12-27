<?php

namespace Tests\Unit;

use App\Services\CompanySetupService;
use App\Support\WorkspacePermissions as W;
use Tests\TestCase;

class DefaultRoleMainSectionTest extends TestCase
{
    private function svc(): CompanySetupService { return app(CompanySetupService::class); }

    public function test_workspaces_follow_the_services_in_the_plan(): void
    {
        $this->assertSame(['sales', 'hr'], W::availableFrom(['all' => false, 'modules' => ['leads', 'hr', 'team_chat']]));
        $this->assertSame(['marketing'], W::availableFrom(['all' => false, 'modules' => ['wa_chat']]));
        $this->assertSame([], W::availableFrom(['all' => false, 'modules' => ['team_chat', 'todo']]));
        $this->assertSame(['sales', 'marketing', 'hr', 'accounts'], W::availableFrom(['all' => true, 'modules' => []]));
    }

    public function test_each_business_role_takes_its_first_available_workspace(): void
    {
        $this->assertSame('sales', $this->svc()->defaultMainFor('Sales Agent', ['sales', 'marketing']));
        $this->assertSame('marketing', $this->svc()->defaultMainFor('Sales Agent', ['marketing']));          // a WhatsApp-only plan
        $this->assertSame('marketing', $this->svc()->defaultMainFor('Marketing Executive', ['sales', 'marketing']));
        $this->assertSame('sales', $this->svc()->defaultMainFor('Marketing Executive', ['sales']));
        $this->assertSame('hr', $this->svc()->defaultMainFor('Manager', ['hr', 'accounts']));               // an HR-only plan
        $this->assertSame('accounts', $this->svc()->defaultMainFor('Manager', ['accounts']));
    }

    public function test_no_available_workspace_means_no_main_and_admin_and_viewer_never_get_one(): void
    {
        $this->assertNull($this->svc()->defaultMainFor('Support Agent', ['hr']));
        $this->assertNull($this->svc()->defaultMainFor('Admin', ['sales', 'marketing', 'hr', 'accounts']));
        $this->assertNull($this->svc()->defaultMainFor('Viewer', ['sales', 'marketing', 'hr', 'accounts']));
    }
}
