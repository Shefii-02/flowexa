<?php

namespace App\Modules\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PHPOpenSourceSaver\JWTAuth\Exceptions\TokenExpiredException;
use PHPOpenSourceSaver\JWTAuth\Exceptions\TokenInvalidException;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

// ─── Permission Middleware ────────────────────────────────────────────────────
class CheckPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions)
    {
        $user = auth()->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // Superadmin and Owner bypass all checks — a real code-level guarantee rather
        // than relying on the `owner` role's seeded permissions row staying complete
        // (a permissions sync/reset could otherwise silently strip owner's access).
        if ($user->isSuperAdmin() || $user->isOwner()) {
            return $next($request);
        }

        // Deleting needs the area's own "Delete" permission, not just "Manage": a DELETE guarded by `x.manage` is checked as `x.delete`
        // (only when that area has a delete permission). Roles that can create and edit can still be kept from deleting.
        if ($request->isMethod('DELETE')) {
            static $deletable = null;
            $deletable ??= array_flip(array_column(array_filter(\Database\Seeders\PermissionsSeeder::catalogue(), fn ($p) => $p['type'] === 'delete'), 'key'));
            $mapped = [];
            foreach ($permissions as $p) {
                if (str_ends_with($p, '.manage') && isset($deletable[substr($p, 0, -7) . '.delete'])) { $mapped[] = substr($p, 0, -7) . '.delete'; }
            }
            if ($mapped) { $permissions = $mapped; }
        }

        foreach ($permissions as $permission) {
            if ($user->hasPermission($permission)) {
                return $next($request);
            }
        }

        return response()->json([
            'message'             => 'You do not have permission to perform this action.',
            'required_permission' => $permissions,
        ], 403);
    }
}
