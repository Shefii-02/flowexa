<?php

namespace App\Modules\Staff\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Modules\Staff\Http\Resources\RoleResource;
use App\Modules\Staff\Services\StaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RoleController extends Controller
{
    public function __construct(
        private readonly StaffService $staffService,
    ) {}

    // ─── GET /roles ───────────────────────────────────────────────────────────
    public function index(): JsonResponse
    {
        $companyId = auth()->user()->company_id;
        $roles = $this->staffService->roles($companyId);

        // A company only ever sees the roles it created itself — never platform defaults
        // or another company's roles. (Platform admins, with no company, still see everything.)
        if ($companyId) {
            $roles = $roles->where('company_id', $companyId)->values();
        }

        return response()->json([
            'roles' => RoleResource::collection($roles),
        ]);
    }

    // ─── GET /roles/{role} ────────────────────────────────────────────────────
    public function show(int $role): JsonResponse
    {
        $companyId = auth()->user()->company_id;
        $roles  = $this->staffService->roles($companyId);
        $found  = $roles->firstWhere('id', $role);

        if (!$found) {
            return response()->json(['message' => 'Role not found.'], 404);
        }

        return response()->json([
            'role' => new RoleResource($found),
        ]);
    }

    // ─── GET /roles/permissions ───────────────────────────────────────────────
    // Returns ALL permissions grouped by section — used by the role editor UI.
    // Also auto-syncs any newly added permissions to the admin role so admins
    // never lose access to a new feature after a seeder run.
    public function allPermissions(): JsonResponse
    {
        $companyId = auth()->user()->company_id;
        if ($companyId) {
            $this->autoSyncAdminRole($companyId);
        }

        // A company's roles editor lists only what its plan can actually give: permissions of services in the plan, bought as an add-on or complimentary
        // and still running. (The platform team, with no company, sees the whole catalogue.)
        $company = $companyId ? auth()->user()->company : null;

        $grouped = Permission::orderBy('sort_order')
            ->get()
            ->filter(fn ($p) => \App\Support\Entitlements::permissionAllowed($company, $p->key))
            ->groupBy('group')
            ->map(fn($perms, $group) => [
                'group'       => $group,
                'permissions' => $perms->map(fn($p) => [
                    'id'    => $p->id,
                    'key'   => $p->key,
                    'label' => $p->label,
                    'type'  => $p->type,
                ])->values(),
            ])
            ->values();

        return response()->json(['permissions' => $grouped]);
    }

    // ─── POST /roles/{role}/reset-permissions ─────────────────────────────────
    public function resetToDefaults(int $role): JsonResponse
    {
        $companyId = auth()->user()->company_id;

        $record = Role::where(function ($q) use ($companyId) {
            $q->whereNull('company_id')->orWhere('company_id', $companyId);
        })->find($role);

        if (!$record) {
            return response()->json(['message' => 'Role not found.'], 404);
        }

        $allPerms   = Permission::all();
        $permMap    = $allPerms->pluck('id', 'key');
        $allKeys    = $allPerms->pluck('key')->toArray();

        // defaultPermissionsForRole() is keyed by the GLOBAL system role names
        // (superadmin/owner/admin/team_lead/counsellor/viewer) — a per-company role literally
        // named "Admin" (capital A, auto-seeded by CompanySetupService::syncDefaultRoles()) is
        // a different row and would fall through to "custom roles have no predefined defaults"
        // (an empty array), wiping this company's admin-tier role entirely on reset. Protected
        // roles use CompanySetupService's own definition instead: every permission except
        // plans.manage/roles.manage.
        $defaultKeys = $record->protected
            ? array_values(array_filter($allKeys, fn ($k) => !in_array($k, ['plans.manage', 'roles.manage'])))
            : $this->defaultPermissionsForRole($record->name, $allKeys);

        $validKeys = array_values(array_unique(array_filter($defaultKeys, fn($k) => $permMap->has($k))));
        $permIds   = array_values($permMap->only($validKeys)->toArray());

        DB::transaction(function () use ($record, $validKeys, $permIds) {
            $record->permissionRelations()->sync($permIds);
            $record->update(['permissions' => $validKeys]);
        });

        return response()->json([
            'message' => 'Permissions reset to defaults.',
            'role'    => new RoleResource($record->fresh()->loadCount('users')),
        ]);
    }

    // ─── POST /roles/sync-catalogue ──────────────────────────────────────────
    // Re-applies the current permission catalogue to this company's roles:
    //  • system roles (owner/admin/team_lead/…) are re-synced to their defaults,
    //    which picks up BOTH newly added and removed permissions;
    //  • custom roles keep their selections but lose any keys that no longer exist.
    public function syncCatalogue(): JsonResponse
    {
        $companyId = auth()->user()->company_id;

        $allPerms = Permission::all();
        $permMap  = $allPerms->pluck('id', 'key');
        $allKeys  = $allPerms->pluck('key')->toArray();

        $roles = Role::where(function ($q) use ($companyId) {
            $q->whereNull('company_id')->orWhere('company_id', $companyId);
        })->get();

        $synced = 0;

        DB::transaction(function () use ($roles, $permMap, $allKeys, &$synced) {
            foreach ($roles as $role) {
                if ($role->is_system) {
                    $keys = $this->defaultPermissionsForRole($role->name, $allKeys);
                } else {
                    // custom role — keep current picks, drop keys that were removed
                    $keys = array_values(array_intersect($role->permissions ?? [], $allKeys));
                }

                $validKeys = array_values(array_unique(array_filter($keys, fn ($k) => $permMap->has($k))));
                $permIds   = array_values($permMap->only($validKeys)->toArray());

                $role->permissionRelations()->sync($permIds);
                $role->update(['permissions' => $validKeys]);
                $synced++;
            }
        });

        return response()->json([
            'message'          => "Permissions refreshed — {$synced} roles synced to the current catalogue.",
            'permission_count' => $allPerms->count(),
            'roles_synced'     => $synced,
        ]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** Compute the canonical permission key list for a named system role. */
    private function defaultPermissionsForRole(string $roleName, array $allKeys): array
    {
        $allViewer = array_values(array_filter($allKeys, fn($k) => str_ends_with($k, '.view')));
        $allManage = array_values(array_filter($allKeys, fn($k) => str_ends_with($k, '.manage')));

        return match ($roleName) {
            // $allKeys, not array_merge($allViewer, $allManage) — some catalogue keys
            // (hr.attendance.view_all, hr.leave.approve, leads.view_all, inbox.view_all,
            // wa_chat.sessions.view_all, instagram.view_all, ...) don't end in exactly
            // ".view"/".manage" and would otherwise silently drop out of owner/admin's
            // "full access" set the moment someone hits Reset-to-defaults or Sync-catalogue.
            'superadmin', 'owner' => $allKeys,

            'admin' => array_values(array_filter(
                $allKeys,
                fn($k) => !in_array($k, ['plans.manage', 'roles.manage'])
            )),

            'team_lead' => array_values(array_unique([
                ...$allViewer,
                'contacts.manage', 'labels.manage', 'campaigns.manage',
                'flow_builder.manage', 'inbox.manage', 'leads.manage',
                'surveys.manage', 'templates.manage',
                'wa_chat.sessions.manage', 'wa_chat.chats.manage',
                'wa_chat.message_sender.manage',
                'wa_agent.automations.manage', 'wa_agent.leads.manage',
                'staff.manage',
                'instagram.manage', 'catalog.manage', 'integrations.manage', 'lead_assignment.manage',
                'leads.view_all', 'wa_chat.sessions.view_all', 'inbox.view_all', 'instagram.view_all', 'meta_ads.view_all',
            ])),

            'counsellor' => [
                'dashboard.view', 'contacts.view', 'contacts.manage',
                'leads.view', 'leads.manage',
                'inbox.view', 'inbox.manage',
                'wa_chat.chats.view', 'wa_chat.chats.manage',
                'wa_chat.message_sender.view', 'wa_chat.message_sender.manage',
                'message_logs.view', 'templates.view',
                'wa_agent.leads.view',
            ],

            'viewer' => array_values(array_unique([
                ...$allViewer,
                'leads.view_all', 'wa_chat.sessions.view_all', 'inbox.view_all', 'instagram.view_all', 'meta_ads.view_all',
            ])),

            default => [], // custom roles have no predefined defaults
        };
    }

    /** Silently sync any new permissions that belong to the admin default set. */
    private function autoSyncAdminRole(int $companyId): void
    {
        $adminRole = Role::where(function ($q) use ($companyId) {
            $q->whereNull('company_id')->orWhere('company_id', $companyId);
        })->where('name', 'admin')->first();

        if (!$adminRole) return;

        $allPerms    = Permission::all();
        $permMap     = $allPerms->pluck('id', 'key');
        $defaultKeys = $this->defaultPermissionsForRole('admin', $allPerms->pluck('key')->toArray());
        $currentKeys = $adminRole->permissions ?? [];
        $missingKeys = array_diff($defaultKeys, $currentKeys);

        if (empty($missingKeys)) return;

        $newKeys = array_values(array_unique(array_merge($currentKeys, $missingKeys)));
        $permIds = array_values($permMap->only($newKeys)->toArray());

        DB::transaction(function () use ($adminRole, $newKeys, $permIds) {
            $adminRole->permissionRelations()->sync($permIds);
            $adminRole->update(['permissions' => $newKeys]);
        });
    }

    // ─── POST /roles ──────────────────────────────────────────────────────────
    public function store(Request $request): JsonResponse
    {
        $user      = auth()->user();
        $companyId = $user->company_id;

        $data = $request->validate([
            'name'           => 'required|string|max:80',
            'description'    => 'nullable|string|max:255',
            'color'          => 'nullable|string|max:7',
            'permission_ids' => 'nullable|array',
            'permission_ids.*' => 'integer|exists:permissions,id',
            // permissions may also be sent by key (API clients) — an unknown key is an error, never silently dropped
            'permissions'    => 'nullable|array',
            'permissions.*'  => ['string', \Illuminate\Validation\Rule::exists('permissions', 'key')],
            'access_main'    => ['required', \Illuminate\Validation\Rule::in(array_keys(config('access_sections')))],   // sets the dashboard and menu of everyone with the role
            'hr_scope'       => ['nullable', 'in:company,team'],
            'access_subs'    => 'nullable|array',
            'access_subs.*'  => [\Illuminate\Validation\Rule::in(array_keys(config('access_sections')))],
        ], ['permissions.*.exists' => 'Unknown permission key: :input.', 'permission_ids.*.exists' => 'Unknown permission id: :input.', 'access_main.required' => 'Choose a main access section for the role — it decides the login dashboard and menu of everyone who has it.']);
        $data = $this->withKeyPermissions($data);

        // Prevent name collision with system roles
        $systemNames = Role::where('is_system', true)->pluck('name')->map(fn($n) => strtolower($n))->toArray();
        if (in_array(strtolower($data['name']), $systemNames)) {
            return response()->json(['message' => 'Cannot use a system role name.'], 422);
        }

        // Prevent duplicate name within company
        if (Role::where('company_id', $companyId)->where('name', $data['name'])->exists()) {
            return response()->json(['message' => 'A role with this name already exists.'], 422);
        }

        $permIds = $data['permission_ids'] ?? [];
        $permKeys = Permission::whereIn('id', $permIds)->pluck('key')->toArray();

        $role = DB::transaction(function () use ($data, $companyId, $permIds, $permKeys) {
            $role = Role::create([
                'company_id'  => $companyId,
                'name'        => $data['name'],
                'label'       => $data['name'],
                'description' => $data['description'] ?? null,
                'color'       => $data['color'] ?? '#6366f1',
                'permissions' => $permKeys,
                'is_system'   => false,
                'is_active'   => true,
                'access_main' => $data['access_main'] ?? null,
                'hr_scope'    => $data['hr_scope'] ?? 'company',
                'access_subs' => array_values(array_diff($data['access_subs'] ?? [], [$data['access_main'] ?? null])),
            ]);

            if (!empty($permIds)) {
                $role->permissionRelations()->sync($permIds);
            }

            return $role->load('users');
        });

        return response()->json([
            'message' => 'Role created.',
            'role'    => new RoleResource($role->loadCount('users')),
        ], 201);
    }

    /** Folds permissions sent by key into permission_ids (both are already validated to exist). */
    private function withKeyPermissions(array $data): array
    {
        if (array_key_exists('permissions', $data)) {
            $ids = Permission::whereIn('key', $data['permissions'] ?? [])->pluck('id')->all();
            $data['permission_ids'] = array_values(array_unique(array_merge($data['permission_ids'] ?? [], $ids)));
            unset($data['permissions']);
        }
        return $data;
    }

    // ─── PUT /roles/{role} ────────────────────────────────────────────────────
    public function update(Request $request, int $role): JsonResponse
    {
        $user      = auth()->user();
        $companyId = $user->company_id;

        $record = Role::where(function ($q) use ($companyId) {
            $q->whereNull('company_id')->orWhere('company_id', $companyId);
        })->find($role);

        if (!$record) {
            return response()->json(['message' => 'Role not found.'], 404);
        }

        if ($record->is_system) {
            // System roles: only description and color can change
            $data = $request->validate([
                'description' => 'nullable|string|max:255',
                'color'       => 'nullable|string|max:7',
            ]);
            $record->update($data);
            return response()->json(['message' => 'Role updated.', 'role' => new RoleResource($record->loadCount('users'))]);
        }

        $data = $request->validate([
            'name'           => 'sometimes|required|string|max:80',
            'description'    => 'nullable|string|max:255',
            'color'          => 'nullable|string|max:7',
            'is_active'      => 'sometimes|boolean',
            'permission_ids' => 'nullable|array',
            'permission_ids.*' => 'integer|exists:permissions,id',
            // permissions may also be sent by key (API clients) — an unknown key is an error, never silently dropped
            'permissions'    => 'nullable|array',
            'permissions.*'  => ['string', \Illuminate\Validation\Rule::exists('permissions', 'key')],
            'access_main'    => ['nullable', \Illuminate\Validation\Rule::in(array_keys(config('access_sections')))],
            'hr_scope'       => ['nullable', 'in:company,team'],
            'access_subs'    => 'nullable|array',
            'access_subs.*'  => [\Illuminate\Validation\Rule::in(array_keys(config('access_sections')))],
        ], ['permissions.*.exists' => 'Unknown permission key: :input.', 'permission_ids.*.exists' => 'Unknown permission id: :input.']);
        $data = $this->withKeyPermissions($data);

        // Duplicate name guard
        if (isset($data['name']) && $data['name'] !== $record->name) {
            if (Role::where('company_id', $companyId)->where('name', $data['name'])->where('id', '!=', $role)->exists()) {
                return response()->json(['message' => 'A role with this name already exists.'], 422);
            }
        }

        // A company's protected (de facto admin-tier) role can be relabelled/recolored freely,
        // but must never lose its floor permission — otherwise a company could end up with no
        // role capable of managing staff at all.
        if ($record->protected && array_key_exists('permission_ids', $data)) {
            $permIds  = $data['permission_ids'] ?? [];
            $permKeys = Permission::whereIn('id', $permIds)->pluck('key')->toArray();
            if (!in_array('staff.manage', $permKeys, true)) {
                return response()->json([
                    'message' => "This company's Admin role must always keep at least Manage Staff — remove it via a different admin-tier role first if you really need to.",
                ], 422);
            }
        }

        DB::transaction(function () use ($record, $data) {
            $permIds = $data['permission_ids'] ?? null;
            unset($data['permission_ids']);

            if (isset($data['name'])) {
                $data['label'] = $data['name'];
            }

            if ($permIds !== null) {
                $permKeys = Permission::whereIn('id', $permIds)->pluck('key')->toArray();
                $data['permissions'] = $permKeys;
                $record->permissionRelations()->sync($permIds);
            }

            if (array_key_exists('access_subs', $data)) {
                $data['access_subs'] = array_values(array_diff($data['access_subs'] ?? [], [$data['access_main'] ?? $record->access_main]));
            }
            $record->update($data);
        });

        return response()->json([
            'message' => 'Role updated.',
            'role'    => new RoleResource($record->fresh()->loadCount('users')),
        ]);
    }

    // ─── DELETE /roles/{role} ─────────────────────────────────────────────────
    public function destroy(int $role): JsonResponse
    {
        $companyId = auth()->user()->company_id;

        $record = Role::where('company_id', $companyId)->find($role);

        if (!$record) {
            return response()->json(['message' => 'Role not found.'], 404);
        }

        if ($record->is_system) {
            return response()->json(['message' => 'System roles cannot be deleted.'], 403);
        }

        if ($record->protected) {
            return response()->json(['message' => "This company's Admin role cannot be deleted."], 403);
        }

        $userCount = $record->users()->count();
        if ($userCount > 0) {
            return response()->json([
                'message' => "Cannot delete role — reassign {$userCount} user(s) first.",
            ], 422);
        }

        $record->permissionRelations()->detach();
        $record->delete();

        return response()->json(['message' => 'Role deleted.']);
    }
}
