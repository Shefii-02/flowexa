<?php

namespace App\Modules\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * For things that touch the whole company, not just the caller's own work (export every contact, company-wide auto-assign, API tokens, the Deals board …):
 * allowed for the owner and for people who can already see every lead or manage HR. A salesperson with "manage leads / contacts" for their OWN
 * leads is not enough — hiding the button was never a guard.
 */
class CompanyWide
{
    public function handle(Request $request, Closure $next)
    {
        $u = auth()->user();
        if (!$u) { return response()->json(['message' => 'Unauthenticated.'], 401); }
        $deny = \App\Support\AccessGate::companyWide($u);
        if ($deny === null) { return $next($request); }
        return response()->json(['message' => $deny['message'], 'required_permission' => $deny['required_permission']], 403);
    }
}
