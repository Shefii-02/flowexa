<?php

namespace App\Modules\WaChat\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\PrebuiltTemplate;
use App\Modules\WaChat\Models\WaApiConfig;
use App\Modules\WaChat\Models\WaOtpCode;
use App\Modules\WaChat\Models\WaOtpLog;
use App\Modules\WaChat\Models\WaOtpService;
use App\Modules\WaChat\Services\OpenWaMessageService;
use App\Modules\WaChat\Support\OtpDeliveryFailure;
use App\Modules\WaChat\Support\OtpSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WaOtpServiceController extends Controller
{
    /** Per-company X-API-Key for the open-wa gateway. */
    private function apiKey(WaOtpService $service): string
    {
        return (string) (optional($service->company)->wa_chat_token ?? '');
    }

    /** Why the last dispatchText/dispatchFile failed — shown to the person using the dashboard test. */
    private ?string $deliveryFailure = null;

    /** What a send from this dashboard is billed as — 'api' for the utility / invoice services, 'test' for the Test Send tab. */
    private string $billAs = 'api';

    /** Send a plain-text message via the WA Chat (open-wa) gateway. Returns response time in ms or null on failure. */
    private function dispatchText(WaOtpService $service, string $phone, string $message, ?string $sessionId = null): ?int
    {
        return $this->handOff($service, $sessionId, fn (string $sid, string $chatId) => app(OpenWaMessageService::class)->billedAs($this->billAs, (int) $service->company_id)
            ->sendText($sid, $this->apiKey($service), $chatId, $message), $phone);
    }

    /** Resolve the session, call the gateway, and record the reason when it can't be delivered. */
    private function handOff(WaOtpService $service, ?string $sessionId, \Closure $send, string $phone): ?int
    {
        $this->deliveryFailure = null;
        $sid = OtpSession::pick($sessionId, null, $service->session_id);
        if (!$sid) {
            $this->deliveryFailure = OtpDeliveryFailure::NO_SESSION;
            return null;
        }
        $chatId = preg_replace('/[^0-9]/', '', $phone) . '@c.us';
        $start  = microtime(true);
        try {
            $res = $send($sid, $chatId);
            if ($res->successful()) {
                return (int) ((microtime(true) - $start) * 1000);
            }
            $this->deliveryFailure = OtpDeliveryFailure::fromStatus($res->status(), $res->json('message'));
        } catch (\Throwable) {
            $this->deliveryFailure = OtpDeliveryFailure::UNREACHABLE;
        }
        return null;
    }

    /** Send a document/file via the WA Chat (open-wa) gateway. Returns ms or null on failure. */
    private function dispatchFile(WaOtpService $service, string $phone, string $fileUrl, string $filename, string $caption, ?string $sessionId = null): ?int
    {
        return $this->handOff($service, $sessionId, fn (string $sid, string $chatId) => app(OpenWaMessageService::class)->billedAs($this->billAs, (int) $service->company_id)
            ->sendMedia($sid, $this->apiKey($service), $chatId, 'document', array_filter([
                'url'      => $fileUrl,
                'filename' => $filename,
                'caption'  => $caption ?: null,
            ], fn ($v) => $v !== null)), $phone);
    }

    // ── Company-level service settings ────────────────────────────────────────

    public function show(): JsonResponse
    {
        $service = WaOtpService::where('company_id', auth()->user()->company_id)->first();
        // `api_token` is $hidden on the model; the company manages its own token
        // here, so surface it (and only here) for display / copy.
        return response()->json([
            'data'      => $service?->makeVisible(['api_token', 'signing_secret']),
            // the address we see for this browser — lets the admin check the IP allowlist (and the proxy-hops setting) against reality
            'client_ip' => \App\Modules\WaChat\Support\ApiAccess::clientIp(request()),
        ]);
    }

    public function storeOrUpdate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'is_active'        => 'boolean',
            'allowed_domains'  => 'nullable|array',
            'allowed_packages' => 'nullable|array',
            'allow_non_browser' => 'boolean',   // curl / Postman / terminal / server-to-server calls
            'allowed_ips'      => 'nullable|array|max:50',
            'allowed_ips.*'    => 'string|max:64',
            'require_signature' => 'boolean',
            'rate_per_minute'  => 'integer|min:0|max:10000',     // 0 = unlimited
            'max_per_phone_hour' => 'integer|min:0|max:1000',    // 0 = unlimited
        ]);

        foreach ((array) ($data['allowed_ips'] ?? []) as $i => $entry) {
            if (!\App\Modules\WaChat\Support\ApiAccess::validIpEntry($entry)) {
                throw \Illuminate\Validation\ValidationException::withMessages(["allowed_ips.{$i}" => "\"{$entry}\" is not a valid IP address or range (use 203.0.113.7 or 203.0.113.0/24)."]);
            }
        }
        if (array_key_exists('allowed_ips', $data)) { $data['allowed_ips'] = array_values(array_unique(array_map('trim', (array) $data['allowed_ips']))); }

        $companyId = auth()->user()->company_id;
        $service = WaOtpService::updateOrCreate(['company_id' => $companyId], $data);
        // signed requests need a secret — make one the moment the requirement is switched on
        if ($service->require_signature && !$service->signing_secret) { $service->update(['signing_secret' => $this->newSecret()]); }
        return response()->json(['message' => 'OTP service saved.', 'data' => $service->fresh()->makeVisible(['api_token', 'signing_secret'])]);
    }

    /** POST /otp-service/signing-secret — make (or replace) the secret that signs requests. Anything signed with the old one stops working. */
    public function signingSecret(): JsonResponse
    {
        $service = WaOtpService::firstOrCreate(['company_id' => auth()->user()->company_id]);
        $service->update(['signing_secret' => $this->newSecret()]);
        return response()->json(['message' => 'Signing secret generated.', 'data' => $service->fresh()->makeVisible(['api_token', 'signing_secret'])]);
    }

    private function newSecret(): string
    {
        return bin2hex(random_bytes(24));
    }

    public function resetToken(): JsonResponse
    {
        $companyId = auth()->user()->company_id;
        $service = WaOtpService::firstOrCreate(['company_id' => $companyId]);
        $service->update([
            'api_token'            => Str::random(64),
            'api_token_created_at' => now(),
        ]);
        return response()->json(['message' => 'Token regenerated.', 'data' => $service->makeVisible('api_token')]);
    }

    public function stopToken(): JsonResponse
    {
        $service = WaOtpService::where('company_id', auth()->user()->company_id)->firstOrFail();
        $service->update(['is_active' => false, 'api_token' => null]);
        return response()->json(['message' => 'Token revoked and service deactivated.']);
    }

    public function logs(Request $request): JsonResponse
    {
        $service = WaOtpService::where('company_id', auth()->user()->company_id)->first();
        $perPage = min(max((int) $request->integer('per_page', 50), 1), 5000);

        // No API service set up yet → nothing logged yet, not a 404.
        if (!$service) {
            return response()->json(WaOtpLog::whereRaw('1 = 0')->paginate($perPage));
        }

        $query = WaOtpLog::where('service_id', $service->id)
            ->when($request->filled('session_id'), fn ($q) => $q->where('session_id', $request->string('session_id')))
            ->when($request->filled('action'), fn ($q) => $q->where('action', $request->string('action')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->date('to')))
            ->orderBy('created_at', 'desc');

        return response()->json($query->paginate($perPage));
    }

    // ── Named API configs (Auth OTP API / Utility / Invoice Share tabs) ────────

    /** GET /otp-service/configs?kind=auth|utility|invoice */
    public function configs(Request $request): JsonResponse
    {
        $configs = WaApiConfig::where('company_id', auth()->user()->company_id)
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->string('kind')))
            ->with('prebuiltTemplate:id,name,type,language,content')
            ->orderBy('kind')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $configs]);
    }

    public function storeConfig(Request $request): JsonResponse
    {
        $data = $this->validateConfig($request);
        $data['company_id'] = auth()->user()->company_id;

        $config = WaApiConfig::create($data);

        return response()->json(['message' => 'Config created.', 'data' => $config->load('prebuiltTemplate:id,name,type,language')], 201);
    }

    public function updateConfig(Request $request, int $id): JsonResponse
    {
        $config = WaApiConfig::where('company_id', auth()->user()->company_id)->findOrFail($id);
        $data = $this->validateConfig($request, $config);

        $config->update($data);

        return response()->json(['message' => 'Config updated.', 'data' => $config->load('prebuiltTemplate:id,name,type,language')]);
    }

    public function destroyConfig(int $id): JsonResponse
    {
        WaApiConfig::where('company_id', auth()->user()->company_id)->findOrFail($id)->delete();
        return response()->json(['message' => 'Config deleted.']);
    }

    /**
     * GET /otp-service/configs/{id}/stats — per-config usage for the "Stats" action.
     */
    public function configStats(int $id): JsonResponse
    {
        $config = WaApiConfig::where('company_id', auth()->user()->company_id)->findOrFail($id);

        $byAction = WaOtpLog::where('config_id', $config->id)
            ->selectRaw('action, COUNT(*) as c')
            ->groupBy('action')
            ->pluck('c', 'action');

        $stats = [
            'total'        => (int) $byAction->sum(),
            'by_action'    => $byAction,
            'last_used_at' => WaOtpLog::where('config_id', $config->id)->max('created_at'),
            'last_30_days' => WaOtpLog::where('config_id', $config->id)
                ->where('created_at', '>=', now()->subDays(30))
                ->count(),
        ];

        if ($config->kind === 'auth') {
            $stats['by_code_status'] = WaOtpCode::where('config_id', $config->id)
                ->selectRaw('status, COUNT(*) as c')
                ->groupBy('status')
                ->pluck('c', 'status');
        }

        return response()->json(['data' => $stats]);
    }

    /**
     * GET /otp-service/prebuilt-templates?type=auth|utility — read-only list of
     * the superadmin library for the config "template" dropdown.
     */
    public function prebuiltTemplates(Request $request): JsonResponse
    {
        $templates = PrebuiltTemplate::active()->forChannel('wa_chat')   // only what the superadmin ticked for WA Chat
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')))
            ->orderBy('name')
            ->orderBy('language')
            ->get(['id', 'name', 'type', 'language', 'content', 'variables']);

        return response()->json(['data' => $templates]);
    }

    /**
     * GET /otp-service/sessions — the company's WhatsApp Chat (open-wa) sessions,
     * fetched live from the gateway so the config "session" dropdown lists the
     * real session ids. `waha_sessions` is not relied on because sessions created
     * straight through the gateway never land there.
     */
    public function sessions(): JsonResponse
    {
        $company = auth()->user()->company;
        $apiKey  = (string) ($company?->wa_chat_token ?? '');
        $base    = rtrim((string) config('services.open_wa.base_url'), '/');

        $rows = [];
        $host = parse_url($base, PHP_URL_HOST) ?: $base;
        // Say WHY the list is empty. A failed gateway call used to be swallowed, so "Laravel cannot reach the gateway" (e.g.
        // WA_CHAT_API_ORIGIN still pointing at localhost in production) looked exactly like "this company has no sessions".
        $gatewayError = null;
        if ($apiKey === '') {
            $gatewayError = 'This company has no WhatsApp Chat key yet. Connect WhatsApp Chat first.';
        } else {
            try {
                $res = Http::withHeaders(['X-API-Key' => $apiKey])->timeout(10)->get("{$base}/sessions");
                if ($res->successful()) {
                    $rows = $res->json('data', $res->json() ?? []);
                } else {
                    $gatewayError = in_array($res->status(), [401, 403], true)
                        ? "The WhatsApp gateway rejected this company's key. Reconnect WhatsApp Chat in the dashboard."
                        : "The WhatsApp gateway ({$host}) answered HTTP {$res->status()} when listing sessions.";
                    \Log::warning('OTP sessions: gateway refused session list', ['host' => $host, 'status' => $res->status()]);
                }
            } catch (\Throwable $e) {
                $gatewayError = "The server could not reach the WhatsApp gateway at {$host}. Check WA_CHAT_API_ORIGIN in the backend .env.";
                \Log::error('OTP sessions: gateway unreachable: ' . $e->getMessage(), ['host' => $host]);
            }
        }

        $connected = ['ready', 'connected', 'working', 'authenticated'];

        $sessions = collect(is_array($rows) ? $rows : [])
            ->map(function ($s) use ($connected, $company) {
                $id = $s['id'] ?? $s['name'] ?? $s['sessionId'] ?? null;
                if (!filled($id)) {
                    return null;
                }

                $row = [
                    'id'           => $id,
                    'display_name' => $s['displayName'] ?? $s['name'] ?? null,
                    'phone'        => $s['phone'] ?? ($s['me']['id'] ?? null),
                    'status'       => $s['status'] ?? null,
                    'connected'    => in_array(strtolower((string) ($s['status'] ?? '')), $connected, true),
                    'gateway_created_at' => $s['createdAt'] ?? $s['created_at'] ?? null,
                    'session_token'      => $s['token'] ?? $s['apiKey'] ?? null,
                ];

                // Mirror the gateway session into waha_sessions so we keep a
                // local record (and a first-seen timestamp) even for sessions
                // the gateway created directly.
                if ($company) {
                  try {   // the local record is bookkeeping: if the table is behind (a migration not run yet) the list must still load — the real error goes to the log
                    $local = \App\Modules\WaChat\Models\WahaSession::updateOrCreate(
                        ['company_id' => $company->id, 'session_name' => $id],
                        array_filter([
                            'display_name'       => $row['display_name'],
                            'phone'              => $row['phone'],
                            'status'             => $row['connected'] ? 'connected' : ($row['status'] ?: 'disconnected'),
                            'last_seen_at'       => now(),
                            'gateway_created_at' => $row['gateway_created_at'] ? \Illuminate\Support\Carbon::parse($row['gateway_created_at']) : null,
                            'session_token'      => $row['session_token'],
                        ], fn ($v) => $v !== null),
                    );
                    $row['created_at'] = $local->created_at?->toISOString();
                  } catch (\Throwable $e) {
                    \Log::warning('OTP sessions: could not mirror the gateway session locally — is the waha_sessions migration run? ' . $e->getMessage(), ['company_id' => $company->id]);
                    $row['created_at'] = null;
                  }
                }

                return $row;
            })
            ->filter()
            ->values();

        return response()->json(['data' => $sessions, 'gateway_error' => $gatewayError]);
    }

    /**
     * Validate a config payload against the rules for its `kind`. On update the
     * existing row supplies the `kind` (it cannot be changed) and the unique
     * name is scoped to (company, kind) ignoring the current row.
     */
    private function validateConfig(Request $request, ?WaApiConfig $existing = null): array
    {
        $kind = $existing?->kind ?? $request->input('kind');
        if (!in_array($kind, WaApiConfig::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => 'Invalid config kind.']);
        }

        $companyId = auth()->user()->company_id;
        $req = $existing === null ? 'required' : 'sometimes';

        $rules = [
            'name' => [
                $req, 'string', 'max:100',
                Rule::unique('openwa_api_configs', 'name')
                    ->where(fn ($q) => $q->where('company_id', $companyId)->where('kind', $kind))
                    ->ignore($existing?->id),
            ],
            'session_id' => ['nullable', 'string', 'max:100'],
            'is_active'  => ['boolean'],
            'sort_order' => ['integer'],
        ];

        if ($kind === 'auth') {
            $rules['prebuilt_template_id'] = [$req, $this->templateExistsRule('auth')];
            $rules['otp_length']           = [$req, 'integer', 'min:4', 'max:10'];
            $rules['otp_expiry_minutes']   = [$req, 'integer', 'min:1', 'max:60'];
            $rules['max_attempts']         = ['nullable', 'integer', 'min:1', 'max:10'];
        }

        if ($kind === 'utility') {
            $rules['prebuilt_template_id'] = ['nullable', 'required_without:custom_content', $this->templateExistsRule('utility')];
            $rules['custom_content']       = ['nullable', 'required_without:prebuilt_template_id', 'string', 'max:2000'];
        }

        if ($kind === 'invoice') {
            // The file URL and filename are passed per request via the public
            // /api-service/invoice-share API — the config only carries a name,
            // session and an optional default caption.
            $rules['caption'] = ['nullable', 'string', 'max:500'];
        }

        $data = $request->validate($rules);
        $data['kind'] = $kind;

        // Clear the alternate field so a config never carries both a template and
        // custom content.
        if ($kind === 'utility') {
            if (!empty($data['prebuilt_template_id'])) {
                $data['custom_content'] = null;
            } elseif (!empty($data['custom_content'])) {
                $data['prebuilt_template_id'] = null;
            }
        }

        return $data;
    }

    /** A Rule closure: the id must be an active prebuilt_templates row of the given type. */
    /** The variables sent must cover every {{token}} the template needs, each with a usable value (the public API makes the same check). Null = they match. */
    private function variablesMismatch(string $template, Request $request, ?WaApiConfig $config = null): ?JsonResponse
    {
        $check = \App\Modules\WaChat\Support\ApiTemplateVariables::check($template, (array) $request->input('variables', []));
        if ($check['ok']) { return null; }
        return response()->json(['success' => false] + \App\Modules\WaChat\Support\ApiTemplateVariables::failure($check, $config?->id, $config?->prebuiltTemplate?->name ?? $config?->name), 422);
    }

    private function templateExistsRule(string $type): \Closure
    {
        return function (string $attribute, $value, \Closure $fail) use ($type) {
            if ($value === null || $value === '') {
                return;
            }
            $ok = PrebuiltTemplate::active()->forChannel('wa_chat')->where('type', $type)->whereKey($value)->exists();
            if (!$ok) {
                $fail("The selected template is not an active {$type} template available for WA Chat.");
            }
        };
    }

    // ── Dashboard test / manual sends ─────────────────────────────────────────

    public function testSend(Request $request): JsonResponse
    {
        $this->billAs = 'test';
        if ($why = app(\App\Modules\WaChat\Services\WaChatBilling::class)->refusal(auth()->user()->company)) {
            return response()->json(['message' => $why, 'code' => 'insufficient_balance'], 402);   // each delivered message is paid from the wallet
        }
        $request->validate([
            'phone'     => 'required|string',
            'service'   => 'nullable|string|max:100',
            'variables' => 'nullable|array',
        ]);

        $companyId = auth()->user()->company_id;
        $service = WaOtpService::firstOrCreate(['company_id' => $companyId]);

        $config = $this->resolveConfig($companyId, 'auth', $request->input('service'));

        $length   = $config?->otp_length ?? 6;
        $expiry   = $config?->otp_expiry_minutes ?? 10;
        $otp      = str_pad((string) random_int(0, (int) pow(10, $length) - 1), $length, '0', STR_PAD_LEFT);
        $template = $config?->prebuiltTemplate?->content ?? 'Your OTP is {{otp}}. Valid for {{expiry}} minutes.';
        if ($bad = $this->variablesMismatch($template, $request, $config)) { return $bad; }   // same check the public API makes
        $message  = $this->fillPlaceholders($template, array_merge(
            $this->testVariables($request),
            ['otp' => $otp, 'code' => $otp, 'expiry' => $expiry],
        ));
        $phone    = preg_replace('/[^0-9]/', '', $request->phone);
        $sid      = $config?->session_id ?: $service->session_id;

        try {
            $ms = $this->dispatchText($service, $phone, $message, $sid);
            if ($ms !== null) {
                WaOtpLog::create([
                    'company_id'  => $service->company_id,
                    'service_id'  => $service->id,
                    'config_id'   => $config?->id,
                    'session_id'  => $sid ?: ($service->session_id ?: null),
                    'phone'       => $phone,
                    'action'      => 'sent',
                    'ip_address'  => $request->ip(),
                    'domain'      => 'dashboard-test',
                    'response_ms' => $ms,
                ]);
                return response()->json(['success' => true, 'otp' => $otp, 'phone' => $phone, 'message' => $message, 'ms' => $ms]);
            }
            return response()->json(['success' => false, 'error' => $this->deliveryFailure ?? 'Delivery failed. Check channel settings.', 'reason' => $this->deliveryFailure], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /** Send a utility / transactional message to a phone number from the dashboard. */
    public function utilityMessageSend(Request $request): JsonResponse
    {
        if ($why = app(\App\Modules\WaChat\Services\WaChatBilling::class)->refusal(auth()->user()->company)) {
            return response()->json(['message' => $why, 'code' => 'insufficient_balance'], 402);   // each delivered message is paid from the wallet
        }
        $request->validate([
            'phone'      => 'required|string',
            'service'    => 'nullable|string|max:100',
            'message'    => 'nullable|string|max:2000',
            'session_id' => 'nullable|string|max:100',
            'variables'  => 'nullable|array',
        ]);

        $companyId = auth()->user()->company_id;
        $service = WaOtpService::where('company_id', $companyId)->first();
        $config  = $this->resolveConfig($companyId, 'utility', $request->input('service'));

        $company = auth()->user()->company;
        $message = $request->message ?: $config?->resolveContent();
        if ($message && ($bad = $this->variablesMismatch($message, $request, $config))) { return $bad; }
        if ($message) {
            $message = $this->fillPlaceholders($message, array_merge($this->testVariables($request), [
                'company'        => $company->name ?? 'Us',
                'company_name'   => $company->name ?? 'Us',
                'business name'  => $company->name ?? 'Us',
            ]));
        }

        if (!$message) {
            return response()->json(['success' => false, 'error' => 'No message content.'], 422);
        }

        $sessionId = OtpSession::pick($request->session_id, $config?->session_id, $service?->session_id);
        $phone = preg_replace('/[^0-9]/', '', $request->phone);

        try {
            $ms = $this->dispatchText($service, $phone, $message, $sessionId);
            if ($ms !== null) {
                if ($service) WaOtpLog::create([
                    'company_id'  => $service->company_id,
                    'service_id'  => $service->id,
                    'config_id'   => $config?->id,
                    'session_id'  => $sessionId ?: null,
                    'phone'       => $phone,
                    'action'      => 'utility',
                    'ip_address'  => $request->ip(),
                    'domain'      => 'dashboard-utility',
                    'response_ms' => $ms,
                ]);
                return response()->json(['success' => true, 'phone' => $phone, 'message' => $message, 'ms' => $ms]);
            }
            return response()->json(['success' => false, 'error' => $this->deliveryFailure ?? 'Delivery failed. Check channel settings.', 'reason' => $this->deliveryFailure], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /** Share an invoice / document file to a customer's WhatsApp number from the dashboard. */
    public function invoiceShare(Request $request): JsonResponse
    {
        if ($why = app(\App\Modules\WaChat\Services\WaChatBilling::class)->refusal(auth()->user()->company)) {
            return response()->json(['message' => $why, 'code' => 'insufficient_balance'], 402);   // each delivered message is paid from the wallet
        }
        $request->validate([
            'phone'      => 'required|string',
            'service'    => 'nullable|string|max:100',
            'file_url'   => 'nullable|string',
            'file'       => 'nullable|file|max:20480',
            'caption'    => 'nullable|string|max:500',
            'filename'   => 'nullable|string|max:200',
            'session_id' => 'nullable|string|max:100',
        ]);

        $companyId = auth()->user()->company_id;
        $service = WaOtpService::where('company_id', $companyId)->first();
        $config  = $this->resolveConfig($companyId, 'invoice', $request->input('service'));

        $sessionId = OtpSession::pick($request->session_id, $config?->session_id, $service?->session_id);
        $phone    = preg_replace('/[^0-9]/', '', $request->phone);
        $fileUrl  = $request->file_url ?: $config?->file_url;
        $filename = $request->filename ?: ($config?->filename ?? 'document.pdf');
        $caption  = $request->caption ?? $config?->caption ?? '';

        if ($request->hasFile('file')) {
            $file     = $request->file('file');
            $filename = $request->filename ?: $file->getClientOriginalName();
            $fileUrl  = \App\Modules\WaChat\Services\WaChatMediaFolders::hostAndRegister((string) file_get_contents($file->getRealPath()), (int) $companyId, auth()->id(), 'wa_document', $filename, $file->getMimeType());   // hosted on the file server and listed under WA Chat → Documents & invoices
        }

        if (!$fileUrl) {
            return response()->json(['success' => false, 'error' => 'No file or file URL provided.'], 422);
        }

        try {
            $ms = $this->dispatchFile($service, $phone, $fileUrl, $filename, $caption, $sessionId);
            if ($ms !== null) {
                if ($service) WaOtpLog::create([
                    'company_id'  => $service->company_id,
                    'service_id'  => $service->id,
                    'config_id'   => $config?->id,
                    'session_id'  => $sessionId ?: null,
                    'phone'       => $phone,
                    'action'      => 'invoice_share',
                    'ip_address'  => $request->ip(),
                    'domain'      => 'dashboard-invoice',
                    'response_ms' => $ms,
                ]);
                return response()->json(['success' => true, 'phone' => $phone, 'file_url' => $fileUrl, 'ms' => $ms]);
            }
            return response()->json(['success' => false, 'error' => $this->deliveryFailure ?? 'Delivery failed. Check channel settings.', 'reason' => $this->deliveryFailure], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** Resolve a named config for the company, or the first active one of that kind. */
    private function resolveConfig(int $companyId, string $kind, ?string $name): ?WaApiConfig
    {
        $query = WaApiConfig::where('company_id', $companyId)->where('kind', $kind)->where('is_active', true);

        if (filled($name)) {
            $query->where('name', $name);
        } else {
            $query->orderBy('sort_order')->orderBy('id');
        }

        return $query->with('prebuiltTemplate:id,name,type,language,content')->first();
    }

    /** Replace {{key}} / {{ key }} tokens from a flat map, leaving unknown tokens intact. */
    private function fillPlaceholders(string $template, array $map): string
    {
        return preg_replace_callback('/\{\{\s*(.+?)\s*\}\}/', function ($m) use ($map) {
            $key = strtolower(trim($m[1]));
            return array_key_exists($key, $map) ? (string) $map[$key] : $m[0];
        }, $template);
    }

    /** Caller-supplied test variables, keyed by (lower-cased) name. */
    private function testVariables(Request $request): array
    {
        $vars = $request->input('variables', []);
        if (!is_array($vars)) return [];

        $out = [];
        foreach ($vars as $k => $v) {
            if (is_scalar($v)) {
                $out[strtolower(trim((string) $k))] = (string) $v;
            }
        }
        return $out;
    }
}
