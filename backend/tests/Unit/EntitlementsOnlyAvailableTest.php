<?php

namespace Tests\Unit;

use App\Support\Entitlements;
use Tests\TestCase;

class EntitlementsOnlyAvailableTest extends TestCase
{
    private function e(array $modules, bool $all = false): array { return ['all' => $all, 'modules' => $modules]; }

    public function test_a_running_complimentary_service_keeps_its_permissions(): void
    {
        // forCompany() lists a complimentary service in `modules` while its period runs
        $out = Entitlements::onlyAvailable(['hr.manage', 'dashboard.view'], $this->e(['hr']));
        $this->assertSame(['hr.manage', 'dashboard.view'], $out);
    }

    public function test_after_the_period_ends_the_service_is_not_in_modules_so_its_permissions_go(): void
    {
        $out = Entitlements::onlyAvailable(['hr.manage', 'hr.attendance.view_all', 'dashboard.view'], $this->e([]));
        $this->assertSame(['dashboard.view'], $out);
    }

    public function test_core_permissions_always_stay_and_other_services_are_judged_alone(): void
    {
        $out = Entitlements::onlyAvailable(['hr.manage', 'accounts.manage', 'dashboard.view'], $this->e(['finance']));
        $this->assertSame(['accounts.manage', 'dashboard.view'], $out);
    }

    public function test_everything_open_keeps_all(): void
    {
        $this->assertSame(['hr.manage', 'accounts.manage'], Entitlements::onlyAvailable(['hr.manage', 'accounts.manage'], $this->e([], true)));
    }
}
