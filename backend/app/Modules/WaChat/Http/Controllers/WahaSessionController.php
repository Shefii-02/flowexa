<?php

namespace App\Modules\WaChat\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Contact;
use App\Models\MessageLog;
use App\Modules\WaChat\Models\WahaSession;
use App\Modules\WaChat\Models\WahaWebhook;
use App\Modules\WaChat\Services\AutomationEngine;
use App\Modules\WaChat\Services\Agent\AgentInbound;
use App\Modules\WaChat\Services\Agent\ConversationalAgentService;
use App\Modules\WaChat\Services\Rag\RagOrchestrator;
use App\Modules\WaChat\Services\WaChatTokenService;
use App\Modules\WaChat\Services\WaChatLeadAttributionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WahaSessionController extends Controller
{
    /** GET /waha/token — live status of this company's gateway key. */
    public function tokenStatus(WaChatTokenService $tokens): JsonResponse
    {
        $company = auth()->user()->company;
        abort_unless($company, 404, 'No company on this account.');

        return response()->json($tokens->status($company));
    }

    /** GET /waha/audit — this company's own slice of the gateway's audit trail. */
    public function auditLog(Request $request, WaChatTokenService $tokens): JsonResponse
    {
        $company = auth()->user()->company;
        abort_unless($company, 404, 'No company on this account.');

        $limit  = (int) $request->query('limit', 50);
        $offset = (int) $request->query('offset', 0);

        try {
            $result = $tokens->gatewayAudit(
                $company,
                $request->query('severity'),
                $limit > 0 ? $limit : 50,
                $offset > 0 ? $offset : 0,
            );
        } catch (\Throwable $e) {   // no gateway key yet / gateway unreachable: an empty trail with a note, not a server error
            Log::warning('WA Chat audit unavailable for company_id=' . $company->id . ': ' . $e->getMessage());
            return response()->json(['data' => ['data' => [], 'total' => 0, 'unreachable_sessions' => 1], 'message' => 'The WhatsApp gateway could not be reached, so the audit trail is empty for now.']);
        }

        return response()->json(['data' => $result]);
    }

    /** POST /waha/token/reconnect — mint a fresh gateway key for this company. */
    public function reconnectToken(WaChatTokenService $tokens): JsonResponse
    {

        $company = auth()->user()->company;
        abort_unless($company, 404, 'No company on this account.');
        Log::info('WA Chat token reconnect requested for company_id=' . auth()->user()->company_id);
        try {
            $tokens->provision($company);
        } catch (\Throwable $e) {
            Log::info('WA Chat token reconnect failed for company_id=' . auth()->user()->company_id . ': ' . $e->getMessage());

            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json([
            'message' => 'WhatsApp Chat reconnected.',
            'status'  => $tokens->status($company->refresh()),
            'wa_chat_token' => $company->wa_chat_token,
        ]);
    }

    // The wa-chat engine is the open-wa node gateway (see config services.open_wa).
    // config('services.open_wa.base_url') already ends in `/api`; the call sites
    // below add their own `/api/...`, so strip it back to the origin here.
    private function wahaBase(): string
    {
        return rtrim(preg_replace('#/api/?$#', '', (string) config('services.open_wa.base_url')), '/');
    }

    /** Per-company key — the gateway scopes every call to this company's sessions. */
    private function wahaHeaders(): array
    {
        return ['X-API-Key' => (string) (auth()->user()?->company?->wa_chat_token ?? '')];
    }

    /** ADMIN key — only for session create/delete, which a scoped key cannot do. */
    private function adminHeaders(): array
    {
        return ['X-API-Key' => (string) config('services.open_wa.admin_key')];
    }

    public function index(): JsonResponse
    {
        \App\Modules\WaChat\Services\WaSessionReconciler::reconcileCompany(auth()->user()->company);   // sessions deleted at the gateway drop out
        $allowed = auth()->user()->allowedAccountIds('wa_session');

        $sessions = WahaSession::where('company_id', auth()->user()->company_id)
            ->when($allowed !== null, fn($q) => $q->whereIn('id', $allowed))
            ->orderBy('created_at', 'desc')->get();
        return response()->json(['data' => $sessions]);
    }

    /**
     * GET /waha/sessions/health — live connected/disconnected status for every
     * session of the company, pulled straight from the open-wa gateway. Lean
     * (short timeout, no DB writes) so it can be polled from the dashboard
     * header. Degrades to an empty list if the gateway is unreachable.
     */
    /**
     * How many WhatsApp sessions this company may create on its plan, how many it has used, and
     * how many are left (max/remaining = null means unlimited). Same count PlanLimitMiddleware
     * enforces on create, so the number shown always matches what the server will allow.
     */
    public function limits(): JsonResponse
    {
        $user    = auth()->user();
        $company = $user->company;
        $plan    = $company?->plan;
        $used    = \DB::table('openwa_sessions')->where('company_id', $company?->id)->count();
        $max     = $user->isSuperAdmin() ? null : $plan?->max_wa_sessions;

        return response()->json([
            'used'      => $used,
            'max'       => $max,
            'remaining' => $max === null ? null : max($max - $used, 0),
            'plan'      => $plan?->name,
        ]);
    }

    public function health(): JsonResponse
    {
        $company = auth()->user()->company;
        $apiKey  = (string) ($company?->wa_chat_token ?? '');
        $base    = rtrim((string) config('services.open_wa.base_url'), '/');

        $rows = [];
        try {
            $res = Http::withHeaders(['X-API-Key' => $apiKey])
                ->timeout(8)->connectTimeout(4)
                ->get("{$base}/sessions");
            if ($res->successful()) {
                $rows = $res->json('data', $res->json() ?? []);
            }
        } catch (\Throwable) {
            $rows = [];
        }

        $connectedStates = ['ready', 'connected', 'working', 'authenticated'];

        $sessions = collect(is_array($rows) ? $rows : [])
            ->map(function ($s) use ($connectedStates) {
                $id = $s['id'] ?? $s['name'] ?? $s['sessionId'] ?? null;
                if (!filled($id)) return null;

                return [
                    'id'        => $id,
                    'name'      => $s['displayName'] ?? $s['name'] ?? $id,
                    'phone'     => $s['phone'] ?? ($s['me']['id'] ?? null),
                    'status'    => $s['status'] ?? 'unknown',
                    'connected' => in_array(strtolower((string) ($s['status'] ?? '')), $connectedStates, true),
                ];
            })
            ->filter()
            ->values();

        return response()->json([
            'data'    => $sessions,
            'summary' => [
                'total'        => $sessions->count(),
                'connected'    => $sessions->where('connected', true)->count(),
                'disconnected' => $sessions->where('connected', false)->count(),
                'reachable'    => !empty($rows) || $sessions->isNotEmpty(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = auth()->user()->company_id;
        $company   = auth()->user()->company;

        $count = WahaSession::where('company_id', $companyId)->count();
        if ($count >= ($company->waha_max_sessions ?? 1)) {
            return response()->json(['message' => 'Session limit reached. Upgrade your plan to add more sessions.'], 422);
        }

        // session_name is generated from the gateway id — the client only labels it.
        // `config`/`proxyUrl`/`proxyType` mirror the gateway's own create-session shape
        // (see https://docs.open-wa.org/api-reference/session-controller-create) — all
        // optional, and passed straight through rather than persisted, since the gateway is
        // the source of truth for a session's live engine settings, not this row.
        $data = $request->validate([
            'display_name'   => 'nullable|string|max:150',
            'requested_name' => 'nullable|string|max:100',
            'engine'        => 'nullable|string|max:30',
            'webhook_url'   => 'nullable|url|max:500',
            'config'                          => 'nullable|array',
            'config.autoRejectCalls'          => 'nullable|boolean',
            'config.maxReconnectAttempts'     => 'nullable|integer|min:0|max:50',
            'config.reconnectBaseDelay'       => 'nullable|integer|min:0',
            'proxyUrl'   => 'nullable|string|max:500',
            'proxyType'  => 'nullable|string|in:http,https,socks4,socks5',
        ]);

        // Create the session on the gateway with the ADMIN key (a company's own
        // scoped key is not allowed to create sessions), then bind the new
        // session id into this company's key allowlist.
        $res = Http::withHeaders($this->adminHeaders())
            ->post("{$this->wahaBase()}/api/sessions", array_filter([
                'name' => 'co' . $companyId . '-' . \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(10)),
                'config' => $data['config'] ?? null,
                'proxyUrl' => $data['proxyUrl'] ?? null,
                'proxyType' => $data['proxyType'] ?? null,
            ], fn($v) => !is_null($v)));

        if (! $res->successful()) {
            return response()->json([
                'message' => 'Gateway refused to create the session (HTTP ' . $res->status() . ').',
            ], 502);
        }

        // An empty id here would collide with any other company's same failure on
        // waha_sessions' unique `session_name` column, surfacing as an opaque DB
        // error instead of this actionable one — mirrors the guard in
        // WaChatTokenService::provision() for the same gateway-response class.
        $gatewaySessionId = (string) $res->json('id');
        if ($gatewaySessionId === '') {
            return response()->json([
                'message' => 'Gateway created the session but returned no id.',
            ], 502);
        }

        // waha_sessions.session_name holds the gateway session **id** (UUID) —
        // that is what allowedSessions matches and what the /{id} routes take.
        // `config`/`proxyUrl`/`proxyType` were only ever meant for the gateway call above —
        // WahaSession has no matching columns, so they're deliberately left out here.
        $session = WahaSession::create([
            'display_name'       => $data['display_name'] ?? null,
            'requested_name'     => $data['requested_name'] ?? null,
            // engine is NOT NULL DEFAULT 'WEBJS' in the schema; an explicit null here
            // would override that default at insert time rather than falling back to it.
            'engine'             => $data['engine'] ?? 'WEBJS',
            'webhook_url'        => $data['webhook_url'] ?? null,
            'company_id'         => $companyId,
            'session_name'       => $gatewaySessionId,
            'gateway_created_at' => now(),
        ]);

        app(WaChatTokenService::class)->syncSessions($company);
        $this->ensureAiWebhookRegistered($session);

        return response()->json(['message' => 'Session created.', 'data' => $session], 201);
    }

    /** Subscribe the gateway to push every event back here — see {@see WahaWebhookRegistrar} (idempotent, repairs http:// hooks). */
    private function ensureAiWebhookRegistered(WahaSession $session): void
    {
        app(\App\Modules\WaChat\Services\WahaWebhookRegistrar::class)->ensure($session);
    }

    public function show(int $id): JsonResponse
    {
        $session = WahaSession::where('company_id', auth()->user()->company_id)->findOrFail($id);
        return response()->json(['data' => $session]);
    }

    public function start(int $id): JsonResponse
    {
        $session = WahaSession::where('company_id', auth()->user()->company_id)->findOrFail($id);
        $session->update(['status' => 'starting']);
        Http::withHeaders($this->wahaHeaders())->post("{$this->wahaBase()}/api/sessions/{$session->session_name}/start");
        // Backfills the webhook subscription for sessions created before it was registered at
        // store() time — see ensureAiWebhookRegistered().
        $this->ensureAiWebhookRegistered($session);
        return response()->json(['message' => 'Session starting.']);
    }

    public function stop(int $id): JsonResponse
    {
        $session = WahaSession::where('company_id', auth()->user()->company_id)->findOrFail($id);
        $session->update(['status' => 'stopped']);
        Http::withHeaders($this->wahaHeaders())->post("{$this->wahaBase()}/api/sessions/{$session->session_name}/stop");
        return response()->json(['message' => 'Session stopped.']);
    }

    public function logout(int $id): JsonResponse
    {
        $session = WahaSession::where('company_id', auth()->user()->company_id)->findOrFail($id);
        $session->update(['status' => 'stopped', 'phone' => null]);
        Http::withHeaders($this->wahaHeaders())->post("{$this->wahaBase()}/api/sessions/{$session->session_name}/logout");
        return response()->json(['message' => 'Session logged out.']);
    }

    public function qr(int $id): JsonResponse
    {
        $session = WahaSession::where('company_id', auth()->user()->company_id)->findOrFail($id);
        $res = Http::withHeaders($this->wahaHeaders())
            ->get("{$this->wahaBase()}/api/sessions/{$session->session_name}/auth/qr");
        return response()->json($res->json());
    }

    /**
     * POST /waha/sessions/{id}/pairing-code — an 8-char code to link via phone number,
     * as an alternative to scanning the QR (see qr() above). Same scoped-key shape as
     * start/stop/logout/qr; the gateway ties the code to whichever session name we pass.
     */
    public function pairingCode(Request $request, int $id): JsonResponse
    {
        $session = WahaSession::where('company_id', auth()->user()->company_id)->findOrFail($id);
        $data = $request->validate(['phoneNumber' => 'required|string|max:20']);

        $res = Http::withHeaders($this->wahaHeaders())
            ->post("{$this->wahaBase()}/api/sessions/{$session->session_name}/pairing-code", $data);

        if (! $res->successful()) {
            return response()->json([
                'message' => 'Gateway could not issue a pairing code (HTTP ' . $res->status() . ').',
            ], 502);
        }

        return response()->json($res->json());
    }

    /**
     * POST /waha/sessions/{id}/force-kill — SIGKILLs a wedged engine and tears the session
     * down on the gateway side, for a session that's stuck and won't respond to a normal
     * stop. Mirrors stop()'s local bookkeeping (status + phone reset), since a force-killed
     * session is no longer authenticated either.
     */
    public function forceKill(int $id): JsonResponse
    {
        $session = WahaSession::where('company_id', auth()->user()->company_id)->findOrFail($id);
        $session->update(['status' => 'stopped', 'phone' => null]);
        Http::withHeaders($this->wahaHeaders())
            ->post("{$this->wahaBase()}/api/sessions/{$session->session_name}/force-kill");
        return response()->json(['message' => 'Session force-killed.']);
    }

    /**
     * DELETE /waha/sessions/{id}[?force=1]
     *
     * The session is removed on the chat gateway (ADMIN key) AND here. The gateway's answer is checked: Laravel's HTTP client does not
     * throw on 401 / 403 / 5xx, so a refused delete used to look like success — the gateway kept the session, this row was dropped, and
     * the next sessions listing re-imported it from the gateway ("deleted but still in the database"). Now:
     *   · 2xx, or 404 (already gone)  → delete here too
     *   · anything else → one retry after force-killing a wedged engine; if it still refuses, nothing is deleted here and the caller is told
     *     why (502). `force=1` removes only the local record anyway, and says the gateway still has the session.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $user    = auth()->user();
        $session = WahaSession::where('company_id', $user->company_id)->findOrFail($id);
        $url     = "{$this->wahaBase()}/api/sessions/{$session->session_name}";

        $status = null; $detail = null;
        try {
            $res = Http::withHeaders($this->adminHeaders())->timeout(10)->delete($url);
            $status = $res->status();
            if (!($res->successful() || $status === 404)) {
                // a wedged engine can refuse a normal delete — kill it, then try once more
                Http::withHeaders($this->adminHeaders())->timeout(10)->post("{$url}/force-kill");
                $res = Http::withHeaders($this->adminHeaders())->timeout(10)->delete($url);
                $status = $res->status();
            }
            $detail = $res->successful() || $status === 404 ? null : mb_substr((string) $res->body(), 0, 300);
        } catch (\Throwable $e) {
            $status = 0; $detail = $e->getMessage();
        }
        $goneOnGateway = $status !== null && (($status >= 200 && $status < 300) || $status === 404);

        if (!$goneOnGateway) {
            Log::error("WA Chat gateway delete refused for session {$session->session_name}: HTTP {$status} {$detail}");
            if (!$request->boolean('force')) {
                return response()->json([
                    'message'        => 'The chat gateway did not delete this session' . ($status ? " (HTTP {$status})" : ' (it could not be reached)') . ', so it was kept here. Try again, or remove only the local record.',
                    'error_code'     => 'gateway_delete_failed',
                    'gateway_status' => $status,
                    'can_force'      => true,
                ], 502);
            }
        }

        // the session's webhook subscriptions go with it (the FK only nulls session_id, leaving orphan rows)
        WahaWebhook::where('session_id', $session->id)->delete();
        $session->delete();
        app(WaChatTokenService::class)->syncSessions($user->company);

        return response()->json([
            'message'         => $goneOnGateway ? 'Session deleted.' : 'Local record removed — the gateway still has this session.',
            'gateway_deleted' => $goneOnGateway,
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $session = WahaSession::where('company_id', auth()->user()->company_id)->findOrFail($id);
        $data = $request->validate([
            'display_name' => 'nullable|string|max:150',
            'phone'        => 'nullable|string|max:30',
            'webhook_url'  => 'nullable|url|max:500',
        ]);
        $session->update(array_filter($data, fn($v) => !is_null($v)));
        return response()->json(['message' => 'Session updated.', 'data' => $session]);
    }

    public function groups(Request $request): JsonResponse
    {
        $sessionId = $request->query('session_id', $request->query('session', 'default'));
        $wahaBase  = $this->wahaBase();
        $wahaKey   = $this->wahaHeaders()['X-API-Key'];

        try {
            $res = Http::withHeaders(['X-API-Key' => $wahaKey])
                ->timeout(15)
                ->get("{$wahaBase}/api/groups", ['session' => $sessionId]);

            if ($res->successful()) {
                return response()->json(['data' => $res->json()]);
            }
            return response()->json(['data' => [], 'error' => 'WAHA returned ' . $res->status()], 200);
        } catch (\Exception $e) {
            return response()->json(['data' => [], 'error' => $e->getMessage()], 200);
        }
    }

    public function groupParticipants(Request $request): JsonResponse
    {
        $sid = $request->query('session_id', $request->query('session', 'default'));
        $gid = rawurlencode($request->query('group_id', ''));

        try {
            // WAHA has no GET .../participants endpoint; participants live in group detail
            $res = Http::withHeaders($this->wahaHeaders())
                ->timeout(15)
                ->get("{$this->wahaBase()}/api/sessions/{$sid}/groups/{$gid}");

            if ($res->successful()) {
                $data = $res->json();
                return response()->json(['participants' => $data['participants'] ?? []]);
            }
            return response()->json(['participants' => []], 200);
        } catch (\Exception $e) {
            return response()->json(['participants' => []], 200);
        }
    }

    // ── Group helper ──────────────────────────────────────────────────────────
    // WAHA uses /api/groups/{gid}/action?session={sid} (session as query param)
    private function wahaGroup(string $method, string $path, array $query = [], array $body = []): JsonResponse
    {
        try {
            $req = Http::withHeaders($this->wahaHeaders())->timeout(15);
            $url = $this->wahaBase() . $path;

            $res = match ($method) {
                'GET'    => $req->get($url, $query),
                'POST'   => empty($query) ? $req->post($url, $body) : $req->withQueryParameters($query)->post($url, $body),
                'PUT'    => empty($query) ? $req->put($url, $body)  : $req->withQueryParameters($query)->put($url, $body),
                'DELETE' => empty($query) ? $req->delete($url, $body) : $req->withQueryParameters($query)->delete($url, $body),
                default  => throw new \InvalidArgumentException("Unsupported method $method"),
            };

            return $res->successful()
                ? response()->json($res->json())
                : response()->json(['error' => 'WAHA error ' . $res->status(), 'body' => $res->json()], $res->status());
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    public function groupInfo(Request $request): JsonResponse
    {
        $sid = $request->query('session_id', 'default');
        $gid = $request->query('group_id', '');

        try {
            $res = Http::withHeaders($this->wahaHeaders())
                ->timeout(15)
                ->get("{$this->wahaBase()}/api/groups", ['session' => $sid]);

            if ($res->successful()) {
                $groups = $res->json();
                $group  = collect(is_array($groups) ? $groups : ($groups['data'] ?? []))
                    ->firstWhere('id', $gid);
                return response()->json($group ?? []);
            }
            return response()->json(['error' => 'WAHA error ' . $res->status()], $res->status());
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    public function createGroup(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        return $this->wahaGroup('POST', '/api/groups', ['session' => $sid], $request->only(['name', 'participants']));
    }

    public function addParticipants(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        $gid = rawurlencode($request->input('group_id', ''));
        return $this->wahaGroup('POST', "/api/groups/{$gid}/participants", ['session' => $sid], ['participants' => $request->input('participants', [])]);
    }

    public function removeParticipants(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        $gid = rawurlencode($request->input('group_id', ''));
        return $this->wahaGroup('DELETE', "/api/groups/{$gid}/participants", ['session' => $sid], ['participants' => $request->input('participants', [])]);
    }

    public function promoteParticipants(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        $gid = rawurlencode($request->input('group_id', ''));
        return $this->wahaGroup('POST', "/api/groups/{$gid}/participants/promote", ['session' => $sid], ['participants' => $request->input('participants', [])]);
    }

    public function demoteParticipants(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        $gid = rawurlencode($request->input('group_id', ''));
        return $this->wahaGroup('POST', "/api/groups/{$gid}/participants/demote", ['session' => $sid], ['participants' => $request->input('participants', [])]);
    }

    public function updateGroupSubject(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        $gid = rawurlencode($request->input('group_id', ''));
        return $this->wahaGroup('PUT', "/api/groups/{$gid}/subject", ['session' => $sid], ['subject' => $request->input('subject', '')]);
    }

    public function updateGroupDescription(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        $gid = rawurlencode($request->input('group_id', ''));
        return $this->wahaGroup('PUT', "/api/groups/{$gid}/description", ['session' => $sid], ['description' => $request->input('description', '')]);
    }

    public function getGroupInviteCode(Request $request): JsonResponse
    {
        $sid = $request->query('session_id', 'default');
        $gid = rawurlencode($request->query('group_id', ''));
        return $this->wahaGroup('GET', "/api/groups/{$gid}/invite-code", ['session' => $sid]);
    }

    public function revokeGroupInviteCode(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        $gid = rawurlencode($request->input('group_id', ''));
        return $this->wahaGroup('POST', "/api/groups/{$gid}/invite-code/revoke", ['session' => $sid]);
    }

    public function leaveGroup(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        $gid = rawurlencode($request->input('group_id', ''));
        return $this->wahaGroup('POST', "/api/groups/{$gid}/leave", ['session' => $sid]);
    }

    public function getMembershipRequests(Request $request): JsonResponse
    {
        $sid = $request->query('session_id', 'default');
        $gid = rawurlencode($request->query('group_id', ''));
        return $this->wahaGroup('GET', "/api/groups/{$gid}/membership-requests", ['session' => $sid]);
    }

    public function approveMembershipRequests(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        $gid = rawurlencode($request->input('group_id', ''));
        return $this->wahaGroup('POST', "/api/groups/{$gid}/membership-requests/approve", ['session' => $sid], ['participants' => $request->input('participants', [])]);
    }

    public function rejectMembershipRequests(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        $gid = rawurlencode($request->input('group_id', ''));
        return $this->wahaGroup('POST', "/api/groups/{$gid}/membership-requests/reject", ['session' => $sid], ['participants' => $request->input('participants', [])]);
    }

    public function joinGroup(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        return $this->wahaGroup('POST', '/api/groups/join', ['session' => $sid], ['code' => $request->input('code', '')]);
    }

    public function getJoinInfo(Request $request): JsonResponse
    {
        $sid  = $request->query('session_id', 'default');
        $code = $request->query('code', '');
        return $this->wahaGroup('GET', '/api/groups/join-info', ['session' => $sid, 'code' => $code]);
    }

    public function getGroupPicture(Request $request): JsonResponse
    {
        $sid = $request->query('session_id', 'default');
        $gid = rawurlencode($request->query('group_id', ''));
        return $this->wahaGroup('GET', "/api/groups/{$gid}/picture", ['session' => $sid]);
    }

    public function deleteGroupPicture(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        $gid = rawurlencode($request->input('group_id', ''));
        return $this->wahaGroup('DELETE', "/api/groups/{$gid}/picture", ['session' => $sid]);
    }

    public function getGroupSettings(Request $request): JsonResponse
    {
        $sid = $request->query('session_id', 'default');
        $gid = rawurlencode($request->query('group_id', ''));
        return $this->wahaGroup('GET', "/api/groups/{$gid}/settings", ['session' => $sid]);
    }

    public function updateGroupSettings(Request $request): JsonResponse
    {
        $sid = $request->input('session_id', 'default');
        $gid = rawurlencode($request->input('group_id', ''));
        $body = $request->only(['messagesAdminsOnly', 'infoAdminsOnly', 'joinApprovalMode']);
        return $this->wahaGroup('PUT', "/api/groups/{$gid}/settings", ['session' => $sid], $body);
    }

    /**
     * Transcribes an inbound voice note. The gateway inlines the media as base64 on the webhook
     * payload itself (message-projector.service.ts) when it's under the size cap; if it was
     * shed for being over that cap, this falls back to the same per-message media download the
     * WA Chat inbox UI already uses. Returns the empty string (unchanged) if transcription isn't
     * possible — no OpenAI key configured, or the media genuinely couldn't be fetched.
     */
    private function resolveVoiceTranscript(WahaSession $session, array $payload): string
    {
        $company = $session->company;
        if (!$company) {
            return '';
        }

        $media = $payload['media'] ?? null;
        $bytes = null;

        if (is_array($media) && !empty($media['data']) && empty($media['omitted'])) {
            $bytes = base64_decode((string) $media['data'], true) ?: null;
        }

        if ($bytes === null) {
            $chatId    = $payload['chatId'] ?? $payload['from'] ?? null;
            $messageId = $payload['id'] ?? null;
            if ($chatId && $messageId) {
                try {
                    $res = Http::withHeaders(['X-API-Key' => (string) $company->wa_chat_token])
                        ->timeout(20)
                        ->get("{$this->wahaBase()}/api/sessions/{$session->session_name}/messages/"
                            . rawurlencode((string) $chatId) . "/{$messageId}/media");
                    if ($res->successful()) {
                        $bytes = $res->body();
                    }
                } catch (\Throwable $e) {
                    Log::warning('WA Chat voice media download failed: ' . $e->getMessage());
                }
            }
        }

        if (!$bytes) {
            return '';
        }

        $ext = str_contains((string) ($media['mimetype'] ?? ''), 'ogg') ? 'ogg' : 'webm';
        $transcript = app(\App\Modules\WaChat\Services\Agent\VoiceService::class)->transcribe($bytes, "voice.{$ext}", $company);

        return $transcript !== null ? trim($transcript) : '';
    }

    // The gateway sends events here — update session status in DB.
    // Its real envelope is `{event, sessionId, data}` (see backend-node
    // WebhookDeliveryService); `session`/`payload` are kept as a fallback for the
    // legacy shape so an older or hand-built caller still works.
    public function webhook(Request $request): JsonResponse
    {
        $event   = $request->input('event');
        $name    = $request->input('sessionId') ?: $request->input('session');
        $payload = $request->input('data') ?: $request->input('payload', []);

        $session = WahaSession::where('session_name', $name)->first();

        // This is the ONE webhook URL every company's WA Chat sessions push through (the gateway
        // is multi-tenant, differentiated only by session_name → company_id) — log the company
        // identification on every hit so a live message can be traced to its tenant.
        if ($session) {
            Log::info("WA Chat webhook: event={$event} session={$name} company_id={$session->company_id}");
        } else {
            Log::warning("WA Chat webhook: event={$event} session={$name} — no matching company (unknown session_name)");
        }

        if ($session && $event !== 'session.status' && \App\Support\CompanyLock::blocked((int) $session->company_id)) {   // plan ended: messages are not processed (connection status above still updates)
            \App\Support\HeldEvents::hold((int) $session->company_id, 'wa_chat', $request->all());
            return response()->json(['ok' => true, 'held' => 'plan_ended']);
        }

        if ($session && $event === 'session.status') {
            $status = WahaSession::mapGatewayStatus($payload['status'] ?? null);
            $phone  = $payload['phone'] ?? $session->phone;
            $session->update(['status' => $status, 'phone' => $phone, 'last_seen_at' => now()]);
        }

        // Run automation rules on inbound messages. `message.received`/`message.sent` are the
        // gateway's real event names (message-projector.service.ts); `message`/`message.any`/
        // `messages.upsert` are kept for the legacy WAHA-style contract.
        if ($session && in_array($event, ['message.received', 'message', 'message.any', 'messages.upsert'])) {
            $fromMe = $payload['fromMe'] ?? false;
            // The gateway re-delivers a webhook it thinks was too slow ("attempt 2"). Handle each message once — otherwise the lead flow,
            // the AI agent and the automations all run again and the customer gets the same reply twice or three times.
            $msgId = (string) ($payload['id'] ?? $payload['messageId'] ?? '');
            if (!$fromMe && $msgId !== '' && !\Illuminate\Support\Facades\Cache::add("wa_chat:in:{$session->company_id}:{$msgId}", 1, now()->addMinutes(30))) {
                return response()->json(['ok' => true, 'duplicate' => true]);
            }
            if (!$fromMe) {
                $from = $payload['from'] ?? ($payload['chatId'] ?? null);
                $body = $payload['body'] ?? ($payload['text'] ?? '');
                $type = $payload['type'] ?? 'text';

                // Understanding a voice note works the same as a typed message: transcribe it up
                // front so lead attribution, keyword automations, and the AI agent below all see
                // real text instead of an empty body (which AgentInbound::hasText() would treat as
                // nothing to reply to). Only *how* the AI replies — text vs. voice — is controlled
                // separately, by whether $type is still 'voice' when ConversationalAgentService runs.
                if ($session && $type === 'voice' && trim($body) === '') {
                    $body = $this->resolveVoiceTranscript($session, $payload);
                }

                // Lead auto-creation + campaign attribution — runs for every reply regardless
                // of whether an AI playbook is configured (ConversationalAgentService's own
                // lead creation below only fires when one is), skipping group chats.
                if ($from && \App\Support\WaChatId::isIndividual((string) $from)) {   // one person only — not a group, broadcast, Status or channel
                    $phone = preg_replace('/@.*/', '', (string) $from);
                    $leadCreated = false;

                    try {
                        $leadCreated = app(WaChatLeadAttributionService::class)->handleInboundMessage(
                            $session->company_id,
                            $name,
                            $phone,
                            null,
                            (string) $from,
                            (string) $body,
                            (string) $type,
                        );
                    } catch (\Throwable $e) {
                        Log::error('Webhook lead attribution error: ' . $e->getMessage());
                    }

                    // What is this conversation about — lead enquiry, technical, billing …? Labelled in the background (shadow mode: a label only).
                    // A privacy-id (@lid) contact has no real number yet — look it up in the background, right away, not only when a lead is opened.
                    \App\Jobs\ResolveContactRealNumber::schedule($session->company_id, $session->id, (string) $from, $phone);

                    \App\Jobs\ClassifyConversationTopic::schedule($session->company_id, $session->id, (string) $from, $phone, (string) $body);

                    // Settings → WA Chat → "Save to CRM contacts" toggle (default on).
                    // Saves/creates the contact and records this message's arrival time on it —
                    // independent of lead attribution above, which skips contacts that already
                    // have an open lead.
                    try {
                        $company = Company::find($session->company_id);
                        // only a real, dialable number is saved — a WhatsApp privacy id (@lid) or other non-number never becomes a CRM contact here
                        if ($company && $company->crmAutoSaveEnabled('wa_chat') && Contact::isRealPhone($phone, (string) $from)) {
                            Contact::forPhone($session->company_id, $phone, ['name' => $phone, 'source' => 'wa_chat'], (string) $from)->update(['last_message_at' => now()]);
                        }
                    } catch (\Throwable $e) {
                        Log::error('Webhook CRM contact save error: ' . $e->getMessage());
                    }

                    // Unified audit log — mirrors WA Cloud's MessageLog write (WebhookService::
                    // handleInbound) so the shared Message Logs page and any future per-channel
                    // usage stats see WA Chat too. Attribution above already guarantees a Contact
                    // row exists for this phone (Contact::firstOrCreate runs regardless of the
                    // CRM toggle), so it's safe to just look it up here.
                    if ($phone !== '') {
                        try {
                            $contact = Contact::where('company_id', $session->company_id)
                                ->where('phone', $phone)->first();

                            MessageLog::create([
                                'company_id'    => $session->company_id,
                                'contact_id'    => $contact?->id,
                                'wa_message_id' => $payload['id'] ?? null,
                                'direction'     => 'inbound',
                                'channel'       => 'wa_chat',
                                'type'          => $type,
                                'phone'         => $phone,
                                'content'       => is_string($body) ? $body : json_encode($body),
                                'status'        => 'received',
                                'lead_created'  => $leadCreated,
                                'cost'          => 0,
                            ]);
                        } catch (\Throwable $e) {
                            Log::error('Webhook MessageLog write error: ' . $e->getMessage());
                        }
                    }
                }

                // The AI turn and the automations take several seconds (the AI provider call). The gateway gives a webhook 10 s and re-sends
                // what it thinks timed out, so they run AFTER the response has gone back — the gateway gets its 200 at once.
                app()->terminating(function () use ($session, $name, $from, $body, $type) {
                    // Conversational AI agent — only when Settings → Response Type has WA Chat
                    // set to "AI Agent" (and, if an office-hours schedule is attached, only
                    // inside it); the company also needs an active playbook, checked inside
                    // ConversationalAgentService itself. Runs BEFORE the automation engine below
                    // so that, if this message opens a brand-new AiAgentSession, the welcome_message
                    // rule's session-based evalWelcome() (AutomationEngine) sees that fresh session
                    // instead of the one from several turns ago.
                    if ($from) {
                        try {
                            $company = Company::find($session->company_id);
                            if ($company && $company->responseModeAllows('wa_chat', 'ai_agent')) {
                                app(ConversationalAgentService::class)->handle(new AgentInbound(
                                    companyId: $session->company_id,
                                    channel: 'open_wa',
                                    sessionRef: $name,
                                    phone: preg_replace('/@.*/', '', (string) $from),
                                    text: (string) $body,
                                    type: (string) $type,
                                    fromGroup: !\App\Support\WaChatId::isIndividual((string) $from),
                                    chatId: (string) $from,
                                ));
                            }
                        } catch (\Throwable $e) {
                            Log::error('Webhook ConversationalAgent error: ' . $e->getMessage());
                        }
                    }

                    try {
                        app(AutomationEngine::class)->handleIncomingMessage([
                            'session' => $name,
                            'from'    => $from,
                            'body'    => $body,
                            'type'    => $type,
                        ]);
                    } catch (\Exception $e) {
                        Log::error('Webhook AutomationEngine error: ' . $e->getMessage());
                    }

                });
            }
        }

        // Keep WHEN WhatsApp confirmed each message: the gateway stores a status but not the moment it changed (shown on Webhook Logs).
        if ($session && $event === 'message.ack' && in_array($payload['status'] ?? null, ['sent', 'delivered', 'read', 'failed'], true) && ($payload['id'] ?? $payload['messageId'] ?? null)) {
            try {
                $st  = $payload['status'];
                $row = MessageLog::where('company_id', $session->company_id)->where('channel', 'wa_chat')->where('direction', 'outbound')->where('wa_message_id', (string) ($payload['id'] ?? $payload['messageId']))->first();
                if ($row && !($row->status === 'read' && $st !== 'read')) {          // a late "delivered" never moves a message back from "read"
                    $row->status = $st;
                    if (in_array($st, ['delivered', 'read'], true) && !$row->delivered_at) { $row->delivered_at = now(); }
                    if ($st === 'read' && !$row->read_at) { $row->read_at = now(); }
                    $row->save();
                }
            } catch (\Throwable $e) {
                Log::error('Webhook delivery-time write error: ' . $e->getMessage());
            }
        }

        // Delivery confirmed → one wallet charge for the message (WhatsApp may repeat or upgrade the ack, delivered → read; only the first one charges).
        $ackId = (string) ($payload['id'] ?? $payload['messageId'] ?? '');
        if ($event === 'message.ack' && in_array($payload['status'] ?? null, ['delivered', 'read'], true) && $ackId !== '') {
            try {
                // A session created straight on the gateway has no openwa_sessions row, so find the payer from the charge registered when the message was sent.
                $payerId = $session?->company_id ?? \Illuminate\Support\Facades\DB::table('wa_chat_charges')->where('session_name', (string) $name)->where('wa_message_id', $ackId)->value('company_id');
                $company = $payerId ? Company::find($payerId) : null;
                if ($company) { app(\App\Modules\WaChat\Services\WaChatBilling::class)->chargeDelivered($company, $name, $ackId); }
            } catch (\Throwable $e) {
                Log::error('Webhook WA Chat billing error: ' . $e->getMessage());   // never fail the webhook over billing
            }
        }

        // Outbound audit log — mirrors the inbound write above so the same message_logs table
        // (and any future per-channel usage stats) sees both directions of a WA Chat conversation,
        // regardless of whether the send was triggered by the AI agent, a chatbot/flow, or a human
        // agent in the chat UI. `message.sent` is the only gateway event fired for a real send;
        // `fromMe` is deliberately not checked here since this event is outbound by definition.
        if ($session && $event === 'message.sent') {
            $to   = $payload['to'] ?? ($payload['chatId'] ?? null);
            $body = $payload['body'] ?? ($payload['text'] ?? '');
            $type = $payload['type'] ?? 'text';

            // A person answered a lead (from the phone, or in the chat screen): a "New" lead becomes "Contacted".
            \App\Modules\Lead\Services\LeadReplyTracker::handleOutbound((int) $session->company_id, $payload);

            if ($to && !str_ends_with((string) $to, '@g.us')) {
                $phone = preg_replace('/@.*/', '', (string) $to);

                try {
                    $contact = Contact::where('company_id', $session->company_id)
                        ->where('phone', $phone)->first();

                    MessageLog::create([
                        'company_id'    => $session->company_id,
                        'contact_id'    => $contact?->id,
                        'wa_message_id' => $payload['id'] ?? null,
                        'direction'     => 'outbound',
                        'channel'       => 'wa_chat',
                        'type'          => $type,
                        'phone'         => $phone,
                        'content'       => is_string($body) ? $body : json_encode($body),
                        'status'        => 'sent',
                        'lead_created'  => false,
                        'cost'          => 0,
                    ]);
                } catch (\Throwable $e) {
                    Log::error('Webhook MessageLog write error (outbound): ' . $e->getMessage());
                }
            }
        }

        return response()->json(['ok' => true]);
    }
}
