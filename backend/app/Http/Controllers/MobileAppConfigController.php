<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What a COMPANY shows in the mobile app — stored in companies.settings['mobile_app'], on top of the superadmin's platform-wide hidden tiles. The SUPERADMIN
 * sets it, per company: one layout per WORKSPACE (settings['mobile_app']['workspaces'][section]) and, as the fallback, one for STAFF and one for TEAM HEADS. Three things: which bottom tabs exist (Home and Profile are always there), which Profile menu items show, and which Explore
 * tiles are hidden. Web is unaffected; hidden pages stay reachable by link, only their entry points disappear.
 *
 *   GET /mobile-config                          any signed-in user — the app reads this on start
 *   GET|PUT|DELETE /superadmin/companies/{id}/app-layout   the superadmin (CompanyAppLayoutController)
 */
class MobileAppConfigController extends Controller
{
    public const TABS = [
        'todo' => 'To-do list', 'chats' => 'Chats', 'explore' => 'Explore', 'attendance' => 'Attendance', 'payroll' => 'Payroll',
    ];
    public const PROFILE_ITEMS = [
        'personal' => 'Personal details', 'documents' => 'Documents', 'leave' => 'Leave', 'devices' => 'Linked devices',
        'app_lock' => 'App lock PIN', 'settings' => 'Settings', 'notifications' => 'Notifications', 'help' => 'Help and support',
    ];

    /** One audience's saved layout with defaults filled in (everything shown unless switched off). Old flat configs count for both audiences. */
    public static function layoutOf(array $saved, string $audience): array
    {
        $own = isset($saved['staff']) || isset($saved['team_head']) ? (array) ($saved[$audience] ?? []) : $saved;
        return self::fromOwn($own);
    }

    /** A saved layout (one audience's, or one workspace's) with defaults filled in. */
    public static function fromOwn(array $own): array
    {
        $tabs = []; $items = [];
        foreach (self::TABS as $k => $_) { $tabs[$k] = (bool) ($own['tabs'][$k] ?? true); }
        foreach (self::PROFILE_ITEMS as $k => $_) { $items[$k] = (bool) ($own['profile_items'][$k] ?? true); }

        return [
            'tabs' => $tabs, 'profile_items' => $items, 'hidden_modules' => array_values((array) ($own['hidden_modules'] ?? [])),
            'hidden_sections' => array_values((array) ($own['hidden_sections'] ?? [])),   // WEB menu sections hidden
        ];
    }

    /** Several layouts (a person's workspaces) as one: a tab or menu item shows if ANY shows it; an Explore tile or web section is hidden only if ALL hide it. */
    public static function combine(array $layouts): array
    {
        $first = array_shift($layouts);
        foreach ($layouts as $l) {
            foreach ($first['tabs'] as $k => $on) { $first['tabs'][$k] = $on || ($l['tabs'][$k] ?? false); }
            foreach ($first['profile_items'] as $k => $on) { $first['profile_items'][$k] = $on || ($l['profile_items'][$k] ?? false); }
            $first['hidden_modules'] = array_values(array_intersect($first['hidden_modules'], $l['hidden_modules']));
            $first['hidden_sections'] = array_values(array_intersect($first['hidden_sections'], $l['hidden_sections']));
        }
        return $first;
    }

    private function saved(): array
    {
        return (array) (auth()->user()->company?->settings['mobile_app'] ?? []);
    }

    /**
     * What THIS user gets. Staff get the staff layout. A team head (company admin / owner / team lead / anyone who can see the team) is
     * both a team head and a member of staff, so they get the two layouts combined: a tab or menu item shows if either layout shows it,
     * and an Explore tile is hidden only if both hide it.
     */
    private function effective(): array
    {
        $saved = $this->saved();
        // The superadmin's layouts for this person's workspaces win when there are any: tabs / items show if any of their workspaces shows them.
        $mine = [];
        foreach ((array) auth()->user()->accessSectionKeys() as $key) {
            if (isset($saved['workspaces'][$key]) && is_array($saved['workspaces'][$key])) { $mine[] = self::fromOwn($saved['workspaces'][$key]); }
        }
        if ($mine) { return self::combine($mine) + ['audience' => 'workspace']; }

        $staff = self::layoutOf($saved, 'staff');
        if (! \App\Modules\Analytics\Http\Controllers\TeamMembersController::canSeeTeam(auth()->user()->loadMissing('role'))) {
            return $staff + ['audience' => 'staff'];
        }
        $head = self::layoutOf($saved, 'team_head');

        return [
            'tabs' => array_map(fn ($k) => $staff['tabs'][$k] || $head['tabs'][$k], array_combine(array_keys(self::TABS), array_keys(self::TABS))),
            'profile_items' => array_map(fn ($k) => $staff['profile_items'][$k] || $head['profile_items'][$k], array_combine(array_keys(self::PROFILE_ITEMS), array_keys(self::PROFILE_ITEMS))),
            'hidden_modules' => array_values(array_intersect($staff['hidden_modules'], $head['hidden_modules'])),
            'hidden_sections' => array_values(array_intersect($staff['hidden_sections'], $head['hidden_sections'])),
            'audience' => 'team_head',
        ];
    }

    /**
     * Narrow the company layout down to the screens picked for this one person (Staff Access → Mobile screens). `pages` is an allowlist of
     * Explore tiles, so anything outside it is hidden; tabs and Profile items can only be switched off here, never on.
     */
    private function withPersonal(array $cfg): array
    {
        $mine = auth()->user()->mobile_screens;
        if (! is_array($mine)) { return $cfg; }
        foreach ($cfg['tabs'] as $k => $on) { $cfg['tabs'][$k] = $on && (bool) ($mine['tabs'][$k] ?? true); }
        foreach ($cfg['profile_items'] as $k => $on) { $cfg['profile_items'][$k] = $on && (bool) ($mine['profile_items'][$k] ?? true); }
        $allowed = (array) ($mine['pages'] ?? []);
        $all = array_column(app(MobileModulesController::class)->catalogue(), 'id');
        $cfg['hidden_modules'] = array_values(array_unique(array_merge($cfg['hidden_modules'], array_diff($all, $allowed))));
        $cfg['personal'] = true;

        return $cfg;
    }

    // GET /mobile-config
    public function show(): JsonResponse
    {
        return response()->json($this->withPersonal($this->effective()));
    }

    // GET /web-config — the WEB menu sections to hide for this user: the superadmin's, then the company's (staff / team head), then their own
    public function web(): JsonResponse
    {
        return response()->json(['hidden' => self::webHiddenFor(auth()->user())]);
    }

    /** Web menu sections hidden for [$user]: the superadmin's, then the company's (staff / team head), then their own choice. Used by the sidebar AND the API gate. */
    public static function webHiddenFor($user): array
    {
        if ($user->isSuperAdmin()) { return []; }   // the platform owner sees everything
        $self = new self();
        $hidden = array_merge(app(MobileModulesController::class)->webHiddenIds(), $self->effective()['hidden_sections']);
        $mine = $user->web_screens;
        if (is_array($mine) && is_array($mine['sections'] ?? null)) {
            $hidden = array_merge($hidden, array_diff(array_keys(MobileModulesController::WEB_SECTIONS), $mine['sections']));
        }

        return array_values(array_unique($hidden));
    }
}
