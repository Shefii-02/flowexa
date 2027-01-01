<?php

namespace App\Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Permission;
use App\Services\CompanySetupService;
use App\Support\WorkspacePermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Superadmin → Workspaces & Roles: what each workspace (access section) gives, and the default roles every company starts with.
 * An edit replaces that one list; "reset" goes back to the built-in one. Workspace edits reach every company at once (they are read live);
 * role edits reach companies when "Apply to all companies" runs (or when a company's roles are next refreshed).
 */
class WorkspacePermissionController extends Controller
{
    public function __construct(private readonly CompanySetupService $setup) {}

    public function show(): JsonResponse
    {
        $defaults = WorkspacePermissions::defaults();
        $edited   = WorkspacePermissions::overrides();
        $all      = Permission::orderBy('sort_order')->pluck('key')->all();

        $sections = [];
        $hidden = WorkspacePermissions::hidden();
        foreach ($defaults as $key => $s) {
            $wild = in_array('*', (array) ($s['permissions'] ?? []), true);
            $sections[] = [
                'key' => $key, 'label' => $s['label'], 'icon' => $s['icon'] ?? '', 'color' => $s['color'] ?? null, 'description' => $s['description'] ?? '',
                'all_permissions' => $wild,   // Company Admin: everything, not editable
                'is_custom' => isset($edited[$key]),
                'hidden' => in_array($key, $hidden, true), 'can_hide' => $key !== 'company_admin',
                'permissions' => $wild ? $all : array_values($edited[$key] ?? (array) $s['permissions']),
            ];
        }

        $built   = $this->setup->builtInRoleDefs();
        $current = $this->setup->roleDefs();
        $roles = [];
        $off = $this->setup->disabledRoles();
        foreach ($built as $name => $d) {
            $roles[] = ['name' => $name, 'description' => $d['description'], 'color' => $d['color'], 'is_custom' => $current[$name]['permissions'] !== $d['permissions'],
                'permissions' => $current[$name]['permissions'], 'enabled' => !in_array($name, $off, true), 'can_disable' => $name !== 'Admin'];
        }

        return response()->json(['sections' => $sections, 'roles' => $roles, 'catalogue' => WorkspacePermissions::catalogue(), 'companies' => Company::count()]);
    }

    public function saveSection(Request $request, string $key): JsonResponse
    {
        $defaults = WorkspacePermissions::defaults();
        abort_unless(isset($defaults[$key]), 404);
        abort_if(in_array('*', (array) ($defaults[$key]['permissions'] ?? []), true), 422, 'Company Admin always has every permission.');
        $keys = $this->validPermissions($request);

        DB::table('access_section_overrides')->updateOrInsert(['section_key' => $key], ['permissions' => json_encode($keys), 'updated_by' => auth()->id(), 'updated_at' => now(), 'created_at' => now()]);
        WorkspacePermissions::forget();
        return response()->json(['saved' => count($keys)]);
    }

    /** PUT workspaces/sections/{key}/visibility — hide a workspace from every company (or show it again). */
    public function setSectionVisibility(Request $request, string $key): JsonResponse
    {
        abort_unless(isset(WorkspacePermissions::defaults()[$key]), 404);
        abort_if($key === 'company_admin', 422, 'Company Admin can not be hidden.');
        $d = $request->validate(['hidden' => ['required', 'boolean']]);
        WorkspacePermissions::setHidden($key, (bool) $d['hidden']);
        return response()->json(['hidden' => (bool) $d['hidden']]);
    }

    /** PUT workspaces/roles/{name}/enabled — whether new companies get this default role when they are created. */
    public function setRoleEnabled(Request $request, string $name): JsonResponse
    {
        abort_unless(isset($this->setup->builtInRoleDefs()[$name]), 404);
        abort_if($name === 'Admin', 422, 'Admin is always created — a company needs an admin role.');
        $d = $request->validate(['enabled' => ['required', 'boolean']]);
        $this->setup->setRoleEnabled($name, (bool) $d['enabled']);
        return response()->json(['enabled' => (bool) $d['enabled']]);
    }

    public function resetSection(string $key): JsonResponse
    {
        DB::table('access_section_overrides')->where('section_key', $key)->delete();
        WorkspacePermissions::forget();
        return response()->json(['reset' => true]);
    }

    public function saveRole(Request $request, string $name): JsonResponse
    {
        abort_unless(isset($this->setup->builtInRoleDefs()[$name]), 404);
        $keys = $this->validPermissions($request);

        DB::table('default_role_presets')->updateOrInsert(['name' => $name], ['permissions' => json_encode($keys), 'updated_by' => auth()->id(), 'updated_at' => now(), 'created_at' => now()]);
        return response()->json(['saved' => count($keys)]);
    }

    public function resetRole(string $name): JsonResponse
    {
        DB::table('default_role_presets')->where('name', $name)->delete();
        return response()->json(['reset' => true]);
    }

    /** Write the current default roles into every company (the roles are matched by name; roles a company made itself are left alone). */
    public function applyRoles(): JsonResponse
    {
        $n = 0;
        Company::orderBy('id')->chunkById(100, function ($companies) use (&$n) {
            foreach ($companies as $c) { $this->setup->syncDefaultRoles($c); $n++; }
        });
        return response()->json(['companies' => $n]);
    }

    /** @return string[] */
    private function validPermissions(Request $request): array
    {
        $d = $request->validate(['permissions' => ['present', 'array', 'max:1000'], 'permissions.*' => ['string', 'max:100']]);
        $known = array_flip(Permission::pluck('key')->all());
        $bad = array_values(array_filter($d['permissions'], fn ($k) => !isset($known[$k])));
        abort_if($bad, 422, 'Unknown permission: ' . implode(', ', array_slice($bad, 0, 3)));
        return array_values(array_unique($d['permissions']));
    }
}
