<?php

namespace App\Support;

use App\Models\User;
use Database\Seeders\PermissionsSeeder;

/**
 * The access rules shared by the portal middleware (CheckPermission, ModuleGate, PlanLimitMiddleware) and the MCP tools.
 * Each check returns null when allowed, otherwise ['message' => string, 'error_code' => string, …] that the caller turns into
 * its own refusal (a 403 JSON body for the portal, an error result for an AI app). Nothing here is cached between calls
 * beyond what the underlying helpers already do.
 */
class AccessGate
{
    /** The company's plan (and add-ons) must include the module. Only the superadmin is exempt. */
    public static function module(User $u, string $moduleKey): ?array
    {
        if ($u->isSuperAdmin() || Entitlements::has($u->company, $moduleKey)) { return null; }

        $m = Modules::get($moduleKey);
        return [
            'message'    => "{$m['label']} is not part of your plan. Upgrade your plan or buy the add-on to use it.",
            'error_code' => 'module_not_available',
            'module'     => $moduleKey,
            'label'      => $m['label'],
        ];
    }

    /**
     * The user needs any one of `$anyOf`. Owners and the superadmin always pass — a code-level guarantee rather than relying on the
     * `owner` role's seeded permissions staying complete (a permissions sync/reset could otherwise strip owner access). For a delete, `x.manage` is checked as
     * `x.delete` when that area has its own delete permission, so roles that create and edit can still be kept from deleting.
     * A refusal carries `required_permission`: the list actually checked.
     */
    public static function permission(User $u, array $anyOf, bool $isDelete = false): ?array
    {
        if ($u->isSuperAdmin() || $u->isOwner()) { return null; }

        if ($isDelete) {
            static $deletable = null;
            $deletable ??= array_flip(array_column(array_filter(PermissionsSeeder::catalogue(), fn ($p) => $p['type'] === 'delete'), 'key'));
            $mapped = [];
            foreach ($anyOf as $p) {
                if (str_ends_with($p, '.manage') && isset($deletable[substr($p, 0, -7) . '.delete'])) { $mapped[] = substr($p, 0, -7) . '.delete'; }
            }
            if ($mapped) { $anyOf = $mapped; }
        }

        foreach ($anyOf as $permission) {
            if ($u->hasPermission($permission)) { return null; }
        }

        return [
            'message'             => 'You do not have permission to perform this action.',
            'error_code'          => 'permission_denied',
            'required_permission' => $anyOf,
        ];
    }

    /** Adding one more `$resource` must stay within the plan's cap (see PlanLimits). Superadmin, no company and unknown resources pass. */
    public static function planLimit(User $u, string $resource): ?array
    {
        $ctx = PlanLimits::context($u);
        if (!$ctx || !isset(PlanLimits::REGISTRY[$resource])) { return null; }
        [$companyId, $plan] = $ctx;

        return PlanLimits::violation($companyId, $plan, $resource);
    }

    /**
     * For company-wide actions (assign a lead to someone, export …): the owner, the superadmin, or anyone who can see every lead or manage HR.
     * Someone with "manage leads" for their OWN leads is not enough. Same rule as the `company.wide` middleware.
     */
    public static function companyWide(User $u): ?array
    {
        if ($u->isSuperAdmin() || $u->isOwner() || $u->hasAnyPermission(['leads.view_all', 'hr.manage'])) { return null; }

        return [
            'message'             => 'This is a company-wide action — ask your manager or the company admin.',
            'error_code'          => 'company_wide_required',
            'required_permission' => ['leads.view_all'],
        ];
    }
}
