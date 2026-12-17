<?php

namespace App\Mcp\Registry;

use Closure;
use Illuminate\Http\Request;

/** Stands in for `jwt.auth` while an MCP call is dispatched to a portal route: mcp.auth has already proved who the user is. */
class PassThroughAuth
{
    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }
}
