<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Modules\Lead\Exceptions\LeadHandoverException;
use App\Modules\Lead\Models\LeadRole;
use App\Modules\Lead\Services\LeadRoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Lead Details → Staff & roles: owner, follow-up staff, closer and payment receiver — each can have several people. Changing needs leads.manage; every change needs a reason on removal/reassign. */
class LeadRolesController extends Controller
{
    public function __construct(private LeadRoleService $roles) {}

    private function cid(): int { return (int) auth()->user()->company_id; }
    private function lead(int $id): Lead { return Lead::where('company_id', $this->cid())->findOrFail($id); }
    private function role(int $id): LeadRole { return LeadRole::where('company_id', $this->cid())->findOrFail($id); }

    private function shape(LeadRole $r): array
    {
        return ['id' => $r->id, 'role' => $r->role, 'user_id' => $r->user_id, 'name' => \App\Models\User::whereKey($r->user_id)->value('name'), 'is_primary' => $r->is_primary, 'since' => $r->created_at?->toIso8601String(), 'reason' => $r->reason];
    }

    public function index(int $lead): JsonResponse
    {
        $l = $this->lead($lead);
        $out = [];
        foreach (LeadRole::ROLES as $role) { $out[$role] = $this->roles->holders($l, $role)->map(fn ($r) => $this->shape($r))->values(); }
        $past = LeadRole::where('lead_id', $l->id)->whereNotNull('ended_at')->orderByDesc('ended_at')->limit(50)->get()->map(fn ($r) => $this->shape($r) + ['ended_at' => $r->ended_at?->toIso8601String()]);
        return response()->json(['roles' => $out, 'past' => $past]);
    }

    public function store(Request $request, int $lead): JsonResponse
    {
        $d = $request->validate(['role' => ['required', 'in:' . implode(',', LeadRole::ROLES)], 'user_id' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:255']]);
        try { $r = $this->roles->add($this->lead($lead), $d['role'], (int) $d['user_id'], auth()->id(), $d['reason'] ?? null); }
        catch (LeadHandoverException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return response()->json(['role' => $this->shape($r)], 201);
    }

    public function reassign(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['user_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:255']]);
        try { $r = $this->roles->reassign($this->role($id), (int) $d['user_id'], (int) auth()->id(), $d['reason']); }
        catch (LeadHandoverException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return response()->json(['role' => $this->shape($r)]);
    }

    public function primary(int $id): JsonResponse
    {
        try { $r = $this->roles->makePrimary($this->role($id), (int) auth()->id()); }
        catch (LeadHandoverException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return response()->json(['role' => $this->shape($r)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        try { $this->roles->remove($this->role($id), (int) auth()->id(), $d['reason']); }
        catch (LeadHandoverException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return response()->json(['ok' => true]);
    }
}
