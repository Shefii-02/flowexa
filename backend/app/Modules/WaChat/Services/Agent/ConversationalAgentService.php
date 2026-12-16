<?php

namespace App\Modules\WaChat\Services\Agent;

use App\Jobs\AnalyzeConversation;
use App\Jobs\NotifyStaffAiHandoff;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CrmTask;
use App\Models\Lead;
use App\Models\LeadAssignmentRule;
use App\Models\LeadEvent;
use App\Models\ContactLabel;
use App\Modules\WaChat\Models\AgentPlaybook;
use App\Modules\WaChat\Models\AiAgentSession;
use App\Modules\WaChat\Models\AutomationLog;
use App\Modules\WaChat\Models\AutomationRule;
use App\Modules\WaChat\Services\Rag\EvidenceCollector;
use App\Modules\WaChat\Services\Rag\LlmClient;
use App\Modules\WaChat\Services\Rag\PlannerAgent;
use App\Services\AgentScheduleChecker;
use App\Services\LeadAssignment\LeadAssignmentEngine;
use Illuminate\Support\Facades\Log;

/**
 * The channel-neutral brain: greeting → guided qualification (slot filling with
 * knowledge-base answers interleaved) → lead handoff. One entry point, called by
 * both the open-wa and Meta Cloud webhooks.
 */
class ConversationalAgentService
{
    public function __construct(
        private readonly AgentGatewayFactory $gateways,
        private readonly AgentTurnPlanner    $planner,
        private readonly EvidenceCollector   $evidence,
        private readonly PlannerAgent        $subQueryPlanner,
        private readonly LeadAssignmentEngine $assignmentEngine,
        private readonly FollowupTaskScheduler $followupScheduler,
        private readonly VoiceService          $voiceService,
        private readonly LlmClient             $llm,
    ) {}

    /** @return bool  true if the agent handled the message (caller should stop). */
    public function handle(AgentInbound $in): bool
    {
        if (\App\Support\CompanyLock::blocked((int) $in->companyId)) return false;   // plan ended: the AI agent does not answer
        if ($in->fromGroup || !$in->hasText()) {
            return false;
        }

        $playbook = $in->playbookId
            ? AgentPlaybook::where('company_id', $in->companyId)->where('is_active', true)->find($in->playbookId)
            : AgentPlaybook::resolveFor($in->companyId, $in->sessionRef, $in->channel === 'meta_cloud' ? 'wa_cloud' : 'wa_chat');
        if (!$playbook) {
            return false;
        }

        // WA Cloud only: this number is handed off to the legacy Flow Builder instead of the
        // conversational AI agent. Return false with NO side effects (no fallback message, no
        // CrmTask) — unlike 'manual', this isn't an unhandled message, the caller's flow-builder
        // routing (WebhookService::handleInbound) picks it up right after this call returns.
        if (($playbook->ai_schedule_mode ?? null) === 'chatbot') {
            return false;
        }

        // The AI agent's own on/off schedule — separate from staff working hours, since a
        // company might want the AI running 24/7 on one WA session but only during set hours
        // on another (or on Instagram). Configured per playbook (which is itself scoped per
        // WA session/number, or company-wide as the default).
        // A reply-routing step with an explicit playbook has its OWN schedule (the chain decides when the AI is on),
        // so the playbook's built-in schedule must not silently veto it.
        if (!$in->playbookId && !AgentScheduleChecker::isActiveNow(
            $playbook->ai_schedule_mode ?? 'always',
            $playbook->ai_schedule_days,
            $playbook->ai_schedule_start,
            $playbook->ai_schedule_end,
            $playbook->ai_schedule_timezone,
            $playbook->ai_schedule_hours,
        )) {
            return $this->handleOutsideSchedule($in, $playbook);
        }

        try {
            return $this->run($in, $playbook);
        } catch (\Throwable $e) {
            Log::error("ConversationalAgentService error (company {$in->companyId}): " . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return false;
        }
    }

    /**
     * The AI agent is outside its configured hours — don't run the AI turn at all, but still
     * capture the lead, tell the customer honestly, and create a CrmTask + live notification
     * for a staff member so the message doesn't just sit unanswered until someone happens to
     * check the inbox.
     */
    private function handleOutsideSchedule(AgentInbound $in, AgentPlaybook $playbook): bool
    {
        $company = Company::find($in->companyId);
        if (!$company) {
            return false;
        }

        $gateway = $this->gateways->for($in->channel);
        $contact = $this->ensureContactAndLead($in);

        $message = $playbook->fallback_transfer_message
            ?: "Thanks for reaching out! We're outside our usual reply hours right now — our team will get back to you as soon as we're back.";
        $gateway->sendText($in->companyId, $in->sessionRef, $this->replyTo($in), $message);

        $staff = $this->assignmentEngine->roundRobinPick($company);
        $task  = CrmTask::create([
            'company_id'  => $company->id,
            'contact_id'  => $contact->id,
            'assigned_to' => $staff?->id,
            'title'       => 'Customer messaged outside AI agent hours',
            'description' => "Phone: {$in->phone}. Message: \"{$in->text}\"",
            'type'        => 'whatsapp',
            'priority'    => 'medium',
            'status'      => 'open',
            'due_at'      => now(),
        ]);

        if ($staff) {
            dispatch(new NotifyStaffAiHandoff($task->id, $staff->id));
        }

        $this->log($in, $playbook, 'outside_ai_schedule', ['task_id' => $task->id]);

        return true;
    }

    private function run(AgentInbound $in, AgentPlaybook $playbook): bool
    {
        $gateway = $this->gateways->for($in->channel);

        // A conversation already handed to the team stays with the team: while it is still inside the conversation window the AI
        // does not answer (and does not greet again) — the staff member replies. After the window it is a new conversation.
        $company = Company::find($in->companyId);
        $handed  = AiAgentSession::where('company_id', $in->companyId)->where('contact_phone', $in->phone)->latest('id')->first();
        if ($company && $handed && $handed->status === 'transferred'
            && $handed->last_message_at && $handed->last_message_at->gt(now()->subHours(ConversationFlow::windowHours($company)))) {
            $handed->update(['last_message_at' => now()]);   // keeps the hand-over alive while the customer keeps writing
            $this->log($in, $playbook, 'ai_paused_handed_to_team', ['reason' => 'This chat was handed to the team — the AI stays quiet until it is closed or ' . ConversationFlow::windowHours($company) . ' h pass without a message.']);
            return false;
        }

        [$session, $isNew] = $this->resumeOrOpenSession($in, $playbook);

        // ── New conversation: greet, open a lead, ask the first question ──────
        if ($isNew) {
            // Only an agent whose job includes leads opens one; a support/HR agent just talks.
            $contact   = $playbook->can('leads') ? $this->ensureContactAndLead($in) : null;
            $returning  = $this->isReturning($in, $session->id);
            $company    = Company::find($in->companyId);
            $ownNew     = $company ? (string) ConversationFlow::setting($company, 'welcome_message', ConversationFlow::DEFAULT_WELCOME_NEW) : ConversationFlow::DEFAULT_WELCOME_NEW;
            $ownBack    = $company ? (string) ConversationFlow::setting($company, 'welcome_message_returning', ConversationFlow::DEFAULT_WELCOME_BACK) : ConversationFlow::DEFAULT_WELCOME_BACK;
            $greeting   = $returning
                ? ($playbook->greeting_returning ?: $playbook->greeting_new ?: $ownBack ?: $ownNew)
                : ($playbook->greeting_new ?: $ownNew);
            $greeting   = $greeting ?: ConversationFlow::DEFAULT_WELCOME_NEW;
            // {name} → the saved name when the customer is known, else the company's default ("there")
            $greeting = $company ? ConversationFlow::personalize((string) $greeting, $company, $contact ?? Contact::where('company_id', $in->companyId)->where('phone', $in->phone)->first(), $in->phone) : (string) $greeting;

            $this->sendAndRecord($gateway, $in, $session, $greeting, 'assistant');
            $this->log($in, $playbook, 'greeting_sent', ['returning' => $returning]);
        }

        // ── Escalation keywords: hand to a human immediately ─────────────────
        if ($this->matchesEscalationKeyword($playbook, $in->text)) {
            return $this->escalate($gateway, $in, $session, $playbook, 'keyword');
        }

        // ── Retrieve knowledge-base context for this message ─────────────────
        $kbContext = '';
        $kbHits    = 0;
        if ($playbook->can('answer_questions')) {
            $subQueries = $this->subQueryPlanner->decompose($in->text);
            $ids        = $playbook->knowledgeBaseIds();   // this agent's own documents + the shared ones, never another agent's
            $found      = $ids ? $this->evidence->collect($subQueries, $in->companyId, $ids) : [];
            $kbContext  = $this->evidence->buildContext($found);
            $kbHits     = count($found);
        }

        // ── One LLM call: reply + slot extraction + flags ────────────────────
        $slots = $session->collected_slots ?? [];
        $customerType = $this->customerType($in);
        $intent = $session->ai_config['intent'] ?? null;
        $plan  = $this->planner->plan(
            company:        $session->company,
            playbook:       $playbook,
            collectedSlots: $slots,
            history:        $session->conversation_history ?? [],
            userMessage:    $in->text,
            kbContext:      $kbContext,
            customerType:   $customerType,
            intent:         $intent,
            customerContext: $this->customerContext($in, $session),
        );

        if (!$plan) {
            // The AI call itself failed (no provider key, a rejected key / quota, a timeout …) — so nothing could be answered from the
            // knowledge base. Say why in the Activity table, and hand the chat to the team ONCE (office-hours aware) instead of sending the
            // same stock line after every message.
            $this->logFailure($in, 'llm_unavailable', (string) (\App\Modules\WaChat\Services\Rag\LlmClient::$lastError ?: 'The AI provider did not answer.'));
            return $this->escalate($gateway, $in, $session, $playbook, 'ai_unavailable');
        }
        $this->log($in, $playbook, 'ai_replied', ['kb_chunks' => $kbHits, 'intent' => $intent, 'customer' => $customerType]);

        // Merge newly extracted slots (never overwrite an existing answer).
        foreach ($plan['extracted_slots'] as $key => $value) {
            if ($value !== '' && $value !== null && !array_key_exists($key, $slots)) {
                $slots[$key] = is_scalar($value) ? (string) $value : json_encode($value);
            }
        }

        // the enquiry type (admission, technical support …) the AI worked out — only a type the agent's questions know
        if (!$intent && !empty($plan['intent']) && in_array($plan['intent'], $playbook->intents(), true)) {
            $intent = $plan['intent'];
            $session->ai_config = array_merge($session->ai_config ?? [], ['intent' => $intent]);
            $this->log($in, $playbook, 'intent_detected', ['intent' => $intent, 'customer' => $customerType]);
        }

        $session->fill([
            'collected_slots'  => $slots,
            'detected_language'=> $plan['language'] ?: $session->detected_language,
            'detected_style'   => $plan['style'] ?: $session->detected_style,
        ]);

        $this->sendAndRecord($gateway, $in, $session, $plan['reply'], 'assistant', $in->text);

        // ── Outcomes ────────────────────────────────────────────────────────
        // Customer explicitly asked to be contacted later, rather than right now — schedule it
        // regardless of what else happens this turn (human handoff / qualification below).
        if ($plan['followup']['requested'] && $playbook->can('followup_tasks')) {
            $this->scheduleRequestedFollowup($in, $plan['followup']);
        }

        if ($plan['wants_human'] || ($plan['unsatisfied'] ?? false)) {
            return $this->escalate($gateway, $in, $session, $playbook, ($plan['unsatisfied'] ?? false) ? 'unsatisfied' : 'requested', sendMessage: ($plan['unsatisfied'] ?? false));
        }

        $missing = $playbook->missingRequiredSlots($slots, $customerType, $intent);
        if (!$playbook->can('qualify')) {
            return true;   // this agent only answers — no qualification flow, no lead hand-off
        }
        if ($plan['qualification_done'] || empty($missing)) {
            $this->completeQualification($in, $session, $playbook);
        } else {
            $session->update(['qualification_status' => 'in_progress']);
        }

        return true;
    }

    /** The active "Welcome Message" Automation Rule's text for this session, if one exists. */
    private function welcomeRuleMessage(AgentInbound $in): ?string
    {
        $rule = AutomationRule::where('company_id', $in->companyId)
            ->where('rule_type', 'welcome_message')
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('session_id')->orWhere('session_id', $in->sessionRef))
            ->orderByRaw('session_id IS NULL')
            ->first();

        foreach ($rule?->actions ?? [] as $action) {
            if (($action['type'] ?? '') === 'send_message' && !empty($action['message'])) {
                return $action['message'];
            }
        }

        return null;
    }

    // ── Session ─────────────────────────────────────────────────────────────

    private function resumeOrOpenSession(AgentInbound $in, AgentPlaybook $playbook): array
    {
        $session = AiAgentSession::where('company_id', $in->companyId)
            ->where('waha_session_id', $in->sessionRef)
            ->where('contact_phone', $in->phone)
            ->where('status', 'active')
            ->latest()
            ->first();

        if ($session) {
            $company = Company::find($in->companyId);
            $quiet   = $company && $session->last_message_at && $session->last_message_at->lt(now()->subHours(ConversationFlow::windowHours($company)));
            if (!$quiet) {
                return [$session, false];
            }
            $session->update(['status' => 'closed']);   // nothing said for the whole window — this message opens a new conversation
        }

        $session = AiAgentSession::create([
            'company_id'           => $in->companyId,
            'playbook_id'          => $playbook->id,
            'waha_session_id'      => $in->sessionRef,
            'contact_phone'        => $in->phone,
            'status'               => 'active',
            'conversation_history' => [],
            'collected_slots'      => [],
            'qualification_status' => 'in_progress',
            'ai_config'            => ['channel' => $in->channel],
            'last_message_at'      => now(),
        ]);

        return [$session, true];
    }

    /**
     * What the AI knows before it answers: the customer's saved name, their lead stage / category, and the last messages of any EARLIER chat
     * with them (older than this conversation) — so it carries on instead of starting from nothing.
     */
    private function customerContext(AgentInbound $in, AiAgentSession $session): string
    {
        try {
            $lines   = [];
            $contact = Contact::where('company_id', $in->companyId)->where('phone', $in->phone)->first();
            if ($name = ConversationFlow::knownName($contact)) { $lines[] = "Name: {$name}"; }
            if ($contact) {
                $lead = Lead::where('company_id', $in->companyId)->where('contact_id', $contact->id)->latest('id')->first();
                if ($lead) { $lines[] = "Lead: stage {$lead->stage}" . ($lead->category ? ", category {$lead->category}" : ''); }
                $labels = $contact->labels()->pluck('name')->all();
                if ($labels) { $lines[] = 'Labels: ' . implode(', ', $labels); }
            }
            $prior = \App\Models\MessageLog::where('company_id', $in->companyId)->where('phone', $in->phone)
                ->where('channel', $in->channel === 'meta_cloud' ? 'wa_cloud' : 'wa_chat')
                ->where('created_at', '<', $session->created_at)->whereNotNull('content')->orderByDesc('id')->limit(12)->get(['direction', 'content', 'created_at'])->reverse();
            if ($prior->isNotEmpty()) {
                $lines[] = 'Earlier chat (oldest first):';
                foreach ($prior as $m) {
                    $text = is_string($m->content) ? $m->content : json_encode($m->content);
                    $lines[] = ($m->direction === 'inbound' ? 'Customer' : 'We') . ' (' . $m->created_at->format('d M') . '): ' . mb_substr(trim($text), 0, 200);
                }
            }

            return implode("\n", $lines);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** 'existing' when this contact has a won / enrolled lead (a customer already), else 'new'. */
    private function customerType(AgentInbound $in): string
    {
        $contact = Contact::where('company_id', $in->companyId)->where('phone', $in->phone)->first();
        if (!$contact) { return 'new'; }
        $won = \App\Modules\Lead\Services\LeadStageService::keysOfType($in->companyId, 'won') ?: ['enrolled'];

        return Lead::where('company_id', $in->companyId)->where('contact_id', $contact->id)->whereIn('stage', $won)->exists() ? 'existing' : 'new';
    }

    private function isReturning(AgentInbound $in, int $currentSessionId): bool
    {
        return AiAgentSession::where('company_id', $in->companyId)
            ->where('contact_phone', $in->phone)
            ->where('id', '!=', $currentSessionId)
            ->exists();
    }

    // ── Sending + history ───────────────────────────────────────────────────

    /**
     * Where the reply goes: the exact chat the message came from ("…@c.us" or a privacy id "…@lid"). Rebuilding "<digits>@c.us" from
     * the phone fails for a privacy-id chat — WhatsApp Web has no such chat — and the AI's reply is then marked Failed.
     */
    private function replyTo(AgentInbound $in): string
    {
        return $in->chatId && str_contains($in->chatId, '@') ? $in->chatId : $in->phone;
    }

    private function sendAndRecord(
        $gateway, AgentInbound $in, AiAgentSession $session,
        string $reply, string $role, ?string $userMessage = null
    ): void {
        // How the AI replies (text vs. voice) is controlled entirely by whether the inbound
        // message that triggered this turn was itself a voice note — understanding a voice note
        // always works (see WahaSessionController::resolveVoiceTranscript() and
        // WebhookService::resolveVoiceTranscript()) regardless of this. Synthesis failure (no
        // OpenAI key, a transient API error) falls back to a plain text reply rather than
        // leaving the customer without an answer.
        $sentAsVoice = false;
        if ($in->type === 'voice') {
            $company = Company::find($in->companyId);
            $audio   = $company ? $this->voiceService->synthesize($reply, $company) : null;
            if ($audio !== null) {
                $url = $this->voiceService->storePublicly($audio, $in->companyId, 'mp3', true);
                $sentAsVoice = $gateway->sendAudio($in->companyId, $in->sessionRef, $this->replyTo($in), $url);
            }
        }
        if (!$sentAsVoice) {
            $sent = $gateway->sendText($in->companyId, $in->sessionRef, $this->replyTo($in), $reply);
            if (!$sent) {
                $this->logFailure($in, 'reply_not_sent', 'The gateway did not accept the reply to ' . $this->replyTo($in) . ' — see Webhook Logs / the server log for its answer.');
            }
        }

        $history = $session->conversation_history ?? [];
        if ($userMessage !== null) {
            $history[] = ['role' => 'user', 'content' => $userMessage];
        }
        $history[] = ['role' => $role, 'content' => $reply];
        if (count($history) > 24) {
            $history = array_slice($history, -24);
        }

        $session->conversation_history = $history;
        $session->last_message_at      = now();
        $session->save();
    }

    // ── Contact + Lead ──────────────────────────────────────────────────────

    private function ensureContactAndLead(AgentInbound $in): Contact
    {
        // A company can run several WhatsApp Cloud numbers and WA Chat sessions at once —
        // "Lead Source" says which channel, "Lead Origin" says which specific one.
        $source = $in->channel === 'open_wa' ? 'wa_chat' : 'whatsapp_cloud';
        [$originType, $originId, $originLabel] = $this->resolveOrigin($in);

        $contact = Contact::forPhone($in->companyId, $in->phone, ['name' => $in->phone, 'source' => $source], $in->chatId);

        $hasOpenLead = Lead::where('company_id', $in->companyId)
            ->where('contact_id', $contact->id)
            ->whereNotIn('stage', ['enrolled', 'lost', 'disqualified'])
            ->exists();

        if (!$hasOpenLead && !\App\Services\LeadSourceGate::intercept($in->companyId, $contact->id, $source, ['origin_type' => $originType, 'origin_id' => $originId, 'origin_label' => $originLabel, 'notes' => 'Auto-created by AI Agent on first WhatsApp message.'])) {
            $newLead = Lead::create([
                'company_id'   => $in->companyId,
                'contact_id'   => $contact->id,
                'stage'        => 'new',
                'source'       => $source,
                'origin_type'  => $originType,
                'origin_id'    => $originId,
                'origin_label' => $originLabel,
                'notes'        => 'Auto-created by AI Agent on first WhatsApp message.',
            ]);
            $this->tagAiLead($newLead, $contact, $in);
        }

        return $contact;
    }

    /** @return array{0:?string,1:?int,2:?string} [originType, originId, originLabel] */
    private function resolveOrigin(AgentInbound $in): array
    {
        if ($in->channel === 'open_wa') {
            $session = \App\Modules\WaChat\Models\WahaSession::where('company_id', $in->companyId)
                ->where('session_name', $in->sessionRef)->first();
            if (!$session) return [null, null, null];
            return ['wa_session', $session->id, $session->display_name ?: $session->session_name];
        }

        $number = \App\Models\WaPhoneNumber::where('company_id', $in->companyId)
            ->where('phone_number_id', $in->sessionRef)->first();
        if (!$number) return [null, null, null];
        return ['phone_number', $number->id, $number->label ?: $number->display_number];
    }

    private function completeQualification(AgentInbound $in, AiAgentSession $session, AgentPlaybook $playbook): void
    {
        $session->update(['qualification_status' => 'complete']);

        $handoff = $playbook->handoff ?? [];
        $contact = Contact::where('company_id', $in->companyId)->where('phone', $in->phone)->first();
        if (!$contact) {
            return;
        }

        $lead = Lead::where('company_id', $in->companyId)
            ->where('contact_id', $contact->id)
            ->whereNotIn('stage', ['enrolled', 'lost', 'disqualified'])
            ->latest()
            ->first();

        $summary = collect($session->collected_slots ?? [])
            ->map(fn($v, $k) => "• {$k}: {$v}")
            ->implode("\n");

        if ($lead && $playbook->can('leads')) {
            $lead->update([
                'stage'    => $handoff['lead_stage'] ?? $lead->stage ?? 'qualified',
                'category' => $handoff['lead_category'] ?? $lead->category,
                'notes'    => trim(($lead->notes ? $lead->notes . "\n\n" : '')
                    . "AI Agent qualification:\n" . $summary),
            ]);
        }

        // Lead-intelligence scoring on the now-complete transcript.
        $lastUser = collect($session->conversation_history ?? [])
            ->last(fn($t) => ($t['role'] ?? '') === 'user')['content'] ?? $in->text;
        if ($playbook->can('lead_scoring')) AnalyzeConversation::dispatch($in->companyId, $contact->id, $in->phone, $lastUser, $in->sessionRef)
            ->onQueue('analysis');

        // Safety net: qualification finished but nothing here actually confirms a booking/sale —
        // put a default check-in on a staff member's plate a week out so a qualified lead never
        // just goes quiet. Staff can complete it early the moment the deal actually closes.
        $company = Company::find($in->companyId);
        if ($company && $playbook->can('followup_tasks')) {
            $this->followupScheduler->schedule(
                $company, $contact,
                'Follow up — AI-qualified lead' . ($contact->name && $contact->name !== $contact->phone ? " ({$contact->name})" : ''),
                "AI agent finished qualifying this lead but the conversation didn't end in a confirmed booking/sale:\n{$summary}",
            );
        }

        $this->log($in, $playbook, 'qualification_complete', ['slots' => $session->collected_slots]);
    }

    /** Customer explicitly asked the AI to be contacted later — schedule it for the day they named (or a week out if unspecified). */
    private function scheduleRequestedFollowup(AgentInbound $in, array $followup): void
    {
        $company = Company::find($in->companyId);
        $contact = Contact::where('company_id', $in->companyId)->where('phone', $in->phone)->first();
        if (!$company || !$contact) {
            return;
        }

        $this->followupScheduler->schedule(
            $company, $contact,
            'Follow up — customer asked to be contacted later',
            $followup['note'] ?: 'Customer asked to be contacted later during a WhatsApp conversation with the AI agent.',
            $followup['day'] ?? null,
        );
    }

    // ── Escalation ──────────────────────────────────────────────────────────

    private function matchesEscalationKeyword(AgentPlaybook $playbook, string $text): bool
    {
        $keywords = $playbook->escalation['keywords'] ?? [];
        $lower    = mb_strtolower($text);

        foreach ($keywords as $kw) {
            if ($kw && str_contains($lower, mb_strtolower($kw))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The customer wants a person (or is not satisfied with the AI): office hours decide what happens.
     *  - inside office hours: the lead is assigned to a staff member right away and they are notified;
     *  - outside office hours: the lead is created and marked important (high priority + a note), a task waits for the team,
     *    and the customer is told the team is not available and will get back to them (message editable in Conversation flow).
     */
    private function escalate($gateway, AgentInbound $in, AiAgentSession $session, AgentPlaybook $playbook, string $reason, bool $sendMessage = true): bool
    {
        $company = Company::find($in->companyId);
        $inHours = true;
        $handled = false;

        if ($company) {
            try {
                $rule    = LeadAssignmentRule::where('company_id', $company->id)->first() ?? LeadAssignmentRule::create(LeadAssignmentRule::defaultForCompany($company->id));
                $inHours = $this->assignmentEngine->withinWorkingHours($company, $rule);
                $contact = $this->ensureContactAndLead($in);
                $lead    = Lead::where('company_id', $company->id)->where('contact_id', $contact->id)->whereNotIn('stage', ['enrolled', 'lost', 'disqualified'])->latest('id')->first();
                $why     = match ($reason) { 'ai_unavailable' => 'The AI could not answer (AI service unavailable) — see Activity for the reason', 'unsatisfied' => 'Customer was not satisfied with the AI answers', 'keyword' => 'Customer used an escalation keyword', default => 'Customer asked for a person' };

                [$oType, $oId] = $this->resolveOrigin($in);
                $sourceOff = \App\Services\LeadSourceGate::channelIsOff($company->id, $in->channel === 'open_wa' ? 'wa_chat' : 'whatsapp_cloud', $oType, $oId ? (int) $oId : null);
                if ($sourceOff) {
                    // this source / account is switched off: no transfer to staff, no task, no notification (the conversation stays with the AI)
                } elseif (!$rule->auto_assign_enabled) {
                    $this->leadNote($lead, "🤝 {$why} — auto-assign is off, so nobody was assigned or notified.");
                } elseif ($inHours) {
                    $this->assignmentEngine->assign($company, $contact, $in->channel === 'open_wa' ? 'wa_chat' : 'whatsapp_cloud', null, null, 'auto', $lead);
                    $this->leadNote($lead, "🤝 {$why} — handed to the team during office hours.");
                } else {
                    $lead?->update(['priority' => 'high']);
                    $this->leadNote($lead, "⭐ Important — {$why} outside office hours. The customer was told the team will get back to them; please follow up first thing.");
                    $staff = $this->assignmentEngine->roundRobinPick($company, [], [], true);
                    $task  = CrmTask::create([
                        'company_id' => $company->id, 'contact_id' => $contact->id, 'assigned_to' => $staff?->id,
                        'title' => '⭐ Customer waiting — outside office hours', 'description' => "Phone: {$in->phone}. {$why}. Last message: \"{$in->text}\"",
                        'type' => 'whatsapp', 'priority' => 'high', 'status' => 'open', 'due_at' => now(),
                    ]);
                    if ($staff) { dispatch(new NotifyStaffAiHandoff($task->id, $staff->id)); }
                }
                $handled = true;
            } catch (\Throwable $e) {
                Log::error('AI hand-off failed: ' . $e->getMessage());
            }
        }

        if ($sendMessage || !$inHours) {
            if ($inHours) {
                $tpl = ($company ? ConversationFlow::setting($company, 'ai_handoff_in_hours_message') : null)
                    ?: ($playbook->escalation['on_escalate_message'] ?? ConversationFlow::DEFAULT_IN_HOURS_MESSAGE);
            } else {
                $tpl = ($company ? ConversationFlow::setting($company, 'ai_handoff_after_hours_message') : null) ?: ConversationFlow::DEFAULT_AFTER_HOURS_MESSAGE;
            }
            $msg = $company ? str_replace('{office_hours}', ConversationFlow::officeHoursText($company), ConversationFlow::personalize((string) $tpl, $company, Contact::where('company_id', $in->companyId)->where('phone', $in->phone)->first(), $in->phone)) : (string) $tpl;
            $this->sendAndRecord($gateway, $in, $session, $msg, 'assistant', $in->text);
        }

        $session->update([
            'status'               => 'transferred',
            'qualification_status' => 'escalated',
        ]);

        $this->log($in, $playbook, 'escalated', ['reason' => $reason, 'in_office_hours' => $inHours, 'handled' => $handled]);

        return true;
    }

    /** A note on the lead's activity timeline (shows in the lead's notes / logs). */
    private function leadNote(?Lead $lead, string $content): void
    {
        if (!$lead) { return; }
        try {
            LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'user_id' => null, 'event' => 'note_added', 'payload' => ['content' => $content]]);
        } catch (\Throwable $e) {
            Log::warning('AI lead note failed: ' . $e->getMessage());
        }
    }

    /**
     * A lead the AI opened: set its category, put the "AI Lead" label on the contact and write a note with the exact time —
     * so staff see at a glance that (and when) the AI created it.
     */
    private function tagAiLead(Lead $lead, Contact $contact, AgentInbound $in): void
    {
        try {
            $company = Company::find($in->companyId);
            if (!$company) { return; }
            $playbook = AgentPlaybook::resolveFor($in->companyId, $in->sessionRef, $in->channel === 'meta_cloud' ? 'wa_cloud' : 'wa_chat');
            $category = ConversationFlow::setting($company, 'ai_lead_category') ?: ($playbook?->handoff['lead_category'] ?? null);
            if ($category && !$lead->category) { $lead->update(['category' => $category]); }

            $label = ContactLabel::firstOrCreate(['company_id' => $company->id, 'name' => (string) ConversationFlow::setting($company, 'ai_lead_label', 'AI Lead')], ['color' => '#7C3AED']);
            $contact->labels()->syncWithoutDetaching([$label->id]);

            $tz = (string) ConversationFlow::setting($company, 'timezone', config('app.timezone'));
            $at = now()->setTimezone($tz)->format('d M Y, h:i A');
            $this->leadNote($lead, "🤖 Lead created by the AI agent on {$at}" . ($lead->category ? " · category: {$lead->category}" : '') . " · label “{$label->name}” added to the contact.");
        } catch (\Throwable $e) {
            Log::warning('AI lead tagging failed: ' . $e->getMessage());
        }
    }

    /** A failed step, shown in the Activity table with its reason. */
    private function logFailure(AgentInbound $in, string $event, string $reason): void
    {
        try {
            AutomationLog::create([
                'company_id' => $in->companyId, 'rule_id' => null, 'session_id' => $in->sessionRef, 'contact_phone' => $in->phone,
                'rule_type' => 'ai_agent', 'trigger_data' => ['event' => $event, 'channel' => $in->channel], 'action_taken' => $event,
                'status' => 'failed', 'error_message' => $reason,
            ]);
        } catch (\Throwable $e) {
            Log::warning('ConversationalAgentService: failure log write failed: ' . $e->getMessage());
        }
    }

    // ── Logs (visible in WA Agent → Logs) ──────────────────────────────────

    private function log(AgentInbound $in, AgentPlaybook $playbook, string $event, array $data): void
    {
        try {
            AutomationLog::create([
                'company_id'    => $in->companyId,
                'rule_id'       => null,
                'session_id'    => $in->sessionRef,
                'contact_phone' => $in->phone,
                'rule_type'     => 'ai_agent',
                'trigger_data'  => ['event' => $event, 'channel' => $in->channel] + $data,
                'action_taken'  => $event,
                'status'        => 'success',
            ]);
        } catch (\Throwable $e) {
            Log::warning('ConversationalAgentService: log write failed: ' . $e->getMessage());
        }
    }
}
