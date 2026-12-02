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
