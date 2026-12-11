<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Support\AccountsService;
use App\Support\AuditLog;
use Illuminate\Http\JsonResponse;

/** Accounts → Opening balances: the ledgers' opening balances with a balance check, and a one-click fix that parks any gap in an "Opening Balance Difference" account. */
class OpeningBalancesController extends Controller
{
    public function __construct(private readonly AccountsService $svc) {}

    public function show(): JsonResponse
    {
        $cid = (int) auth()->user()->company_id;
        $this->svc->seedDefaults($cid);
        return response()->json($this->svc->openingCheck($cid));
    }

    public function postDifference(): JsonResponse
    {
        $cid = (int) auth()->user()->company_id;
        $r = $this->svc->postOpeningDifference($cid);
        if (($r['posted'] ?? 0) != 0) { AuditLog::record('accounts', 'updated', $r['message'], ['difference' => $r['posted']]); }
        return response()->json($r + ['check' => $this->svc->openingCheck($cid)]);
    }
}
