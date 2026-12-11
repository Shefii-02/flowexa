<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** The Marketing Team section must not open payroll, HR admin, accounts, billing or the technical gateway pages. */
class MarketingAccessTest extends TestCase
{
    private function marketing(): array
    {
        return config('access_sections.marketing.permissions');
    }

    public function test_marketing_holds_none_of_the_forbidden_permissions(): void
    {
        $forbidden = \App\Console\Commands\MarketingAccessAudit::FORBIDDEN;
        $this->assertSame([], array_values(array_intersect($forbidden, $this->marketing())));
    }

    public function test_no_payroll_hr_admin_or_accounts_route_is_open_to_marketing(): void
    {
        $perms = $this->marketing();
        // Gated inside the controller instead of by middleware (team views need hr.manage / staff.view / a team to oversee; the rest are the caller's own rows).
        $selfOrControllerGated = ['hr/overview', 'hr/leave-balances', 'hr/loans', 'hr/goals', 'hr/checklists', 'hr/employees', '/statutory', '/ecr', '/esi', '/settlement', 'hr/team-day', 'hr/day-reports', 'hr/dashboard', 'hr/my-day', 'hr/comp-off', 'hr/documents/me', 'hr/sales/me'];
        $open = [];
        foreach (Route::getRoutes() as $r) {
            if (!preg_match('#^api/v1/(accounts|hr)/|payroll#', $r->uri())) continue;
            if (preg_match('#payroll/me|^api/v1/hr/(attendance|leave|target|day-report|visits|earnings|sales-activity)(/|$)#', $r->uri()) && !str_contains($r->uri(), 'admin')) continue;   // a person's own attendance, payslip, target…
            $required = collect($r->gatherMiddleware())->filter(fn ($m) => is_string($m) && str_starts_with($m, 'permission:'))->map(fn ($m) => explode(',', substr($m, 11)))->flatten()->all();
            // a route is open to marketing when it asks for no permission at all, or for one marketing holds
            if (collect($selfOrControllerGated)->contains(fn ($g) => str_contains($r->uri(), $g))) continue;
            if (!$required || array_intersect($required, $perms)) $open[] = implode('|', $r->methods()) . ' ' . $r->uri();
        }
        $this->assertSame([], $open, "Open to marketing:\n" . implode("\n", $open));
    }

    /** Sales-side routes (leads, CRM deals / tasks): open to marketing only where they are marketing's own work or scoped to the caller's own rows. */
    public function test_sales_side_routes_are_closed_or_own_scoped_for_marketing(): void
    {
        $perms = $this->marketing();
        // Intended for marketing: audiences (segments, CRM contacts dashboard). Own-rows only (checked in the controller / service): personal tasks and calendar,
        // lead notes & events (a lead is only returned to its assignee unless leads.view_all, which marketing lacks).
        $intended = ['crm/segments', 'crm/dashboard', 'tasks', 'crm/tasks', 'calendar-events', 'notes', 'events'];
        $open = [];
        foreach (Route::getRoutes() as $r) {
            if (!preg_match('#^api/v1/(leads|crm|tasks|lead-assignment|lead-routing|deals|sales)#', $r->uri())) continue;
            if (collect($intended)->contains(fn ($g) => str_contains($r->uri(), $g))) continue;
            $mw = collect($r->gatherMiddleware())->filter(fn ($m) => is_string($m));
            if ($mw->contains('company.wide')) continue;   // managers / admins only
            $required = $mw->filter(fn ($m) => str_starts_with($m, 'permission:'))->map(fn ($m) => explode(',', substr($m, 11)))->flatten()->all();
            // leads.view alone = the signed-in person's own leads / team (reports, list, personal tools) — marketing reads lead reports with it, but cannot manage or see all leads
            if ($required === ['leads.view']) continue;
            if (!$required || array_intersect($required, $perms)) $open[] = implode('|', $r->methods()) . ' ' . $r->uri() . ' [' . implode(',', $required) . ']';
        }
        $this->assertSame([], $open, "Sales-side routes open to marketing:\n" . implode("\n", $open));
    }

    public function test_channel_connection_and_widget_writes_are_admin_only(): void
    {
        $adminOnly = ['#^api/v1/widgets(/.*)?$#' => ['POST', 'PUT', 'DELETE'], '#^api/v1/meta-ads/accounts#' => ['POST', 'PUT', 'DELETE'], '#^api/v1/instagram/accounts#' => ['POST', 'PUT', 'DELETE']];
        $open = [];
        foreach (Route::getRoutes() as $r) {
            foreach ($adminOnly as $re => $methods) {
                if (!preg_match($re, $r->uri()) || !array_intersect($methods, $r->methods())) continue;
                if (str_contains($r->uri(), 'comments') || str_contains($r->uri(), 'conversations') || str_contains($r->uri(), 'widgets/live')) continue;   // replying to comments / chats is day-to-day work
                if (!in_array('permission:settings.manage', $r->gatherMiddleware(), true)) $open[] = implode('|', $r->methods()) . ' ' . $r->uri();
            }
        }
        $this->assertSame([], $open, "Not admin-gated:\n" . implode("\n", $open));
    }

    public function test_marketing_executive_role_exists_with_marketing_section(): void
    {
        $src = file_get_contents(base_path('app/Services/CompanySetupService.php'));
        $this->assertStringContainsString("'name'        => 'Marketing Executive'", $src);
        $this->assertStringContainsString("'access_main' => 'marketing'", $src);
    }

    public function test_sales_team_section_cannot_manage_labels_or_marketing_tools(): void
    {
        $sales = config('access_sections.sales.permissions');
        foreach (['labels.manage', 'meta_ads.manage', 'flow_builder.manage', 'surveys.manage', 'wa_agent.ai.manage', 'campaigns.manage'] as $p) {
            $this->assertNotContains($p, $sales, "the Sales Team section must not grant $p");
        }
    }
}
