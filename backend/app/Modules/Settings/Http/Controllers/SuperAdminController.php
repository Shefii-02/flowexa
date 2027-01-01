<?php

namespace App\Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\MessageLog;
use App\Models\Plan;
use App\Modules\Settings\DTOs\MessageLogFilterDTO;
use App\Modules\Settings\DTOs\SuperAdminCreateCompanyDTO;
use App\Modules\Settings\DTOs\TopUpDTO;
use App\Modules\Settings\DTOs\UpdateCompanyStatusDTO;
use App\Modules\Settings\DTOs\UpdateSettingsDTO;
use App\Modules\Settings\DTOs\WaCredentialsDTO;
use App\Modules\Settings\Http\Requests\SuperAdminCreateCompanyRequest;
use App\Modules\Settings\Http\Requests\TopUpRequest;
use App\Modules\Settings\Http\Requests\UpdateCompanyStatusRequest;
use App\Modules\Settings\Http\Requests\UpdateSettingsRequest;
use App\Modules\Settings\Http\Requests\WaCredentialsRequest;
use App\Modules\Settings\Http\Resources\SuperAdminCompanyConfigResource;
use App\Modules\Settings\Http\Resources\SuperAdminCompanyResource;
use App\Modules\Settings\Services\SettingsService;
use App\Modules\Settings\Services\SuperAdminService;
use App\Modules\WaChat\Services\WaChatTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// ─── SuperAdmin Controller ────────────────────────────────────────────────────
class SuperAdminController extends Controller
{
    /** System roles that always keep full access and cannot be edited. */
    private const PROTECTED_ROLE_NAMES = ['superadmin', 'owner'];

    public function __construct(private readonly SuperAdminService $superAdminService) {}

    public function dashboard(): JsonResponse
    {
        return response()->json($this->superAdminService->dashboard());
    }

    public function stats(): JsonResponse
    {
        return response()->json($this->superAdminService->stats());
    }

    public function billing(): JsonResponse
    {
        return response()->json($this->superAdminService->billing());
    }

    public function companies(Request $request): JsonResponse
    {
        $companies = $this->superAdminService->companies(
            $request->all()
        );

        return response()->json(
            SuperAdminCompanyResource::collection($companies)
        );
    }

    /** GET /superadmin/companies/{company}/plan-overview — what the company's plan (and add-ons) give it, and how much it has used. */
    public function planOverview(Company $company): JsonResponse
    {
        $plan = $company->plan;
        $e = \App\Support\Entitlements::forCompany($company);
        $usage = $plan ? \App\Support\PlanLimits::usage($company->id, $plan) : [];
        $addons = \App\Models\CompanyAddon::with('addon')->where('company_id', $company->id)->latest()->limit(30)->get()
            ->map(fn ($a) => ['id' => $a->id, 'name' => $a->addon?->name, 'type' => $a->addon?->type, 'status' => $a->isActive() ? 'active' : 'expired',
                'billing_cycle' => $a->billing_cycle, 'amount_paid' => (float) $a->amount_paid, 'starts_at' => $a->starts_at, 'expires_at' => $a->expires_at]);
        $payments = \App\Models\PaymentOrder::where('company_id', $company->id)->where('status', 'paid')->latest()->limit(10)
            ->get(['id', 'purpose', 'gateway', 'method', 'amount', 'discount', 'coupon_code', 'paid_at', 'created_at']);
        $current = \App\Models\CompanyPlan::where('company_id', $company->id)->where('status', 'active')->latest()->first();

        return response()->json([
            'plan' => $plan ? array_merge($plan->only(['id', 'name', 'price', 'price_yearly', 'duration_type', 'is_public', 'archived_at', 'deleted_at', 'messages_limit', 'lead_assign_methods']),
                ['archived' => (bool) $plan->archived_at, 'removed' => $plan->trashed()]) : null,
            'subscription' => ['status' => $company->status, 'plan_expires_at' => $company->plan_expires_at, 'trial_ends_at' => $company->trial_ends_at,
                'duration_type' => $current?->duration_type, 'amount_paid' => $current ? (float) $current->amount_paid : null, 'started_at' => $current?->starts_at],
            'modules'  => collect(\App\Support\Modules::catalog())->map(fn ($m) => $m + [
                'enabled' => $e['all'] || in_array($m['key'], $e['modules'], true),
                'source'  => in_array($m['key'], $e['from_addons'], true) ? 'addon' : (in_array($m['key'], $e['from_plan'], true) ? 'plan' : (in_array($m['key'], $e['from_complimentary'], true) ? 'complimentary' : null)),
                'complimentary_until' => $e['complimentary'][$m['key']] ?? null,
                'disabled' => in_array($m['key'], $e['disabled'] ?? [], true),
            ])->values(),
            'usage'    => collect($usage)->values(),
            'complimentary' => $this->complimentaryRows($company, $plan),
            'extensions' => \Illuminate\Support\Facades\Schema::hasTable('company_plan_extensions')
                ? \Illuminate\Support\Facades\DB::table('company_plan_extensions')->where('company_id', $company->id)->latest('id')->limit(30)->get() : [],
            'addons'   => $addons,
            'billing'  => (array) ($company->settings['billing'] ?? []),
            'payments' => $payments,
        ]);
    }

    /** POST /superadmin/companies/{company}/module-toggle — switch one feature off (or back on) for this company, plan-included or complimentary. */
    public function toggleModule(Request $request, Company $company): JsonResponse
    {
        $d = $request->validate(['module' => ['required', 'string', \Illuminate\Validation\Rule::in(\App\Support\Modules::keys())], 'enabled' => ['required', 'boolean']]);
        $q = \Illuminate\Support\Facades\DB::table('company_module_overrides')->where('company_id', $company->id)->where('module', $d['module']);
        if ($d['enabled']) { $q->delete(); }
        elseif (!$q->exists()) {
            $u = auth()->user();
            \Illuminate\Support\Facades\DB::table('company_module_overrides')->insert(['company_id' => $company->id, 'module' => $d['module'],
                'disabled_by' => $u?->id, 'disabled_by_name' => $u?->name, 'created_at' => now(), 'updated_at' => now()]);
        }
        \App\Support\Entitlements::forget();
        return response()->json(['message' => $d['enabled'] ? 'Feature turned on.' : 'Feature turned off.']);
    }

    /** Every complimentary feature the plan offers (running, ended, or not yet started) with its free period and any manual extension. */
    private function complimentaryRows(Company $company, ?Plan $plan): array
    {
        if (!$plan || !\Illuminate\Support\Facades\Schema::hasTable('company_complimentary')) { return []; }
        $rows = \Illuminate\Support\Facades\DB::table('company_complimentary')->where('company_id', $company->id)->get()->keyBy('module');
        $extra = \Illuminate\Support\Facades\Schema::hasTable('company_plan_extensions')
            ? \Illuminate\Support\Facades\DB::table('company_plan_extensions')->where('company_id', $company->id)->where('kind', 'complimentary')->selectRaw('module, SUM(days) d')->groupBy('module')->pluck('d', 'module') : collect();
        $cat = collect(\App\Support\Modules::catalog())->keyBy('key');
        $out = [];
        foreach ($plan->complimentaryMap() as $module => $months) {
            $r = $rows->get($module);
            $exp = $r ? \Illuminate\Support\Carbon::parse($r->expires_at) : null;
            $out[] = ['key' => $module, 'label' => $cat[$module]['label'] ?? $module, 'icon' => $cat[$module]['icon'] ?? '', 'months' => $months,
                'expires_at' => $exp?->toIso8601String(), 'active' => $exp ? $exp->isFuture() : false, 'disabled' => in_array($module, \App\Support\Entitlements::disabled($company->id), true), 'extended_days' => (int) ($extra[$module] ?? 0)];
        }
        return $out;
    }

    /** POST /superadmin/companies/{company}/extend-plan — push the plan expiry out by N days (from the current expiry, or from today if already lapsed). */
    public function extendPlan(Request $request, Company $company): JsonResponse
    {
        $d = $request->validate(['days' => ['required_without:months', 'nullable', 'integer', 'min:1', 'max:3650'], 'months' => ['required_without:days', 'nullable', 'integer', 'min:1', 'max:120'], 'note' => ['nullable', 'string', 'max:255'], 'action' => ['nullable', 'in:extend,reduce']]);
        $reduce = ($d['action'] ?? 'extend') === 'reduce';
        $old = $company->plan_expires_at;
        if ($reduce && !$old) { return response()->json(['message' => 'This plan has no expiry date to reduce.'], 422); }
        $base = $reduce ? $old->copy() : ($old && $old->isFuture() ? $old->copy() : now());
        $new = $this->shiftDate($base, $d, $reduce);
        $d['days'] = max(1, (int) round(abs($base->diffInDays($new)))) * ($reduce ? -1 : 1);
        \Illuminate\Support\Facades\DB::transaction(function () use ($company, $new, $old, $d) {
            $company->forceFill(['plan_expires_at' => $new])->save();
            \App\Models\CompanyPlan::where('company_id', $company->id)->where('status', 'active')->latest()->first()?->forceFill(['expires_at' => $new])->save();
            $this->logExtension($company->id, 'plan', null, $old, $new, (int) $d['days'], $d['note'] ?? null);
        });
        \App\Support\Entitlements::forget();
        return response()->json(['message' => $reduce ? 'Plan validity reduced.' : 'Plan validity extended.', 'plan_expires_at' => $new]);
    }

    /** POST /superadmin/companies/{company}/extend-complimentary — extend (or restart) one complimentary feature's free period. */
    public function extendComplimentary(Request $request, Company $company): JsonResponse
    {
        $d = $request->validate(['module' => ['required', 'string', \Illuminate\Validation\Rule::in(\App\Support\Modules::keys())],
            'days' => ['required_without:months', 'nullable', 'integer', 'min:1', 'max:3650'], 'months' => ['required_without:days', 'nullable', 'integer', 'min:1', 'max:120'], 'note' => ['nullable', 'string', 'max:255'], 'action' => ['nullable', 'in:extend,reduce']]);
        $reduce = ($d['action'] ?? 'extend') === 'reduce';
        $plan = $company->plan;
        $months = $plan?->complimentaryMap()[$d['module']] ?? null;
        $row = \Illuminate\Support\Facades\DB::table('company_complimentary')->where('company_id', $company->id)->where('module', $d['module'])->first();
        if (!$row && !$months) { return response()->json(['message' => 'This plan does not offer that feature as complimentary.'], 422); }

        $old = $row ? \Illuminate\Support\Carbon::parse($row->expires_at) : null;
        if ($reduce && !$old) { return response()->json(['message' => 'This free period has not started yet, so there is nothing to reduce.'], 422); }
        $base = $reduce ? $old->copy() : ($old && $old->isFuture() ? $old->copy() : now());
        $new = $this->shiftDate($base, $d, $reduce);
        $d['days'] = max(1, (int) round(abs($base->diffInDays($new)))) * ($reduce ? -1 : 1);
        if ($row) {
            \Illuminate\Support\Facades\DB::table('company_complimentary')->where('id', $row->id)->update(['expires_at' => $new, 'updated_at' => now()]);
        } else {
            \Illuminate\Support\Facades\DB::table('company_complimentary')->insert(['company_id' => $company->id, 'module' => $d['module'], 'plan_id' => $plan->id,
                'months' => $months, 'starts_at' => now(), 'expires_at' => $new, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->logExtension($company->id, 'complimentary', $d['module'], $old, $new, (int) $d['days'], $d['note'] ?? null);
        \App\Support\Entitlements::forget();
        return response()->json(['message' => $reduce ? 'Complimentary period reduced.' : 'Complimentary period extended.', 'expires_at' => $new]);
    }

    /** $base moved forward (extend) or back (reduce) by the requested months or days. */
    private function shiftDate(\Illuminate\Support\Carbon $base, array $d, bool $reduce): \Illuminate\Support\Carbon
    {
        $n = !empty($d['months']) ? (int) $d['months'] : (int) $d['days'];
        $unit = !empty($d['months']) ? 'Months' : 'Days';
        return $base->copy()->{($reduce ? 'sub' : 'add') . $unit}($n);
    }

    private function logExtension(int $companyId, string $kind, ?string $module, $old, $new, int $days, ?string $note): void
    {
        $u = auth()->user();
        \Illuminate\Support\Facades\DB::table('company_plan_extensions')->insert(['company_id' => $companyId, 'kind' => $kind, 'module' => $module,
            'old_expires_at' => $old, 'new_expires_at' => $new, 'days' => $days, 'note' => $note, 'extended_by' => $u?->id, 'extended_by_name' => $u?->name,
            'created_at' => now(), 'updated_at' => now()]);
    }

    public function showCompany(Company $company): JsonResponse
    {
        return response()->json(['company' => $company->load(['plan', 'wallet', 'users.role'])]);
    }

    public function createCompany(SuperAdminCreateCompanyRequest $request): JsonResponse
    {
        $company = $this->superAdminService->createCompany(
            SuperAdminCreateCompanyDTO::fromRequest($request->validated())
        );
        return response()->json(['message' => 'Company created.', 'company' => $company], 201);
    }

    public function updateCompany(Request $request, Company $company): JsonResponse
    {
        $request->validate([
            'name'          => ['sometimes', 'string', 'max:100'],
            'company_name'  => ['sometimes', 'string', 'max:100'],
            'owner_name'    => ['sometimes', 'nullable', 'string', 'max:100'],
            'owner_email'   => ['sometimes', 'nullable', 'email'],
            'owner_phone'   => ['sometimes', 'nullable', 'string', 'max:20'],
            'email'         => ['sometimes', 'email'],
            'company_email' => ['sometimes', 'email'],
            'company_phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'website'       => ['sometimes', 'nullable', 'string', 'max:150'],
            'max_devices_per_user' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'max_web_devices_per_user' => ['sometimes', 'integer', 'min:1', 'max:20'],
        ]);
        $c = $this->superAdminService->updateCompany($company, $request->all());
        return response()->json(['message' => 'Company updated.', 'company' => $c]);
    }

    /** POST /superadmin/companies/{company}/reset-api-key — rotate the platform app_id + private_token pair. */
    public function resetApiKey(Company $company): JsonResponse
    {
        $result = $this->superAdminService->resetApiKey($company);
        return response()->json([
            'message'       => 'API key reset. Store it safely — the private token is shown only once.',
            'app_id'        => $result['app_id'],
            'private_token' => $result['private_token'],
        ]);
    }

    // ── Company Config (full field set) ─────────────────────────────────────────

    /** GET /superadmin/companies/{company}/config */
    public function showCompanyConfig(Company $company): JsonResponse
    {
        return response()->json(['config' => new SuperAdminCompanyConfigResource($company)]);
    }

    /** PUT /superadmin/companies/{company}/config */
    public function updateCompanyConfig(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate([
            'name'                     => ['sometimes', 'string', 'max:100'],
            'email'                    => ['sometimes', 'nullable', 'email'],
            'phone'                    => ['sometimes', 'nullable', 'string', 'max:20'],
            'website'                  => ['sometimes', 'nullable', 'string', 'max:150'],
            'status'                   => ['sometimes', \Illuminate\Validation\Rule::in(['active', 'trial', 'suspended', 'expired'])],
            'suspended_reason'         => ['sometimes', 'nullable', 'string', 'max:255'],
            'industry_template'        => ['sometimes', \Illuminate\Validation\Rule::in(\App\Modules\Catalog\IndustryTemplates::keys())],
            'max_devices_per_user'     => ['sometimes', 'integer', 'min:1', 'max:20'],
            'max_web_devices_per_user' => ['sometimes', 'integer', 'min:1', 'max:20'],

            'trial_ends_at'            => ['sometimes', 'nullable', 'date'],
            'plan_expires_at'          => ['sometimes', 'nullable', 'date'],

            'storage_limit_bytes'      => ['sometimes', 'integer', 'min:0'],

            'wa_config'                => ['sometimes', \Illuminate\Validation\Rule::in(['wallet', 'own_account'])],
            'wa_chat_billing'          => ['sometimes', \Illuminate\Validation\Rule::in(['wallet', 'included'])],
            'wa_chat_credits_per_message' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:20'],   // null = follow the plan
            'wa_cloud_rates'           => ['sometimes', 'nullable', 'array'],   // ₹ per message before GST, by category; a missing / blank key = Meta default
            'wa_cloud_rates.marketing'      => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'wa_cloud_rates.utility'        => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'wa_cloud_rates.authentication' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'wa_cloud_rates.service'        => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'wa_cloud_gst_percent'     => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:50'],
            'wa_phone_id'              => ['sometimes', 'nullable', 'string', 'max:100'],
            'wa_business_id'           => ['sometimes', 'nullable', 'string', 'max:100'],
            'meta_app_id'              => ['sometimes', 'nullable', 'string', 'max:100'],
            'wa_profile_id'            => ['sometimes', 'nullable', 'string', 'max:100'],
            'wa_webhook_token'         => ['sometimes', 'nullable', 'string', 'max:150'],
            'wa_access_token'          => ['sometimes', 'nullable', 'string', 'max:2000'],

            'wa_auth_enabled'          => ['sometimes', 'boolean'],
            'wa_chat_token'            => ['sometimes', 'nullable', 'string', 'max:150'],
            'wa_chat_token_expires_at' => ['sometimes', 'nullable', 'date'],

            'waha_enabled'             => ['sometimes', 'boolean'],
            'waha_max_sessions'        => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'waha_max_webhooks'        => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'waha_media_limit_mb'      => ['sometimes', 'integer', 'min:0'],

            'settings'                 => ['sometimes', 'nullable'],
        ]);

        $company = $this->superAdminService->updateCompanyConfig($company, $data);

        return response()->json(['message' => 'Company config updated.', 'config' => new SuperAdminCompanyConfigResource($company)]);
    }

    // ── Observability: failed queue jobs ──────────────────────────────────────────

    public function failedJobs(Request $request): JsonResponse
    {
        $paginator = $this->superAdminService->failedJobs($request->all());

        $paginator->getCollection()->transform(function ($row) {
            $payload = json_decode($row->payload, true) ?: [];
            $jobClass = $payload['displayName'] ?? ($payload['job'] ?? 'Unknown job');

            return [
                'id'             => $row->id,
                'uuid'           => $row->uuid,
                'connection'     => $row->connection,
                'queue'          => $row->queue,
                'job'            => $jobClass,
                'exception'      => \Illuminate\Support\Str::limit((string) $row->exception, 300),
                'exception_full' => $row->exception,
                'failed_at'      => $row->failed_at,
            ];
        });

        return response()->json($paginator);
    }

    public function retryFailedJob(string $uuid): JsonResponse
    {
        $this->superAdminService->retryFailedJob($uuid);
        return response()->json(['message' => 'Job re-queued.']);
    }

    public function deleteFailedJob(string $uuid): JsonResponse
    {
        $ok = $this->superAdminService->deleteFailedJob($uuid);
        return $ok
            ? response()->json(['message' => 'Job deleted.'])
            : response()->json(['message' => 'Not found.'], 404);
    }

    public function flushFailedJobs(): JsonResponse
    {
        $n = $this->superAdminService->flushFailedJobs();
        return response()->json(['message' => "Deleted {$n} failed job(s)."]);
    }

    // ── AI response testing (superadmin's own token — no impersonation needed) ───

    /** GET /superadmin/companies/{company}/ai-settings — resolved provider/model/keys for any company. */
    public function companyAiSettings(Company $company): JsonResponse
    {
        return response()->json(\App\Modules\WaChat\Http\Controllers\AiAgentController::buildAiSettings($company));
    }

    /**
     * POST /superadmin/ai-test — ask the AI agent a question as any company, using the
     * superadmin's own session. Leaves no trace in that company's data (see
     * RagOrchestrator::answer()'s $isTest param) — no Contact/Lead, no lingering session.
     */
    public function aiTest(Request $request, \App\Modules\WaChat\Services\Rag\RagOrchestrator $rag): JsonResponse
    {
        $data = $request->validate([
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'query'      => ['required', 'string', 'max:2000'],
            'ai_config'  => ['nullable', 'array'],
            'use_rag'    => ['nullable', 'boolean'],
        ]);

        $result = $rag->answer(
            query:         $data['query'],
            contactPhone:  '00000000000',
            wahaSessionId: 'superadmin-test',
            companyId:     (int) $data['company_id'],
            aiConfig:      $data['ai_config'] ?? [],
            isTest:        true,
            useRag:        $data['use_rag'] ?? true,
        );

        return response()->json($result);
    }

    // ── WA Chat gateway token (open-wa) ──────────────────────────────────────────

    /** GET /superadmin/companies/{company}/wa-chat/status — live check against the gateway. */
    public function waChatStatus(Company $company, WaChatTokenService $waChatTokens): JsonResponse
    {
        return response()->json($waChatTokens->status($company));
    }

    /** POST /superadmin/companies/{company}/wa-chat/provision — mint a fresh gateway key. */
    public function waChatProvision(Company $company, WaChatTokenService $waChatTokens): JsonResponse
    {
        try {
            $waChatTokens->provision($company);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json([
            'message' => 'WA Chat token provisioned.',
            'status'  => $waChatTokens->status($company->fresh()),
        ]);
    }

    // ── Observability: API request log / activity feed ──────────────────────────

    public function apiLogs(Request $request, WaChatTokenService $waChatTokens): JsonResponse
    {
        if ($request->input('source') === 'backend_node') {
            return $this->backendNodeActivity($request, $waChatTokens);
        }

        return response()->json($this->superAdminService->apiLogs($request->all()));
    }

    public function apiLogStats(Request $request): JsonResponse
    {
        if ($request->input('source') === 'backend_node') {
            // Per-day/per-route breakdowns aren't worth proxying for this — the list view
            // (with its own total) already tells the story; the dashboard stays Laravel-only.
            return response()->json(['range_days' => 0, 'total_requests' => 0, 'error_count' => 0,
                'error_rate' => 0, 'avg_duration_ms' => 0, 'requests_today' => 0,
                'by_day' => [], 'top_companies' => [], 'top_routes' => [], 'status_breakdown' => []]);
        }

        return response()->json($this->superAdminService->apiLogStats($request->all()));
    }

    /** Live proxy — every action backend-node's own audit trail recorded, any severity. */
    private function backendNodeActivity(Request $request, WaChatTokenService $waChatTokens): JsonResponse
    {
        $perPage = max(1, (int) $request->input('per_page', 40));
        $page    = max(1, (int) $request->input('page', 1));

        try {
            // One company's own slice (its WA Chat sessions only) when company_id is given; the whole gateway otherwise.
            $result = $request->filled('company_id')
                ? $waChatTokens->gatewayAudit(Company::findOrFail((int) $request->input('company_id')), null, $perPage, ($page - 1) * $perPage)
                : $waChatTokens->gatewayActivity($perPage, ($page - 1) * $perPage);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $rows = collect($result['data'])->map(fn ($row) => [
            'id'          => $row['id'] ?? null,
            'created_at'  => $row['createdAt'] ?? null,
            'company'     => null,
            'user'        => !empty($row['apiKeyName']) ? ['name' => $row['apiKeyName']] : null,
            'actor_role'  => null,
            'method'      => $row['method'] ?? '—',
            'path'        => $row['path'] ?? ($row['sessionName'] ?? ''),
            'route_name'  => $row['action'] ?? null,
            'status_code' => $row['statusCode'] ?? (($row['severity'] ?? 'info') === 'error' ? 500 : 200),
            'duration_ms' => 0,
            'is_error'    => ($row['severity'] ?? 'info') === 'error',
        ])->values();

        return response()->json([
            'data'         => $rows,
            'total'        => $result['total'],
            'current_page' => $page,
            'per_page'     => $perPage,
            'last_page'    => (int) ceil(max($result['total'], 1) / $perPage),
        ]);
    }

    // ── Observability: error log (Laravel / frontend, stored — or backend_node, proxied live) ────

    public function errorLogs(Request $request, WaChatTokenService $waChatTokens): JsonResponse
    {
        if ($request->input('source') === 'backend_node') {
            return $this->backendNodeErrors($request, $waChatTokens);
        }
        if ($request->input('source') === 'permission') {
            return $this->permissionDenials($request);
        }

        return response()->json($this->superAdminService->errorLogs($request->all()));
    }

    public function showError(int $id): JsonResponse
    {
        return response()->json(['error' => $this->superAdminService->errorLog($id)]);
    }

    /**
     * "Permission denied" source: every 403 any company's staff hit (one row per person + call, repeats counted), in the error list's own shape plus
     * what the refusal needed and the plain-words fix. Filters: company_id, search (message / path / permission / person), status, from, to.
     */
    private function permissionDenials(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->input('per_page', 40)));
        $q = \App\Models\PermissionDenial::with('user:id,name')
            ->when($request->filled('company_id'), fn ($x) => $x->where('company_id', (int) $request->input('company_id')))
            ->when($request->filled('status'), fn ($x) => $x->where('status', $request->input('status')))
            ->when($request->filled('search'), function ($x) use ($request) {
                $t = '%' . $request->input('search') . '%';
                $x->where(fn ($w) => $w->where('message', 'like', $t)->orWhere('path', 'like', $t)->orWhere('required_permission', 'like', $t)->orWhere('actor_role', 'like', $t)
                    ->orWhereIn('user_id', \App\Models\User::where('name', 'like', $t)->pluck('id')));
            })
            ->when($request->filled('from'), fn ($x) => $x->whereDate('last_at', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($x) => $x->whereDate('last_at', '<=', $request->input('to')))
            ->orderByDesc('last_at')->orderByDesc('id');
        $page = $q->paginate($perPage, ['*'], 'page', max(1, (int) $request->input('page', 1)));
        $companies = Company::whereIn('id', $page->getCollection()->pluck('company_id')->filter()->unique())->pluck('name', 'id');

        $page->getCollection()->transform(fn ($d) => [
            'id' => $d->id, 'created_at' => ($d->last_at ?? $d->created_at)?->toIso8601String(),
            'company' => $d->company_id ? ['id' => $d->company_id, 'name' => $companies[$d->company_id] ?? '—'] : null,
            'user' => $d->user ? ['id' => $d->user->id, 'name' => $d->user->name] : null, 'actor_role' => $d->actor_role,
            'exception_class' => 'Permission denied', 'message' => $d->message ?: 'You do not have permission to perform this action.',
            'file' => $d->path, 'line' => null,
            'method' => $d->method, 'path' => $d->path, 'route_name' => $d->route_name, 'client' => $d->client, 'error_code' => $d->error_code,
            'required_permission' => $d->required_permission, 'solution' => $d->solution, 'hits' => (int) $d->hits, 'status' => $d->status,
            'solved_at' => $d->solved_at?->toIso8601String(),
        ]);
        return response()->json($page);
    }

    /** DELETE /superadmin/errors?source=laravel|frontend|backend_node — wipe that source's trail. */
    public function clearErrorLogs(Request $request, WaChatTokenService $waChatTokens): JsonResponse
    {
        $source = (string) $request->input('source', 'laravel');

        if ($source === 'backend_node') {
            try {
                $deleted = $waChatTokens->clearGatewayErrors();
            } catch (\Throwable $e) {
                return response()->json(['message' => $e->getMessage()], 502);
            }
            return response()->json(['message' => "Cleared {$deleted} gateway error log(s).", 'deleted' => $deleted]);
        }

        if ($source === 'permission') {
            $deleted = \App\Models\PermissionDenial::query()->delete();
            return response()->json(['message' => "Cleared {$deleted} permission-denied record(s).", 'deleted' => $deleted]);
        }

        $deleted = $this->superAdminService->clearErrorLogs($source);
        return response()->json(['message' => "Cleared {$deleted} error log(s).", 'deleted' => $deleted]);
    }

    /** Live proxy — nothing from backend-node's own audit trail is stored in Flowexa's DB. */
    private function backendNodeErrors(Request $request, WaChatTokenService $waChatTokens): JsonResponse
    {
        $perPage = max(1, (int) $request->input('per_page', 40));
        $page    = max(1, (int) $request->input('page', 1));

        try {
            $result = $request->filled('company_id')
                ? $waChatTokens->gatewayAudit(Company::findOrFail((int) $request->input('company_id')), 'error', $perPage, ($page - 1) * $perPage)
                : $waChatTokens->gatewayErrors($perPage, ($page - 1) * $perPage);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $rows = collect($result['data'])->map(fn ($row) => [
            'id'              => $row['id'] ?? null,
            'created_at'      => $row['createdAt'] ?? null,
            'company'         => null,
            'user'            => null,
            'actor_role'      => null,
            'exception_class' => $row['action'] ?? 'gateway_error',
            'message'         => $row['errorMessage'] ?: ($row['sessionName'] ?? $row['apiKeyName'] ?? '—'),
            'file'            => $row['sessionName'] ?? $row['apiKeyName'] ?? null,
            'line'            => null,
        ])->values();

        return response()->json([
            'data'         => $rows,
            'total'        => $result['total'],
            'current_page' => $page,
            'per_page'     => $perPage,
            'last_page'    => (int) ceil(max($result['total'], 1) / $perPage),
        ]);
    }

    // ── Observability: raw Laravel log file viewer ────────────────────────────────

    public function systemLogFiles(): JsonResponse
    {
        return response()->json(['files' => $this->superAdminService->systemLogFiles()]);
    }

    public function systemLog(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file'   => ['required', 'string', 'max:100'],
            'lines'  => ['sometimes', 'integer', 'min:10', 'max:2000'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        return response()->json($this->superAdminService->systemLog(
            $data['file'],
            (int) ($data['lines'] ?? 300),
            $data['search'] ?? null
        ));
    }

    /** DELETE /superadmin/system-log — truncate a log file in place. */
    public function clearSystemLog(Request $request): JsonResponse
    {
        $data = $request->validate(['file' => ['required', 'string', 'max:100']]);

        $ok = $this->superAdminService->clearSystemLog($data['file']);

        return $ok
            ? response()->json(['message' => "{$data['file']} cleared."])
            : response()->json(['message' => 'File not found.'], 404);
    }

    public function updateStatus(UpdateCompanyStatusRequest $request, Company $company): JsonResponse
    {
        $c = $this->superAdminService->updateStatus($company, UpdateCompanyStatusDTO::fromRequest($request->validated()));
        return response()->json(['message' => "Company status set to {$c->status}.", 'company' => $c]);
    }

    public function deleteCompany(Company $company): JsonResponse
    {
        $this->superAdminService->deleteCompany($company);
        return response()->json(['message' => 'Company deleted.']);
    }

    public function topUp(TopUpRequest $request, Company $company): JsonResponse
    {
        $result = $this->superAdminService->topUp($company, TopUpDTO::fromRequest($request->validated()));
        return response()->json(['message' => "Credited {$result['credited']} messages.", 'balance' => $result['balance']]);
    }

    public function impersonate(Company $company): JsonResponse
    {
        $token = $this->superAdminService->impersonate($company);
        return response()->json([
            'message'      => "Impersonating {$company->name}.",
            'access_token' => $token,
            'token_type'   => 'bearer',
        ]);
    }

    public function plans(): JsonResponse
    {
        return response()->json(['plans' => $this->superAdminService->plans()]);
    }

    public function createPlan(Request $request): JsonResponse
    {
        $request->validate([
            'name'           => ['required', 'string', 'max:50'],
            'messages_limit' => ['required', 'integer', 'min:1'],
            'price'          => ['required', 'numeric', 'min:0'],
            'features'       => ['nullable', 'array'],
            'is_active'      => ['nullable', 'boolean'],
        ]);
        $plan = $this->superAdminService->createPlan($request->all());
        return response()->json(['message' => 'Plan created.', 'plan' => $plan], 201);
    }

    public function updatePlan(Request $request, Plan $plan): JsonResponse
    {
        $request->validate([
            'name'           => ['sometimes', 'string', 'max:50'],
            'messages_limit' => ['sometimes', 'integer', 'min:10'],
            'price'          => ['sometimes', 'numeric', 'min:0'],
            'features'       => ['nullable', 'array'],
            'is_active'      => ['nullable', 'boolean'],
        ]);
        $p = $this->superAdminService->updatePlan($plan, $request->all());
        return response()->json(['message' => 'Plan updated.', 'plan' => $p]);
    }

    public function users(Request $request): JsonResponse
    {
        return response()->json($this->superAdminService->users($request->all()));
    }

    public function exitImpersonation(\Illuminate\Http\Request $request): \Illuminate\Http\JsonResponse
    {
        // The superadmin's original token is passed as X-Original-Token header
        // set by frontend when impersonating
        $originalToken = $request->header('X-Original-Token');
        if (!$originalToken) {
            return response()->json(['message' => 'No original token found.'], 422);
        }
        return response()->json([
            'message'      => 'Returned to superadmin account.',
            'access_token' => $originalToken,
        ]);
    }


    /** The full permission catalogue from the DB, grouped. */
    private function permissionCatalogue(): array
    {
        return \App\Models\Permission::orderBy('sort_order')->orderBy('key')->get()
            ->groupBy('group')
            ->map(fn ($g) => $g->map(fn ($p) => [
                'key'   => $p->key,
                'label' => $p->label,
                'type'  => $p->type,
            ])->values())
            ->toArray();
    }

    /**
     * GET /superadmin/permissions — the global role editor.
     *
     * Only system roles (company_id IS NULL) are managed here. Per-company
     * roles have their own editor at /superadmin/companies/{company}/permissions.
     */
    public function permissions(): \Illuminate\Http\JsonResponse
    {
        $roles = \App\Models\Role::whereNull('company_id')
            ->orderBy('sort_order')->orderBy('id')
            ->withCount('users')
            ->get()
            ->map(fn ($r) => [
                'id'          => $r->id,
                'name'        => $r->name,
                'label'       => $r->label,
                'description' => $r->description,
                'company'     => null,
                'company_id'  => null,
                'is_system'   => (bool) $r->is_system,
                'protected'   => in_array($r->name, self::PROTECTED_ROLE_NAMES, true),
                'user_count'  => $r->users_count,
                'permissions' => $r->permissions ?? [],
            ]);

        return response()->json([
            'roles'           => $roles,
            'catalogue'       => $this->permissionCatalogue(),
            'all_permissions' => \App\Models\Permission::pluck('key')->all(),
        ]);
    }

    /** GET /superadmin/companies/{company}/permissions — company-scoped editor. */
    public function companyPermissions(Company $company): \Illuminate\Http\JsonResponse
    {
        $roles = \App\Models\Role::where('company_id', $company->id)
            ->orderBy('sort_order')->orderBy('id')->get()->map(fn ($r) => [
                'id'          => $r->id,
                'name'        => $r->name,
                'label'       => $r->label,
                'is_system'   => $r->is_system,
                'protected'   => in_array($r->name, ['superadmin', 'owner'], true),
                'permissions' => $r->permissions ?? [],
                'user_count'  => $r->users()->count(),
            ]);

        return response()->json([
            'company'   => ['id' => $company->id, 'name' => $company->name],
            'catalogue' => $this->permissionCatalogue(),
            'roles'     => $roles,
        ]);
    }

    /** PUT /superadmin/companies/{company}/roles/{role}/permissions */
    public function updateCompanyRolePermissions(\Illuminate\Http\Request $request, Company $company, int $roleId): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['permissions' => ['present', 'array'], 'permissions.*' => ['string']]);

        $role = \App\Models\Role::where('company_id', $company->id)->findOrFail($roleId);
        if (in_array($role->name, ['superadmin', 'owner'], true)) {
            return response()->json(['message' => 'The superadmin and owner roles always have full access.'], 422);
        }

        $ids = \App\Models\Permission::whereIn('key', $data['permissions'])->pluck('id')->all();
        $role->syncPermissions($ids); // updates both the pivot and the JSON column

        return response()->json(['message' => 'Permissions updated.', 'role' => $role->fresh()]);
    }

    /** POST /superadmin/companies/{company}/permissions/resync — rebuild default system roles for the company. */
    public function resyncCompanyPermissions(Company $company): \Illuminate\Http\JsonResponse
    {
        $permMap = \App\Models\Permission::pluck('id', 'key');
        $roleDefs = (new \Database\Seeders\PermissionsSeeder())->rolePermissions($permMap->keys()->all());

        foreach (\App\Models\Role::where('company_id', $company->id)->where('is_system', true)->get() as $role) {
            $keys = $roleDefs[$role->name] ?? null;
            if ($keys === null) {
                continue;
            }
            $valid = array_values(array_unique(array_filter($keys, fn ($k) => $permMap->has($k))));
            $role->syncPermissions(array_values($permMap->only($valid)->all()));
        }

        return response()->json(['message' => 'Default role permissions re-applied for this company.']);
    }

    /**
     * PUT /superadmin/permissions/{roleId} — update a system role's permissions.
     *
     * Only global roles (company_id IS NULL) are editable here; superadmin and
     * owner are locked to full access. Submitted keys are checked against the
     * catalogue: unknown-and-new keys are rejected, while legacy keys already
     * on the role are preserved (some route middleware still checks those).
     */
    public function updatePermissions(\Illuminate\Http\Request $request, int $roleId): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'permissions'   => ['present', 'array'],
            'permissions.*' => ['string'],
        ]);

        $role = \App\Models\Role::whereNull('company_id')->find($roleId);
        if (! $role) {
            return response()->json(['message' => 'System role not found.'], 404);
        }

        if (in_array($role->name, self::PROTECTED_ROLE_NAMES, true)) {
            return response()->json([
                'message' => ucfirst($role->name) . ' always has full access and cannot be edited.',
            ], 403);
        }

        $submitted     = array_values(array_unique($data['permissions']));
        $catalogueKeys = \App\Models\Permission::pluck('id', 'key');   // key => id
        $existingKeys  = $role->permissions ?? [];

        $unknownNew = array_values(array_filter(
            $submitted,
            fn ($k) => ! $catalogueKeys->has($k) && ! in_array($k, $existingKeys, true)
        ));

        // Pivot table: only real catalogue permissions.
        $permIds = $catalogueKeys->only($submitted)->values()->all();
        $role->permissionRelations()->sync($permIds);

        // JSON column: catalogue keys + any legacy key that is still submitted.
        $jsonKeys = array_values(array_filter(
            $submitted,
            fn ($k) => $catalogueKeys->has($k) || in_array($k, $existingKeys, true)
        ));
        $role->update(['permissions' => $jsonKeys]);

        return response()->json([
            'message'         => 'Permissions updated.',
            'role'            => [
                'id'          => $role->id,
                'name'        => $role->name,
                'label'       => $role->label,
                'permissions' => $role->permissions ?? [],
            ],
            'ignored_unknown' => $unknownNew,
        ]);
    }
}
