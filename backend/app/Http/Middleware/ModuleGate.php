<?php

namespace App\Http\Middleware;

use App\Support\AccessGate;
use App\Support\Modules;
use Closure;
use Illuminate\Http\Request;

/**
 * Refuses an API call to a module the company's plan (and add-ons) does not include. The module is read from the URL
 * prefix (see Modules::REGISTRY), so no route group needs editing and a new route under an owned prefix is covered at once.
 */
class ModuleGate
{
    public function handle(Request $request, Closure $next): mixed
    {
        $module = Modules::forPath($request->path());
        $user = $module ? auth()->user() : null;
        if (!$user) { return $next($request); }

        $deny = AccessGate::module($user, $module);   // superadmin passes; otherwise Entitlements::has
        return $deny ? response()->json($deny, 403) : $next($request);
    }
}
