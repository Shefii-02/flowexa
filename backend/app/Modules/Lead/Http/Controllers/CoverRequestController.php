<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Lead\Exceptions\LeadHandoverException;
use App\Modules\Lead\Models\LeadHandover;
use App\Modules\Lead\Services\CoverRequestService;
use App\Modules\Lead\Services\LeadRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The Temporary assignments page: what waits for approval, what is running now, and the history of every assignment, kept apart. Approve / reject is for the company owner. */
class CoverRequestController extends Controller
{
    public function __construct(private CoverRequestService $requests) {}

    private function cid(): int { return (int) auth()->user()->company_id; }

    private function mine(int $id): object
    {
        return DB::table('lead_cover_requests')->where('company_id', $this->cid())->where('id', $id)->first() ?? abort(404);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        if (!LeadRules::canApproveCover(auth()->user())) { return response()->json(['message' => 'Only the company owner can approve a temporary assignment.'], 403); }
        $d = $request->validate(['note' => 'nullable|string|max:1000']);
        $this->mine($id);
        try { return response()->json(['request' => $this->requests->approve($id, (int) auth()->id(), $d['note'] ?? null)]); }
        catch (LeadHandoverException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        if (!LeadRules::canApproveCover(auth()->user())) { return response()->json(['message' => 'Only the company owner can reject a temporary assignment.'], 403); }
        $d = $request->validate(['note' => 'required|string|max:1000']);
        $this->mine($id);
        return response()->json(['request' => $this->requests->reject($id, $d['note'], (int) auth()->id())]);
    }

    /** GET /leads/temporary-assignments?tab=pending|active|history&staff=&from=&to= */
    public function index(Request $request): JsonResponse
    {
        $tab = in_array($request->query('tab'), ['pending', 'history'], true) ? $request->query('tab') : 'active';
        $cid = $this->cid();
        $names = DB::table('users')->where('company_id', $cid)->pluck('name', 'id');
        $who = fn ($id) => $id ? ['id' => (int) $id, 'name' => $names[$id] ?? 'Unknown'] : null;
        $staff = (int) $request->query('staff', 0);
        $from = $request->query('from'); $to = $request->query('to');
        $lead = fn ($ids) => DB::table('leads as l')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->whereIn('l.id', $ids)->pluck('c.name', 'l.id');
        $rows = collect();

        if ($tab !== 'active') {
            $q = DB::table('lead_cover_requests')->where('company_id', $cid)->where('status', $tab === 'pending' ? 'pending' : 'rejected')
                ->when($staff, fn ($w) => $w->where(fn ($x) => $x->where('from_user_id', $staff)->orWhere('to_user_id', $staff)->orWhere('requested_by', $staff)))
                ->when($from, fn ($w) => $w->whereDate('created_at', '>=', $from))->when($to, fn ($w) => $w->whereDate('created_at', '<=', $to))->orderByDesc('id')->limit(300)->get();
            $lc = $lead($q->pluck('lead_id'));
            $orig = DB::table('leads')->whereIn('id', $q->pluck('lead_id'))->pluck('original_owner_id', 'id');
            $rows = $rows->concat($q->map(fn ($r) => ['kind' => 'request', 'id' => (int) $r->id, 'lead_id' => (int) $r->lead_id, 'lead_name' => $lc[$r->lead_id] ?? 'Lead #' . $r->lead_id, 'original_owner' => $who($orig[$r->lead_id] ?? $r->from_user_id), 'from' => $who($r->from_user_id), 'to' => $who($r->to_user_id),
                'type' => 'temporary', 'status' => $r->status, 'reason' => $r->reason, 'notes' => $r->notes, 'starts_at' => null, 'ends_at' => $r->ends_on, 'ended_at' => null, 'requested_by' => $who($r->requested_by), 'decided_by' => $who($r->decided_by), 'decision_note' => $r->decision_note, 'at' => $r->created_at]));
        }
        if ($tab !== 'pending') {
            $q = LeadHandover::where('company_id', $cid)
                ->when($tab === 'active', fn ($w) => $w->where('type', 'temporary')->whereIn('status', ['active', 'to_decide']), fn ($w) => $w->whereNotIn('status', ['active', 'to_decide']))
                ->when($staff, fn ($w) => $w->where(fn ($x) => $x->where('original_owner_id', $staff)->orWhere('from_user_id', $staff)->orWhere('to_user_id', $staff)))
                ->when($from, fn ($w) => $w->whereDate('created_at', '>=', $from))->when($to, fn ($w) => $w->whereDate('created_at', '<=', $to))->orderByDesc('id')->limit(300)->get();
            $lc = $lead($q->pluck('lead_id'));
            $req = DB::table('lead_cover_requests')->whereIn('handover_id', $q->pluck('id'))->pluck('requested_by', 'handover_id');
            $rows = $rows->concat($q->map(fn ($h) => ['kind' => 'handover', 'id' => (int) $h->id, 'lead_id' => (int) $h->lead_id, 'lead_name' => $lc[$h->lead_id] ?? 'Lead #' . $h->lead_id, 'original_owner' => $who($h->original_owner_id), 'from' => $who($h->from_user_id), 'to' => $who($h->to_user_id),
                'type' => $h->type, 'status' => $h->status, 'reason' => $h->reason, 'notes' => $h->notes, 'starts_at' => $h->starts_at?->toIso8601String(), 'ends_at' => $h->ends_at?->toIso8601String(), 'ended_at' => $h->ended_at?->toIso8601String(),
                'requested_by' => $who($req[$h->id] ?? null), 'decided_by' => null, 'decision_note' => null, 'at' => $h->created_at?->toIso8601String(), 'due' => $h->status === 'active' && $h->ends_at && $h->ends_at->lte(now())]));
        }
        return response()->json(['tab' => $tab, 'rows' => $rows->sortByDesc('at')->values(), 'can_approve' => LeadRules::canApproveCover(auth()->user()),
            'counts' => ['pending' => DB::table('lead_cover_requests')->where('company_id', $cid)->where('status', 'pending')->count()]]);
    }
}
