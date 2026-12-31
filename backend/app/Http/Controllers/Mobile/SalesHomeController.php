<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Resources\Mobile\SalesDashboardResource;
use App\Http\Resources\Mobile\SalesListResource;
use App\Http\Controllers\SalesTeamHomeController;
use App\Services\Mobile\SalesDashboardService;
use App\Services\Mobile\SalesFeedService;
use App\Services\Mobile\SalesMe\CardLists;
use App\Services\Mobile\SalesMe\InboxList;
use App\Services\Mobile\SalesMe\MyLeads;
use App\Services\Mobile\SalesMe\SalesMeLists;
use App\Services\Mobile\SalesTeam\SalesTeamLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Everything the Flutter Sales Home loads, in one controller (routes/sales_home.php):
 *   stat cards ........ dashboard
 *   my leads page ..... myLeads (?filter=)
 *   for me ............ hotLeads · tasks · followUps · installments   (own items; offset + limit ≤ 30)
 *   for team .......... team (control panel) · teamList               (team heads; offset + limit ≤ 50)
 *   original route .... feed (?tab=), kept for apps already installed
 * Thin: the lists themselves live in Services/Mobile/SalesMe and Services/Mobile/SalesTeam, the response shape in SalesListResource.
 */
class SalesHomeController extends Controller
{
    public function __construct(private readonly SalesDashboardService $dashboard, private readonly SalesFeedService $feed) {}

    /** GET /app/sales/dashboard — the signed-in salesperson's stat cards. */
    public function dashboard(Request $request): SalesDashboardResource
    {
        return new SalesDashboardResource($this->dashboard->forUser($request->user()));
    }

    /** GET /app/sales/quick-counts — the badges on the Home quick actions (mine only). */
    public function quickCounts(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->dashboard->quickCounts($request->user(), app(InboxList::class))]);
    }

    // ── for me ─────────────────────────────────────────────────────────────
    /** GET /app/sales/me/hot-leads */
    public function hotLeads(Request $request): SalesListResource
    {
        return $this->me($request, 'hot');
    }

    /** GET /app/sales/me/tasks?scope=overdue|today|done */
    public function tasks(Request $request): SalesListResource
    {
        return $this->me($request, 'tasks');
    }

    /** GET /app/sales/me/follow-ups */
    public function followUps(Request $request): SalesListResource
    {
        return $this->me($request, 'followups');
    }

    /** GET /app/sales/me/installments */
    public function installments(Request $request): SalesListResource
    {
        return $this->me($request, 'installments');
    }

    /** GET /app/sales/my_leads?filter=… — the "My leads" page: my leads by filter, plus my installments and tasks. See MyLeads for the filter names. */
    public function myLeads(Request $request): SalesListResource
    {
        $u = $request->user();
        SalesMeLists::authorize($u);

        return new SalesListResource(app(MyLeads::class)->page($u, $request));
    }

    /** GET /app/sales/feed?tab=hot|tasks|followups|installments — the original combined route. */
    public function feed(Request $request): SalesListResource
    {
        $u = $request->user();
        SalesMeLists::authorize($u);

        return new SalesListResource($this->feed->page($u, $request));
    }

    /** GET /app/sales/inbox?channel=&offset=&limit= */
    public function inbox(Request $request): SalesListResource
    {
        $u = $request->user();
        SalesMeLists::authorize($u);

        return new SalesListResource(app(InboxList::class)->page($u, $request));
    }

    // ── one page per stat card (CardLists) ─────────────────────────────────
    /** GET /app/sales/cards/my-leads?range=today|all */
    public function cardMyLeads(Request $request): SalesListResource
    {
        return $this->card($request, 'my-leads');
    }

    /** GET /app/sales/cards/new-leads?range=today|all */
    public function cardNewLeads(Request $request): SalesListResource
    {
        return $this->card($request, 'new-leads');
    }

    /** GET /app/sales/cards/follow-ups?range=today|all */
    public function cardFollowUps(Request $request): SalesListResource
    {
        return $this->card($request, 'follow-ups');
    }

    /** GET /app/sales/cards/missed-follow-ups?range=today|all */
    public function cardMissedFollowUps(Request $request): SalesListResource
    {
        return $this->card($request, 'missed-follow-ups');
    }

    /** GET /app/sales/cards/missed?range=today|all */
    public function cardMissed(Request $request): SalesListResource
    {
        return $this->card($request, 'missed');
    }

    /** GET /app/sales/cards/contacted?range=today|all */
    public function cardContacted(Request $request): SalesListResource
    {
        return $this->card($request, 'contacted');
    }

    /** GET /app/sales/cards/converted?range=today|all */
    public function cardConverted(Request $request): SalesListResource
    {
        return $this->card($request, 'converted');
    }

    /** GET /app/sales/cards/lost?range=today|all */
    public function cardLost(Request $request): SalesListResource
    {
        return $this->card($request, 'lost');
    }

    /** GET /app/sales/cards/transferred?range=today|all */
    public function cardTransferred(Request $request): SalesListResource
    {
        return $this->card($request, 'transferred');
    }

    /** GET /app/sales/cards/transferred-to-me?range=today|all */
    public function cardTransferredToMe(Request $request): SalesListResource
    {
        return $this->card($request, 'transferred-to-me');
    }

    /** GET /app/sales/cards/transferred-from-me?range=today|all */
    public function cardTransferredFromMe(Request $request): SalesListResource
    {
        return $this->card($request, 'transferred-from-me');
    }

    /** GET /app/sales/cards/switched?range=today|all — switch-lead requests I sent or received */
    public function cardSwitched(Request $request): SalesListResource
    {
        return $this->card($request, 'switched');
    }

    private function card(Request $request, string $card): SalesListResource
    {
        $u = $request->user();
        SalesMeLists::authorize($u);

        return new SalesListResource(app(CardLists::class)->page($u, $card, $request));
    }

    private function me(Request $request, string $tab): SalesListResource
    {
        $u = $request->user();
        SalesMeLists::authorize($u);

        return new SalesListResource(SalesMeLists::for($tab)->page($u, $request));
    }

    // ── for team ───────────────────────────────────────────────────────────
    /** GET /app/sales/team — the control panel (problems, lead pool, today, overall, people). 403 for anyone who leads nobody. */
    public function team(): JsonResponse
    {
        return app(SalesTeamHomeController::class)->show();
    }

    /** GET /app/sales/team/{kind} — leads|unassigned|pending|overdue|followups|activity|converted|lost|new. */
    public function teamList(Request $request, string $kind): SalesListResource
    {
        $list = SalesTeamLists::for($kind);   // 422 for an unknown kind

        return new SalesListResource($list->page($request->user(), $request));   // 403 inside for anyone who leads nobody
    }
}
