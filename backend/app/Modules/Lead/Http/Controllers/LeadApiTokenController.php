<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\LeadApiToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Manage the company's Lead API tokens (Leads → API Integration). Needs leads.manage. The token itself is returned once, on creation. */
class LeadApiTokenController extends Controller
{
    private function cid(): int { return (int) auth()->user()->company_id; }

    private function shape(LeadApiToken $t): array
    {
        return ['id' => $t->id, 'name' => $t->name, 'prefix' => $t->token_prefix, 'scopes' => $t->scopes, 'default_source' => $t->default_source, 'default_category' => $t->default_category,
            'default_priority' => $t->default_priority, 'default_country_code' => $t->default_country_code, 'default_assign_to' => $t->default_assign_to, 'is_active' => $t->is_active,
            'expires_at' => $t->expires_at?->toIso8601String(), 'last_used_at' => $t->last_used_at?->toIso8601String(), 'usage_count' => (int) $t->usage_count, 'created_at' => $t->created_at?->toIso8601String()];
    }

    private function rules(bool $create): array
    {
        $cid = $this->cid();

        return [
            'name' => [$create ? 'required' : 'sometimes', 'string', 'max:80'],
            'scopes' => [$create ? 'required' : 'sometimes', 'array', 'min:1'], 'scopes.*' => ['in:' . implode(',', LeadApiToken::SCOPES)],
            'default_source' => ['nullable', 'string', 'max:30'], 'default_category' => ['nullable', 'string', 'max:100'], 'default_priority' => ['nullable', 'string', 'max:10'],
            'default_country_code' => ['nullable', 'regex:/^\d{1,4}$/'],
            'default_assign_to' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('users', 'id')->where('company_id', $cid)],
            'expires_at' => ['nullable', 'date', 'after:now'], 'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => LeadApiToken::where('company_id', $this->cid())->orderByDesc('id')->get()->map(fn ($t) => $this->shape($t))->values()]);
    }

    /**
     * GET /leads/api-tokens/leads — the leads that arrived through the API, newest first.
     * Filters: from / to (date received), assigned = assigned | unassigned | <staff id>, stage, token_id, search, page / per_page.
     */
    public function leads(Request $request): JsonResponse
    {
        $cid = $this->cid();
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'stage' => ['nullable', 'string', 'max:40'], 'token_id' => ['nullable', 'integer'],
            'assigned' => ['nullable', 'string', 'max:20'], 'search' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        $base = fn () => DB::table('leads as l')->join('contacts as c', 'c.id', '=', 'l.contact_id')->leftJoin('users as u', 'u.id', '=', 'l.assigned_to')
            ->where('l.company_id', $cid)->whereNull('l.deleted_at')->where('l.origin_type', 'api_token')
            ->when($request->filled('from'), fn ($q) => $q->where('l.created_at', '>=', \Illuminate\Support\Carbon::parse($request->query('from'))->startOfDay()))
            ->when($request->filled('to'), fn ($q) => $q->where('l.created_at', '<=', \Illuminate\Support\Carbon::parse($request->query('to'))->endOfDay()))
            ->when($request->filled('stage'), fn ($q) => $q->where('l.stage', $request->query('stage')))
            ->when($request->filled('token_id'), fn ($q) => $q->where('l.origin_id', $request->integer('token_id')))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('c.name', 'like', '%' . $request->query('search') . '%')->orWhere('c.phone', 'like', '%' . $request->query('search') . '%')));

        $assigned = (string) $request->query('assigned', '');
        $list = $base()->when($assigned === 'unassigned', fn ($q) => $q->whereNull('l.assigned_to'))
            ->when($assigned === 'assigned', fn ($q) => $q->whereNotNull('l.assigned_to'))
            ->when(ctype_digit($assigned), fn ($q) => $q->where('l.assigned_to', (int) $assigned));

        $counts = $base()->selectRaw('count(*) total, sum(l.assigned_to is null) unassigned')->first();
        $page = $list->orderByDesc('l.id')->select('l.id', 'l.stage', 'l.priority', 'l.source', 'l.origin_id', 'l.origin_label', 'l.assigned_to', 'l.created_at', 'c.name', 'c.phone', 'u.name as staff')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'phone' => $r->phone, 'stage' => $r->stage, 'priority' => $r->priority, 'source' => $r->source,
                'token_id' => $r->origin_id, 'token' => $r->origin_label, 'assigned_to' => $r->assigned_to, 'staff' => $r->staff, 'created_at' => $r->created_at])->values(),
            'total' => $page->total(), 'last_page' => $page->lastPage(), 'page' => $page->currentPage(),
            'summary' => ['total' => (int) $counts->total, 'unassigned' => (int) $counts->unassigned, 'assigned' => (int) $counts->total - (int) $counts->unassigned],
            'stages' => \App\Modules\Lead\Services\LeadStageService::all($cid)->map(fn ($s) => ['key' => $s->key, 'label' => $s->label])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate($this->rules(true));
        [$plain, $hash, $prefix] = LeadApiToken::generate();
        $t = LeadApiToken::create($d + ['company_id' => $this->cid(), 'token_hash' => $hash, 'token_prefix' => $prefix, 'default_source' => $d['default_source'] ?? 'api', 'created_by' => auth()->id()]);

        // the only time the token is ever shown
        return response()->json(['message' => 'Token created. Copy it now — it will not be shown again.', 'token' => $plain, 'data' => $this->shape($t)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $t = LeadApiToken::where('company_id', $this->cid())->findOrFail($id);
        $t->update($request->validate($this->rules(false)));

        return response()->json(['message' => 'Token saved.', 'data' => $this->shape($t->fresh())]);
    }

    /** Replaces the token's secret (the old one stops working at once) and shows the new one once. */
    public function regenerate(int $id): JsonResponse
    {
        $t = LeadApiToken::where('company_id', $this->cid())->findOrFail($id);
        [$plain, $hash, $prefix] = LeadApiToken::generate();
        $t->update(['token_hash' => $hash, 'token_prefix' => $prefix]);

        return response()->json(['message' => 'New token created. The old one no longer works. Copy it now — it will not be shown again.', 'token' => $plain, 'data' => $this->shape($t->fresh())]);
    }

    public function destroy(int $id): JsonResponse
    {
        LeadApiToken::where('company_id', $this->cid())->findOrFail($id)->delete();

        return response()->json(['message' => 'Token revoked.']);
    }

    public function logs(int $id): JsonResponse
    {
        LeadApiToken::where('company_id', $this->cid())->findOrFail($id);

        return response()->json(['data' => DB::table('lead_api_logs')->where('lead_api_token_id', $id)->orderByDesc('id')->limit(50)->get(['method', 'path', 'status', 'ip', 'note', 'created_at'])]);
    }
}
