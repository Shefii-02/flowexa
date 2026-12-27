<?php

namespace App\Http\Controllers;

use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\UserNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * "Services & Pricing" for a company's owner/admin: the platform's price list (the one the superadmin edits) with a Request button on every service, combo and add-on.
 * A request lands in the platform team's Service Requests inbox and rings their bell. Nothing is bought or billed here — the team follows up.
 */
class ServiceRequestController extends Controller
{
    private function mayRequest(): bool
    {
        $u = auth()->user();
        return $u && $u->company_id && in_array($u->role?->name, ['owner', 'admin'], true);
    }

    // ─── GET /service-catalog (company) — the saved price list; `data: null` = the built-in one the page already has ─────────────────────────────
    public function catalog(): JsonResponse
    {
        abort_unless($this->mayRequest(), 403, 'Only the company owner or admin can view this page.');
        $v = DB::table('sales_pricing_versions')->orderByDesc('id')->first();
        return response()->json(['data' => $v ? json_decode($v->data ?? 'null', true) : null]);
    }

    // ─── GET /service-requests (company) — this company's own requests ─────────────────────────────────────────────────────────────────────────
    public function mine(): JsonResponse
    {
        abort_unless($this->mayRequest(), 403);
        return response()->json(['requests' => ServiceRequest::where('company_id', auth()->user()->company_id)->latest()->limit(100)
            ->get(['id', 'kind', 'item_id', 'item_name', 'billing', 'quoted_price', 'preferred_time', 'message', 'status', 'created_at'])]);
    }

    // ─── POST /service-requests (company) ──────────────────────────────────────────────────────────────────────────────────────────────────────
    public function store(Request $request): JsonResponse
    {
        abort_unless($this->mayRequest(), 403, 'Only the company owner or admin can send a request.');
        $d = $request->validate([
            'kind'           => ['required', Rule::in(ServiceRequest::KINDS)],
            'item_id'        => ['nullable', 'string', 'max:60'],
            'item_name'      => ['required', 'string', 'max:160'],
            'billing'        => ['nullable', Rule::in(['yearly', 'monthly'])],
            'quoted_price'   => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'phone'          => ['required', 'string', 'regex:/^[0-9+\-\s()]{7,20}$/'],
            'preferred_time' => ['nullable', 'string', 'max:60'],
            'message'        => ['nullable', 'string', 'max:1000'],
        ]);
        $u = auth()->user();

        // Asking twice for the same thing while the first is still open → one request, not a pile.
        $open = ServiceRequest::where('company_id', $u->company_id)->where('kind', $d['kind'])->where('item_name', $d['item_name'])->whereIn('status', ['new', 'contacted'])->first();
        if ($open) {
            return response()->json(['message' => 'You already asked for this — our team will contact you shortly.', 'duplicate' => true], 200);
        }

        $req = ServiceRequest::create($d + ['company_id' => $u->company_id, 'requested_by' => $u->id, 'status' => 'new']);

        $staff = User::whereHas('role', fn ($r) => $r->whereIn('name', ['superadmin', 'superadmin_staff']))->pluck('id')->all();
        UserNotifier::record($staff, null, 'service_request', 'New service request', ($u->company?->name ?? 'A company') . ' asked for ' . $d['item_name'], ['action' => '/superadmin/service-requests', 'service_request_id' => $req->id]);

        return response()->json(['message' => 'Request sent. Our team will contact you shortly.'], 201);
    }

    // ─── GET /superadmin/service-requests ──────────────────────────────────────────────────────────────────────────────────────────────────────
    public function index(Request $request): JsonResponse
    {
        $q = ServiceRequest::with(['company:id,name,phone', 'requester:id,name,email', 'assignee:id,name'])
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->when($request->search, fn ($q, $s) => $q->where(fn ($w) => $w->where('item_name', 'like', "%$s%")->orWhere('phone', 'like', "%$s%")->orWhereHas('company', fn ($c) => $c->where('name', 'like', "%$s%"))))
            ->latest();
        $counts = ServiceRequest::selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');

        return response()->json([
            'requests' => $q->paginate(20),
            'counts'   => collect(ServiceRequest::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)]),
            'staff'    => User::whereHas('role', fn ($r) => $r->whereIn('name', ['superadmin', 'superadmin_staff']))->get(['id', 'name']),
        ]);
    }

    // ─── PUT /superadmin/service-requests/{id} ─────────────────────────────────────────────────────────────────────────────────────────────────
    public function update(Request $request, int $id): JsonResponse
    {
        $req = ServiceRequest::findOrFail($id);
        $d = $request->validate([
            'status'      => ['sometimes', Rule::in(ServiceRequest::STATUSES)],
            'assigned_to' => ['sometimes', 'nullable', 'exists:users,id'],
            'notes'       => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);
        if (($d['status'] ?? null) === 'contacted' && !$req->last_contacted_at) { $d['last_contacted_at'] = now(); }
        $req->update($d);
        return response()->json(['request' => $req->fresh(['company:id,name,phone', 'requester:id,name,email', 'assignee:id,name'])]);
    }

    // ─── DELETE /superadmin/service-requests/{id} ──────────────────────────────────────────────────────────────────────────────────────────────
    public function destroy(int $id): JsonResponse
    {
        ServiceRequest::findOrFail($id)->delete();
        return response()->json(['message' => 'Deleted.']);
    }
}
