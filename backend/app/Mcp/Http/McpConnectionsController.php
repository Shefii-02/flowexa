<?php

namespace App\Mcp\Http;

use App\Http\Controllers\Controller;
use App\Mcp\McpActivity;
use App\Mcp\OAuth\McpOAuthService;
use App\Mcp\TeamzoServer;
use App\Mcp\TeamzoTool;
use App\Models\Company;
use App\Models\McpOAuthGrant;
use App\Models\McpToolCall;
use App\Models\McpToolSetting;
use App\Models\User;
use App\Support\AccessGate;
use App\Support\Entitlements;
use App\Support\Modules;
use App\Support\SecurityPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The portal's "AI connections" page (/api/v1/mcp-connections/*, plan module `ai_connector` via module.gate): the company on/off switch,
 * per-feature (tool) switches, the user's own and the company's connections with revoke, and the activity log with filters, detail and CSV.
 *
 * "Admin" here = owner/superadmin, or settings.manage AND company-wide (AccessGate::companyWide). Admin-only routes carry the
 * `permission:settings.manage` + `company.wide` middleware; isAdmin() is the same rule for "admin sees all, everyone else sees their own".
 */
class McpConnectionsController extends Controller
{
    private const KINDS = ['tool_call', 'connected', 'revoked', 'settings_changed'];
    private const EXPORT_CAP = 10000;

    public function __construct(private readonly McpOAuthService $oauth) {}

    // ── company switch ──────────────────────────────────────────────────────

    /** GET /mcp-connections/settings */
    public function settings(): JsonResponse
    {
        return response()->json($this->settingsPayload(auth()->user()));
    }

    /** PUT /mcp-connections/settings {enabled} — admin. Turning it off keeps every connection: mcp.auth refuses calls while it is off. */
    public function updateSettings(Request $r): JsonResponse
    {
        $data = $r->validate(['enabled' => ['required', 'boolean']]);
        $u = auth()->user();
        $enabled = (bool) $data['enabled'];

        if ((bool) Company::whereKey($u->company_id)->value('ai_connectors_enabled') !== $enabled) {
            Company::whereKey($u->company_id)->update(['ai_connectors_enabled' => $enabled]);
            McpActivity::record('settings_changed', [
                'user_id' => $u->id, 'company_id' => $u->company_id, 'arguments' => ['ai_connectors_enabled' => $enabled],
                'result_summary' => $enabled ? 'AI connections switched on for the company' : 'AI connections switched off for the company',
            ]);
        }

        return response()->json($this->settingsPayload($u));
    }

    // ── feature switches ────────────────────────────────────────────────────

    /** GET /mcp-connections/tools — every switchable tool grouped by module, with the company's switch for each. Anyone may read it. */
    public function tools(): JsonResponse
    {
        $u = auth()->user();
        $company = $u->company;
        McpToolSetting::forgetCache();

        $groups = [];
        foreach ($this->catalogue() as $tool) {
            $key = $tool->moduleKey() ?? 'general';
            $groups[$key] ??= [
                'module'       => $key,
                'module_label' => $tool->moduleKey() ? (Modules::get($key)['label'] ?? $key) : 'General',
                'in_plan'      => $tool->moduleKey() === null || Entitlements::has($company, $key),
                'tools'        => [],
            ];
            $groups[$key]['tools'][] = [
                'name' => $tool->name(), 'label' => method_exists($tool, 'label') ? $tool->label() : null, 'description' => $tool->description(), 'scope' => $tool->scope(),
                'enabled' => McpToolSetting::isEnabled((int) $u->company_id, $tool->name()),
            ];
        }

        return response()->json(array_values($groups));
    }

    /** PUT /mcp-connections/tools {changes:[{tool, enabled}]} — admin. Only real changes are saved; one settings_changed row lists them. */
    public function updateTools(Request $r): JsonResponse
    {
        $names = array_map(fn ($t) => $t->name(), $this->catalogue());
        $data = $r->validate([
            'changes'           => ['required', 'array', 'min:1', 'max:200'],
            'changes.*.tool'    => ['required', 'string', Rule::in($names)],
            'changes.*.enabled' => ['required', 'boolean'],
        ]);
        $u = auth()->user();
        $cid = (int) $u->company_id;

        $wanted = [];   // last entry per tool wins, in the order first seen
        foreach ($data['changes'] as $c) { $wanted[$c['tool']] = (bool) $c['enabled']; }

        McpToolSetting::forgetCache();
        $changed = [];
        foreach ($wanted as $tool => $enabled) {
            if (McpToolSetting::isEnabled($cid, $tool) !== $enabled) { $changed[] = ['tool' => $tool, 'enabled' => $enabled]; }
        }

        if ($changed) {
            DB::transaction(function () use ($changed, $cid, $u) {
                foreach ($changed as $c) {
                    // through the model, so the saved event clears McpToolSetting's static cache
                    McpToolSetting::updateOrCreate(['company_id' => $cid, 'tool' => $c['tool']], ['enabled' => $c['enabled'], 'updated_by' => $u->id]);
                }
            });
            McpToolSetting::forgetCache();
            $on = array_column(array_filter($changed, fn ($c) => $c['enabled']), 'tool');
            $off = array_column(array_filter($changed, fn ($c) => !$c['enabled']), 'tool');
            McpActivity::record('settings_changed', [
                'user_id' => $u->id, 'company_id' => $cid, 'arguments' => ['tools' => $changed],
                'result_summary' => mb_substr(trim(($on ? 'Switched on: ' . implode(', ', $on) . '. ' : '') . ($off ? 'Switched off: ' . implode(', ', $off) . '.' : '')), 0, 500),
            ]);
        }

        return response()->json(['message' => $changed ? 'Saved.' : 'Nothing changed.', 'changed' => $changed]);
    }

    // ── connections ─────────────────────────────────────────────────────────

    /** GET /mcp-connections/mine — the signed-in user's active connections. */
    public function mine(): JsonResponse
    {
        $u = auth()->user();
        $grants = McpOAuthGrant::where('company_id', $u->company_id)->where('user_id', $u->id)->whereNull('revoked_at')
            ->orderByDesc('created_at')->orderByDesc('id')->get();

        return response()->json($grants->map(fn (McpOAuthGrant $g) => $this->grantRow($g))->values());
    }

    /** POST /mcp-connections/keys {name, scopes[], expires_in_days?} — create an API key for the signed-in user. The plain key is returned once. */
    public function createKey(Request $r): JsonResponse
    {
        $data = $r->validate([
            'name'            => ['required', 'string', 'max:100'],
            'scopes'          => ['nullable', 'array'],
            'scopes.*'        => ['string', Rule::in(McpOAuthService::SCOPES)],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:730'],
        ]);
        $u = auth()->user();
        if (! $u->canUseChannel('ai')) {
            return response()->json(['message' => 'AI app access is disabled for your account.', 'error_code' => 'ai_access_disabled'], 403);
        }
        $active = McpOAuthGrant::where('company_id', $u->company_id)->where('user_id', $u->id)->whereNull('revoked_at')
            ->where('client_id', 'like', McpOAuthGrant::KEY_CLIENT_PREFIX . '%')->count();
        if ($active >= 10) {
            return response()->json(['message' => 'You already have 10 API keys. Revoke one first.'], 422);
        }

        [$grant, $plain] = $this->oauth->createApiKey(
            $u, trim($data['name']), (array) ($data['scopes'] ?? []),
            isset($data['expires_in_days']) ? now()->addDays((int) $data['expires_in_days']) : null,
        );

        return response()->json(['key' => $plain, 'connection' => $this->grantRow($grant)], 201);
    }

    /** GET /mcp-connections/mine/{id}/key — the plain API key, to its owner only (an admin cannot read someone else's). */
    public function showKey(int $id): JsonResponse
    {
        $u = auth()->user();
        $g = McpOAuthGrant::where('company_id', $u->company_id)->where('user_id', $u->id)->whereNull('revoked_at')
            ->where('client_id', 'like', McpOAuthGrant::KEY_CLIENT_PREFIX . '%')->whereNotNull('key_encrypted')->findOrFail($id);

        try { $key = \Illuminate\Support\Facades\Crypt::decryptString($g->key_encrypted); }
        catch (\Illuminate\Contracts\Encryption\DecryptException) { abort(404); }

        return response()->json(['key' => $key]);
    }

    /** DELETE /mcp-connections/mine/{id} — revoke one of your own connections (no delete permission needed). */
    public function revokeMine(int $id): Response
    {
        $u = auth()->user();
        $g = McpOAuthGrant::where('company_id', $u->company_id)->where('user_id', $u->id)->whereNull('revoked_at')->findOrFail($id);
        $this->oauth->revokeGrant($g, 'Disconnected by the user in Teamzo.');

        return response()->noContent();
    }

    /** GET /mcp-connections — admin: every active connection in the company, with whose it is. */
    public function index(): JsonResponse
    {
        $u = auth()->user();
        $grants = McpOAuthGrant::where('company_id', $u->company_id)->whereNull('revoked_at')
            ->orderByDesc('created_at')->orderByDesc('id')->get();
        $names = User::whereIn('id', $grants->pluck('user_id')->unique())->pluck('name', 'id');

        return response()->json($grants->map(fn (McpOAuthGrant $g) => $this->grantRow($g) + [
            'user' => isset($names[$g->user_id]) ? ['id' => (int) $g->user_id, 'name' => $names[$g->user_id]] : null,
        ])->values());
    }

    /** DELETE /mcp-connections/{id} — admin: revoke anyone's connection in the company. */
    public function revoke(int $id): Response
    {
        $u = auth()->user();
        $g = McpOAuthGrant::where('company_id', $u->company_id)->whereNull('revoked_at')->findOrFail($id);
        $this->oauth->revokeGrant($g, 'Disconnected by ' . ($g->user_id === $u->id ? 'the user' : ($u->name ?: 'an admin')) . ' in Teamzo.');

        return response()->noContent();
    }

    // ── activity log ────────────────────────────────────────────────────────

    /** GET /mcp-connections/activity — admins see the whole company, everyone else only their own rows. */
    public function activity(Request $r): JsonResponse
    {
        $f = $this->validateFilters($r);
        $perPage = max(1, min(100, (int) ($f['per_page'] ?? 25)));
        $page = $this->activityQuery($f)->paginate($perPage);

        return response()->json([
            'data' => array_map(fn (McpToolCall $c) => $this->activityRow($c), $page->items()),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            // flat copies: the shape the portal's other paginated lists use (LeadCollection)
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]);
    }

    /** GET /mcp-connections/activity/{id} — one row plus its (already redacted) arguments. Someone else's row is 404 for a non-admin. */
    public function activityDetail(int $id): JsonResponse
    {
        $c = $this->activityQuery([])->where('mcp_tool_calls.id', $id)->firstOrFail();

        return response()->json($this->activityRow($c) + ['arguments' => $c->arguments]);
    }

    /** GET /mcp-connections/activity/export — admin: CSV of the same filter, newest first, at most 10,000 rows. */
    public function exportActivity(Request $r): StreamedResponse
    {
        $f = $this->validateFilters($r);
        $query = $this->activityQuery($f)->limit(self::EXPORT_CAP);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['time', 'user', 'app', 'kind', 'module', 'tool', 'ok', 'result_summary', 'error', 'duration_ms'], ',', '"', '');
            foreach ($query->cursor() as $c) {
                fputcsv($out, array_map(fn ($v) => $this->csvCell($v), [
                    $c->created_at?->format('Y-m-d H:i:s'), $c->user_name, $c->client_name, $c->kind, $c->module, $c->tool,
                    $c->ok ? 'yes' : 'no', $c->result_summary, $c->error, $c->duration_ms,
                ]), ',', '"', '');
            }
            fclose($out);
        }, 'ai-activity-' . now()->format('Ymd') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ── internals ───────────────────────────────────────────────────────────

    /** Owner / superadmin, or settings.manage AND company-wide. Same rule as the admin routes' middleware. */
    private function isAdmin(User $u): bool
    {
        return AccessGate::permission($u, ['settings.manage']) === null && AccessGate::companyWide($u) === null;
    }

    private function settingsPayload(User $u): array
    {
        return [
            'enabled'             => (bool) Company::whereKey($u->company_id)->value('ai_connectors_enabled'),
            'mcp_url'             => rtrim((string) config('app.url'), '/') . '/mcp',
            'ip_allowlist_active' => !empty(SecurityPolicy::forCompany($u->company_id)['ip_allowlist']),
            'can_manage'          => $this->isAdmin($u),
        ];
    }

    /** @return array<int, TeamzoTool> every tool the company can switch (whoami and other always-on tools excluded) */
    private function catalogue(): array
    {
        $out = [];
        foreach (TeamzoServer::toolClasses() as $class) {
            $tool = app($class);
            if ($tool instanceof TeamzoTool && !$tool->alwaysOn() && $tool->name() !== 'whoami') { $out[] = $tool; }
        }
        foreach (\App\Mcp\Registry\Feature::all() as $f) { $out[] = $f; }   // resource features: one switch per operation / action

        return $out;
    }

    private function grantRow(McpOAuthGrant $g): array
    {
        return [
            'id' => $g->id, 'client_name' => $g->client_name, 'type' => $g->isApiKey() ? 'api_key' : 'oauth', 'can_copy' => $g->isApiKey() && $g->key_encrypted !== null,
            'expires_at' => $g->access_expires_at && $g->isApiKey() ? $g->access_expires_at->toIso8601String() : null, 'scopes' => array_values((array) $g->scopes),
            'created_at' => $g->created_at?->toIso8601String(), 'last_used_at' => $g->last_used_at?->toIso8601String(),
        ];
    }

    private function validateFilters(Request $r): array
    {
        return $r->validate([
            'user_id'  => ['nullable', 'integer'],
            'client'   => ['nullable', 'string', 'max:150'],
            'module'   => ['nullable', 'string', 'max:40'],
            'tool'     => ['nullable', 'string', 'max:80'],
            'kind'     => ['nullable', Rule::in(self::KINDS)],
            'ok'       => ['nullable', Rule::in(['true', 'false', '1', '0', 1, 0, true, false])],
            'from'     => ['nullable', 'date'],
            'to'       => ['nullable', 'date'],
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);
    }

    /** The company's log rows (only the caller's own unless admin), with the user's name, filtered and newest first. */
    private function activityQuery(array $f): Builder
    {
        $u = auth()->user();
        $admin = $this->isAdmin($u);
        $q = McpToolCall::query()
            ->leftJoin('users as u', fn ($j) => $j->on('u.id', '=', 'mcp_tool_calls.user_id')->whereNull('u.deleted_at'))
            ->select('mcp_tool_calls.*', 'u.name as user_name', 'u.id as user_ref')
            ->where('mcp_tool_calls.company_id', $u->company_id);

        if (!$admin) { $q->where('mcp_tool_calls.user_id', $u->id); }
        elseif (!empty($f['user_id'])) { $q->where('mcp_tool_calls.user_id', (int) $f['user_id']); }   // ignored for non-admins

        if (!empty($f['client'])) { $q->where('mcp_tool_calls.client_name', $f['client']); }
        if (!empty($f['module'])) { $q->where('mcp_tool_calls.module', $f['module']); }
        if (!empty($f['tool'])) { $q->where('mcp_tool_calls.tool', $f['tool']); }
        if (!empty($f['kind'])) { $q->where('mcp_tool_calls.kind', $f['kind']); }
        if (isset($f['ok']) && $f['ok'] !== '') { $q->where('mcp_tool_calls.ok', filter_var($f['ok'], FILTER_VALIDATE_BOOLEAN)); }
        if (!empty($f['from'])) { $q->where('mcp_tool_calls.created_at', '>=', \Illuminate\Support\Carbon::parse($f['from'])->startOfDay()); }
        if (!empty($f['to'])) { $q->where('mcp_tool_calls.created_at', '<=', \Illuminate\Support\Carbon::parse($f['to'])->endOfDay()); }

        return $q->orderByDesc('mcp_tool_calls.created_at')->orderByDesc('mcp_tool_calls.id');
    }

    private function activityRow(McpToolCall $c): array
    {
        return [
            'id' => $c->id, 'kind' => $c->kind, 'created_at' => $c->created_at?->toIso8601String(),
            'user' => $c->user_ref ? ['id' => (int) $c->user_ref, 'name' => $c->user_name] : null,
            'client_name' => $c->client_name, 'module' => $c->module, 'tool' => $c->tool, 'ok' => (bool) $c->ok,
            'error' => $c->error, 'result_summary' => $c->result_summary, 'duration_ms' => $c->duration_ms === null ? null : (int) $c->duration_ms,
        ];
    }

    /** Text that a spreadsheet would run as a formula (= + - @, or a leading tab / carriage return) is prefixed with a single quote. */
    private function csvCell(mixed $v): mixed
    {
        return is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $v : $v;
    }
}
