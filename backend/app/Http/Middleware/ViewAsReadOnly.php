<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

/**
 * "View as staff": an admin opens the app as someone else, read-only, to check what that person can see. Its token carries `view_as`;
 * with it nothing can be changed — only GET / HEAD / OPTIONS (and signing out) go through.
 */
class ViewAsReadOnly
{
    public function handle(Request $request, Closure $next)
    {
        if (!$request->isMethodSafe() && $request->bearerToken() && !preg_match('#auth/(logout|refresh)$#', $request->path())) {
            try {
                if (JWTAuth::setToken($request->bearerToken())->getPayload()->get('view_as')) {
                    return response()->json(['message' => 'You are viewing this account read-only — nothing can be changed. Switch back to your own account to make changes.', 'error_code' => 'view_as_read_only'], 403);
                }
            } catch (\Throwable) {
                // not a readable token: the normal auth middleware deals with it
            }
        }
        return $next($request);
    }
}
