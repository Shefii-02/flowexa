<?php

namespace App\Modules\WaChat\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\WaChat\Models\AutomationRule;
use App\Modules\WaChat\Models\AutomationLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AutomationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $companyId = Auth::user()->company_id;

        $rules = AutomationRule::where('company_id', $companyId)
            ->orderBy('priority', 'desc')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($rules);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            // Nullable: no session picked means the rule applies to every one of the company's
            // WA Chat sessions (mirrors WA Cloud's wa_phone_number_id === null == "all numbers" —
            // see WaCloudAutomationEngine::numberMatches), not "no session at all".
            'session_id'       => 'nullable|string',
            'rule_type'        => 'required|in:welcome_message,out_of_office,lead_qualifier,follow_up_reminder,follow_up_agent,keyword_trigger,inactivity_trigger',
            'name'             => 'required|string|max:120',
            'conditions'       => 'nullable|array',
            'actions'          => 'required|array',
            'keywords'         => 'nullable|array',
            'priority'         => 'integer|min:0|max:100',
            'is_active'        => 'boolean',
            'schedule_start'   => 'nullable|date_format:H:i',
            'schedule_end'     => 'nullable|date_format:H:i',
            'schedule_days'    => 'nullable|array',
            'delay_hours'      => 'nullable|integer|min:1',
            'inactivity_hours' => 'nullable|integer|min:1',
        ]);

        $rule = AutomationRule::create(array_merge($data, [
            'company_id' => Auth::user()->company_id,
        ]));

        return response()->json($rule, 201);
    }

    public function show(int $id): JsonResponse
    {
        $rule = AutomationRule::where('id', $id)
            ->where('company_id', Auth::user()->company_id)
            ->firstOrFail();

        return response()->json($rule);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $rule = AutomationRule::where('id', $id)
            ->where('company_id', Auth::user()->company_id)
            ->firstOrFail();

        $data = $request->validate([
            'session_id'       => 'sometimes|nullable|string',
            'rule_type'        => 'sometimes|in:welcome_message,out_of_office,lead_qualifier,follow_up_reminder,follow_up_agent,keyword_trigger,inactivity_trigger',
            'name'             => 'sometimes|string|max:120',
            'conditions'       => 'nullable|array',
            'actions'          => 'sometimes|array',
            'keywords'         => 'nullable|array',
            'priority'         => 'integer|min:0|max:100',
            'is_active'        => 'boolean',
            'schedule_start'   => 'nullable|date_format:H:i',
            'schedule_end'     => 'nullable|date_format:H:i',
            'schedule_days'    => 'nullable|array',
            'delay_hours'      => 'nullable|integer|min:1',
            'inactivity_hours' => 'nullable|integer|min:1',
        ]);

        $rule->update($data);

        return response()->json($rule);
    }

    public function destroy(int $id): JsonResponse
    {
        $rule = AutomationRule::where('id', $id)
            ->where('company_id', Auth::user()->company_id)
            ->firstOrFail();

        $rule->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    public function logs(Request $request): JsonResponse
    {
        $companyId = Auth::user()->company_id;

        $logs = AutomationLog::where('company_id', $companyId)
            ->when($request->rule_id,  fn($q) => $q->where('rule_id', $request->rule_id))
            ->when($request->status,   fn($q) => $q->where('status', $request->status))
            ->when($request->rule_type, fn($q) => $q->where('rule_type', $request->rule_type))
            ->when($request->session_id, fn($q) => $q->where('session_id', $request->session_id))
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        return response()->json($logs);
    }

    /**
     * GET /wa-agent/automations/ai-status — how WA Chat is answering right now: the response method, whether the AI can run
     * (provider key, playbook, schedule), the open-wa sessions + webhook state, and what the AI / automations did recently.
     */
    public function aiStatus(): JsonResponse
    {
        $company = Auth::user()->company;
        $cid     = (int) $company->id;
        $mode    = $company->settings['response_mode_wa_chat'] ?? 'manual';
        $sched   = $company->settings['response_schedule_wa_chat'] ?? ['mode' => 'always'];
        $playbook = \App\Modules\WaChat\Models\AgentPlaybook::resolveFor($cid, null, 'wa_chat');

        $sessions = \App\Modules\WaChat\Models\WahaSession::where('company_id', $cid)->orderBy('id')->get()->map(fn ($s) => [
            'name' => $s->display_name ?: $s->session_name, 'status' => $s->status, 'engine' => $s->engine, 'last_seen_at' => $s->last_seen_at?->toIso8601String(),
        ])->values();
        // one common webhook serves every session — nothing to set up per company; what matters is that messages are arriving through it
        $lastIn = \App\Models\MessageLog::where('company_id', $cid)->where('channel', 'wa_chat')->where('direction', 'inbound')->max('created_at');

        $since = now()->subDay();
        $ai24  = AutomationLog::where('company_id', $cid)->where('rule_type', 'ai_agent')->where('created_at', '>=', $since)
            ->selectRaw('action_taken, count(*) c')->groupBy('action_taken')->pluck('c', 'action_taken');
        $recent = AutomationLog::where('company_id', $cid)->whereIn('rule_type', ['ai_agent', 'welcome_message', 'out_of_office', 'keyword_trigger', 'lead_qualifier'])
            ->orderByDesc('id')->limit(15)->get(['id', 'rule_type', 'action_taken', 'contact_phone', 'status', 'trigger_data', 'created_at'])
            ->map(fn ($l) => ['id' => $l->id, 'type' => $l->rule_type, 'event' => $l->rule_type === 'ai_agent' ? $l->action_taken : $l->rule_type, 'phone' => $l->contact_phone,
                'status' => $l->status, 'detail' => $l->trigger_data['reason'] ?? null, 'at' => $l->created_at?->toIso8601String()])->values();

        return response()->json(['data' => [
            'response_mode' => $mode,
            'schedule'      => $sched,
            'ai_active_now' => $mode === 'ai_agent' && $company->responseModeAllows('wa_chat', 'ai_agent'),
            'ai_key'        => app(\App\Modules\WaChat\Services\Rag\LlmClient::class)->isConfigured($company),
            'playbook'      => $playbook ? ['id' => $playbook->id, 'name' => $playbook->agent_name ?: $playbook->template_key, 'active' => (bool) $playbook->is_active] : null,
            'sessions'      => $sessions,
            'webhook'       => ['common' => true, 'last_received_at' => $lastIn ? \Illuminate\Support\Carbon::parse($lastIn)->toIso8601String() : null],
            'activity_24h'  => ['greetings' => (int) ($ai24['greeting_sent'] ?? 0), 'handoffs' => (int) ($ai24['escalated'] ?? 0), 'outside_hours' => (int) ($ai24['outside_ai_schedule'] ?? 0),
                'qualified' => (int) ($ai24['qualification_complete'] ?? 0), 'ai_unavailable' => (int) ($ai24['llm_unavailable'] ?? 0)],
            'recent'        => $recent,
            'settings'      => [
                'welcome_after_hours' => (int) ($company->settings['welcome_after_hours'] ?? 72), 'welcome_message' => $company->settings['welcome_message'] ?? '', 'welcome_message_returning' => $company->settings['welcome_message_returning'] ?? '', 'greeting_default_name' => $company->settings['greeting_default_name'] ?? '',
                'ai_handoff_in_hours_message' => $company->settings['ai_handoff_in_hours_message'] ?? '', 'ai_handoff_after_hours_message' => $company->settings['ai_handoff_after_hours_message'] ?? '',
                'ai_lead_label' => $company->settings['ai_lead_label'] ?? 'AI Lead', 'ai_lead_category' => $company->settings['ai_lead_category'] ?? '',
            ],
            'defaults'      => ['welcome_new' => \App\Modules\WaChat\Services\Agent\ConversationFlow::DEFAULT_WELCOME_NEW, 'welcome_back' => \App\Modules\WaChat\Services\Agent\ConversationFlow::DEFAULT_WELCOME_BACK, 'in_hours' => \App\Modules\WaChat\Services\Agent\ConversationFlow::DEFAULT_IN_HOURS_MESSAGE, 'after_hours' => \App\Modules\WaChat\Services\Agent\ConversationFlow::DEFAULT_AFTER_HOURS_MESSAGE],
        ]]);
    }

    public function toggleActive(int $id): JsonResponse
    {
        $rule = AutomationRule::where('id', $id)
            ->where('company_id', Auth::user()->company_id)
            ->firstOrFail();

        $rule->update(['is_active' => !$rule->is_active]);

        return response()->json($rule);
    }
}
