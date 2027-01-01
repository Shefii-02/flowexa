<?php

namespace App\Support;

use App\Models\Permission;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What each workspace (access section) gives. The built-in lists live in config/access_sections.php; the superadmin can replace one section's
 * list (Workspaces & Roles) — that edit is stored in `access_section_overrides` and merged into the config when the app boots, so every place
 * that reads `config('access_sections')` (a person's effective permissions, the staff access screens) sees it at once, for every company.
 */
class WorkspacePermissions
{
    private const CACHE_KEY = 'access_section_overrides';

    /** The services a workspace needs: it is available to a company when its plan (or add-ons) has at least one of them. Same table as the web app's workspace list. */
    public const WORKSPACE_MODULES = [
        'sales'     => ['crm', 'leads', 'tasks'],
        'marketing' => ['wa_chat', 'wa_cloud', 'ai_agent', 'social_dm', 'web_widgets', 'meta_ads'],
        'hr'        => ['hr'],
        'accounts'  => ['finance'],
    ];

    private const HIDDEN_KEY = 'hidden_workspaces';

    /** Workspaces the superadmin switched off for every company (Workspaces & Roles → Workspaces → Show / Hide). Company Admin can never be hidden. */
    public static function hidden(): array
    {
        try {
            return Cache::remember(self::HIDDEN_KEY, 3600, function () {
                if (!Schema::hasTable('platform_settings')) { return []; }
                $v = json_decode((string) DB::table('platform_settings')->where('key', self::HIDDEN_KEY)->value('value'), true);
                return array_values(array_diff(array_filter((array) $v, 'is_string'), ['company_admin']));
            });
        } catch (\Throwable) {
            return [];
        }
    }

    public static function setHidden(string $workspace, bool $hidden): void
    {
        $list = array_values(array_diff(self::hidden(), [$workspace]));
        if ($hidden) { $list[] = $workspace; }
        DB::table('platform_settings')->updateOrInsert(['key' => self::HIDDEN_KEY], ['value' => json_encode(array_values(array_unique($list))), 'updated_at' => now(), 'created_at' => now()]);
        Cache::forget(self::HIDDEN_KEY);
    }

    /** Workspaces (sales, marketing, hr, accounts — in that order) available for an entitlements array from Entitlements::forCompany(). */
    public static function availableFrom(array $entitlements): array
    {
        $have = array_flip($entitlements['modules'] ?? []);
        $out = [];
        foreach (self::WORKSPACE_MODULES as $workspace => $needs) {
            if (in_array($workspace, self::hidden(), true)) { continue; }
            if (!empty($entitlements['all']) || array_intersect_key($have, array_flip($needs))) { $out[] = $workspace; }
        }
        return $out;
    }

    public static function availableFor(\App\Models\Company $company): array
    {
        return self::availableFrom(Entitlements::forCompany($company));
    }

    /** The config file as shipped — before any edit. */
    public static function defaults(): array
    {
        return require config_path('access_sections.php');
    }

    /** section_key => permission keys, as edited by the superadmin. */
    public static function overrides(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, 3600, function () {
                if (!Schema::hasTable('access_section_overrides')) { return []; }
                return DB::table('access_section_overrides')->pluck('permissions', 'section_key')
                    ->map(fn ($j) => array_values((array) json_decode((string) $j, true)))->all();
            });
        } catch (\Throwable) {
            return [];   // database not reachable yet (first install, a console command before migrate): the built-in lists apply
        }
    }

    /** Call once at boot: put the edited lists into config('access_sections'). */
    public static function apply(): void
    {
        $config = config('access_sections');
        if (!is_array($config)) { return; }
        foreach (self::overrides() as $key => $perms) {
            if (isset($config[$key]) && $key !== 'company_admin') { $config[$key]['permissions'] = $perms; }
        }
        config(['access_sections' => $config]);
    }

    public static function forget(): void { Cache::forget(self::CACHE_KEY); }

    /** Permissions grouped by the service they belong to (null = core): [{module, label, permissions:[{key,label,type}]}], services in registry order. */
    public static function catalogue(): array
    {
        $groups = [];
        foreach (Permission::orderBy('sort_order')->orderBy('key')->get(['key', 'label', 'type', 'group']) as $p) {
            $m = Modules::permissionModule($p->key);
            $groups[$m ?? '_core'][] = ['key' => $p->key, 'label' => $p->label, 'type' => $p->type, 'group' => $p->group];
        }
        $out = [];
        foreach (array_merge(['_core'], Modules::keys()) as $m) {
            if (empty($groups[$m])) { continue; }
            $out[] = ['module' => $m === '_core' ? null : $m, 'label' => $m === '_core' ? 'Core (every plan)' : (Modules::get($m)['label'] ?? $m), 'permissions' => $groups[$m]];
        }
        return $out;
    }
}
