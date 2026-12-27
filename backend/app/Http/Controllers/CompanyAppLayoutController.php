<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Support\WorkspacePermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Superadmin → what ONE company shows in its mobile app and on its web menu, per WORKSPACE (Company Admin, Sales, Marketing, HR, Accounts, Administrators).
 * Two more entries — staff and team heads — are the fallback for people whose workspaces have no layout of their own. The company's own admin no longer
 * edits this (it used to be Settings → Mobile App). Stored in companies.settings['mobile_app']; read back by MobileAppConfigController.
 */
class CompanyAppLayoutController extends Controller
{
    private const AUDIENCES = ['staff' => 'Default — staff', 'team_head' => 'Default — team heads'];

    /** target key => human label, for every layout that can be set */
    private function targets(): array
    {
        $t = self::AUDIENCES;
        foreach (WorkspacePermissions::defaults() as $key => $s) { $t[$key] = $s['label']; }
        return $t;
    }

    public function show(int $company): JsonResponse
    {
        $c = Company::findOrFail($company);
        $saved = (array) ($c->settings['mobile_app'] ?? []);
        $mods = app(MobileModulesController::class);

        $rows = [];
        foreach ($this->targets() as $key => $label) {
            $isAudience = isset(self::AUDIENCES[$key]);
            $own = $isAudience ? ($saved[$key] ?? null) : ($saved['workspaces'][$key] ?? null);
            $rows[] = [
                'key' => $key, 'label' => $label, 'kind' => $isAudience ? 'default' : 'workspace',
                'icon' => $isAudience ? null : (WorkspacePermissions::defaults()[$key]['icon'] ?? null),
                'is_custom' => is_array($own),
                'layout' => $isAudience ? MobileAppConfigController::layoutOf($saved, $key) : MobileAppConfigController::fromOwn((array) $own),
            ];
        }

        return response()->json([
            'company' => ['id' => $c->id, 'name' => $c->name], 'targets' => $rows,
            'tab_labels' => MobileAppConfigController::TABS, 'profile_item_labels' => MobileAppConfigController::PROFILE_ITEMS,
            'catalogue' => $mods->allowedCatalogue(), 'web_sections' => $mods->allowedWebSections(),
        ]);
    }

    public function save(Request $request, int $company, string $target): JsonResponse
    {
        abort_unless(isset($this->targets()[$target]), 404);
        $d = $request->validate([
            'tabs' => ['required', 'array'], 'tabs.*' => ['boolean'],
            'profile_items' => ['required', 'array'], 'profile_items.*' => ['boolean'],
            'hidden_modules' => ['present', 'array'], 'hidden_modules.*' => ['string', 'max:100'],
            'hidden_sections' => ['present', 'array'], 'hidden_sections.*' => ['string', 'max:50'],
        ]);
        $mods = app(MobileModulesController::class);
        $layout = [
            'tabs' => array_intersect_key(array_map('boolval', $d['tabs']), MobileAppConfigController::TABS),
            'profile_items' => array_intersect_key(array_map('boolval', $d['profile_items']), MobileAppConfigController::PROFILE_ITEMS),
            'hidden_modules' => array_values(array_intersect(array_unique($d['hidden_modules']), array_column($mods->allowedCatalogue(), 'id'))),
            'hidden_sections' => array_values(array_intersect(array_unique($d['hidden_sections']), array_column($mods->allowedWebSections(), 'id'))),
        ];

        $c = Company::findOrFail($company);
        $settings = (array) ($c->settings ?? []);
        $app = (array) ($settings['mobile_app'] ?? []);
        if (isset(self::AUDIENCES[$target])) {
            // an old flat config counted for both audiences — keep it as both before one of them is edited
            if (!isset($app['staff']) && !isset($app['team_head']) && $app) { $app = ['staff' => $app, 'team_head' => $app]; }
            $app[$target] = $layout;
        } else {
            $app['workspaces'][$target] = $layout;
        }
        $settings['mobile_app'] = $app;
        Company::withoutEvents(fn () => $c->update(['settings' => $settings]));   // not a company edit: must not refresh its default roles

        return $this->show($company);
    }

    public function reset(int $company, string $target): JsonResponse
    {
        abort_unless(isset($this->targets()[$target]), 404);
        $c = Company::findOrFail($company);
        $settings = (array) ($c->settings ?? []);
        $app = (array) ($settings['mobile_app'] ?? []);
        if (isset(self::AUDIENCES[$target])) { unset($app[$target]); } else { unset($app['workspaces'][$target]); if (empty($app['workspaces'])) { unset($app['workspaces']); } }
        $settings['mobile_app'] = $app;
        Company::withoutEvents(fn () => $c->update(['settings' => $settings]));   // not a company edit: must not refresh its default roles

        return $this->show($company);
    }
}
