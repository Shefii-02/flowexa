<?php

namespace App\Modules\Review\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Modules\Lead\Models\LeadRole;
use App\Modules\Review\Models\ReviewRequest;
use App\Modules\Review\Services\ReviewAccess;
use App\Modules\Review\Services\ReviewRequestService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewRequestController extends Controller
{
    public function __construct(private ReviewRequestService $svc) {}

    private function lead(int $id): Lead
    {
        $u = auth()->user();
        $lead = Lead::where('company_id', $u->company_id)->with(['contact', 'listing'])->findOrFail($id);
        $mine = ReviewAccess::isAdmin($u) || (int) $lead->assigned_to === (int) $u->id || LeadRole::active()->where('lead_id', $lead->id)->where('user_id', $u->id)->exists();
        abort_unless($mine, 403, 'This lead is not yours.');
        return $lead;
    }

    private function payload(?ReviewRequest $r): ?array
    {
        return $r ? ['id' => $r->id, 'status' => $r->status, 'url' => $this->svc->url($r), 'message' => $this->svc->message($r), 'customer_phone' => $r->customer_phone,
            'opened_at' => $r->opened_at, 'submitted_at' => $r->submitted_at, 'expires_at' => $r->expires_at] : null;
    }

    public function show(int $lead): JsonResponse
    {
        $l = $this->lead($lead);
        $r = ReviewRequest::where('lead_id', $l->id)->latest('id')->first();
        if ($r && in_array($r->status, ReviewRequest::OPEN, true) && $r->isExpired()) { $r->update(['status' => 'expired']); }
        return response()->json(['request' => $this->payload($r)]);
    }

    public function store(Request $request, int $lead): JsonResponse
    {
        $l = $this->lead($lead);
        try { $r = $this->svc->create($l, auth()->user(), $request->boolean('renew')); }
        catch (DomainException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return response()->json(['request' => $this->payload($r)], $r->wasRecentlyCreated ? 201 : 200);
    }
}
