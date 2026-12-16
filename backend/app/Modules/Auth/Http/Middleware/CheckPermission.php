<?php

namespace App\Modules\Auth\Http\Middleware;

use App\Support\AccessGate;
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

        // Superadmin and Owner bypass all checks, and a DELETE guarded by `x.manage` is checked as `x.delete` — see AccessGate::permission.
        $deny = AccessGate::permission($user, $permissions, $request->isMethod('DELETE'));
        if ($deny === null) {
            return $next($request);
        }

        return response()->json([
            'message'             => $deny['message'],
            'required_permission' => $deny['required_permission'],
        ], 403);
    }
}
