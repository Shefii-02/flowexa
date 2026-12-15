<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Requests\Mobile\LeadListRequest;
use App\Http\Resources\Mobile\LeadCollection;
use App\Http\Resources\Mobile\LeadResource;
use App\Modules\Lead\DTOs\LeadFilterDTO;
use App\Modules\Lead\Services\LeadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The app's leads reads: list, one lead, and the summary numbers behind the Leads page cards. */
class LeadController extends Controller
{
    public function __construct(private readonly LeadService $leads) {}

    private function canViewAll(): bool
    {
        return auth()->user()->hasPermission('leads.view_all');
    }

    /** GET /api/v1/app/leads */
    public function index(LeadListRequest $request): JsonResponse
    {
        $page = $this->leads->list(auth()->user()->company_id, auth()->id(), $this->canViewAll(), LeadFilterDTO::fromRequest($request->validated()));

        return (new LeadCollection($page))->response();
    }

    /** GET /api/v1/app/leads/{lead} */
    public function show(int $lead): JsonResponse
    {
        $l = $this->leads->show($lead, auth()->user()->company_id, auth()->id(), $this->canViewAll());

        return response()->json(['lead' => new LeadResource($l)]);
    }

    /** GET /api/v1/app/leads/analytics?staff_id= — the Leads page cards (today's work board, stage / source / priority counts). A person may ask for their own id. */
    public function analytics(Request $request): JsonResponse
    {
        $me = auth()->user();
        $asked = $request->integer('staff_id');
        $staff = ($asked && ($this->canViewAll() || $asked === (int) $me->id))
            ? DB::table('users')->where('company_id', $me->company_id)->where('id', $asked)->value('id') : null;

        return response()->json(['analytics' => $this->leads->analytics($me->company_id, $me->id, $this->canViewAll(), $staff ? (int) $staff : null)]);
    }
}
