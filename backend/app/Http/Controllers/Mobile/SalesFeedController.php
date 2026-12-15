<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Modules\Analytics\Http\Controllers\TeamMembersController;
use App\Services\Mobile\SalesFeedService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/app/sales/feed?tab=hot|tasks|followups|installments&offset=0&limit=10 — one page of a Sales Home list. */
class SalesFeedController extends Controller
{
    public function __construct(private readonly SalesFeedService $feed) {}

    public function index(Request $request): JsonResponse
    {
        $u = $request->user();
        abort_unless($u->isSuperAdmin() || $u->isOwner() || TeamMembersController::canSeeTeam($u) || $u->hasAnyPermission(['leads.view', 'contacts.view', 'wa_agent.leads.view']), 403);

        return response()->json($this->feed->page($u, $request));
    }
}
