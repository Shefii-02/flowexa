<?php
namespace App\Modules\Webhook\Services;

use App\Models\Company;
use App\Models\Contact;
use App\Models\FlowBuilder;
use App\Models\FlowNode;
use App\Models\FlowSession;
use App\Models\MessageBlacklist;
use App\Models\MessageLog;
use App\Models\SurveyForm;
use App\Models\SurveyFormResponse;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Modules\Conversation\Events\WaMessageReceived;
use App\Modules\Lead\DTOs\CreateLeadDTO;
use App\Modules\Lead\Repositories\Interfaces\LeadRepositoryInterface;
use App\Modules\Webhook\DTOs\InboundMessageDTO;
use App\Modules\Webhook\DTOs\StatusUpdateDTO;
use App\Modules\WaChat\Services\WaChatLeadAttributionService;
use App\Modules\WaChat\Services\Agent\VoiceService;
use App\Modules\WaChat\Services\Rag\EvidenceCollector;
use App\Modules\WaChat\Services\Rag\LanguageDetector;
use App\Modules\WaChat\Services\Rag\PlannerAgent;
use App\Modules\WaChat\Services\Rag\QueryRewriter;
use App\Modules\WaChat\Services\Rag\ResponseGenerator;
use App\Modules\WaChat\Services\Rag\Verifier;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebhookService
{
    // ── STOP / unsubscribe keywords ────────────────────────────────────────
    private const OPT_OUT_KEYWORDS = [
        'stop', 'unsubscribe', 'optout', 'opt out', 'quit', 'cancel', 'remove', 'end', 'block', 'no more',
    ];

    // ── Re-subscribe keywords ──────────────────────────────────────────────
    private const OPT_IN_KEYWORDS = [
        'start', 'subscribe', 'yes', 'optin', 'opt in', 'resume', 'restart', 'begin',
    ];

    // ── Greeting keywords → send welcome menu ──────────────────────────────
    // 'm' is the one-key shortcut for the Main Menu (see SHORTCUT_HINT).
    private const GREETING_KEYWORDS = [
        'hi', 'hello', 'hey', 'start', 'main menu', 'menu', 'm', 'hai', 'helo', 'hii', 'hola', 'namaste', 'vanakkam', 'ഹലോ',
    ];

    // ── Exit-chat keywords → end the flow session ──────────────────────────
    private const EXIT_KEYWORDS = ['e', 'exit', 'exit chat', 'end chat'];

    // Shown in the standard messages so customers always know how to get back or leave.
    private const SHORTCUT_HINT = "• Type *M* or *Menu* for the Main Menu\n• Type *E* to Exit Chat";

    // A flow session ends after this long without a message from the customer; they are then told it timed out.
    public const SESSION_IDLE_MINUTES = 60;
    public const SESSION_TIMEOUT_MESSAGE = "Your session has timed out due to inactivity on the channel. You may clear your chat for safety and security reasons.\n\nPlease type “Hi” to go to the welcome message menu.";

    // Options row cap enforced by WhatsApp for interactive lists
    private const MAX_LIST_ROWS = 10;

    public function __construct(
        private readonly LeadRepositoryInterface $leadRepository,
        private readonly PlannerAgent            $ragPlanner,
        private readonly EvidenceCollector       $ragCollector,
        private readonly Verifier                $ragVerifier,
        private readonly ResponseGenerator       $ragGenerator,
        private readonly QueryRewriter           $ragQueryRewriter,
        private readonly LanguageDetector        $ragLanguageDetector,
        private readonly VoiceService             $voiceService,
    ) {}

    // ─── Handle inbound message ───────────────────────────────────────────────
    public function handleInbound(Company $company, InboundMessageDTO $dto, ?string $receivedOnPhoneNumberId = null): void
    {
        $this->forcedBuilderId = null; // per message — this service object is reused across queued jobs
        // 0. Meta re-delivers a webhook when we answer slowly — handle each message id only once,
        // otherwise the bot replies (and creates leads / logs) again for every retry.
        if ($dto->messageId && !\Illuminate\Support\Facades\Cache::add("wa-inbound:{$dto->messageId}", 1, now()->addDay())) {
            Log::info("Duplicate inbound webhook {$dto->messageId} ignored for company {$company->id}");
            return;
        }

        // 1. Blacklist check — silent ignore, no reply, no lead
        $isBlacklisted = MessageBlacklist::where('company_id', $company->id)
            ->where('phone', $dto->phone)
            ->exists();

        if ($isBlacklisted) {
            Log::info("Blacklisted number {$dto->phone} ignored for company {$company->id}");
            return;
        }

        // 2. Find or create contact
        $contact = $this->resolveContact($company, $dto);

        // 3a. Lead auto-creation + campaign attribution — runs for every reply regardless
        // of whether an AI playbook is configured (ConversationalAgentService's own lead
        // creation below only fires when one is). Best-effort, same as the automation
        // engines below: a failure here must never break inbound message processing.
        // Run before the MessageLog write below so that write can record whether this
        // exact message was the one that created a new lead.
        // A real voice note is transcribed first (it is anyway, a few lines down) so the review check can read what was said.
        $voiceTranscript = null;
        if ($dto->type === 'audio' && ($dto->rawPayload['audio']['voice'] ?? false) && trim((string) $dto->text) === '') {
            $voiceTranscript = $this->resolveVoiceTranscript($company, $dto);
        }
        $leadCreated = false;
        try {
            $leadCreated = app(WaChatLeadAttributionService::class)->handleInboundMetaCloudMessage(
                $company->id,
                (string) ($company->wa_phone_id ?: 'meta_cloud'),
                $dto->phone,
                null,
                (string) ($dto->text ?? $dto->replyTitle ?? $dto->caption ?? $voiceTranscript ?? ''),
                $voiceTranscript !== null ? 'voice' : (string) $dto->type,
            );
        } catch (\Throwable $e) {
            Log::warning('WA Cloud lead attribution failed: ' . $e->getMessage());
        }

        // 3. Log inbound message with full content (existing per-message audit log)
        MessageLog::create([
            'company_id'    => $company->id,
            'contact_id'    => $contact->id,
            'wa_message_id' => $dto->messageId,
            'direction'     => 'inbound',
            'channel'       => 'wa_cloud',
            'source'        => 'webhook',
            'type'          => $dto->type,
            'phone'         => $dto->phone,
            'content'       => $this->extractContent($dto),
            'status'        => 'received',
            'lead_created'  => $leadCreated,
            'cost'          => 0,
        ]);

        // Settings → WA Cloud → "Save to CRM contacts" toggle (default on). Contact
        // creation above always happens — MessageLog/opt-out/automations all need it —
        // this only gates recording the message's arrival time on the contact.
        if ($company->crmAutoSaveEnabled('wa_cloud')) {
            $contact->update(['last_message_at' => now()]);
        }

        // 3b. Mirror into the realtime conversation inbox (wa_conversations/wa_messages) —
        // separate from MessageLog above, which is the flat audit trail. This is what
        // powers the shared inbox UI (counsellors seeing/replying to the same thread).
        $this->logInboundToInbox($company, $contact, $dto, $receivedOnPhoneNumberId);

        // A real voice note (Meta flags it audio.voice === true, distinct from a shared audio
        // file) gets Whisper-transcribed once here so understanding it works everywhere a typed
        // message's text would be used below — keyword automations and the AI agent alike —
        // same "understanding always works" behavior as the open-wa side (see
        // WahaSessionController::resolveVoiceTranscript()).
        $inboundText = (string) ($dto->text ?? $dto->replyTitle ?? $dto->caption ?? $voiceTranscript ?? '');

        // 3c. WA Cloud automation rules (welcome / keyword / out-of-office). Best-effort —
        // an automation failure must never break inbound processing. Time-based rules
        // (follow-ups, inactivity) run from the wa-cloud:run-automations schedule instead.
        try {
            app(\App\Modules\WaCloud\Services\WaCloudAutomationEngine::class)->runInbound(
                $company,
                $dto->phone,
                $inboundText,
                $company->wa_phone_id,
            );
        } catch (\Throwable $e) {
            Log::warning('WA Cloud automation (inbound) failed: ' . $e->getMessage());
        }

        // 4. STOP / opt-out handling (before any flow routing)
        if ($dto->type === 'text') {
            $msgText = strtolower(trim($dto->text ?? ''));

            if (in_array($msgText, self::OPT_OUT_KEYWORDS)) {
                $contact->update(['opted_in' => false, 'opted_out_at' => now()]);
                $this->sendText(
                    $company,
                    $dto->phone,
                    "You have been unsubscribed. ✅\n\nYou will no longer receive messages from us.\n\nReply *START* anytime to resubscribe."
                );
                Log::info("Contact {$contact->id} opted out via keyword: {$msgText}");
                return;
            }

            if (in_array($msgText, self::OPT_IN_KEYWORDS) && !$contact->opted_in) {
                $contact->update(['opted_in' => true, 'opted_out_at' => null]);
                $this->sendText($company, $dto->phone, "Welcome back! 👋 You have been resubscribed successfully. ✅");
                // Continue — send welcome menu below
            }
        }

        // 5. Check opted-in status — skip opted-out contacts
        if (!$contact->fresh()->opted_in) {
            Log::info("Contact {$contact->id} is opted out — skipping flow routing");
            return;
        }

        // 5a. Survey-form template button — the customer tapped a quick-reply button
        // that the company linked to a survey form. Start that survey and stop here.
        if (in_array($dto->type, ['button', 'interactive'], true)
            && $this->handleTemplateSurveyButton($company, $contact, $dto)) {
            return;
        }

        // 5a-2. Reply routing (Automation → Reply routing): per phone number — or all numbers, optionally by business
        // hours — decide whether this message goes to a chatbot flow, an AI agent, a sales-team member, an auto-reply or
        // nobody. No matching route = untouched legacy behaviour below.
        $routeMode = 'default';
        try {
            $routeMode = $this->applyReplyRoute($company, $contact, $dto, $inboundText, $voiceTranscript !== null ? 'voice' : $dto->type, $receivedOnPhoneNumberId);
        } catch (\Throwable $e) {
            Log::warning('WA Cloud reply routing failed, using default handling: ' . $e->getMessage());
        }
        if ($routeMode === 'stop') {
            return;
        }

        // 5b. Conversational AI agent — normally gated by the company-wide Settings →
        // Response Type toggle ("AI Agent"), but a number with its OWN AI Schedule
        // override (Automation → AI Agent → AI Schedule, same per-number control WA Chat
        // uses) takes precedence over that company-wide default for THIS number only —
        // 'manual'/'always'/'scheduled' all try the agent (ConversationalAgentService
        // resolves the fine-grained on/off-hours behavior itself, including the
        // manual-mode staff handoff); 'chatbot' explicitly skips it in favor of the
        // legacy flow-builder routing below.
        $numberMode = optional(
            \App\Modules\WaChat\Models\AgentPlaybook::where('company_id', $company->id)
                ->where('session_id', $company->wa_phone_id)
                ->first()
        )->ai_schedule_mode;

        $tryAiAgent = $numberMode !== null
            ? in_array($numberMode, ['manual', 'always', 'scheduled'], true)
            : $company->responseModeAllows('wa_cloud', 'ai_agent');
        if ($routeMode === 'chatbot') {
            $tryAiAgent = false; // the route chose the chatbot flow for this message
        }

        // $voiceTranscript (resolved above, once) means this was a real voice note — reuse it
        // rather than re-downloading from Meta. $agentType is normalized to 'voice' in that case
        // so ConversationalAgentService::run() knows to reply in kind (see sendAndRecord()).
        $agentType = $voiceTranscript !== null ? 'voice' : $dto->type;
        $agentText = $inboundText;

        if ($tryAiAgent && in_array($agentType, ['text', 'interactive', 'voice'], true)) {
            if (trim($agentText) !== '') {
                $handled = app(\App\Modules\WaChat\Services\Agent\ConversationalAgentService::class)->handle(
                    new \App\Modules\WaChat\Services\Agent\AgentInbound(
                        companyId:  $company->id,
                        channel:    'meta_cloud',
                        sessionRef: (string) ($company->wa_phone_id ?: 'meta_cloud'),
                        phone:      $dto->phone,
                        text:       $agentText,
                        type:       $agentType,
                    )
                );
                if ($handled) {
                    return;
                }
            }
        }

        // 6a. Native WhatsApp Flow submission — customer tapped Submit on a bottom-sheet
        // form. This arrives as ONE message with all answers, not a stepped conversation,
        // so it's checked before the sequential-survey-answer path below.
        if ($dto->type === 'interactive' && ($dto->interactiveType ?? null) === 'nfm_reply') {
            if ($this->handleNfmReply($company, $contact, $dto)) return;
        }

        // 6b. Active survey capture (sequential text-message mode) — checked BEFORE
        // keyword/greeting/menu matching, so a customer's answer (which might literally
        // be "hi", "1", "yes", etc.) is captured as survey data instead of being
        // mistaken for a bot command.
        if ($dto->type === 'text' && $this->handleSurveyAnswerIfActive($company, $contact, $dto)) {
            return;
        }

        // 7-13. Flow Builder ("Chat Bot") — same per-number override as 5b above: a number
        // with its own AI Schedule mode set to 'chatbot' reaches here (5b already skipped
        // the AI agent for it); with no override, falls back to the company-wide Settings →
        // Response Type "Chat Bot" toggle. Outside either, stop here and send nothing
        // further — a "manual" channel shouldn't get an automated reply, and the fallback
        // text below is a chat-bot-menu prompt that only makes sense when the bot is active.
        $tryChatbot = $numberMode !== null
            ? $numberMode === 'chatbot'
            : $company->responseModeAllows('wa_cloud', 'chat_bot');
        if ($routeMode === 'chatbot') {
            $tryChatbot = true;
        }

        if (!$tryChatbot) {
            return;
        }

        // 7. Resolve active flow builder
        [$builder, $triggerReason] = $this->resolveFlowBuilderWithReason($company, $dto->text ?? '');

        // 8. Check active flow session (mid-conversation)
        $session = FlowSession::where('company_id', $company->id)
            ->where('phone', $dto->phone)
            ->where('expires_at', '>', now())
            ->first();
        // The customer is active again: extend the session by this flow's timeout and re-arm its follow-up.
        $session?->update([
            'expires_at' => now()->addMinutes($this->idleMinutes($this->sessionBuilderId($session) ?? $builder?->id)),
            'context'    => collect($session->context ?? [])->except('nudged')->all(),
        ]);

        // 8b. "E" / "Exit" → end the chat: drop the flow session and say goodbye. (A free-text "M" or
        // "Menu" is handled by the greeting step below and always reopens the Main Menu.)
        if ($dto->type === 'text' && in_array(strtolower(trim($dto->text ?? '')), self::EXIT_KEYWORDS, true)) {
            $session?->delete();
            $this->sendText($company, $dto->phone, "Chat ended. 👋 Thank you for contacting us!\n\nType *M* anytime to open the Main Menu again.");
            return;
        }

        // 8c. "Was your issue solved?" feedback after a terminal node (see askIfResolved()).
        if ($session && $this->handleResolutionReply($company, $dto, $session)) {
            return;
        }

        // 9. Interactive reply → match flow node
        if ($dto->type === 'interactive' && $dto->replyId) {
            $this->handleFlowReply($company, $contact, $dto, $builder?->id);
            return;
        }

        // 10. If a KEYWORD builder matched → always send its welcome menu
        if ($triggerReason === 'keyword' && $builder) {
            Log::info("Keyword triggered builder {$builder->id} '{$builder->name}' — sending its welcome menu");
            $session?->delete();
            $this->sendWelcomeMenu($company, $dto->phone, $builder->id, $contact);
            return;
        }

        // 11. Text greeting OR new conversation → send welcome menu
        if ($dto->type === 'text' && $this->isGreeting($dto->text)) {
            $session?->delete();
            $this->sendWelcomeMenu($company, $dto->phone, $builder?->id, $contact);
            return;
        }

        // 12. Mid-session text → try to match current node's children
        if ($session && $dto->type === 'text') {
            $matched = $this->matchTextToNode($company, $contact, $dto, $session, $builder?->id);
            if ($matched) return;
        }

        // 13. Not a greeting, keyword or option. What happens is the flow's choice (Flow messages → first message):
        //     a custom reply, the flow's first chatbot message (welcome menu), or both. Mid-chat it is always the reply.
        $m = \App\Modules\Flow\Support\FlowMessages::forBuilder($this->sessionBuilderId($session) ?? $builder?->id);
        $action = $session ? 'message' : $m['nosession_action'];

        if ($action === 'welcome') {
            $this->sendWelcomeMenu($company, $dto->phone, $builder?->id, $contact);
            return;
        }
        $this->sendText($company, $dto->phone, $m['unknown_message']);
        if ($action === 'both') {
            usleep(500000);
            $this->sendWelcomeMenu($company, $dto->phone, $builder?->id, $contact);
        }
    }

    /** Sent when a flow session ran out after an hour of silence (see wa-cloud:expire-flow-sessions). */
    public function sendSessionTimeout(Company $company, string $phone, ?string $message = null): void
    {
        $this->sendText($company, $phone, $message ?: self::SESSION_TIMEOUT_MESSAGE);
    }

    /** "Are you still there?" nudge for a customer who went quiet before the session timed out. */
    public function sendFollowup(Company $company, string $phone, string $message): void
    {
        $this->sendText($company, $phone, $message);
    }

    /** The flow a session belongs to, via the node it is currently on. */
    public function sessionBuilderId(?FlowSession $session): ?int
    {
        return $session?->current_node_id ? FlowNode::whereKey($session->current_node_id)->value('flow_builder_id') : null;
    }

    /** How long a session of this flow may stay silent before it times out. */
    private function idleMinutes(?int $builderId): int
    {
        return (int) \App\Modules\Flow\Support\FlowMessages::forBuilder($builderId)['timeout_minutes'];
    }

    // ─── Handle status update (sent/delivered/read/failed) ────────────────────
    public function handleStatusUpdate(Company $company, StatusUpdateDTO $dto): void
    {
        $log = MessageLog::where('wa_message_id', $dto->waMessageId)->first();
        if ($log) {
            $updates = ['status' => $dto->status];
            if ($dto->status === 'delivered') $updates['delivered_at'] = now();
            if ($dto->status === 'read')      $updates['read_at']      = now();
            if ($dto->status === 'failed') {
                // Meta accepted the send, then reported the real delivery failure here
                $updates['failure_reason'] = mb_substr(
                    'Not delivered by WhatsApp'
                        . ($dto->errorCode ? " (code {$dto->errorCode})" : '')
                        . ' — ' . ($dto->errorMessage ?: 'no reason given by Meta'),
                    0, 500
                );
            }
            $log->update($updates);
        }

        // Mirror the status onto the inbox message row too, so the shared inbox shows
        // sent/delivered/read ticks the same way MessageLog does for the audit trail.
        $inboxMessage = WaMessage::where('wa_message_id', $dto->waMessageId)->first();
        if ($inboxMessage) {
            // Defensive: only reference errorMessage if your StatusUpdateDTO actually
            // carries one — adjust the property name here to match your DTO if it differs.
            $failureReason = ($dto->status === 'failed' && property_exists($dto, 'errorMessage'))
                ? $dto->errorMessage
                : null;

            $inboxMessage->update([
                'status'            => $dto->status,
                'failure_reason'    => $failureReason,
                'status_updated_at' => now(),
            ]);
            $this->broadcastInboxMessage($inboxMessage);
        }

        // Meta's exact billing for this message (comes with the sent / delivered status) — kept per campaign number.
        if ($dto->pricingCategory !== null || $dto->billable !== null) {
            \App\Models\CampaignContact::where('wa_message_id', $dto->waMessageId)->update([
                'billable'         => $dto->billable,
                'pricing_category' => $dto->pricingCategory,
                'pricing_model'    => $dto->pricingModel,
            ]);
        }

        // Pay for it once WhatsApp says it was delivered: delivered message × the company's rate for Meta's pricing category (+ GST).
        if ($dto->status === 'delivered' || ($dto->status === 'read' && $dto->pricingCategory !== null)) {
            try { app(\App\Modules\WaCloud\Services\WaCloudBilling::class)->chargeDelivered($company, $dto->waMessageId, $dto->pricingCategory, $dto->billable); }
            catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('WaCloudBilling: ' . $e->getMessage()); }
        }

        if (in_array($dto->status, ['delivered', 'read', 'failed'])) {
            $cc = \App\Models\CampaignContact::where('wa_message_id', $dto->waMessageId)->first();
            if ($cc) {
                $cc->update([
                    'status'       => $dto->status,
                    'delivered_at' => $dto->status === 'delivered' ? now() : $cc->delivered_at,
                    'read_at'      => $dto->status === 'read'      ? now() : $cc->read_at,
                ] + ($dto->status === 'failed' ? [
                    // Meta accepted the send, then reported the real delivery failure here
                    'failed_reason' => in_array($dto->errorCode, [131049, 130472], true)
                        ? 'WhatsApp is limiting marketing messages to this number. Retry is available from ' . now()->addHours(2)->format('d M, h:i A') . '.'
                        : 'Not delivered by WhatsApp'
                            . ($dto->errorCode ? " (code {$dto->errorCode})" : '')
                            . ' — ' . mb_substr($dto->errorMessage ?: 'no reason given by Meta', 0, 400),
                    // 130472 = Meta holds this user out of marketing messages for an experiment; it is
                    // temporary and free, so it is retried once after the same 2h wait as a capped number
                    'error_type'    => in_array($dto->errorCode, [131049, 130472], true) ? 'frequency_capped' : 'delivery',
                    // a capped user fails the same way if retried straight away — hold retries for 2h
                    'retry_after'   => in_array($dto->errorCode, [131049, 130472], true) ? now()->addHours(2) : null,
                ] : []));

                \App\Models\Campaign::where('id', $cc->campaign_id)
                    ->increment($dto->status === 'failed' ? 'failed' : $dto->status);
            }
        }
    }

    // ════════════════════════════════════════════════════════════════════
    // SURVEY FORMS — node type 'survey': asks each configured question as a
    // plain text message, one at a time, and stores the customer's replies.
    // ════════════════════════════════════════════════════════════════════

    // Begin a survey triggered by a flow-builder node.
    private function startSurvey(Company $company, Contact $contact, string $phone, FlowNode $node): void
    {
        $form = SurveyForm::where('id', $node->survey_form_id)
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->first();

        if (!$form || empty($form->fields)) {
            Log::warning("Survey node {$node->id} has no usable survey_form — falling back to fallback message", ['company' => $company->id]);
            $this->sendFallbackMessage($company, $phone);
            return;
        }

        $this->startSurveyForm($company, $contact, $phone, $form, $node);
    }

    /**
     * Begin a survey for a given form: create the response row, link it to the
     * session, and send it (native Flow if published, else sequential questions).
     * $node is optional — a SURVEY_FORM template button triggers this with no node.
     */
    private function startSurveyForm(Company $company, Contact $contact, string $phone, SurveyForm $form, ?FlowNode $node = null): void
    {
        if (empty($form->fields)) {
            $this->sendFallbackMessage($company, $phone);
            return;
        }

        $response = SurveyFormResponse::create([
            'survey_form_id'      => $form->id,
            'company_id'          => $company->id,
            'contact_id'          => $contact->id,
            'phone'               => $phone,
            'flow_node_id'        => $node?->id,
            'answers'             => [],
            'status'              => 'in_progress',
            'current_field_index' => 0,
        ]);

        FlowSession::updateOrCreate(
            ['company_id' => $company->id, 'phone' => $phone],
            [
                'contact_id'                 => $contact->id,
                'current_node_id'            => $node?->id,
                'active_survey_response_id'  => $response->id,
                'context'                    => ['survey_form_id' => $form->id],
                'expires_at'                 => now()->addHours(24),
            ]
        );

        // Native bottom-sheet Flow (published on Meta) — one message, one screen with
        // all fields, single nfm_reply on submit. Preferred whenever it's available.
        if ($form->isNativeFlowReady()) {
            $this->sendSurveyFlowMessage($company, $phone, $form);
            return;
        }

        // Fallback: sequential text-message survey (no Flow published for this form yet)
        if ($form->description) {
            $this->sendText($company, $phone, $form->description);
            usleep(150000);
        }

        $this->sendSurveyQuestion($company, $phone, $form, 0);
    }

    /**
     * A quick-reply button on a template that the company linked to a survey form.
     * Meta only tells us the button caption + payload, so we match that against the
     * SURVEY_FORM buttons stored on this company's templates.
     * Returns true if a survey was started.
     */
    private function handleTemplateSurveyButton(Company $company, Contact $contact, InboundMessageDTO $dto): bool
    {
        $tapped = trim((string) ($dto->replyTitle ?? $dto->replyId ?? ''));
        if ($tapped === '') {
            return false;
        }

        $templates = WaTemplate::where('company_id', $company->id)
            ->whereNotNull('buttons')
            ->get(['id', 'buttons']);

        foreach ($templates as $template) {
            foreach (($template->buttons ?? []) as $btn) {
                if (($btn['type'] ?? '') !== 'SURVEY_FORM' || empty($btn['survey_form_id'])) {
                    continue;
                }
                if (mb_strtolower(trim((string) ($btn['text'] ?? ''))) !== mb_strtolower($tapped)) {
                    continue;
                }

                $form = SurveyForm::where('id', $btn['survey_form_id'])
                    ->where('company_id', $company->id)
                    ->where('is_active', true)
                    ->first();

                if (!$form || empty($form->fields)) {
                    Log::warning("[template-survey] button matched but form {$btn['survey_form_id']} is missing/inactive", ['company' => $company->id]);
                    return false;
                }

                Log::info("[template-survey] starting survey {$form->id} from template {$template->id} button '{$tapped}'");
                $this->startSurveyForm($company, $contact, $dto->phone, $form);
                return true;
            }
        }

        return false;
    }

    // Ask one question. Choice questions become a button/list picker so answers stay
    // clean; text/number questions are asked as plain text and the reply is captured raw.
    private function sendSurveyQuestion(Company $company, string $phone, SurveyForm $form, int $index): void
    {
        $field = $form->fields[$index] ?? null;
        if (!$field) return;

        $questionText = $field['question_text'];

        if (($field['type'] ?? 'text') === 'choice' && !empty($field['options'])) {
            $options = collect($field['options'])->values()->map(fn ($opt, $i) => [
                'title'    => (string) $opt,
                'reply_id' => 'survey_opt_' . $i,
            ])->all();

            if (count($options) <= 3) {
                $this->sendButtonFromArray($company, $phone, $questionText, $options);
            } else {
                $this->sendListFromArray($company, $phone, $questionText, $options);
            }
            return;
        }

        $this->sendText($company, $phone, $questionText);
    }

    // Send the survey as a native WhatsApp Flow — one interactive message that opens
    // a bottom-sheet form with all fields on one screen. No data-exchange endpoint
    // needed here since the form is static (navigate mode, terminal screen).
   private function sendSurveyFlowMessage(
    Company $company,
    string $phone,
    SurveyForm $form
): void {
    Log::info("Bottom sheet opening");

    $this->dispatch($company, [
        'messaging_product' => 'whatsapp',
        'to'                => $phone,
        'type'              => 'interactive',

        'interactive' => [
            'type' => 'flow',

            'body' => [
                'text' => $form->description
                    ?: "Please fill out this quick form: {$form->name}",
            ],

            'action' => [
                'name' => 'flow',

                'parameters' => [
                    'flow_message_version' => '3',

                    'flow_token' =>
                        'survey_' . $form->id . '_' . now()->timestamp,

                    'flow_id' => $form->flow_id,

                    'flow_cta' => 'Start',

                    'flow_action' => 'navigate',

                    'flow_action_payload' => [
                        'screen' => 'SURVEY',
                        // 'data'   => new \stdClass(),
                    ],
                ],
            ],
        ],
    ]);

    Log::info("Bottom sheet done");
}

    // Captures a native Flow submission (one message, all answers at once) instead of
    // stepping through fields one by one. Returns true if this was a survey submission
    // (caller should stop further routing); false if there's no matching survey in
    // progress (e.g. a Flow message unrelated to a survey — safe to fall through).
    private function handleNfmReply(Company $company, Contact $contact, InboundMessageDTO $dto): bool
    {
        $session = FlowSession::where('company_id', $company->id)
            ->where('phone', $dto->phone)
            ->where('expires_at', '>', now())
            ->whereNotNull('active_survey_response_id')
            ->first();

        if (!$session) return false;

        $response = SurveyFormResponse::where('id', $session->active_survey_response_id)
            ->where('status', 'in_progress')
            ->first();

        if (!$response) {
            $session->update(['active_survey_response_id' => null]);
            return false;
        }

        $form = SurveyForm::find($response->survey_form_id);
        if (!$form) {
            $response->update(['status' => 'abandoned']);
            $session->update(['active_survey_response_id' => null]);
            return false;
        }

        // The raw nfm_reply payload's response_json is a JSON-encoded string containing
        // {field_key: answer, ...} for every field on the screen — decode it directly
        // rather than reconstructing it field-by-field like the sequential path does.
        $raw = $dto->rawPayload['interactive']['nfm_reply']['response_json'] ?? null;
        $answers = $raw ? (json_decode($raw, true) ?: []) : [];

        if (empty($answers)) {
            Log::warning('[survey-flow] nfm_reply had no parseable response_json', [
                'company' => $company->id,
                'form'    => $form->id,
                'raw'     => $dto->rawPayload['interactive']['nfm_reply'] ?? null,
            ]);
        }

        $response->update([
            'answers'             => $answers,
            'current_field_index' => count($form->fields ?? []),
        ]);

        $this->finishSurvey($company, $contact, $response, $form);
        $session->update(['active_survey_response_id' => null]);

        return true;
    }

    // Called from handleInbound BEFORE any keyword/menu routing (sequential text-message
    // mode only — native Flow submissions are handled by handleNfmReply above instead).
    // Returns true if this message was consumed as a survey answer.
    private function handleSurveyAnswerIfActive(Company $company, Contact $contact, InboundMessageDTO $dto): bool
    {
        $session = FlowSession::where('company_id', $company->id)
            ->where('phone', $dto->phone)
            ->where('expires_at', '>', now())
            ->whereNotNull('active_survey_response_id')
            ->first();

        if (!$session) return false;

        $response = SurveyFormResponse::where('id', $session->active_survey_response_id)
            ->where('status', 'in_progress')
            ->first();

        if (!$response) {
            // Stale link — clear it and fall through to normal routing
            $session->update(['active_survey_response_id' => null]);
            return false;
        }

        $form = SurveyForm::find($response->survey_form_id);
        if (!$form || empty($form->fields)) {
            $response->update(['status' => 'abandoned']);
            $session->update(['active_survey_response_id' => null]);
            return false;
        }

        $index = $response->current_field_index;
        $field = $form->fields[$index] ?? null;
        if (!$field) {
            // Index out of range somehow — treat as complete
            $this->finishSurvey($company, $contact, $response, $form);
            $session->update(['active_survey_response_id' => null]);
            return true;
        }

        // Interpret the answer. For a 'choice' field answered via button/list, the reply
        // arrives as type=interactive with replyId 'survey_opt_N' — but we also accept a
        // typed number/text match, since customers sometimes type instead of tapping.
        $rawAnswer = trim($dto->text ?? '');
        $answer = $rawAnswer;

        if (($field['type'] ?? 'text') === 'choice' && !empty($field['options'])) {
            $options = array_values($field['options']);
            if (preg_match('/^survey_opt_(\d+)$/', $dto->replyId ?? '', $m) && isset($options[(int) $m[1]])) {
                $answer = $options[(int) $m[1]];
            } elseif (ctype_digit($rawAnswer) && isset($options[(int) $rawAnswer - 1])) {
                $answer = $options[(int) $rawAnswer - 1]; // "2" → second option, 1-indexed for humans
            } elseif (!in_array($rawAnswer, $options, true)) {
                // Didn't match any option — re-ask instead of silently accepting garbage
                $this->sendText($company, $dto->phone, "Please choose one of the listed options.");
                $this->sendSurveyQuestion($company, $dto->phone, $form, $index);
                return true;
            }
        }

        if (($field['type'] ?? 'text') === 'number' && !is_numeric($rawAnswer)) {
            $this->sendText($company, $dto->phone, "Please reply with a number for: {$field['question_text']}");
            return true;
        }

        if (!empty($field['required']) && $rawAnswer === '') {
            $this->sendText($company, $dto->phone, "This question needs an answer: {$field['question_text']}");
            return true;
        }

        $answers = $response->answers ?? [];
        $answers[$field['key']] = $answer;
        $nextIndex = $index + 1;

        $response->update(['answers' => $answers, 'current_field_index' => $nextIndex]);

        if ($nextIndex >= count($form->fields)) {
            $this->finishSurvey($company, $contact, $response, $form);
            $session->update(['active_survey_response_id' => null]);
        } else {
            $this->sendSurveyQuestion($company, $dto->phone, $form, $nextIndex);
        }

        return true;
    }

    private function finishSurvey(Company $company, Contact $contact, SurveyFormResponse $response, SurveyForm $form): void
    {
        $response->update(['status' => 'completed', 'completed_at' => now()]);

        $this->sendText($company, $response->phone, "Thanks! Your responses have been recorded. ✅");

        // Auto-create a lead if the triggering node had a lead_category set — mirrors
        // the existing autoCreateLead() behavior for ordinary flow nodes.
        if ($response->flow_node_id) {
            $node = FlowNode::find($response->flow_node_id);
            if ($node && $node->capturesContact()) {
                $r = $this->autoCreateLead($company, $contact, $node, false);
                // The click was logged when the survey started; attach the lead to it (or log it now if there was none,
                // e.g. the survey was started from a template button).
                $hitId = \App\Models\FlowNodeHit::where('company_id', $company->id)->where('contact_id', $contact->id)
                    ->where('flow_node_id', $node->id)->whereNull('lead_id')->orderByDesc('id')->value('id');
                if ($hitId && $r['lead_id']) {
                    \App\Models\FlowNodeHit::whereKey($hitId)->update(['lead_id' => $r['lead_id'], 'created_lead' => $r['created']]);
                } elseif (!$hitId) {
                    $this->recordNodeHit($company, $contact, $node, $r['lead_id'], $r['created']);
                }
            }
        }

        Log::info("Survey completed: form={$form->id} response={$response->id} phone={$response->phone}");
    }

    // ════════════════════════════════════════════════════════════════════
    // TEMPLATE NODES — node type 'template': sends an approved WA template
    // as a flow step (e.g. a menu option that triggers a formal notification).
    // ════════════════════════════════════════════════════════════════════
    private function sendTemplateNode(Company $company, string $phone, FlowNode $node): void
    {
        $template = WaTemplate::where('id', $node->wa_template_id)
            ->where('company_id', $company->id)
            ->where('status', 'approved')
            ->first();

        if (!$template || !$template->wa_template_id) {
            Log::warning("Template node {$node->id} has no approved template linked — falling back", ['company' => $company->id]);
            $this->sendFallbackMessage($company, $phone);
            return;
        }

        // NOTE: this sends the template as-authored, with no runtime variable
        // substitution — flow nodes don't currently have a per-customer variable
        // source. If the template has {{1}}, {{2}} body variables, wire a mapping
        // here (e.g. from contact fields) before going to production with those.
        $this->dispatch($company, [
            'messaging_product' => 'whatsapp',
            'to'                => $phone,
            'type'              => 'template',
            'template'          => [
                'name'     => $template->name,
                'language' => ['code' => $template->language],
            ],
        ]);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // CONVERSATION INBOX — mirrors inbound/outbound messages into
    // wa_conversations/wa_messages so the shared realtime inbox stays in sync
    // with everything the bot (and agents) send/receive.
    // ═══════════════════════════════════════════════════════════════════════
    private function logInboundToInbox(Company $company, Contact $contact, InboundMessageDTO $dto, ?string $receivedOnPhoneNumberId = null): void
    {
        try {
            $displayName = $contact->name ?: ($dto->profileName ?: null);

            $conversation = WaConversation::firstOrCreate(
                ['company_id' => $company->id, 'phone' => $dto->phone],
                ['contact_id' => $contact->id, 'contact_name' => $displayName, 'status' => 'open']
            );

            // Tag the conversation with the company number it arrived on. Nothing set this
            // before, so wa_phone_number_id stayed NULL — the inbox's per-number access filter
            // (whereIn wa_phone_number_id) then hid every inbound thread from agents restricted
            // to specific numbers, and the list couldn't show which number a chat was on.
            $this->tagConversationNumber($conversation, $company, $receivedOnPhoneNumberId);

            $conversation->update(array_filter([
                'status'          => 'open',
                'last_message_at' => now(),
                'unread_count'    => $conversation->unread_count + 1,
                'contact_id'      => $conversation->contact_id ?: $contact->id,
                // Keep the inbox label fresh with the latest WhatsApp display name.
                'contact_name'    => $displayName ?: $conversation->contact_name,
            ], fn ($v) => $v !== null));

            $message = WaMessage::create([
                'conversation_id' => $conversation->id,
                'company_id'      => $company->id,
                'direction'       => 'inbound',
                'sender_type'     => 'customer',
                'wa_message_id'   => $dto->messageId,
                'type'            => $dto->type,
                'content'         => $this->inboxContentFor($company, $dto),
                'status'          => 'delivered',
                'status_updated_at' => now(),
            ]);

            $this->broadcastInboxMessage($message->fresh(['conversation']));
        } catch (\Throwable $e) {
            // Inbox logging is additive — never let it break actual bot processing
            Log::warning('[inbox] failed to log inbound message: ' . $e->getMessage(), ['company' => $company->id]);
        }
    }

    /** Fill wa_conversations.wa_phone_number_id (only when empty) from a Meta phone_number_id. */
    private function tagConversationNumber(WaConversation $conversation, Company $company, ?string $metaPhoneNumberId): void
    {
        if ($conversation->wa_phone_number_id || !$metaPhoneNumberId) {
            return;
        }

        $numberId = \App\Models\WaPhoneNumber::where('company_id', $company->id)
            ->where('phone_number_id', $metaPhoneNumberId)
            ->value('id');

        if ($numberId) {
            $conversation->update(['wa_phone_number_id' => $numberId]);
        }
    }

    private function logOutboundToInbox(Company $company, array $payload, ?string $waId, string $status, ?string $failureReason = null): void
    {
        try {
            $conversation = WaConversation::firstOrCreate(
                ['company_id' => $company->id, 'phone' => $payload['to']],
                ['status' => 'open']
            );
            $conversation->update(['last_message_at' => now()]);
            $this->tagConversationNumber($conversation, $company, $company->wa_phone_id);

            $message = WaMessage::create([
                'conversation_id' => $conversation->id,
                'company_id'      => $company->id,
                'direction'       => 'outbound',
                'sender_type'     => 'bot',
                'wa_message_id'   => $waId,
                'type'            => $payload['type'],
                'content'         => $this->outboundInboxContent($payload),
                'status'          => $status,
                'failure_reason'  => $failureReason,
                'status_updated_at' => now(),
            ]);

            $this->broadcastInboxMessage($message->fresh(['conversation']));
        } catch (\Throwable $e) {
            Log::warning('[inbox] failed to log outbound message: ' . $e->getMessage(), ['company' => $company->id]);
        }
    }

    private function broadcastInboxMessage(WaMessage $message): void
    {
        try {
            if (class_exists(WaMessageReceived::class)) {
                broadcast(new WaMessageReceived($message));
            }
        } catch (\Throwable $e) {
            Log::warning('[inbox] broadcast failed: ' . $e->getMessage());
        }
    }

    // ─── Resolve which flow builder to use ────────────────────────────────────
    // Priority: keyword → season (date range) → default active
    private function resolveFlowBuilderWithReason(Company $company, string $text): array
    {
        // The reply route picked a specific chatbot flow for this number → use it (when it's still active).
        if ($this->forcedBuilderId) {
            $forced = FlowBuilder::where('company_id', $company->id)->where('is_active', true)->find($this->forcedBuilderId);
            if ($forced) {
                return [$forced, 'route'];
            }
        }
        $keyword = strtolower(trim($text));
        $now     = now();

        $keywordBuilders = FlowBuilder::where('company_id', $company->id)
            ->where('trigger_type', 'keyword')
            ->where('is_active', true)
            ->get();

        foreach ($keywordBuilders as $builder) {
            $keywords = $builder->trigger_keywords ?? [];
            if (is_string($keywords)) {
                $keywords = json_decode($keywords, true) ?? [];
            }

            $lowerKeywords = array_map('strtolower', array_map('trim', $keywords));

            if (in_array($keyword, $lowerKeywords, true)) {
                Log::info("Keyword flow triggered: builder={$builder->id} name='{$builder->name}' keyword='{$keyword}'");
                return [$builder, 'keyword'];
            }
        }

        $seasonBuilder = FlowBuilder::where('company_id', $company->id)
            ->where('trigger_type', 'season')
            ->where('is_active', true)
            ->where('active_from',  '<=', $now)
            ->where('active_until', '>=', $now)
            ->orderByDesc('active_from')
            ->first();

        if ($seasonBuilder) {
            Log::info("Season flow active: builder={$seasonBuilder->id} name='{$seasonBuilder->name}'");
            return [$seasonBuilder, 'season'];
        }

        $default = FlowBuilder::where('company_id', $company->id)
            ->where('trigger_type', 'default')
            ->where('is_active', true)
            ->first();

        if (!$default) {
            Log::warning("No active flow builder found for company={$company->id}");
            return [null, null];
        }

        return [$default, 'default'];
    }

    // ─── Match reply_id to flow node → send response → maybe create lead ─────
    private function handleFlowReply(
        Company $company,
        Contact $contact,
        InboundMessageDTO $dto,
        ?int $builderId
    ): void {
        // Log::info("Handling flow reply: company={$company->id} contact={$contact->id} reply_id={$dto->replyId} builder_id={$builderId}");
        $query = FlowNode::where('company_id', $company->id)
            ->where('reply_id', $dto->replyId)
            ->where('is_active', true);

        if ($builderId) {
            $query->where('flow_builder_id', $builderId);
        }

        $node = $query->first();

        if (!$node) {
            Log::warning("No flow node found for reply_id={$dto->replyId} company={$company->id}");
            $this->sendFallbackMessage($company, $dto->phone);
            return;
        }

        $node->increment('trigger_count');

        Log::info("Flow node triggered: node={$node->id} reply_id={$dto->replyId} company={$company->id} type={$node->type}");

         // ── REDIRECT support ──────────────────────────────────────────────
        // If node has redirect_to_reply_id, jump to that node instead.
        // Used for "Back" buttons and "Main Menu" buttons.
        if ($node->redirect_to_reply_id) {
            // A reused (shared) target must not lose the branch the customer came from:
            // capture this node's own lead category before jumping.
            if ($node->capturesContact()) {
                $this->autoCreateLead($company, $contact, $node);
            }

            $targetQuery = FlowNode::where('company_id', $company->id)
                ->where('reply_id', $node->redirect_to_reply_id)
                ->where('is_active', true);

            if ($builderId) {
                $targetQuery->where('flow_builder_id', $builderId);
            }

            $target = $targetQuery->first();

            if ($target) {
                Log::info("Redirect: {$node->reply_id} → {$target->reply_id}");

                // Update session to the target node
                FlowSession::updateOrCreate(
                    ['company_id' => $company->id, 'phone' => $dto->phone],
                    [
                        'contact_id'      => $contact->id,
                        'current_node_id' => $target->id,
                        'flow_builder_id' => $target->flow_builder_id,
                        'expires_at'      => now()->addMinutes($this->idleMinutes($target->flow_builder_id)),
                    ]
                );

                $target->increment('trigger_count');
                $this->sendNodeResponse($company, $dto->phone, $target);

                // Auto-lead if target has category
                if ($target->capturesContact()) {
                    $this->autoCreateLead($company, $contact, $target);
                }
                return;
            }

            // redirect_to_reply_id is 'WELCOME' → send welcome menu
            if (strtoupper($node->redirect_to_reply_id) === 'WELCOME') {
                FlowSession::where('company_id', $company->id)
                    ->where('phone', $dto->phone)
                    ->delete();
                $this->sendWelcomeMenu($company, $dto->phone, $builderId);
                return;
            }

            Log::warning("Redirect target '{$node->redirect_to_reply_id}' not found — sending node response");
        }
        // Normal flow — no redirect
        FlowSession::updateOrCreate(
            ['company_id' => $company->id, 'phone' => $dto->phone],
            [
                'contact_id'      => $contact->id,
                'current_node_id' => $node->id,
                'flow_builder_id' => $node->flow_builder_id,
                'context'         => [
                    'last_reply_id' => $dto->replyId,
                    'last_title'    => $dto->replyTitle,
                    'history'       => [$dto->replyId],
                ],
                'expires_at' => now()->addMinutes($this->idleMinutes($node->flow_builder_id)),
            ]
        );

        // ── Special node types short-circuit the normal response-building path ──
        if ($node->type === 'survey' && $node->survey_form_id) {
            Log::info("Survey Starting");
            if ($node->capturesContact()) {
                $this->recordNodeHit($company, $contact, $node, null, false); // the lead follows when the survey is completed
            }
            $this->startSurvey($company, $contact, $dto->phone, $node);
            return;
        }

        if ($node->type === 'template' && $node->wa_template_id) {
            $this->sendTemplateNode($company, $dto->phone, $node);
            if ($node->capturesContact()) {
                $this->autoCreateLead($company, $contact, $node);
            }
            return;
        }

        $this->sendNodeResponse($company, $dto->phone, $node);

        if ($node->capturesContact()) {
            $this->autoCreateLead($company, $contact, $node);
        }
    }

    // ─── Try matching text input to current node's children ───────────────────
    private function matchTextToNode(
        Company $company,
        Contact $contact,
        InboundMessageDTO $dto,
        FlowSession $session,
        ?int $builderId
    ): bool {
        if (!$session->current_node_id) return false;

        $currentNode = FlowNode::find($session->current_node_id);
        if (!$currentNode) return false;

        // Knowledge Base node: every message here is a question for the AI agent, not a menu
        // pick — answer it and stay parked on this node so the customer can keep asking
        // follow-ups until they type "menu" (handled earlier in handleInbound) to leave.
        if ($currentNode->isKnowledgeBase()) {
            $this->answerFromKnowledgeBase($company, $dto->phone, $dto->text ?? '', $currentNode);
            return true;
        }

        $children = $currentNode->children()->where('is_active', true)->where('send_with_parent', false)->get();   // typed text matches the OPTIONS, not the extra cards
        $msgText  = strtolower(trim($dto->text ?? ''));

        $matched = $children->first(function ($child) use ($msgText) {
            return strtolower(trim($child->title)) === $msgText
                || strtolower(trim($child->reply_id)) === $msgText;
        });

        if ($matched) {
            $fakeDto = new InboundMessageDTO(
                phone: $dto->phone,
                waId: $dto->waId,
                messageId: $dto->messageId,
                type: 'interactive',
                text: $dto->text,
                interactiveType: 'button_reply',
                replyId: $matched->reply_id,
                replyTitle: $matched->title,
                rawPayload: $dto->rawPayload,
                caption: $dto->caption,
            );
            $this->handleFlowReply($company, $contact, $fakeDto, $builderId);
            return true;
        }

        $this->sendNodeResponse($company, $dto->phone, $currentNode);
        return true;
    }

    // ─── Knowledge Base flow node: answer a free-text question from the company's own
    // AI knowledge base. Reuses the same retrieval/generation components (and every fix
    // already made to them — stemming, script-aware tokenization, query rewriting) as the
    // main WA Chat/WA Cloud AI agent, WITHOUT going through RagOrchestrator's own session
    // handling — the flow builder already tracks the conversation via FlowSession, so a
    // second parallel session/Contact/Lead record would just be redundant.
    //
    // An AI-agent node can be narrowed two ways (both optional, set where the node is edited):
    //   ai_kb_ids   — answer only from these knowledge-base documents (default: the whole knowledge base)
    //   ai_agent_id — answer in the voice of this existing agent playbook (name, tone, instructions)
    private function answerFromKnowledgeBase(Company $company, string $phone, string $query, ?FlowNode $node = null): void
    {
        $query = trim($query);
        if ($query === '') {
            $this->sendText($company, $phone, "I didn't catch a question there — what would you like to know?");
            return;
        }

        $language    = $this->ragLanguageDetector->detect($query);
        $searchQuery = $this->ragQueryRewriter->rewrite($company, $query, []) ?: $query;
        $subQueries  = $this->ragPlanner->decompose($searchQuery);
        $evidence    = $this->ragCollector->collect($subQueries, $company->id, array_map('intval', $node?->ai_kb_ids ?? []));
        $context     = $this->ragCollector->buildContext($evidence);
        $isRelevant  = $this->ragVerifier->verify($evidence, $searchQuery);

        if ($isRelevant) {
            $aiConfig = [];
            if ($node?->ai_agent_id && ($playbook = \App\Modules\WaChat\Models\AgentPlaybook::where('company_id', $company->id)->find($node->ai_agent_id))) {
                $aiConfig = [
                    'agent_name'    => $playbook->agent_name ?: 'AI Assistant',
                    'company_name'  => $company->name,
                    'system_prompt' => trim(($playbook->system_prompt ?? '') . ($playbook->tone ? "\nSpeak in a {$playbook->tone} tone." : '')),
                ];
            }
            $response = $this->ragGenerator->generate($query, $context, $language, [], $aiConfig, $company);
        } else {
            $response = "I couldn't find a specific answer to that in our knowledge base. "
                . "You can try rephrasing, or:\n\n" . self::SHORTCUT_HINT;
        }

        $this->sendText($company, $phone, $response);
    }

    // ─── Send welcome menu (root node) ────────────────────────────────────────
    private function sendWelcomeMenu(Company $company, string $phone, ?int $builderId, ?Contact $contact = null): void
    {
        $query = FlowNode::where('company_id', $company->id)
            ->whereNull('parent_id')
            ->where('is_active', true);

        if ($builderId) {
            $query->where('flow_builder_id', $builderId);
        }

        $root = $query->orderBy('sort_order')->first();

        if (!$root) {
            $this->sendText($company, $phone, "Welcome! 👋 How can we help you today?");
            return;
        }

        $root->increment('trigger_count');
        $this->sendNodeResponse($company, $phone, $root);

        // A welcome (first) node can carry a lead category too — count the customer like any other node would.
        if ($contact && $root->capturesContact()) {
            $this->autoCreateLead($company, $contact, $root);
        }
    }

    // ─── Build and send node response ──────────────────────────────────────────
    // private function sendNodeResponse(Company $company, string $phone, FlowNode $node): void
    // {
    //     if ($node->is_dynamic && $node->dynamic_api_url) {
    //         if ($node->message) {
    //             $this->sendText($company, $phone, $node->message);
    //             usleep(100000);
    //         }

    //         $options = $this->resolveDynamicOptions($node);

    //         if ($options === null) {
    //             $this->sendFallbackMessage($company, $phone);
    //             return;
    //         }

    //         $this->sendDynamicOptions($company, $phone, $node, $options);
    //         return;
    //     }

    //     $children = $node->children()->where('is_active', true)->orderBy('sort_order')->get();

    //     if ($node->hasMultipleMessages()) {
    //         $this->sendMultipleMessages($company, $phone, $node->multi_messages);

    //         if ($children->isNotEmpty()) {
    //             usleep(100000);
    //             if ($node->type === 'button' && $children->count() <= 3) {
    //                 $this->sendButton($company, $phone, '👇 Please select an option:', $children);
    //             } else {
    //                 $this->sendList($company, $phone, '👇 Please select an option:', $children);
    //             }
    //         }

    //         if ($node->message) {
    //             usleep(100000);
    //             $this->sendText($company, $phone, $node->message);
    //         }

    //         return;
    //     }

    //     if ($node->media_type === 'audio' && $node->media_url) {
    //         $this->sendAudio($company, $phone, $node->media_url);
    //         if ($node->message) {
    //             usleep(100000);
    //             $this->sendText($company, $phone, $node->message);
    //         }
    //         return;
    //     }

    //     if ($node->media_type === 'location' && $node->location_lat) {
    //         $this->sendLocation($company, $phone, $node);
    //         return;
    //     }

    //     if ($children->isEmpty()) {
    //         if ($node->media_type && $node->media_url) {
    //             $this->sendSingleMedia($company, $phone, $node->media_type, $node->media_url, $node->media_caption, $node->media_filename);
    //         } else {
    //             $this->sendText($company, $phone, $node->message ?: 'Thanks for your reply!');
    //         }
    //         return;
    //     }

    //     if ($node->type === 'button' && $children->count() <= 3) {
    //         $this->sendButtonWithOptionalMedia($company, $phone, $node, $children);
    //     } else {
    //         $this->sendList($company, $phone, $node->message, $children);
    //     }
    // }

    /**
     * Sends a node's message and then its extra cards one by one (children flagged "send with parent": each is its own message with its own
     * header and buttons / list). Cards never carry cards of their own, so this cannot loop.
     */
    private function sendNodeResponse(Company $company, string $phone, FlowNode $node): void
    {
        $cards = $node->cardChildren()->get();
        if ($cards->isEmpty()) { $this->sendNodeResponseCore($company, $phone, $node); return; }

        $this->sendNodeResponseCore($company, $phone, $node, true);
        foreach ($cards as $i => $card) {
            usleep(700000);   // a short pause so WhatsApp shows them in order
            $this->sendNodeResponseCore($company, $phone, $card, $i < $cards->count() - 1);
        }
    }

    /** $moreFollow = another card is still to come, so a node with no options of its own is not a dead end yet. */
    private function sendNodeResponseCore(Company $company, string $phone, FlowNode $node, bool $moreFollow = false): void
    {
        // ── Knowledge Base node ────────────────────────────────────────────
        // Just landed here — send the node's own prompt (or a sensible default) and wait for
        // the customer's actual question. matchTextToNode() below handles every message after
        // this while the flow session stays parked on this node.
        if ($node->isKnowledgeBase()) {
            $this->sendText($company, $phone, ($node->message ?: "Sure — what would you like to know? Ask me anything.") . "\n\n" . self::SHORTCUT_HINT);
            return;
        }

        // ── Dynamic node ──────────────────────────────────────────────────
        if ($node->is_dynamic && $node->dynamic_api_url) {
            if ($node->message) {
                $this->sendText($company, $phone, $node->message);
                usleep(300000);
            }
            $options = $this->resolveDynamicOptions($node);
            if ($options === null) { $this->sendFallbackMessage($company, $phone); return; }
            $this->sendDynamicOptions($company, $phone, $node, $options);
            return;
        }

        $children = $node->children()->where('is_active', true)->where('send_with_parent', false)->orderBy('sort_order')->get();

        // ── Multi-message ─────────────────────────────────────────────────
        if ($node->hasMultipleMessages()) {
            $blocks     = array_values($node->multi_messages);
            $hasOptions = in_array($node->type, ['list', 'button'], true) && ($children->isNotEmpty() || !empty($node->action_buttons));

            // The options (up to 3 buttons, or a list) travel WITH the last text message instead of arriving as a
            // separate "please select" message: that text becomes the body of the interactive message.
            $carrier = null;
            $prompt  = trim((string) $node->options_prompt);
            if ($hasOptions && $prompt === '') {
                $last = end($blocks);
                $text = trim((string) ($last['content'] ?? $last['text'] ?? ''));
                if (($last['type'] ?? 'text') === 'text' && $text !== '') {
                    $carrier = $text;
                    array_pop($blocks);
                }
            }

            if ($blocks) {
                $this->sendMultipleMessages($company, $phone, $blocks);
            }

            if ($hasOptions) {
                if ($blocks) { usleep(500000); }
                $messages = app(\App\Modules\Flow\Support\FlowMessageBuilder::class)->build(
                    $node, $children, $phone,
                    fn (string $type, string $url) => ($id = $this->uploadMediaToMeta($company, $url, $this->guessMimeType($type, $url))) ? ['id' => $id] : ['link' => $url],
                    $carrier ?? ($prompt !== '' ? $prompt : '👇 Please select an option:')
                );
                foreach ($messages as $i => $payload) {
                    if ($i > 0) { usleep(300000); }
                    $this->dispatch($company, $payload);
                }
            } elseif ($children->isNotEmpty()) {
                usleep(500000);
                if ($node->type === 'button' && $children->count() <= 3) {
                    $this->sendButton($company, $phone, '👇 Please select an option:', $children);
                } else {
                    $this->sendList($company, $phone, '👇 Please select an option:', $children);
                }
            } elseif ($moreFollow) {
                // more cards follow — nothing to recover from yet
            } elseif (!$node->is_dead_end) {
                // Has multi-messages but no children and NOT marked as terminal
                // → treat as accidental dead end, send welcome menu again
                $this->sendDeadEndRecovery($company, $phone);
            } else {
                $this->askIfResolved($company, $phone);
            }
            return;
        }

        // ── List / button with header, footer and link / call / copy-code buttons ─────
        // (older flows are covered too: the builder reproduces the plain list / button / media-header messages)
        if (in_array($node->type, ['list', 'button'], true) && ($children->isNotEmpty() || !empty($node->action_buttons))) {
            // "Options message": the node's own text goes out first, then the list / buttons arrive as a second
            // message carrying the prompt ("Please choose from any of the options below 👇").
            $prompt = trim((string) $node->options_prompt);
            if ($prompt !== '' && trim((string) $node->message) !== '') {
                $this->sendText($company, $phone, $node->message);
                usleep(400000);
            }
            $messages = app(\App\Modules\Flow\Support\FlowMessageBuilder::class)->build(
                $node, $children, $phone,
                fn (string $type, string $url) => ($id = $this->uploadMediaToMeta($company, $url, $this->guessMimeType($type, $url))) ? ['id' => $id] : ['link' => $url],
                $prompt !== '' ? $prompt : null
            );
            foreach ($messages as $i => $payload) {
                if ($i > 0) { usleep(300000); }
                $this->dispatch($company, $payload);
            }
            return;
        }

        // ── Single rich media (no children) ──────────────────────────────
        if ($children->isEmpty()) {
            // Send the message or media
            if ($node->media_type === 'audio' && $node->media_url) {
                $this->sendAudio($company, $phone, $node->media_url);
                if ($node->message) { usleep(300000); $this->sendText($company, $phone, $node->message); }
            } elseif ($node->media_type === 'location' && $node->location_lat) {
                $this->sendLocation($company, $phone, $node);
            } elseif ($node->media_type && $node->media_url) {
                $this->sendSingleMedia($company, $phone, $node->media_type, $node->media_url, $node->media_caption, $node->media_filename);
                if ($node->message) { usleep(300000); $this->sendText($company, $phone, $node->message); }
            } else {
                $this->sendText($company, $phone, $node->message ?: '✅ Done!');
            }

            // ── Dead end recovery ─────────────────────────────────────────
            // If node type expects children (list/button) but has none AND is not
            // explicitly marked as a terminal node → customer is stuck → recover.
            if ($moreFollow) {
                // another card follows this one — it is not the end of the conversation
            } elseif (!$node->is_dead_end && in_array($node->type, ['list', 'button'])) {
                usleep(600000);
                $this->sendDeadEndRecovery($company, $phone);
            } else {
                // Terminal node (no options left) — check the customer got what they needed.
                $this->askIfResolved($company, $phone);
            }
            return;
        }

        // ── Normal button / list with children ────────────────────────────
        if ($node->type === 'button' && $children->count() <= 3) {
            $this->sendButtonWithOptionalMedia($company, $phone, $node, $children);
        } else {
            $this->sendList($company, $phone, $node->message, $children);
        }
    }

    // ── Resolution check — after a terminal node's answer, ask "Was your issue solved?" ──
    // YES  → thank them and close the chat.
    // NO   → ask them to type their issue, tell them staff will contact them, then close the chat.
    private const RESOLVED_YES = '__RESOLVED_YES__';
    private const RESOLVED_NO  = '__RESOLVED_NO__';

    private function askIfResolved(Company $company, string $phone): void
    {
        $session = FlowSession::where('company_id', $company->id)->where('phone', $phone)->first();
        $m = \App\Modules\Flow\Support\FlowMessages::forBuilder($this->sessionBuilderId($session));
        if (!$m['resolved_enabled']) {
            return; // this flow does not ask — the conversation simply ends at the answer
        }
        $session?->update(['context' => array_merge($session->context ?? [], ['awaiting' => 'resolved'])]);

        usleep(500000);
        $this->sendButtonFromArray($company, $phone, $m['resolved_question'], [
            ['reply_id' => self::RESOLVED_YES, 'title' => mb_substr($m['resolved_yes_label'], 0, 20)],
            ['reply_id' => self::RESOLVED_NO,  'title' => mb_substr($m['resolved_no_label'], 0, 20)],
        ]);
    }

    /** @return bool true when the message was consumed by the resolution check */
    private function handleResolutionReply(Company $company, InboundMessageDTO $dto, FlowSession $session): bool
    {
        $awaiting = ($session->context ?? [])['awaiting'] ?? null;
        if (!$awaiting) {
            return false;
        }

        $m = \App\Modules\Flow\Support\FlowMessages::forBuilder($this->sessionBuilderId($session));
        $text = strtolower(trim($dto->text ?? ''));
        $reply = $dto->type === 'interactive' ? $dto->replyId : null;
        $isNav = in_array($text, self::EXIT_KEYWORDS, true) || $this->isGreeting($dto->text);

        if ($awaiting === 'resolved') {
            $yes = $reply === self::RESOLVED_YES || in_array($text, ['yes', 'y'], true);
            $no  = $reply === self::RESOLVED_NO  || in_array($text, ['no', 'n'], true);

            if ($yes) {
                $session->delete();
                $this->sendText($company, $dto->phone, $m['resolved_yes_reply']);
                return true;
            }
            if ($no) {
                // Reply routing: when a later responder (AI agent / staff) is configured, "not solved" escalates to it
                // instead of the flow's own "describe the issue" step.
                try {
                    $c = \App\Models\Contact::where('company_id', $company->id)->where('phone', $dto->phone)->first();
                    if ($c && $this->applyReplyRoute($company, $c, $dto, 'My issue is not resolved, I need more help', 'text', null, true) === 'stop') {
                        $session->delete();
                        return true;
                    }
                } catch (\Throwable $e) {
                    Log::warning('Reply-route escalation failed: ' . $e->getMessage());
                }
                $session->update(['context' => array_merge($session->context ?? [], ['awaiting' => 'issue'])]);
                $this->sendText($company, $dto->phone, $m['resolved_no_reply']);
                return true;
            }
            // Anything else (menu, a node button, …) abandons the check and flows on as normal.
            $session->update(['context' => collect($session->context ?? [])->except('awaiting')->all()]);
            return false;
        }

        if ($awaiting === 'issue' && $dto->type === 'text' && $text !== '' && !$isNav) {
            $session->delete();
            Log::info("Unresolved issue reported: company={$company->id} phone={$dto->phone}");
            $this->sendText($company, $dto->phone, $m['issue_received_reply']);
            usleep(400000);
            $this->sendText($company, $dto->phone, $m['closed_reply']);
            return true;
        }

        $session->update(['context' => collect($session->context ?? [])->except('awaiting')->all()]);
        return false;
    }

    // ── Dead end recovery — sent when customer reaches a node with no options ──
    // Sends a support message + re-sends the root welcome menu after a delay.
      private function sendDeadEndRecovery(Company $company, string $phone): void
    {
        $this->sendText(
            $company,
            $phone,
            "🙏 We're sorry if that was a dead end!\n\n" .
            "For further assistance please contact our support team or reply *menu* to start over.\n\n" .
            "📞 *Support:* " . ($company->support_phone ?? 'Contact us anytime') . "\n" .
            "📧 *Email:* "   . ($company->support_email ?? 'support@company.com') . "\n\n" .
            self::SHORTCUT_HINT
        );

        // Re-send welcome menu after 2 seconds so customer can restart
        usleep(2000000);
        $this->sendWelcomeMenu($company, $phone, null);

        Log::warning("Dead end hit: company={$company->id} phone={$phone}");
    }

    // private function sendDeadEndRecovery(Company $company, string $phone): void
    // {
    //     $this->sendText(
    //         $company,
    //         $phone,
    //         "🙏 We're sorry if that was a dead end!\n\n" .
    //         "For further assistance please contact our support team or reply *menu* to start over.\n\n" .
    //         "📞 *Support:* " . ($company->support_phone ?? 'Contact us anytime') . "\n" .
    //         "📧 *Email:* "   . ($company->support_email ?? 'support@company.com')
    //     );

    //     // Re-send welcome menu after 2 seconds so customer can restart
    //     usleep(2000000);
    //     $this->sendWelcomeMenu($company, $phone, null);

    //     Log::warning("Dead end hit: company={$company->id} phone={$phone}");
    // }

    // ─── Fetch + normalize options for a dynamic node ──────────────────────────
    private function resolveDynamicOptions(FlowNode $node): ?array
    {
        try {
            $headers = [];
            if ($node->dynamic_api_headers) {
                $decoded = json_decode($node->dynamic_api_headers, true);
                if (is_array($decoded)) $headers = $decoded;
            }

            $request = Http::withHeaders($headers)->timeout(8);
            $method  = strtoupper($node->dynamic_api_method ?? 'GET');

            $response = $method === 'POST'
                ? $request->post($node->dynamic_api_url)
                : $request->get($node->dynamic_api_url);

            if (!$response->successful()) {
                Log::warning("Dynamic node API failed: node={$node->id} status={$response->status()}");
                return null;
            }

            $data = $response->json();
            $rows = (is_array($data) && array_is_list($data)) ? $data : ($data['data'] ?? $data['results'] ?? []);

            if (!is_array($rows) || empty($rows)) {
                Log::warning("Dynamic node API returned no rows: node={$node->id}");
                return null;
            }

            $labelField = $node->dynamic_label_field ?: 'name';
            $valueField = $node->dynamic_value_field ?: 'id';

            $options = collect($rows)->map(fn($row) => [
                'title'       => (string) ($row[$labelField] ?? 'Option'),
                'reply_id'    => (string) ($row[$valueField] ?? ''),
                'description' => $node->dynamic_description_field ? (string) ($row[$node->dynamic_description_field] ?? '') : '',
                'image'       => $node->dynamic_image_field ? ($row[$node->dynamic_image_field] ?? null) : null,
                'subtitle'    => $node->dynamic_subtitle_field ? ($row[$node->dynamic_subtitle_field] ?? null) : null,
            ])
                ->filter(fn($o) => $o['reply_id'] !== '')
                ->take(self::MAX_LIST_ROWS)
                ->values()
                ->all();

            return empty($options) ? null : $options;
        } catch (\Exception $e) {
            Log::error("Dynamic node fetch exception: node={$node->id} " . $e->getMessage());
            return null;
        }
    }

    // ─── Send normalized dynamic options as image(s) + button/list ────────────
    private function sendDynamicOptions(Company $company, string $phone, FlowNode $node, array $options): void
    {
        $hasImages = collect($options)->contains(fn($o) => !empty($o['image']));

        if ($hasImages) {
            foreach ($options as $i => $opt) {
                if ($i > 0) usleep(400000);
                if (!empty($opt['image'])) {
                    $caption = trim(implode("\n", array_filter([$opt['title'], $opt['subtitle'] ?? null, $opt['description'] ?? null])));
                    $this->sendSingleMedia($company, $phone, 'image', $opt['image'], $caption, null);
                }
            }
            usleep(400000);
        }

        $body = $node->message ?: 'Please choose an option:';

        if (count($options) <= 3) {
            $this->sendButtonFromArray($company, $phone, $body, $options);
        } else {
            $this->sendListFromArray($company, $phone, $body, $options);
        }
    }

    // ─── Default fallback message when something upstream fails ───────────────
    private function sendFallbackMessage(Company $company, string $phone): void
    {
        $this->sendText(
            $company,
            $phone,
            "Sorry, that option isn't available right now — please try again in a moment, or reply *menu* to start over.\n\n" . self::SHORTCUT_HINT
        );
    }

    // ─── Send an array of messages sequentially ────────────────────────────────
    private function sendMultipleMessages(Company $company, string $phone, array $messages): void
    {
        foreach ($messages as $i => $msg) {
            if ($i > 0) usleep(200000);

            $type = $msg['type'] ?? 'text';

            match ($type) {
                'text'     => $this->sendText($company, $phone, $msg['content'] ?? $msg['text'] ?? ''),
                'image'    => $this->sendSingleMedia($company, $phone, 'image',    $msg['url'], $msg['caption'] ?? null, null, $msg['mime_type'] ?? null),
                'video'    => $this->sendSingleMedia($company, $phone, 'video',    $msg['url'], $msg['caption'] ?? null, null, $msg['mime_type'] ?? null),
                'document' => $this->sendSingleMedia($company, $phone, 'document', $msg['url'], $msg['caption'] ?? null, $msg['filename'] ?? 'Document.pdf', $msg['mime_type'] ?? null),
                'audio'    => $this->sendAudio($company, $phone, $msg['url'], $msg['mime_type'] ?? null),
                'location' => $this->dispatch($company, [
                    'messaging_product' => 'whatsapp',
                    'to'                => $phone,
                    'type'              => 'location',
                    'location'          => [
                        'latitude'  => $msg['lat'],
                        'longitude' => $msg['lng'],
                        'name'      => $msg['name']    ?? '',
                        'address'   => $msg['address'] ?? '',
                    ],
                ]),
                default => null,
            };
        }
    }

    // ─── Auto-create lead from flow ───────────────────────────────────────────
    /**
     * Reaching a node with a lead category: make the customer a lead in that category unless they already are one,
     * and (unless $record is false) log the click for the category's "Flow clicks" analytics.
     * @return array{lead_id: ?int, created: bool}
     */
    private function autoCreateLead(Company $company, Contact $contact, FlowNode $node, bool $record = true): array
    {
        // "Capture as: other (not a lead)" — a technical issue, a complaint …: kept in Lead Review (Held) under its topic, never made a lead here
        if ($node->capture_mode === 'other') {
            \App\Services\LeadSourceGate::holdOther($company->id, $contact->id, 'flow', (string) ($node->capture_topic ?: 'other'), [
                'flow_node_id' => $node->id, 'origin_type' => 'flow_node', 'origin_id' => $node->id, 'origin_label' => $node->title, 'sample_text' => $node->title,
            ]);
            if ($record) $this->recordNodeHit($company, $contact, $node, null, false);
            return ['lead_id' => null, 'created' => false, 'held' => true];
        }
        $category = $node->lead_category;
        // ONE open lead per customer, whatever its category / source (a WA Chat first-message lead has no category — a flow click
        // must not add a second one). A repeat click is logged on the existing lead and keeps its staff member.
        $existing = \App\Services\OpenLeadResolver::open($company->id, $contact->id);
        if ($existing) {
            Log::info("Lead already active for contact {$contact->id} — skipping auto-create");
            if (blank($existing->category) && $category) {
                $existing->forceFill(['category' => $category, 'flow_node_id' => $existing->flow_node_id ?: $node->id])->save();
            }
            \App\Services\OpenLeadResolver::noteRepeat($existing, 'flow', ['category' => $category, 'node' => $node->title]);
            $this->addCaptureCategories($existing, $node);   // every category this button carries joins the lead's own
            if ($record) $this->recordNodeHit($company, $contact, $node, $existing->id, false);
            return ['lead_id' => $existing->id, 'created' => false];
        }

        if (\App\Services\LeadSourceGate::intercept($company->id, $contact->id, 'flow', [
            'flow_node_id' => $node->id, 'category' => $node->lead_category, 'origin_type' => 'flow_node', 'origin_id' => $node->id, 'origin_label' => $node->title,
        ])) {
            return ['lead_id' => null, 'created' => false, 'held' => true];
        }

        $dto = CreateLeadDTO::fromFlow(
            contactId: $contact->id,
            flowNodeId: $node->id,
            category: $node->lead_category,
            originLabel: $node->title,
        );

        try {
            [$lead, $created] = \App\Services\OpenLeadResolver::createOnce($company->id, $contact->id, fn () => $this->leadRepository->create($company->id, $dto));
            if (!$created) {
                $this->addCaptureCategories($lead, $node);
                if ($record) $this->recordNodeHit($company, $contact, $node, $lead->id, false);
                return ['lead_id' => $lead->id, 'created' => false];
            }
            Log::info("Auto-created lead {$lead->id} for contact {$contact->id} from flow node {$node->id}");
            $this->addCaptureCategories($lead, $node);
            if ($record) $this->recordNodeHit($company, $contact, $node, $lead->id, true);
            return ['lead_id' => $lead->id, 'created' => true];
        } catch (\Exception $e) {
            Log::error("Auto-create lead failed: " . $e->getMessage());
            if ($record) $this->recordNodeHit($company, $contact, $node, null, false);
            return ['lead_id' => null, 'created' => false];
        }
    }

    /** A node can carry several lead categories: the first is the lead's main one (set on creation), the rest are linked here. Never breaks the chat. */
    private function addCaptureCategories(\App\Models\Lead $lead, FlowNode $node): void
    {
        try {
            $cats = $node->captureCategories();
            if (count($cats) > 0) { app(\App\Services\LeadCategorizer::class)->add($lead, $cats); }
        } catch (\Throwable $e) {
            Log::warning('Flow node categories not linked: ' . $e->getMessage());
        }
    }

    /** Remember that this customer reached a categorised node (analytics only — must never break the chat). */
    private function recordNodeHit(Company $company, Contact $contact, FlowNode $node, ?int $leadId, bool $createdLead): void
    {
        try {
            \App\Models\FlowNodeHit::create([
                'company_id'      => $company->id,
                'flow_builder_id' => $node->flow_builder_id,
                'flow_node_id'    => $node->id,
                'contact_id'      => $contact->id,
                'lead_id'         => $leadId,
                'created_lead'    => $createdLead,
                'category'        => mb_substr((string) $node->lead_category, 0, 100),
                'node_title'      => mb_substr((string) $node->title, 0, 100),
                'phone'           => $contact->phone,
                'contact_name'    => $contact->name,
                'clicked_at'      => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning("Flow node hit not recorded: " . $e->getMessage());
        }
    }

    // ─── Resolve or create contact ────────────────────────────────────────────
    private function resolveContact(Company $company, InboundMessageDTO $dto): Contact
    {
        $contact = Contact::forPhone($company->id, $dto->phone, [
            'wa_id'    => $dto->waId,
            'opted_in' => true,
            // The WhatsApp display name the customer set — the best label we get from the
            // Cloud API (it does not expose profile photos).
            'name'     => $dto->profileName ?: null,
        ]);

        // Backfill the name on an existing contact that has none, or whose "name" is just the
        // phone number (older auto-created rows), without ever clobbering a name a human set.
        $profileName = trim((string) $dto->profileName);
        if ($profileName !== '' && (blank($contact->name) || $contact->name === $contact->phone)) {
            $contact->forceFill(['name' => $profileName])->save();
        }

        return $contact;
    }

    /**
     * wa_messages.content for an inbound message. Media is downloaded and kept so the inbox can show
     * the real photo / voice note / video / file; `body` then only carries the caption (the inbox
     * falls back to a "[Image]"-style label when there is no media, e.g. the download failed).
     */
    private function inboxContentFor(Company $company, InboundMessageDTO $dto): array
    {
        $media = app(InboxMediaStore::class)->storeInbound($company, $dto);
        if (!$media) {
            return ['body' => $this->extractContent($dto)];
        }
        return ['body' => (string) ($media['caption'] ?? ''), 'media' => $media];
    }

    private function outboundInboxContent(array $payload): array
    {
        $media = app(InboxMediaStore::class)->fromOutboundPayload($payload);
        if (!$media) {
            return ['body' => $this->extractOutboundContent($payload)];
        }
        return ['body' => (string) ($media['caption'] ?? ''), 'media' => $media];
    }

    // ─── Extract readable content from message ────────────────────────────────
    private function extractContent(InboundMessageDTO $dto): string
    {
        return match ($dto->type) {
            'text'        => $dto->text ?? '',
            'interactive' => $dto->replyTitle ?? $dto->replyId ?? '[interactive reply]',
            'image'       => '[Image]' . ($dto->caption ? ': ' . $dto->caption : ''),
            'audio'       => '[Voice note]',
            'video'       => '[Video]',
            'document'    => '[Document]',
            'sticker'     => '[Sticker]',
            'location'    => '[Location]',
            default       => '[' . $dto->type . ']',
        };
    }

    /**
     * Public entry point for the AI agent to send a plain text reply over the
     * Meta Cloud API, reusing the same dispatch + logging + inbox mirroring.
     */
    public function sendAgentText(Company $company, string $phone, string $text): void
    {
        $this->sendText($company, $phone, $text);
    }

    /**
     * Public entry point for the AI agent to send a voice-note reply over the Meta Cloud API —
     * used when the inbound message that triggered this turn was itself a voice note (see
     * ConversationalAgentService::run() / VoiceService::synthesize()). $audioUrl must be a
     * publicly fetchable URL; sendAudio() re-fetches it to upload to Meta.
     */
    public function sendAgentAudio(Company $company, string $phone, string $audioUrl): void
    {
        $this->sendAudio($company, $phone, $audioUrl, 'audio/mpeg');
    }

    // ─── WhatsApp API helpers ─────────────────────────────────────────────────
    private ?int $forcedBuilderId = null;

    /**
     * Applies the matching reply route — an ORDERED CHAIN of responders (e.g. chatbot → AI agent → manual staff).
     * Each step has its own schedule. The message goes to the first step that is on right now and can answer; a step
     * that can't (AI declines, nobody to hand over to…) passes it to the next one. The customer's position in the
     * chain is remembered for 12 h so a conversation stays with whoever took it, and it escalates forward when the
     * customer asks for a person (route keywords) or says a chatbot flow did not solve their issue.
     *
     * Returns 'default' (no route → legacy logic), 'chatbot' (run the flow logic with the step's flow forced) or
     * 'stop' (a step fully handled it).
     */
    private function applyReplyRoute(Company $company, \App\Models\Contact $contact, InboundMessageDTO $dto, string $text, string $type,
        ?string $receivedOn, bool $escalate = false): string
    {
        $router = app(\App\Modules\WaCloud\Services\WaCloudReplyRouter::class);
        $meta = $receivedOn ?: $company->wa_phone_id;
        $route = $router->resolve($company, $meta);
        if (!$route) {
            return 'default';
        }
        $numberId = $router->numberId($company, $meta);
        $phone = $dto->phone;
        $steps = $route->resolvedSteps();
        $n = count($steps);
        if ($n === 0) {
            return 'default';
        }

        $cur = $router->currentStep($company, $phone, $route) ?? 0;
        $from = $cur;
        if ($escalate && $cur < $n - 1) {
            $from = $cur + 1;                                            // "issue not solved" → next responder
        } elseif ($n > 1 && $router->wantsEscalation($route, $text)) {
            $from = $router->escalationTarget($steps, $cur);             // "I want an agent" → next human step
        }

        for ($i = min($from, $n - 1); $i < $n; $i++) {
            $step = $steps[$i];
            if (!$router->stepActive($step)) {
                continue;                                                // this responder is off right now
            }
            $stepNo = $i + 1;
            $stepType = (string) ($step['type'] ?? 'manual');

            switch ($stepType) {
                case 'chatbot':
                    $this->forcedBuilderId = !empty($step['flow_builder_id']) ? (int) $step['flow_builder_id'] : null;
                    $router->rememberStep($company, $phone, $route, $i);
                    $router->record($company, $route, $numberId, $phone, $i > $cur ? 'fallback' : 'handled', 'chatbot', null,
                        !empty($step['flow_builder_id']) ? "flow #{$step['flow_builder_id']}" : 'default flow', $stepNo);
                    return 'chatbot';

                case 'ai_agent':
                    $handled = false;
                    if (in_array($type, ['text', 'interactive', 'voice'], true) && trim($text) !== '' && !empty($step['playbook_id'])) {
                        $handled = app(\App\Modules\WaChat\Services\Agent\ConversationalAgentService::class)->handle(
                            new \App\Modules\WaChat\Services\Agent\AgentInbound(
                                companyId: $company->id, channel: 'meta_cloud', sessionRef: (string) ($company->wa_phone_id ?: 'meta_cloud'),
                                phone: $phone, text: $text, type: $type, playbookId: (int) $step['playbook_id'],
                            )
                        );
                    }
                    if ($handled) {
                        $router->rememberStep($company, $phone, $route, $i);
                        $router->record($company, $route, $numberId, $phone, $i > $cur ? 'fallback' : 'handled', 'ai_agent', null, "agent #{$step['playbook_id']}", $stepNo);
                        return 'stop';
                    }
                    $router->record($company, $route, $numberId, $phone, 'fallback', 'ai_agent', null, "step {$stepNo} AI could not answer → next", $stepNo);
                    break;   // → next step

                case 'handover':
                    $r = $router->handover($company, $phone, (array) ($step['handover'] ?? []), $route->id);
                    if (in_array($r['status'], ['assigned', 'notifying', 'existing', 'ai', 'skipped'], true)) {
                        $ack = trim((string) ($step['handover']['ack_message'] ?? ''));
                        if ($ack !== '' && $r['status'] !== 'skipped' && \Illuminate\Support\Facades\Cache::add("wcrr:ack:{$route->id}:{$phone}", 1, now()->addHours(6))) {
                            $this->sendText($company, $phone, $ack);
                        }
                        $router->rememberStep($company, $phone, $route, $i);
                        $router->record($company, $route, $numberId, $phone,
                            $r['status'] === 'skipped' ? 'skipped' : ($i > $cur ? 'fallback' : 'handled'), 'handover', $r['staff_id'], $r['detail'], $stepNo);
                        return 'stop';
                    }
                    $router->record($company, $route, $numberId, $phone, 'failed', 'handover', null, $r['detail'], $stepNo);
                    break;   // nobody could take it → next step

                case 'auto_reply':
                    $this->routeAutoReply($company, (string) ($step['reply_text'] ?? ''), "{$route->id}:{$i}", $phone);
                    $router->rememberStep($company, $phone, $route, $i);
                    $router->record($company, $route, $numberId, $phone, $i > $cur ? 'fallback' : 'handled', 'auto_reply', null, null, $stepNo);
                    return 'stop';

                default: // 'manual' — leave it for staff in the inbox
                    $router->rememberStep($company, $phone, $route, $i);
                    $router->record($company, $route, $numberId, $phone, 'skipped', 'manual', null, 'left in the inbox for staff', $stepNo);
                    return 'stop';
            }
        }

        // Every step was off or declined — nothing automatic answers; staff will see it in the inbox.
        $router->record($company, $route, $numberId, $phone, 'skipped', 'manual', null, 'no step could answer', null);
        return 'stop';
    }

    /** Auto-reply text, at most once per contact per 6 h per step so a chatty customer is not answered every time. */
    private function routeAutoReply(Company $company, string $text, string $throttleKey, string $phone): void
    {
        $body = trim($text);
        if ($body === '' || !\Illuminate\Support\Facades\Cache::add("wcrr:auto:{$throttleKey}:{$phone}", 1, now()->addHours(6))) {
            return;
        }
        $this->sendText($company, $phone, $body);
    }

    private function sendText(Company $company, string $phone, string $text): void
    {
        $this->dispatch($company, [
            'messaging_product' => 'whatsapp',
            'to'                => $phone,
            'type'              => 'text',
            'text'              => ['body' => $text, 'preview_url' => false],
        ]);
    }

    private function sendButton(Company $company, string $phone, string $body, $children): void
    {
        $this->dispatch($company, [
            'messaging_product' => 'whatsapp',
            'to'                => $phone,
            'type'              => 'interactive',
            'interactive'       => [
                'type' => 'button',
                'body' => ['text' => $body],
                'action' => [
                    'buttons' => $children->map(fn($c) => [
                        'type'  => 'reply',
                        'reply' => [
                            'id'    => mb_substr($c->reply_id, 0, 256),
                            'title' => mb_substr($c->title, 0, 20),
                        ],
                    ])->values()->all(),
                ],
            ],
        ]);
    }

    private function sendButtonFromArray(Company $company, string $phone, string $body, array $options): void
    {
        $this->dispatch($company, [
            'messaging_product' => 'whatsapp',
            'to'                => $phone,
            'type'              => 'interactive',
            'interactive'       => [
                'type' => 'button',
                'body' => ['text' => $body],
                'action' => [
                    'buttons' => collect($options)->map(fn($o) => [
                        'type'  => 'reply',
                        'reply' => [
                            'id'    => mb_substr($o['reply_id'], 0, 256),
                            'title' => mb_substr($o['title'], 0, 20),
                        ],
                    ])->values()->all(),
                ],
            ],
        ]);
    }

    private function sendList(Company $company, string $phone, string $body, $children): void
    {
        $this->dispatch($company, [
            'messaging_product' => 'whatsapp',
            'to'                => $phone,
            'type'              => 'interactive',
            'interactive'       => [
                'type' => 'list',
                'body' => ['text' => $body],
                'action' => [
                    'button'   => 'View Options',
                    'sections' => [[
                        'title' => 'Options',
                        'rows'  => $children->map(fn($c) => [
                            'id'          => mb_substr($c->reply_id, 0, 200),
                            'title'       => mb_substr($c->title, 0, 24),
                            'description' => mb_substr($c->message ?? '', 0, 72),
                        ])->values()->all(),
                    ]],
                ],
            ],
        ]);
    }

    private function sendListFromArray(Company $company, string $phone, string $body, array $options): void
    {
        $this->dispatch($company, [
            'messaging_product' => 'whatsapp',
            'to'                => $phone,
            'type'              => 'interactive',
            'interactive'       => [
                'type' => 'list',
                'body' => ['text' => $body],
                'action' => [
                    'button'   => 'View Options',
                    'sections' => [[
                        'title' => 'Options',
                        'rows'  => collect($options)->map(fn($o) => [
                            'id'          => mb_substr($o['reply_id'], 0, 200),
                            'title'       => mb_substr($o['title'], 0, 24),
                            'description' => mb_substr($o['description'] ?? $o['subtitle'] ?? '', 0, 72),
                        ])->values()->all(),
                    ]],
                ],
            ],
        ]);
    }

    private function sendButtonWithOptionalMedia(Company $company, string $phone, FlowNode $node, $children): void
    {
        $interactive = [
            'type' => 'button',
            'body' => ['text' => $node->message],
            'action' => [
                'buttons' => $children->map(fn($c) => [
                    'type'  => 'reply',
                    'reply' => [
                        'id'    => mb_substr($c->reply_id, 0, 256),
                        'title' => mb_substr($c->title,    0, 20),
                    ],
                ])->values()->all(),
            ],
        ];

        if ($node->media_type && $node->media_url && in_array($node->media_type, ['image', 'video', 'document'])) {
            $mediaId = $this->uploadMediaToMeta($company, $node->media_url, $this->guessMimeType($node->media_type, $node->media_url));
            $header  = ['type' => strtoupper($node->media_type)];
            $header[strtolower($node->media_type)] = $mediaId ? ['id' => $mediaId] : ['link' => $node->media_url];
            $interactive['header'] = $header;
        }

        $this->dispatch($company, [
            'messaging_product' => 'whatsapp',
            'to'                => $phone,
            'type'              => 'interactive',
            'interactive'       => $interactive,
        ]);
    }

    private function sendSingleMedia(Company $company, string $phone, string $type, string $url, ?string $caption, ?string $filename, ?string $mimeType = null): void
    {
        $mimeType = $mimeType ?: $this->guessMimeType($type, $url);
        $mediaId  = $this->uploadMediaToMeta($company, $url, $mimeType);

        $payload = $mediaId ? ['id' => $mediaId] : ['link' => $url];
        if ($caption)  $payload['caption']  = $caption;
        if ($filename) $payload['filename'] = $filename;

        $this->dispatch($company, [
            'messaging_product' => 'whatsapp',
            'to'                => $phone,
            'type'              => $type,
            $type               => $payload,
        ]);
    }

    private function sendAudio(Company $company, string $phone, string $url, ?string $mimeType = null): void
    {
        $mimeType = $mimeType ?: 'audio/mpeg';
        $mediaId  = $this->uploadMediaToMeta($company, $url, $mimeType);

        $this->dispatch($company, [
            'messaging_product' => 'whatsapp',
            'to'                => $phone,
            'type'              => 'audio',
            'audio'             => $mediaId ? ['id' => $mediaId] : ['link' => $url],
        ]);
    }

    private function sendLocation(Company $company, string $phone, FlowNode $node): void
    {
        $this->dispatch($company, [
            'messaging_product' => 'whatsapp',
            'to'                => $phone,
            'type'              => 'location',
            'location'          => [
                'latitude'  => $node->location_lat,
                'longitude' => $node->location_lng,
                'name'      => $node->location_name    ?? '',
                'address'   => $node->location_address ?? '',
            ],
        ]);
    }

    /**
     * Downloads a customer's inbound voice note from Meta (two-step: resolve the media id to a
     * fetch URL, then fetch it with the same access token — Meta media URLs aren't public) and
     * transcribes it with Whisper. Returns '' if anything along the way isn't available (no
     * media id, no token, download/transcription failure) — the caller treats that exactly like
     * any other message with no usable text.
     */
    private function resolveVoiceTranscript(Company $company, InboundMessageDTO $dto): string
    {
        $mediaId = $dto->rawPayload['audio']['id'] ?? null;
        if (!$mediaId || !$company->decrypt_wa_access_token) {
            return '';
        }

        try {
            $token = $company->decrypt_wa_access_token;
            try { $token = decrypt($token); } catch (\Exception) { /* already plain */ }

            $meta = Http::withToken($token)->timeout(15)->get("https://graph.facebook.com/v21.0/{$mediaId}");
            $mediaUrl = $meta->successful() ? $meta->json('url') : null;
            if (!$mediaUrl) {
                return '';
            }

            $file = Http::withToken($token)->timeout(30)->get($mediaUrl);
            if (!$file->successful()) {
                return '';
            }

            $mimeType = $dto->rawPayload['audio']['mime_type'] ?? 'audio/ogg';
            $ext = str_contains($mimeType, 'ogg') ? 'ogg' : (str_contains($mimeType, 'mp4') ? 'm4a' : 'bin');

            $transcript = $this->voiceService->transcribe($file->body(), "voice.{$ext}", $company);
            return $transcript !== null ? trim($transcript) : '';
        } catch (\Throwable $e) {
            Log::warning('WA Cloud voice transcription failed: ' . $e->getMessage());
            return '';
        }
    }

    private function uploadMediaToMeta(Company $company, string $url, string $mimeType): ?string
    {
        if (!$company->wa_phone_id || !$company->decrypt_wa_access_token) return null;

        try {
            $token = $company->decrypt_wa_access_token;
            try { $token = decrypt($token); } catch (\Exception) { /* already plain */ }

            $fileResponse = Http::timeout(15)->get($url);
            if (!$fileResponse->successful()) {
                Log::error("uploadMediaToMeta: could not fetch source file {$url} — status={$fileResponse->status()}");
                return null;
            }

            $response = Http::withToken($token)
                ->timeout(20)
                ->attach('file', $fileResponse->body(), basename(parse_url($url, PHP_URL_PATH) ?: 'file'), ['Content-Type' => $mimeType])
                ->post("https://graph.facebook.com/v21.0/{$company->wa_phone_id}/media", [
                    'messaging_product' => 'whatsapp',
                    'type'              => $mimeType,
                ]);

            if ($response->successful()) {
                return $response->json('id');
            }

            Log::error("uploadMediaToMeta: Meta upload failed for {$url} — " . $response->body());
            return null;
        } catch (\Exception $e) {
            Log::error("uploadMediaToMeta exception for {$url}: " . $e->getMessage());
            return null;
        }
    }

    private function guessMimeType(string $type, string $url): string
    {
        $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));

        return match (true) {
            $type === 'image' && $ext === 'png'          => 'image/png',
            $type === 'image'                            => 'image/jpeg',
            $type === 'video'                            => 'video/mp4',
            $type === 'audio' && $ext === 'ogg'           => 'audio/ogg',
            $type === 'audio'                             => 'audio/mpeg',
            $type === 'document' && $ext === 'pdf'        => 'application/pdf',
            $type === 'document' && $ext === 'doc'        => 'application/msword',
            $type === 'document' && $ext === 'docx'       => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            default                                       => 'application/octet-stream',
        };
    }

    // ─── POST to Meta Graph API (single dispatch path) ─────────────────────────
    // Bot-reply loop guard: at most this many bot messages in a row to one customer without them replying.
    private const MAX_BOT_MESSAGES_IN_A_ROW = 4;

    /** True when sending $payload now would repeat the last bot message or exceed the in-a-row cap. */
    private function isRepeatBotSend(Company $company, array $payload): bool
    {
        try {
            $conv = WaConversation::where('company_id', $company->id)->where('phone', $payload['to'])->first();
            if (!$conv) { return false; }

            $lastInboundId = (int) WaMessage::where('conversation_id', $conv->id)->where('direction', 'inbound')->max('id');
            $recent = WaMessage::where('conversation_id', $conv->id)->where('direction', 'outbound')
                ->where('sender_type', 'bot')->where('id', '>', $lastInboundId)
                ->orderByDesc('id')->limit(self::MAX_BOT_MESSAGES_IN_A_ROW)->get();

            if ($recent->count() >= self::MAX_BOT_MESSAGES_IN_A_ROW) { return true; }

            $body = $this->extractOutboundContent($payload);
            return $recent->contains(fn ($m) => ($m->type === $payload['type']) && (($m->content['body'] ?? null) == $body));
        } catch (\Throwable $e) {
            return false; // never block sending because the guard itself failed
        }
    }

    private function dispatch(Company $company, array $payload): void
    {
        if ($this->isRepeatBotSend($company, $payload)) {
            Log::warning("Bot send suppressed (repeat / too many in a row) to={$payload['to']} company={$company->id}");
            return;
        }

        // Companies on the Baileys button gateway send from a normal WhatsApp number, not through Meta.
        if (($company->wa_channel ?? 'cloud') === 'baileys' && $company->baileys_session_id) {
            $this->dispatchViaBaileys($company, $payload);
            return;
        }

        if (!$company->wa_phone_id || !$company->decrypt_wa_access_token) {
            Log::error("Company {$company->id} has no WA credentials — cannot send message");
            return;
        }

        try {
            $token = $company->decrypt_wa_access_token;
            try {
                $token = decrypt($token);
            } catch (\Exception) { /* already plain */
            }

            $response = Http::withToken($token)
                ->timeout(10)
                ->post("https://graph.facebook.com/v21.0/{$company->wa_phone_id}/messages", $payload);

            if ($response->successful()) {
                $waId = $response->json('messages.0.id');

                MessageLog::create([
                    'company_id'    => $company->id,
                    'wa_message_id' => $waId,
                    'direction'     => 'outbound',
                    'channel'       => 'wa_cloud',
                    'source'        => 'automation',
                    'type'          => $payload['type'],
                    'phone'         => $payload['to'],
                    'content'       => $this->extractOutboundContent($payload),
                    'status'        => 'sent',
                    'cost'          => 1,
                ]);

                $this->logOutboundToInbox($company, $payload, $waId, 'sent');

                Log::info("WA message sent: waId={$waId} to={$payload['to']} company={$company->id}");
            } else {
                $error = $response->json('error.message') ?? 'Unknown error';
                $code  = $response->json('error.code');
                Log::error("WA send failed: [{$code}] {$error}", [
                    'company'  => $company->id,
                    'to'       => $payload['to'],
                    'type'     => $payload['type'],
                    'response' => $response->json(),
                ]);

                MessageLog::create([
                    'company_id' => $company->id,
                    'direction'  => 'outbound',
                    'channel'    => 'wa_cloud',
                    'source'     => 'automation',
                    'type'       => $payload['type'],
                    'phone'      => $payload['to'],
                    'content'    => $this->extractOutboundContent($payload) . " [FAILED: {$error}]",
                    'status'     => 'failed',
                    'cost'       => 0,
                ]);

                $this->logOutboundToInbox($company, $payload, null, 'failed', $error);
            }
        } catch (\Exception $e) {
            Log::error("WA dispatch exception: " . $e->getMessage(), ['company' => $company->id]);
        }
    }

    private function dispatchViaBaileys(Company $company, array $payload): void
    {
        $client = app(\App\Modules\Flow\Support\BaileysGatewayClient::class);
        try {
            $r = ($payload['type'] ?? '') === 'interactive'
                ? $client->sendInteractive($company->baileys_session_id, $payload['to'], $payload)
                : (($payload['type'] ?? '') === 'text'
                    ? $client->sendText($company->baileys_session_id, $payload['to'], $payload['text']['body'] ?? '')
                    : ['ok' => false, 'messageId' => null, 'mode' => null, 'error' => 'Baileys channel sends text and buttons / lists only (got ' . ($payload['type'] ?? '?') . ')']);
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'messageId' => null, 'mode' => null, 'error' => $e->getMessage()];
        }

        try {
        MessageLog::create([
            'company_id' => $company->id, 'wa_message_id' => $r['messageId'], 'direction' => 'outbound', 'channel' => 'wa_baileys',
            'source' => 'automation', 'type' => $payload['type'], 'phone' => $payload['to'],
            'content' => $this->extractOutboundContent($payload) . ($r['ok'] ? '' : " [FAILED: {$r['error']}]"),
            'status' => $r['ok'] ? 'sent' : 'failed', 'cost' => 0,
        ]);
        $this->logOutboundToInbox($company, $payload, $r['messageId'], $r['ok'] ? 'sent' : 'failed', $r['error']);
        } catch (\Throwable $e) { Log::warning('Baileys send log failed: ' . $e->getMessage()); }   // the message is already out — a log failure must not break the flow
        if (!$r['ok']) { Log::error("Baileys send failed company={$company->id}: {$r['error']}"); }
    }

    private function extractOutboundContent(array $payload): string
    {
        return match ($payload['type']) {
            'text'        => $payload['text']['body'] ?? '',
            'image'       => '[Image]' . (!empty($payload['image']['caption']) ? ': ' . $payload['image']['caption'] : ''),
            'video'       => '[Video]' . (!empty($payload['video']['caption']) ? ': ' . $payload['video']['caption'] : ''),
            'document'    => '[Document]' . (!empty($payload['document']['filename']) ? ': ' . $payload['document']['filename'] : ''),
            'audio'       => '[Audio message]',
            'location'    => '[Location]' . (!empty($payload['location']['name']) ? ': ' . $payload['location']['name'] : ''),
            'template'    => '[Template] ' . ($payload['template']['name'] ?? ''),
            'interactive' => match ($payload['interactive']['type'] ?? '') {
                'button' => $payload['interactive']['body']['text'] ?? '[button message]',
                'list'   => $payload['interactive']['body']['text'] ?? '[list message]',
                'cta_url' => $payload['interactive']['body']['text'] ?? '[link message]',
                default  => '[interactive]',
            },
            default => '[' . $payload['type'] . ']',
        };
    }

    private function isGreeting(?string $text): bool
    {
        if (!$text) return false;
        return in_array(strtolower(trim($text)), self::GREETING_KEYWORDS);
    }
}
// class WebhookService
// {
//     // ── STOP / unsubscribe keywords ────────────────────────────────────────
//     private const OPT_OUT_KEYWORDS = [
//         'stop',
//         'unsubscribe',
//         'optout',
//         'opt out',
//         'quit',
//         'cancel',
//         'remove',
//         'end',
//         'block',
//         'no more',
//     ];

//     // ── Re-subscribe keywords ──────────────────────────────────────────────
//     private const OPT_IN_KEYWORDS = [
//         'start',
//         'subscribe',
//         'yes',
//         'optin',
//         'opt in',
//         'resume',
//         'restart',
//         'begin',
//     ];

//     // ── Greeting keywords → send welcome menu ──────────────────────────────
//     private const GREETING_KEYWORDS = [
//         'hi',
//         'hello',
//         'hey',
//         'start',
//         'menu',
//         'hai',
//         'helo',
//         'hii',
//         'hola',
//         'namaste',
//         'vanakkam',
//         'ഹലോ',
//     ];

//     // Options row cap enforced by WhatsApp for interactive lists
//     private const MAX_LIST_ROWS = 10;

//     public function __construct(
//         private readonly LeadRepositoryInterface $leadRepository,
//     ) {}

//     // ─── Handle inbound message ───────────────────────────────────────────────
//     public function handleInbound(Company $company, InboundMessageDTO $dto): void
//     {
//         // 1. Blacklist check — silent ignore, no reply, no lead
//         $isBlacklisted = MessageBlacklist::where('company_id', $company->id)
//             ->where('phone', $dto->phone)
//             ->exists();

//         if ($isBlacklisted) {
//             Log::info("Blacklisted number {$dto->phone} ignored for company {$company->id}");
//             return;
//         }

//         // 2. Find or create contact
//         $contact = $this->resolveContact($company, $dto);

//         // 3. Log inbound message with full content
//         MessageLog::create([
//             'company_id'    => $company->id,
//             'contact_id'    => $contact->id,
//             'wa_message_id' => $dto->messageId,
//             'direction'     => 'inbound',
//             'type'          => $dto->type,
//             'phone'         => $dto->phone,
//             'content'       => $this->extractContent($dto),
//             'status'        => 'received',
//             'cost'          => 0,
//         ]);

//         $contact->update(['last_message_at' => now()]);

//         // 4. STOP / opt-out handling (before any flow routing)
//         if ($dto->type === 'text') {
//             $msgText = strtolower(trim($dto->text ?? ''));

//             if (in_array($msgText, self::OPT_OUT_KEYWORDS)) {
//                 $contact->update(['opted_in' => false, 'opted_out_at' => now()]);
//                 $this->sendText(
//                     $company,
//                     $dto->phone,
//                     "You have been unsubscribed. ✅\n\nYou will no longer receive messages from us.\n\nReply *START* anytime to resubscribe."
//                 );
//                 Log::info("Contact {$contact->id} opted out via keyword: {$msgText}");
//                 return;
//             }

//             if (in_array($msgText, self::OPT_IN_KEYWORDS) && !$contact->opted_in) {
//                 $contact->update(['opted_in' => true, 'opted_out_at' => null]);
//                 $this->sendText(
//                     $company,
//                     $dto->phone,
//                     "Welcome back! 👋 You have been resubscribed successfully. ✅"
//                 );
//                 // Continue — send welcome menu below
//             }
//         }

//         // 5. Check opted-in status — skip opted-out contacts
//         if (!$contact->fresh()->opted_in) {
//             Log::info("Contact {$contact->id} is opted out — skipping flow routing");
//             return;
//         }

//         // 6. Resolve active flow builder
//         [$builder, $triggerReason] = $this->resolveFlowBuilderWithReason($company, $dto->text ?? '');

//         // 7. Check active flow session (mid-conversation)
//         $session = FlowSession::where('company_id', $company->id)
//             ->where('phone', $dto->phone)
//             ->where('expires_at', '>', now())
//             ->first();

//         // 8. Interactive reply → match flow node
//         if ($dto->type === 'interactive' && $dto->replyId) {
//             $this->handleFlowReply($company, $contact, $dto, $builder?->id);
//             return;
//         }

//         // 9. ── KEY FIX ──
//         // If a KEYWORD builder matched → always send its welcome menu
//         // regardless of what the text was (it was the trigger word itself)
//         if ($triggerReason === 'keyword' && $builder) {
//             Log::info("Keyword triggered builder {$builder->id} '{$builder->name}' — sending its welcome menu");
//             $session?->delete(); // clear any existing session — fresh start
//             $this->sendWelcomeMenu($company, $dto->phone, $builder->id);
//             return;
//         }

        // // 10. Text greeting OR new conversation → send welcome menu
        // if ($dto->type === 'text' && $this->isGreeting($dto->text)) {
        //     $session?->delete();
        //     $this->sendWelcomeMenu($company, $dto->phone, $builder?->id);
        //     return;
        // }

        // // 11. Mid-session text → try to match current node's children
        // if ($session && $dto->type === 'text') {
//             $matched = $this->matchTextToNode($company, $contact, $dto, $session, $builder?->id);
//             if ($matched) return;
//         }

//         // 12. Default fallback response
//         $this->sendText(
//             $company,
//             $dto->phone,
//             "Thank you for your message! 😊 Our team will get back to you shortly.\n\nReply *menu* to see our options."
//         );
//     }

//     // ─── Handle status update (sent/delivered/read/failed) ────────────────────
//     public function handleStatusUpdate(Company $company, StatusUpdateDTO $dto): void
//     {
//         $log = MessageLog::where('wa_message_id', $dto->waMessageId)->first();
//         if ($log) {
//             $updates = ['status' => $dto->status];
//             if ($dto->status === 'delivered') $updates['delivered_at'] = now();
//             if ($dto->status === 'read')      $updates['read_at']      = now();
//             $log->update($updates);
//         }

//         if (in_array($dto->status, ['delivered', 'read', 'failed'])) {
//             $cc = \App\Models\CampaignContact::where('wa_message_id', $dto->waMessageId)->first();
//             if ($cc) {
//                 $cc->update([
//                     'status'       => $dto->status,
//                     'delivered_at' => $dto->status === 'delivered' ? now() : $cc->delivered_at,
//                     'read_at'      => $dto->status === 'read'      ? now() : $cc->read_at,
//                 ]);

//                 \App\Models\Campaign::where('id', $cc->campaign_id)
//                     ->increment($dto->status === 'failed' ? 'failed' : $dto->status);
//             }
//         }
//     }

//     // ─── Resolve which flow builder to use ────────────────────────────────────
//     // Priority: keyword → season (date range) → default active
//     private function resolveFlowBuilderWithReason(Company $company, string $text): array
//     {
//         $keyword = strtolower(trim($text));
//         $now     = now();

//         // ── 1. Keyword match ──────────────────────────────────────────────
//         $keywordBuilders = FlowBuilder::where('company_id', $company->id)
//             ->where('trigger_type', 'keyword')
//             ->where('is_active', true)
//             ->get();

//         foreach ($keywordBuilders as $builder) {
//             $keywords = $builder->trigger_keywords ?? [];
//             if (is_string($keywords)) {
//                 $keywords = json_decode($keywords, true) ?? [];
//             }

//             $lowerKeywords = array_map('strtolower', array_map('trim', $keywords));

//             if (in_array($keyword, $lowerKeywords, true)) {
//                 Log::info("Keyword flow triggered: builder={$builder->id} name='{$builder->name}' keyword='{$keyword}'");
//                 return [$builder, 'keyword'];
//             }
//         }

//         // ── 2. Season / date-range match (IST-aware) ──────────────────────
//         $seasonBuilder = FlowBuilder::where('company_id', $company->id)
//             ->where('trigger_type', 'season')
//             ->where('is_active', true)
//             ->where('active_from',  '<=', $now)
//             ->where('active_until', '>=', $now)
//             ->orderByDesc('active_from')
//             ->first();

//         if ($seasonBuilder) {
//             Log::info("Season flow active: builder={$seasonBuilder->id} name='{$seasonBuilder->name}'");
//             return [$seasonBuilder, 'season'];
//         }

//         // ── 3. Default fallback ────────────────────────────────────────────
//         $default = FlowBuilder::where('company_id', $company->id)
//             ->where('trigger_type', 'default')
//             ->where('is_active', true)
//             ->first();

//         if (!$default) {
//             Log::warning("No active flow builder found for company={$company->id}");
//             return [null, null];
//         }

//         return [$default, 'default'];
//     }

//     // ─── Match reply_id to flow node → send response → maybe create lead ─────
//     private function handleFlowReply(
//         Company $company,
//         Contact $contact,
//         InboundMessageDTO $dto,
//         ?int $builderId
//     ): void {

//         Log::info("Handling flow reply: company={$company->id} contact={$contact->id} reply_id={$dto->replyId} builder_id={$builderId}");
//         $query = FlowNode::where('company_id', $company->id)
//             ->where('reply_id', $dto->replyId)
//             ->where('is_active', true);

//         if ($builderId) {
//             $query->where('flow_builder_id', $builderId);
//         }

//         $node = $query->first();

//         if (!$node) {
//             Log::warning("No flow node found for reply_id={$dto->replyId} company={$company->id}");
//             $this->sendFallbackMessage($company, $dto->phone);
//             return;
//         }

//         $node->increment('trigger_count');

//         Log::info("Flow node triggered: node={$node->id} reply_id={$dto->replyId} company={$company->id}");

//         FlowSession::updateOrCreate(
//             ['company_id' => $company->id, 'phone' => $dto->phone],
//             [
//                 'contact_id'      => $contact->id,
//                 'current_node_id' => $node->id,
//                 'flow_builder_id' => $node->flow_builder_id,
//                 'context'         => [
//                     'last_reply_id' => $dto->replyId,
//                     'last_title'    => $dto->replyTitle,
//                     'history'       => [$dto->replyId],
//                 ],
//                 'expires_at' => now()->addHours(24),
//             ]
//         );

//         $this->sendNodeResponse($company, $dto->phone, $node);

//         if ($node->lead_category) {
//             $this->autoCreateLead($company, $contact, $node);
//         }
//     }

//     // ─── Try matching text input to current node's children ───────────────────
//     private function matchTextToNode(
//         Company $company,
//         Contact $contact,
//         InboundMessageDTO $dto,
//         FlowSession $session,
//         ?int $builderId
//     ): bool {
//         if (!$session->current_node_id) return false;

//         $currentNode = FlowNode::find($session->current_node_id);
//         if (!$currentNode) return false;

//         $children = $currentNode->children()->where('is_active', true)->get();
//         $msgText  = strtolower(trim($dto->text ?? ''));

//         $matched = $children->first(function ($child) use ($msgText) {
//             return strtolower(trim($child->title)) === $msgText
//                 || strtolower(trim($child->reply_id)) === $msgText;
//         });

//         if ($matched) {
//             $fakeDto = new InboundMessageDTO(
//                 phone: $dto->phone,
//                 waId: $dto->waId,
//                 messageId: $dto->messageId,
//                 type: 'interactive',
//                 text: $dto->text,
//                 interactiveType: 'button_reply',
//                 replyId: $matched->reply_id,
//                 replyTitle: $matched->title,
//                 rawPayload: $dto->rawPayload,
//                 caption: $dto->caption,
//             );
//             $this->handleFlowReply($company, $contact, $fakeDto, $builderId);
//             return true;
//         }

//         // Re-send current node options instead of matching nothing
//         $this->sendNodeResponse($company, $dto->phone, $currentNode);
//         return true;
//     }

//     // ─── Send welcome menu (root node) ────────────────────────────────────────
//     private function sendWelcomeMenu(Company $company, string $phone, ?int $builderId): void
//     {
//         $query = FlowNode::where('company_id', $company->id)
//             ->whereNull('parent_id')
//             ->where('is_active', true);

//         if ($builderId) {
//             $query->where('flow_builder_id', $builderId);
//         }

//         $root = $query->orderBy('sort_order')->first();

//         if (!$root) {
//             $this->sendText($company, $phone, "Welcome! 👋 How can we help you today?");
//             return;
//         }

//         $root->increment('trigger_count');
//         $this->sendNodeResponse($company, $phone, $root);
//     }

//     // ─── Build and send node response ──────────────────────────────────────────
//     // Order of precedence: dynamic (API-driven) → multi-message → single rich media
//     // → leaf text/media → button/list with static children.
//     private function sendNodeResponse(Company $company, string $phone, FlowNode $node): void
//     {
//         // ── Dynamic node: options fetched live from an external API ──────────
//         if ($node->is_dynamic && $node->dynamic_api_url) {
//             if ($node->message) {
//                 $this->sendText($company, $phone, $node->message);
//                 usleep(100000);
//             }

//             $options = $this->resolveDynamicOptions($node);

//             if ($options === null) {
//                 $this->sendFallbackMessage($company, $phone);
//                 return;
//             }

//             $this->sendDynamicOptions($company, $phone, $node, $options);
//             return;
//         }

//         $children = $node->children()->where('is_active', true)->orderBy('sort_order')->get();

//         // ── Multi-message node: send each block one-by-one, then options last ──
//         if ($node->hasMultipleMessages()) {
//             $this->sendMultipleMessages($company, $phone, $node->multi_messages);

//             if ($children->isNotEmpty()) {
//                 usleep(100000); // 0.5s gap before the buttons/list
//                 if ($node->type === 'button' && $children->count() <= 3) {
//                     $this->sendButton($company, $phone, '👇 Please select an option:', $children);
//                 } else {
//                     $this->sendList($company, $phone, '👇 Please select an option:', $children);
//                 }
//             }

//             if ($node->message) {
//                 usleep(100000);
//                 $this->sendText($company, $phone, $node->message);
//             }

//             return;
//         }

//         // ── Single rich-media node (no multi_messages) ──────────────────────────
//         if ($node->media_type === 'audio' && $node->media_url) {
//             $this->sendAudio($company, $phone, $node->media_url);
//             if ($node->message) {
//                 usleep(100000);
//                 $this->sendText($company, $phone, $node->message);
//             }
//             return;
//         }

//         if ($node->media_type === 'location' && $node->location_lat) {
//             $this->sendLocation($company, $phone, $node);
//             return;
//         }

//         if ($children->isEmpty()) {
//             if ($node->media_type && $node->media_url) {
//                 $this->sendSingleMedia($company, $phone, $node->media_type, $node->media_url, $node->media_caption, $node->media_filename);
//             } else {
//                 $this->sendText($company, $phone, $node->message ?: 'Thanks for your reply!');
//             }
//             return;
//         }

//         // ── Button / list with static children ──────────────────────────────────
//         if ($node->type === 'button' && $children->count() <= 3) {
//             $this->sendButtonWithOptionalMedia($company, $phone, $node, $children);
//         } else {
//             $this->sendList($company, $phone, $node->message, $children);
//         }
//     }

//     // ─── Fetch + normalize options for a dynamic node ──────────────────────────
//     private function resolveDynamicOptions(FlowNode $node): ?array
//     {
//         try {
//             $headers = [];
//             if ($node->dynamic_api_headers) {
//                 $decoded = json_decode($node->dynamic_api_headers, true);
//                 if (is_array($decoded)) $headers = $decoded;
//             }

//             $request = Http::withHeaders($headers)->timeout(8);
//             $method  = strtoupper($node->dynamic_api_method ?? 'GET');

//             $response = $method === 'POST'
//                 ? $request->post($node->dynamic_api_url)
//                 : $request->get($node->dynamic_api_url);

//             if (!$response->successful()) {
//                 Log::warning("Dynamic node API failed: node={$node->id} status={$response->status()}");
//                 return null;
//             }

//             $data = $response->json();
//             $rows = (is_array($data) && array_is_list($data)) ? $data : ($data['data'] ?? $data['results'] ?? []);

//             if (!is_array($rows) || empty($rows)) {
//                 Log::warning("Dynamic node API returned no rows: node={$node->id}");
//                 return null;
//             }

//             $labelField = $node->dynamic_label_field ?: 'name';
//             $valueField = $node->dynamic_value_field ?: 'id';

//             $options = collect($rows)->map(fn($row) => [
//                 'title'       => (string) ($row[$labelField] ?? 'Option'),
//                 'reply_id'    => (string) ($row[$valueField] ?? ''),
//                 'description' => $node->dynamic_description_field ? (string) ($row[$node->dynamic_description_field] ?? '') : '',
//                 'image'       => $node->dynamic_image_field ? ($row[$node->dynamic_image_field] ?? null) : null,
//                 'subtitle'    => $node->dynamic_subtitle_field ? ($row[$node->dynamic_subtitle_field] ?? null) : null,
//             ])
//                 ->filter(fn($o) => $o['reply_id'] !== '')
//                 ->take(self::MAX_LIST_ROWS)
//                 ->values()
//                 ->all();

//             return empty($options) ? null : $options;
//         } catch (\Exception $e) {
//             Log::error("Dynamic node fetch exception: node={$node->id} " . $e->getMessage());
//             return null;
//         }
//     }

//     // ─── Send normalized dynamic options as image(s) + button/list ────────────
//     private function sendDynamicOptions(Company $company, string $phone, FlowNode $node, array $options): void
//     {
//         $hasImages = collect($options)->contains(fn($o) => !empty($o['image']));

//         if ($hasImages) {
//             foreach ($options as $i => $opt) {
//                 if ($i > 0) usleep(400000);
//                 if (!empty($opt['image'])) {
//                     $caption = trim(implode("\n", array_filter([$opt['title'], $opt['subtitle'] ?? null, $opt['description'] ?? null])));
//                     $this->sendSingleMedia($company, $phone, 'image', $opt['image'], $caption, null);
//                 }
//             }
//             usleep(400000);
//         }

//         $body = $node->message ?: 'Please choose an option:';

//         if (count($options) <= 3) {
//             $this->sendButtonFromArray($company, $phone, $body, $options);
//         } else {
//             $this->sendListFromArray($company, $phone, $body, $options);
//         }
//     }

//     // ─── Default fallback message when something upstream fails ───────────────
//     private function sendFallbackMessage(Company $company, string $phone): void
//     {
//         $this->sendText(
//             $company,
//             $phone,
//             "Sorry, that option isn't available right now — please try again in a moment, or reply *menu* to start over."
//         );
//     }

//     // ─── Send an array of messages sequentially (text/image/video/document/audio/location) ─
//     private function sendMultipleMessages(Company $company, string $phone, array $messages): void
//     {
//         foreach ($messages as $i => $msg) {
//             if ($i > 0) {
//                 usleep(200000); // WhatsApp doesn't guarantee order without a delay
//             }

//             $type = $msg['type'] ?? 'text';

//             match ($type) {
//                 'text'     => $this->sendText($company, $phone, $msg['content'] ?? $msg['text'] ?? ''),
//                 'image'    => $this->sendSingleMedia($company, $phone, 'image',    $msg['url'], $msg['caption'] ?? null, null, $msg['mime_type'] ?? null),
//                 'video'    => $this->sendSingleMedia($company, $phone, 'video',    $msg['url'], $msg['caption'] ?? null, null, $msg['mime_type'] ?? null),
//                 'document' => $this->sendSingleMedia($company, $phone, 'document', $msg['url'], $msg['caption'] ?? null, $msg['filename'] ?? 'Document.pdf', $msg['mime_type'] ?? null),
//                 'audio'    => $this->sendAudio($company, $phone, $msg['url'], $msg['mime_type'] ?? null),
//                 'location' => $this->dispatch($company, [
//                     'messaging_product' => 'whatsapp',
//                     'to'                => $phone,
//                     'type'              => 'location',
//                     'location'          => [
//                         'latitude'  => $msg['lat'],
//                         'longitude' => $msg['lng'],
//                         'name'      => $msg['name']    ?? '',
//                         'address'   => $msg['address'] ?? '',
//                     ],
//                 ]),
//                 default => null,
//             };
//         }
//     }

//     // ─── Auto-create lead from flow ───────────────────────────────────────────
//     private function autoCreateLead(Company $company, Contact $contact, FlowNode $node): void
//     {
//         $existing = $this->leadRepository->findByContact($contact->id, $company->id);
//         if ($existing && !in_array($existing->stage, ['enrolled', 'lost'])) {
//             Log::info("Lead already active for contact {$contact->id} — skipping auto-create");
//             return;
//         }

//         $dto = CreateLeadDTO::fromFlow(
//             contactId: $contact->id,
//             flowNodeId: $node->id,
//             category: $node->lead_category,
//         );

//         try {
//             $lead = $this->leadRepository->create($company->id, $dto);
//             Log::info("Auto-created lead {$lead->id} for contact {$contact->id} from flow node {$node->id}");
//         } catch (\Exception $e) {
//             Log::error("Auto-create lead failed: " . $e->getMessage());
//         }
//     }

//     // ─── Resolve or create contact ────────────────────────────────────────────
//     private function resolveContact(Company $company, InboundMessageDTO $dto): Contact
//     {
//         return Contact::firstOrCreate(
//             ['company_id' => $company->id, 'phone' => $dto->phone],
//             ['wa_id' => $dto->waId, 'opted_in' => true]
//         );
//     }

//     // ─── Extract readable content from message ────────────────────────────────
//     private function extractContent(InboundMessageDTO $dto): string
//     {
//         return match ($dto->type) {
//             'text'        => $dto->text ?? '',
//             'interactive' => $dto->replyTitle ?? $dto->replyId ?? '[interactive reply]',
//             'image'       => '[Image]' . ($dto->caption ? ': ' . $dto->caption : ''),
//             'audio'       => '[Voice note]',
//             'video'       => '[Video]',
//             'document'    => '[Document]',
//             'sticker'     => '[Sticker]',
//             'location'    => '[Location]',
//             default       => '[' . $dto->type . ']',
//         };
//     }

//     // ─── WhatsApp API helpers ─────────────────────────────────────────────────
//     private function sendText(Company $company, string $phone, string $text): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'text',
//             'text'              => ['body' => $text, 'preview_url' => false],
//         ]);
//     }

//     private function sendButton(Company $company, string $phone, string $body, $children): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'interactive',
//             'interactive'       => [
//                 'type' => 'button',
//                 'body' => ['text' => $body],
//                 'action' => [
//                     'buttons' => $children->map(fn($c) => [
//                         'type'  => 'reply',
//                         'reply' => [
//                             'id'    => mb_substr($c->reply_id, 0, 256),
//                             'title' => mb_substr($c->title, 0, 20),
//                         ],
//                     ])->values()->all(),
//                 ],
//             ],
//         ]);
//     }

//     // ── Button variant for dynamic (array-based) options ──────────────────
//     private function sendButtonFromArray(Company $company, string $phone, string $body, array $options): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'interactive',
//             'interactive'       => [
//                 'type' => 'button',
//                 'body' => ['text' => $body],
//                 'action' => [
//                     'buttons' => collect($options)->map(fn($o) => [
//                         'type'  => 'reply',
//                         'reply' => [
//                             'id'    => mb_substr($o['reply_id'], 0, 256),
//                             'title' => mb_substr($o['title'], 0, 20),
//                         ],
//                     ])->values()->all(),
//                 ],
//             ],
//         ]);
//     }

//     private function sendList(Company $company, string $phone, string $body, $children): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'interactive',
//             'interactive'       => [
//                 'type' => 'list',
//                 'body' => ['text' => $body],
//                 'action' => [
//                     'button'   => 'View Options',
//                     'sections' => [[
//                         'title' => 'Options',
//                         'rows'  => $children->map(fn($c) => [
//                             'id'          => mb_substr($c->reply_id, 0, 200),
//                             'title'       => mb_substr($c->title, 0, 24),
//                             'description' => mb_substr($c->message ?? '', 0, 72),
//                         ])->values()->all(),
//                     ]],
//                 ],
//             ],
//         ]);
//     }

//     // ── List variant for dynamic (array-based) options ─────────────────────
//     private function sendListFromArray(Company $company, string $phone, string $body, array $options): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'interactive',
//             'interactive'       => [
//                 'type' => 'list',
//                 'body' => ['text' => $body],
//                 'action' => [
//                     'button'   => 'View Options',
//                     'sections' => [[
//                         'title' => 'Options',
//                         'rows'  => collect($options)->map(fn($o) => [
//                             'id'          => mb_substr($o['reply_id'], 0, 200),
//                             'title'       => mb_substr($o['title'], 0, 24),
//                             'description' => mb_substr($o['description'] ?? $o['subtitle'] ?? '', 0, 72),
//                         ])->values()->all(),
//                     ]],
//                 ],
//             ],
//         ]);
//     }

//     // ── Button with optional media header (single node, no multi_messages) ─
//     private function sendButtonWithOptionalMedia(Company $company, string $phone, FlowNode $node, $children): void
//     {
//         $interactive = [
//             'type' => 'button',
//             'body' => ['text' => $node->message],
//             'action' => [
//                 'buttons' => $children->map(fn($c) => [
//                     'type'  => 'reply',
//                     'reply' => [
//                         'id'    => mb_substr($c->reply_id, 0, 256),
//                         'title' => mb_substr($c->title,    0, 20),
//                     ],
//                 ])->values()->all(),
//             ],
//         ];

//         if ($node->media_type && $node->media_url && in_array($node->media_type, ['image', 'video', 'document'])) {
//             $mediaId = $this->uploadMediaToMeta($company, $node->media_url, $this->guessMimeType($node->media_type, $node->media_url));
//             $header  = ['type' => strtoupper($node->media_type)];
//             $header[strtolower($node->media_type)] = $mediaId ? ['id' => $mediaId] : ['link' => $node->media_url];
//             $interactive['header'] = $header;
//         }

//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'interactive',
//             'interactive'       => $interactive,
//         ]);
//     }

//     // ── Send image / video / document ───────────────────────────────────────
//     // Uploads to Meta's Media API first and sends by `id` — this is the
//     // reliable path recommended by WhatsApp. Only falls back to `link` if the
//     // upload itself fails (e.g. Meta's API is down), since a `link` send
//     // requires META's servers to fetch our URL directly, which silently fails
//     // behind broken storage:link setups, bad SSL chains, or bot-blocking WAFs —
//     // exactly the "text sends, media doesn't" symptom this replaces.
//     private function sendSingleMedia(Company $company, string $phone, string $type, string $url, ?string $caption, ?string $filename, ?string $mimeType = null): void
//     {
//         $mimeType = $mimeType ?: $this->guessMimeType($type, $url);
//         $mediaId  = $this->uploadMediaToMeta($company, $url, $mimeType);

//         $payload = $mediaId ? ['id' => $mediaId] : ['link' => $url];
//         if ($caption)  $payload['caption']  = $caption;
//         if ($filename) $payload['filename'] = $filename;

//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => $type,
//             $type               => $payload,
//         ]);
//     }

//     // ── Send audio ────────────────────────────────────────────────────────
//     private function sendAudio(Company $company, string $phone, string $url, ?string $mimeType = null): void
//     {
//         $mimeType = $mimeType ?: 'audio/mpeg';
//         $mediaId  = $this->uploadMediaToMeta($company, $url, $mimeType);

//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'audio',
//             'audio'             => $mediaId ? ['id' => $mediaId] : ['link' => $url],
//         ]);
//     }

//     // ── Send location ─────────────────────────────────────────────────────
//     private function sendLocation(Company $company, string $phone, FlowNode $node): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'location',
//             'location'          => [
//                 'latitude'  => $node->location_lat,
//                 'longitude' => $node->location_lng,
//                 'name'      => $node->location_name    ?? '',
//                 'address'   => $node->location_address ?? '',
//             ],
//         ]);
//     }

//     // ── Upload a locally-hosted file to Meta's Media API, return its media id ──
//     // Fetches the bytes from our own storage URL (server-to-server, so it works
//     // even if Meta's own crawler would be blocked) and re-uploads them to
//     // /{phone_number_id}/media. Returns null on any failure so callers can fall
//     // back to `link` instead of dropping the message entirely.
//     private function uploadMediaToMeta(Company $company, string $url, string $mimeType): ?string
//     {
//         if (!$company->wa_phone_id || !$company->decrypt_wa_access_token) return null;

//         try {
//             $token = $company->decrypt_wa_access_token;
//             try { $token = decrypt($token); } catch (\Exception) { /* already plain */ }

//             $fileResponse = Http::timeout(15)->get($url);
//             if (!$fileResponse->successful()) {
//                 Log::error("uploadMediaToMeta: could not fetch source file {$url} — status={$fileResponse->status()}");
//                 return null;
//             }

//             $response = Http::withToken($token)
//                 ->timeout(20)
//                 ->attach('file', $fileResponse->body(), basename(parse_url($url, PHP_URL_PATH) ?: 'file'), ['Content-Type' => $mimeType])
//                 ->post("https://graph.facebook.com/v21.0/{$company->wa_phone_id}/media", [
//                     'messaging_product' => 'whatsapp',
//                     'type'              => $mimeType,
//                 ]);

//             if ($response->successful()) {
//                 return $response->json('id');
//             }

//             Log::error("uploadMediaToMeta: Meta upload failed for {$url} — " . $response->body());
//             return null;
//         } catch (\Exception $e) {
//             Log::error("uploadMediaToMeta exception for {$url}: " . $e->getMessage());
//             return null;
//         }
//     }

//     // ── Best-effort mime type guess from node type + file extension ────────
//     private function guessMimeType(string $type, string $url): string
//     {
//         $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));

//         return match (true) {
//             $type === 'image' && $ext === 'png'          => 'image/png',
//             $type === 'image'                            => 'image/jpeg',
//             $type === 'video'                            => 'video/mp4',
//             $type === 'audio' && $ext === 'ogg'           => 'audio/ogg',
//             $type === 'audio'                             => 'audio/mpeg',
//             $type === 'document' && $ext === 'pdf'        => 'application/pdf',
//             $type === 'document' && $ext === 'doc'        => 'application/msword',
//             $type === 'document' && $ext === 'docx'       => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
//             default                                       => 'application/octet-stream',
//         };
//     }

//     // ─── POST to Meta Graph API (single dispatch path — no more duplicate) ────
//     private function dispatch(Company $company, array $payload): void
//     {
//         if (!$company->wa_phone_id || !$company->decrypt_wa_access_token) {
//             Log::error("Company {$company->id} has no WA credentials — cannot send message");
//             return;
//         }

//         try {
//             $token = $company->decrypt_wa_access_token;
//             try {
//                 $token = decrypt($token);
//             } catch (\Exception) { /* already plain */
//             }

//             $response = Http::withToken($token)
//                 ->timeout(10)
//                 ->post("https://graph.facebook.com/v21.0/{$company->wa_phone_id}/messages", $payload);

//             if ($response->successful()) {
//                 $waId = $response->json('messages.0.id');

//                 MessageLog::create([
//                     'company_id'    => $company->id,
//                     'wa_message_id' => $waId,
//                     'direction'     => 'outbound',
//                     'type'          => $payload['type'],
//                     'phone'         => $payload['to'],
//                     'content'       => $this->extractOutboundContent($payload),
//                     'status'        => 'sent',
//                     'cost'          => 1,
//                 ]);

//                 Log::info("WA message sent: waId={$waId} to={$payload['to']} company={$company->id}");
//             } else {
//                 $error = $response->json('error.message') ?? 'Unknown error';
//                 $code  = $response->json('error.code');
//                 Log::error("WA send failed: [{$code}] {$error}", [
//                     'company'  => $company->id,
//                     'to'       => $payload['to'],
//                     'type'     => $payload['type'],
//                     'response' => $response->json(),
//                 ]);

//                 // Persist failures too — previously only successes were logged to
//                 // MessageLog, making "media silently failed" invisible in the UI.
//                 MessageLog::create([
//                     'company_id' => $company->id,
//                     'direction'  => 'outbound',
//                     'type'       => $payload['type'],
//                     'phone'      => $payload['to'],
//                     'content'    => $this->extractOutboundContent($payload) . " [FAILED: {$error}]",
//                     'status'     => 'failed',
//                     'cost'       => 0,
//                 ]);
//             }
//         } catch (\Exception $e) {
//             Log::error("WA dispatch exception: " . $e->getMessage(), ['company' => $company->id]);
//         }
//     }

//     private function extractOutboundContent(array $payload): string
//     {
//         return match ($payload['type']) {
//             'text'        => $payload['text']['body'] ?? '',
//             'image'       => '[Image]' . (!empty($payload['image']['caption']) ? ': ' . $payload['image']['caption'] : ''),
//             'video'       => '[Video]' . (!empty($payload['video']['caption']) ? ': ' . $payload['video']['caption'] : ''),
//             'document'    => '[Document]' . (!empty($payload['document']['filename']) ? ': ' . $payload['document']['filename'] : ''),
//             'audio'       => '[Audio message]',
//             'location'    => '[Location]' . (!empty($payload['location']['name']) ? ': ' . $payload['location']['name'] : ''),
//             'interactive' => match ($payload['interactive']['type'] ?? '') {
//                 'button' => $payload['interactive']['body']['text'] ?? '[button message]',
//                 'list'   => $payload['interactive']['body']['text'] ?? '[list message]',
//                 default  => '[interactive]',
//             },
//             default => '[' . $payload['type'] . ']',
//         };
//     }

//     private function isGreeting(?string $text): bool
//     {
//         if (!$text) return false;
//         return in_array(strtolower(trim($text)), self::GREETING_KEYWORDS);
//     }
// }
// namespace App\Modules\Webhook\Services;

// use App\Models\Company;
// use App\Models\Contact;
// use App\Models\FlowBuilder;
// use App\Models\FlowNode;
// use App\Models\FlowSession;
// use App\Models\MessageBlacklist;
// use App\Models\MessageLog;
// use App\Modules\Lead\DTOs\CreateLeadDTO;
// use App\Modules\Lead\Repositories\Interfaces\LeadRepositoryInterface;
// use App\Modules\Webhook\DTOs\InboundMessageDTO;
// use App\Modules\Webhook\DTOs\StatusUpdateDTO;
// use Illuminate\Support\Facades\Http;
// use Illuminate\Support\Facades\Log;

// class WebhookService
// {
//     // ── STOP / unsubscribe keywords ────────────────────────────────────────
//     private const OPT_OUT_KEYWORDS = [
//         'stop',
//         'unsubscribe',
//         'optout',
//         'opt out',
//         'quit',
//         'cancel',
//         'remove',
//         'end',
//         'block',
//         'no more',
//     ];

//     // ── Re-subscribe keywords ──────────────────────────────────────────────
//     private const OPT_IN_KEYWORDS = [
//         'start',
//         'subscribe',
//         'yes',
//         'optin',
//         'opt in',
//         'resume',
//         'restart',
//         'begin',
//     ];

//     // ── Greeting keywords → send welcome menu ──────────────────────────────
//     private const GREETING_KEYWORDS = [
//         'hi',
//         'hello',
//         'hey',
//         'start',
//         'menu',
//         'hai',
//         'helo',
//         'hii',
//         'hola',
//         'namaste',
//         'vanakkam',
//         'ഹലോ',
//     ];

//     // Options row cap enforced by WhatsApp for interactive lists
//     private const MAX_LIST_ROWS = 10;

//     public function __construct(
//         private readonly LeadRepositoryInterface $leadRepository,
//     ) {}

//     // ─── Handle inbound message ───────────────────────────────────────────────
//     public function handleInbound(Company $company, InboundMessageDTO $dto): void
//     {
//         // 1. Blacklist check — silent ignore, no reply, no lead
//         $isBlacklisted = MessageBlacklist::where('company_id', $company->id)
//             ->where('phone', $dto->phone)
//             ->exists();

//         if ($isBlacklisted) {
//             Log::info("Blacklisted number {$dto->phone} ignored for company {$company->id}");
//             return;
//         }

//         // 2. Find or create contact
//         $contact = $this->resolveContact($company, $dto);

//         // 3. Log inbound message with full content
//         MessageLog::create([
//             'company_id'    => $company->id,
//             'contact_id'    => $contact->id,
//             'wa_message_id' => $dto->messageId,
//             'direction'     => 'inbound',
//             'type'          => $dto->type,
//             'phone'         => $dto->phone,
//             'content'       => $this->extractContent($dto),
//             'status'        => 'received',
//             'cost'          => 0,
//         ]);

//         $contact->update(['last_message_at' => now()]);

//         // 4. STOP / opt-out handling (before any flow routing)
//         if ($dto->type === 'text') {
//             $msgText = strtolower(trim($dto->text ?? ''));

//             if (in_array($msgText, self::OPT_OUT_KEYWORDS)) {
//                 $contact->update(['opted_in' => false, 'opted_out_at' => now()]);
//                 $this->sendText(
//                     $company,
//                     $dto->phone,
//                     "You have been unsubscribed. ✅\n\nYou will no longer receive messages from us.\n\nReply *START* anytime to resubscribe."
//                 );
//                 Log::info("Contact {$contact->id} opted out via keyword: {$msgText}");
//                 return;
//             }

//             if (in_array($msgText, self::OPT_IN_KEYWORDS) && !$contact->opted_in) {
//                 $contact->update(['opted_in' => true, 'opted_out_at' => null]);
//                 $this->sendText(
//                     $company,
//                     $dto->phone,
//                     "Welcome back! 👋 You have been resubscribed successfully. ✅"
//                 );
//                 // Continue — send welcome menu below
//             }
//         }

//         // 5. Check opted-in status — skip opted-out contacts
//         if (!$contact->fresh()->opted_in) {
//             Log::info("Contact {$contact->id} is opted out — skipping flow routing");
//             return;
//         }

//         // 6. Resolve active flow builder
//         // $builder = $this->resolveFlowBuilder($company, $dto->text ?? '');

//         [$builder, $triggerReason] = $this->resolveFlowBuilderWithReason($company, $dto->text ?? '');

//         // 7. Check active flow session (mid-conversation)
//         $session = FlowSession::where('company_id', $company->id)
//             ->where('phone', $dto->phone)
//             ->where('expires_at', '>', now())
//             ->first();


//         // 8. Interactive reply → match flow node
//         if ($dto->type === 'interactive' && $dto->replyId) {
//             $this->handleFlowReply($company, $contact, $dto, $builder?->id);
//             return;
//         }

//          // 9. ── KEY FIX ──
//         // If a KEYWORD builder matched → always send its welcome menu
//         // regardless of what the text was (it was the trigger word itself)
//         if ($triggerReason === 'keyword' && $builder) {
//             Log::info("Keyword triggered builder {$builder->id} '{$builder->name}' — sending its welcome menu");
//             $session?->delete(); // clear any existing session — fresh start
//             $this->sendWelcomeMenu($company, $dto->phone, $builder->id);
//             return;
//         }

//         // 10. Text greeting OR new conversation → send welcome menu
//         if ($dto->type === 'text' && $this->isGreeting($dto->text)) {
//             $session?->delete();
//             $this->sendWelcomeMenu($company, $dto->phone, $builder?->id);
//             return;
//         }

//         // 11. Mid-session text → try to match current node's children
//         if ($session && $dto->type === 'text') {
//             $matched = $this->matchTextToNode($company, $contact, $dto, $session, $builder?->id);
//             if ($matched) return;
//         }

//         // 12. Default fallback response
//         $this->sendText(
//             $company,
//             $dto->phone,
//             "Thank you for your message! 😊 Our team will get back to you shortly.\n\nReply *menu* to see our options."
//         );
//     }

//     // ─── Handle status update (sent/delivered/read/failed) ────────────────────
//     public function handleStatusUpdate(Company $company, StatusUpdateDTO $dto): void
//     {
//         $log = MessageLog::where('wa_message_id', $dto->waMessageId)->first();
//         if ($log) {
//             $updates = ['status' => $dto->status];
//             if ($dto->status === 'delivered') $updates['delivered_at'] = now();
//             if ($dto->status === 'read')      $updates['read_at']      = now();
//             $log->update($updates);
//         }

//         if (in_array($dto->status, ['delivered', 'read', 'failed'])) {
//             $cc = \App\Models\CampaignContact::where('wa_message_id', $dto->waMessageId)->first();
//             if ($cc) {
//                 $cc->update([
//                     'status'       => $dto->status,
//                     'delivered_at' => $dto->status === 'delivered' ? now() : $cc->delivered_at,
//                     'read_at'      => $dto->status === 'read'      ? now() : $cc->read_at,
//                 ]);

//                 \App\Models\Campaign::where('id', $cc->campaign_id)
//                     ->increment($dto->status === 'failed' ? 'failed' : $dto->status);
//             }
//         }
//     }

//     // ─── Resolve which flow builder to use ────────────────────────────────────
//     // Priority: keyword → season (date range) → default active

//     private function resolveFlowBuilderWithReason(Company $company, string $text): array
//     {
//         $keyword = strtolower(trim($text));
//         $now     = now();

//         // ── 1. Keyword match ──────────────────────────────────────────────
//         $keywordBuilders = FlowBuilder::where('company_id', $company->id)
//             ->where('trigger_type', 'keyword')
//             ->where('is_active', true)
//             ->get();

//         foreach ($keywordBuilders as $builder) {
//             $keywords = $builder->trigger_keywords ?? [];
//             if (is_string($keywords)) {
//                 $keywords = json_decode($keywords, true) ?? [];
//             }

//             $lowerKeywords = array_map('strtolower', array_map('trim', $keywords));

//             if (in_array($keyword, $lowerKeywords, true)) {
//                 Log::info("Keyword flow triggered: builder={$builder->id} name='{$builder->name}' keyword='{$keyword}'");
//                 return [$builder, 'keyword']; // ← returns reason
//             }
//         }

//         // ── 2. Season / date-range match (IST-aware) ──────────────────────
//         $seasonBuilder = FlowBuilder::where('company_id', $company->id)
//             ->where('trigger_type', 'season')
//             ->where('is_active', true)
//             ->where('active_from',  '<=', $now)
//             ->where('active_until', '>=', $now)
//             ->orderByDesc('active_from')
//             ->first();

//         if ($seasonBuilder) {
//             Log::info("Season flow active: builder={$seasonBuilder->id} name='{$seasonBuilder->name}'");
//             return [$seasonBuilder, 'season'];
//         }

//         // ── 3. Default fallback ────────────────────────────────────────────
//         $default = FlowBuilder::where('company_id', $company->id)
//             ->where('trigger_type', 'default')
//             ->where('is_active', true)
//             ->first();

//         if (!$default) {
//             Log::warning("No active flow builder found for company={$company->id}");
//             return [null, null];
//         }

//         return [$default, 'default'];
//     }

//     // private function resolveFlowBuilder(Company $company, string $text): ?FlowBuilder
//     // {
//         // $keyword = strtolower(trim($text));
//         // $now     = now();

//         // $keywordBuilders = FlowBuilder::where('company_id', $company->id)
//         //     ->where('trigger_type', 'keyword')
//         //     ->where('is_active', true)
//         //     ->get();

//         // foreach ($keywordBuilders as $builder) {
//         //     // $keywords = json_decode($builder->trigger_keywords ?? '[]', true);
//         //     $keywords = $builder->trigger_keywords ?? [];
//         //     if (in_array($keyword, array_map('strtolower', $keywords))) {
//         //         Log::info("Keyword flow triggered: builder {$builder->id} for keyword '{$keyword}'");
//         //         return $builder;
//         //     }
//         // }

//         // $seasonBuilder = FlowBuilder::where('company_id', $company->id)
//         //     ->where('trigger_type', 'season')
//         //     ->where('is_active', true)
//         //     ->where('active_from',  '<=', $now)
//         //     ->where('active_until', '>=', $now)
//         //     ->first();

//         // if ($seasonBuilder) {
//         //     Log::info(
//         //         "Season flow active: builder={$seasonBuilder->id} name='{$seasonBuilder->name}'" .
//         //             " from={$seasonBuilder->active_from->toDateTimeString()}" .
//         //             " until={$seasonBuilder->active_until->toDateTimeString()}" .
//         //             " now_ist={$now->toDateTimeString()}"
//         //     );
//         //     return $seasonBuilder;
//         // }

//         // // ── 3. Default active flow (fallback) ────────────────────────────
//         // $default = FlowBuilder::where('company_id', $company->id)
//         //     ->where('trigger_type', 'default')
//         //     ->where('is_active', true)
//         //     ->first();

//         // if (!$default) {
//         //     Log::warning("No active flow builder found for company={$company->id}");
//         // }

//         // return $default;
//     // }

//     // ─── Match reply_id to flow node → send response → maybe create lead ─────
//     private function handleFlowReply(
//         Company $company,
//         Contact $contact,
//         InboundMessageDTO $dto,
//         ?int $builderId
//     ): void {

//         Log::info("Handling flow reply: company={$company->id} contact={$contact->id} reply_id={$dto->replyId} builder_id={$builderId}");
//         $query = FlowNode::where('company_id', $company->id)
//             ->where('reply_id', $dto->replyId)
//             ->where('is_active', true);

//         if ($builderId) {
//             $query->where('flow_builder_id', $builderId);
//         }

//         $node = $query->first();

//         if (!$node) {
//             Log::warning("No flow node found for reply_id={$dto->replyId} company={$company->id}");
//             $this->sendFallbackMessage($company, $dto->phone);
//             return;
//         }

//         $node->increment('trigger_count');

//         Log::info("Flow node triggered: node={$node->id} reply_id={$dto->replyId} company={$company->id}");
//         Log::info($node);

//         FlowSession::updateOrCreate(
//             ['company_id' => $company->id, 'phone' => $dto->phone],
//             [
//                 'contact_id'      => $contact->id,
//                 'current_node_id' => $node->id,
//                 'flow_builder_id' => $node->flow_builder_id,
//                 'context'         => [
//                     'last_reply_id' => $dto->replyId,
//                     'last_title'    => $dto->replyTitle,
//                     'history'       => [$dto->replyId],
//                 ],
//                 'expires_at' => now()->addHours(24),
//             ]
//         );

//         $this->sendNodeResponse($company, $dto->phone, $node);

//         if ($node->lead_category) {
//             $this->autoCreateLead($company, $contact, $node);
//         }
//     }

//     // ─── Try matching text input to current node's children ───────────────────
//     private function matchTextToNode(
//         Company $company,
//         Contact $contact,
//         InboundMessageDTO $dto,
//         FlowSession $session,
//         ?int $builderId
//     ): bool {
//         if (!$session->current_node_id) return false;

//         $currentNode = FlowNode::find($session->current_node_id);
//         if (!$currentNode) return false;

//         $children = $currentNode->children()->where('is_active', true)->get();
//         $msgText  = strtolower(trim($dto->text ?? ''));

//         $matched = $children->first(function ($child) use ($msgText) {
//             return strtolower(trim($child->title)) === $msgText
//                 || strtolower(trim($child->reply_id)) === $msgText;
//         });

//         if ($matched) {
//             $fakeDto = new InboundMessageDTO(
//                 phone: $dto->phone,
//                 waId: $dto->waId,
//                 messageId: $dto->messageId,
//                 type: 'interactive',
//                 text: $dto->text,
//                 interactiveType: 'button_reply',
//                 replyId: $matched->reply_id,
//                 replyTitle: $matched->title,
//                 rawPayload: $dto->rawPayload,
//                 caption: $dto->caption,
//             );
//             $this->handleFlowReply($company, $contact, $fakeDto, $builderId);
//             return true;
//         }

//         // Re-send current node options instead of matching nothing
//         $this->sendNodeResponse($company, $dto->phone, $currentNode);
//         return true;
//     }

//     // ─── Send welcome menu (root node) ────────────────────────────────────────
//     private function sendWelcomeMenu(Company $company, string $phone, ?int $builderId): void
//     {
//         $query = FlowNode::where('company_id', $company->id)
//             ->whereNull('parent_id')
//             ->where('is_active', true);

//         if ($builderId) {
//             $query->where('flow_builder_id', $builderId);
//         }

//         $root = $query->orderBy('sort_order')->first();

//         if (!$root) {
//             $this->sendText($company, $phone, "Welcome! 👋 How can we help you today?");
//             return;
//         }

//         $root->increment('trigger_count');
//         $this->sendNodeResponse($company, $phone, $root);
//     }

//     // ─── Build and send node response ──────────────────────────────────────────
//     // Order of precedence: dynamic (API-driven) → multi-message → single rich media
//     // → leaf text/media → button/list with static children.
//     private function sendNodeResponse(Company $company, string $phone, FlowNode $node): void
//     {
//         // ── Dynamic node: options fetched live from an external API ──────────
//         if ($node->is_dynamic && $node->dynamic_api_url) {
//             if ($node->message) {
//                 $this->sendText($company, $phone, $node->message);
//                 usleep(300000);
//             }

//             $options = $this->resolveDynamicOptions($node);

//             if ($options === null) {
//                 $this->sendFallbackMessage($company, $phone);
//                 return;
//             }

//             $this->sendDynamicOptions($company, $phone, $node, $options);
//             return;
//         }

//         $children = $node->children()->where('is_active', true)->orderBy('sort_order')->get();

//         // ── Multi-message node: send each block one-by-one, then options last ──
//         if ($node->hasMultipleMessages()) {
//             $this->sendMultipleMessages($company, $phone, $node->multi_messages);

//             if ($children->isNotEmpty()) {
//                 usleep(500000); // 0.5s gap before the buttons/list
//                 if ($node->type === 'button' && $children->count() <= 3) {
//                     $this->sendButton($company, $phone, '👇 Please select an option:', $children);
//                 } else {
//                     $this->sendList($company, $phone, '👇 Please select an option:', $children);
//                 }
//             }
//             return;
//         }

//         // ── Single rich-media node (no multi_messages) ──────────────────────────
//         if ($node->media_type === 'audio' && $node->media_url) {
//             $this->sendAudio($company, $phone, $node->media_url);
//             if ($node->message) {
//                 usleep(300000);
//                 $this->sendText($company, $phone, $node->message);
//             }
//             return;
//         }

//         if ($node->media_type === 'location' && $node->location_lat) {
//             $this->sendLocation($company, $phone, $node);
//             return;
//         }

//         if ($children->isEmpty()) {
//             if ($node->media_type && $node->media_url) {
//                 $this->sendSingleMedia($company, $phone, $node->media_type, $node->media_url, $node->media_caption, $node->media_filename);
//             } else {
//                 $this->sendText($company, $phone, $node->message ?: 'Thanks for your reply!');
//             }
//             return;
//         }

//         // ── Button / list with static children ──────────────────────────────────
//         if ($node->type === 'button' && $children->count() <= 3) {
//             $this->sendButtonWithOptionalMedia($company, $phone, $node, $children);
//         } else {
//             $this->sendList($company, $phone, $node->message, $children);
//         }
//     }

//     // ─── Fetch + normalize options for a dynamic node ──────────────────────────
//     // Returns null on any failure (bad response, timeout, empty payload) so the
//     // caller can fall back to a friendly message instead of a dead end.
//     private function resolveDynamicOptions(FlowNode $node): ?array
//     {
//         try {
//             $headers = [];
//             if ($node->dynamic_api_headers) {
//                 $decoded = json_decode($node->dynamic_api_headers, true);
//                 if (is_array($decoded)) $headers = $decoded;
//             }

//             $request = Http::withHeaders($headers)->timeout(8);
//             $method  = strtoupper($node->dynamic_api_method ?? 'GET');

//             $response = $method === 'POST'
//                 ? $request->post($node->dynamic_api_url)
//                 : $request->get($node->dynamic_api_url);

//             if (!$response->successful()) {
//                 Log::warning("Dynamic node API failed: node={$node->id} status={$response->status()}");
//                 return null;
//             }

//             $data = $response->json();
//             $rows = (is_array($data) && array_is_list($data)) ? $data : ($data['data'] ?? $data['results'] ?? []);

//             if (!is_array($rows) || empty($rows)) {
//                 Log::warning("Dynamic node API returned no rows: node={$node->id}");
//                 return null;
//             }

//             $labelField = $node->dynamic_label_field ?: 'name';
//             $valueField = $node->dynamic_value_field ?: 'id';

//             $options = collect($rows)->map(fn($row) => [
//                 'title'       => (string) ($row[$labelField] ?? 'Option'),
//                 'reply_id'    => (string) ($row[$valueField] ?? ''),
//                 'description' => $node->dynamic_description_field ? (string) ($row[$node->dynamic_description_field] ?? '') : '',
//                 'image'       => $node->dynamic_image_field ? ($row[$node->dynamic_image_field] ?? null) : null,
//                 'subtitle'    => $node->dynamic_subtitle_field ? ($row[$node->dynamic_subtitle_field] ?? null) : null,
//             ])
//                 ->filter(fn($o) => $o['reply_id'] !== '')
//                 ->take(self::MAX_LIST_ROWS)
//                 ->values()
//                 ->all();

//             return empty($options) ? null : $options;
//         } catch (\Exception $e) {
//             Log::error("Dynamic node fetch exception: node={$node->id} " . $e->getMessage());
//             return null;
//         }
//     }

//     // ─── Send normalized dynamic options as image(s) + button/list ────────────
//     private function sendDynamicOptions(Company $company, string $phone, FlowNode $node, array $options): void
//     {
//         $hasImages = collect($options)->contains(fn($o) => !empty($o['image']));

//         // WhatsApp list/button rows can't carry an image — send one photo per
//         // option first (caption = title/subtitle/description), then the picker.
//         if ($hasImages) {
//             foreach ($options as $i => $opt) {
//                 if ($i > 0) usleep(400000);
//                 if (!empty($opt['image'])) {
//                     $caption = trim(implode("\n", array_filter([$opt['title'], $opt['subtitle'] ?? null, $opt['description'] ?? null])));
//                     $this->sendSingleMedia($company, $phone, 'image', $opt['image'], $caption, null);
//                 }
//             }
//             usleep(400000);
//         }

//         $body = $node->message ?: 'Please choose an option:';

//         if (count($options) <= 3) {
//             $this->sendButtonFromArray($company, $phone, $body, $options);
//         } else {
//             $this->sendListFromArray($company, $phone, $body, $options);
//         }
//     }

//     // ─── Default fallback message when something upstream fails ───────────────
//     private function sendFallbackMessage(Company $company, string $phone): void
//     {
//         $this->sendText(
//             $company,
//             $phone,
//             "Sorry, that option isn't available right now — please try again in a moment, or reply *menu* to start over."
//         );
//     }

//     // ─── Send an array of messages sequentially (text/image/video/document/audio/location) ─
//     private function sendMultipleMessages(Company $company, string $phone, array $messages): void
//     {
//         foreach ($messages as $i => $msg) {
//             if ($i > 0) {
//                 usleep(400000); // WhatsApp doesn't guarantee order without a delay
//             }

//             $type = $msg['type'] ?? 'text';

//             match ($type) {
//                 'text'     => $this->sendText($company, $phone, $msg['content'] ?? $msg['text'] ?? ''),
//                 'image'    => $this->sendSingleMedia($company, $phone, 'image',    $msg['url'], $msg['caption'] ?? null, null),
//                 'video'    => $this->sendSingleMedia($company, $phone, 'video',    $msg['url'], $msg['caption'] ?? null, null),
//                 'document' => $this->sendSingleMedia($company, $phone, 'document', $msg['url'], $msg['caption'] ?? null, $msg['filename'] ?? 'Document.pdf'),
//                 'audio'    => $this->sendAudio($company, $phone, $msg['url']),
//                 'location' => $this->dispatch($company, [
//                     'messaging_product' => 'whatsapp',
//                     'to'                => $phone,
//                     'type'              => 'location',
//                     'location'          => [
//                         'latitude'  => $msg['lat'],
//                         'longitude' => $msg['lng'],
//                         'name'      => $msg['name']    ?? '',
//                         'address'   => $msg['address'] ?? '',
//                     ],
//                 ]),
//                 default => null,
//             };
//         }
//     }

//     // ─── Auto-create lead from flow ───────────────────────────────────────────
//     private function autoCreateLead(Company $company, Contact $contact, FlowNode $node): void
//     {
//         $existing = $this->leadRepository->findByContact($contact->id, $company->id);
//         if ($existing && !in_array($existing->stage, ['enrolled', 'lost'])) {
//             Log::info("Lead already active for contact {$contact->id} — skipping auto-create");
//             return;
//         }

//         $dto = CreateLeadDTO::fromFlow(
//             contactId: $contact->id,
//             flowNodeId: $node->id,
//             category: $node->lead_category,
//         );

//         try {
//             $lead = $this->leadRepository->create($company->id, $dto);
//             Log::info("Auto-created lead {$lead->id} for contact {$contact->id} from flow node {$node->id}");
//         } catch (\Exception $e) {
//             Log::error("Auto-create lead failed: " . $e->getMessage());
//         }
//     }

//     // ─── Resolve or create contact ────────────────────────────────────────────
//     private function resolveContact(Company $company, InboundMessageDTO $dto): Contact
//     {
//         return Contact::firstOrCreate(
//             ['company_id' => $company->id, 'phone' => $dto->phone],
//             ['wa_id' => $dto->waId, 'opted_in' => true]
//         );
//     }

//     // ─── Extract readable content from message ────────────────────────────────
//     private function extractContent(InboundMessageDTO $dto): string
//     {
//         return match ($dto->type) {
//             'text'        => $dto->text ?? '',
//             'interactive' => $dto->replyTitle ?? $dto->replyId ?? '[interactive reply]',
//             'image'       => '[Image]' . ($dto->caption ? ': ' . $dto->caption : ''),
//             'audio'       => '[Voice note]',
//             'video'       => '[Video]',
//             'document'    => '[Document]',
//             'sticker'     => '[Sticker]',
//             'location'    => '[Location]',
//             default       => '[' . $dto->type . ']',
//         };
//     }

//     // ─── WhatsApp API helpers ─────────────────────────────────────────────────
//     private function sendText(Company $company, string $phone, string $text): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'text',
//             'text'              => ['body' => $text, 'preview_url' => false],
//         ]);
//     }

//     private function sendButton(Company $company, string $phone, string $body, $children): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'interactive',
//             'interactive'       => [
//                 'type' => 'button',
//                 'body' => ['text' => $body],
//                 'action' => [
//                     'buttons' => $children->map(fn($c) => [
//                         'type'  => 'reply',
//                         'reply' => [
//                             'id'    => mb_substr($c->reply_id, 0, 256),
//                             'title' => mb_substr($c->title, 0, 20),
//                         ],
//                     ])->values()->all(),
//                 ],
//             ],
//         ]);
//     }

//     // ── Button variant for dynamic (array-based) options ──────────────────
//     private function sendButtonFromArray(Company $company, string $phone, string $body, array $options): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'interactive',
//             'interactive'       => [
//                 'type' => 'button',
//                 'body' => ['text' => $body],
//                 'action' => [
//                     'buttons' => collect($options)->map(fn($o) => [
//                         'type'  => 'reply',
//                         'reply' => [
//                             'id'    => mb_substr($o['reply_id'], 0, 256),
//                             'title' => mb_substr($o['title'], 0, 20),
//                         ],
//                     ])->values()->all(),
//                 ],
//             ],
//         ]);
//     }

//     private function sendList(Company $company, string $phone, string $body, $children): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'interactive',
//             'interactive'       => [
//                 'type' => 'list',
//                 'body' => ['text' => $body],
//                 'action' => [
//                     'button'   => 'View Options',
//                     'sections' => [[
//                         'title' => 'Options',
//                         'rows'  => $children->map(fn($c) => [
//                             'id'          => mb_substr($c->reply_id, 0, 200),
//                             'title'       => mb_substr($c->title, 0, 24),
//                             'description' => mb_substr($c->message ?? '', 0, 72),
//                         ])->values()->all(),
//                     ]],
//                 ],
//             ],
//         ]);
//     }

//     // ── List variant for dynamic (array-based) options ─────────────────────
//     private function sendListFromArray(Company $company, string $phone, string $body, array $options): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'interactive',
//             'interactive'       => [
//                 'type' => 'list',
//                 'body' => ['text' => $body],
//                 'action' => [
//                     'button'   => 'View Options',
//                     'sections' => [[
//                         'title' => 'Options',
//                         'rows'  => collect($options)->map(fn($o) => [
//                             'id'          => mb_substr($o['reply_id'], 0, 200),
//                             'title'       => mb_substr($o['title'], 0, 24),
//                             'description' => mb_substr($o['description'] ?? $o['subtitle'] ?? '', 0, 72),
//                         ])->values()->all(),
//                     ]],
//                 ],
//             ],
//         ]);
//     }

//     // ── Button with optional media header (single node, no multi_messages) ─
//     private function sendButtonWithOptionalMedia(Company $company, string $phone, FlowNode $node, $children): void
//     {
//         $interactive = [
//             'type' => 'button',
//             'body' => ['text' => $node->message],
//             'action' => [
//                 'buttons' => $children->map(fn($c) => [
//                     'type'  => 'reply',
//                     'reply' => [
//                         'id'    => mb_substr($c->reply_id, 0, 256),
//                         'title' => mb_substr($c->title,    0, 20),
//                     ],
//                 ])->values()->all(),
//             ],
//         ];

//         if ($node->media_type && $node->media_url && in_array($node->media_type, ['image', 'video', 'document'])) {
//             $interactive['header'] = [
//                 'type'                         => strtoupper($node->media_type),
//                 strtolower($node->media_type)  => ['link' => $node->media_url],
//             ];
//         }

//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'interactive',
//             'interactive'       => $interactive,
//         ]);
//     }

//     // ── Send image / video / document ───────────────────────────────────────
//     private function sendSingleMedia(Company $company, string $phone, string $type, string $url, ?string $caption, ?string $filename): void
//     {
//         $payload = ['link' => $url];
//         if ($caption)  $payload['caption']  = $caption;
//         if ($filename) $payload['filename'] = $filename;

//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => $type,
//             $type               => $payload,
//         ]);
//     }

//     // ── Send audio ────────────────────────────────────────────────────────
//     private function sendAudio(Company $company, string $phone, string $url): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'audio',
//             'audio'             => ['link' => $url],
//         ]);
//     }

//     // ── Send location ─────────────────────────────────────────────────────
//     private function sendLocation(Company $company, string $phone, FlowNode $node): void
//     {
//         $this->dispatch($company, [
//             'messaging_product' => 'whatsapp',
//             'to'                => $phone,
//             'type'              => 'location',
//             'location'          => [
//                 'latitude'  => $node->location_lat,
//                 'longitude' => $node->location_lng,
//                 'name'      => $node->location_name    ?? '',
//                 'address'   => $node->location_address ?? '',
//             ],
//         ]);
//     }

//     // ─── POST to Meta Graph API (single dispatch path — no more duplicate) ────
//     private function dispatch(Company $company, array $payload): void
//     {
//         if (!$company->wa_phone_id || !$company->wa_access_token) {
//             Log::error("Company {$company->id} has no WA credentials — cannot send message");
//             return;
//         }

//         try {
//             $token = $company->wa_access_token;
//             try {
//                 $token = decrypt($token);
//             } catch (\Exception) { /* already plain */
//             }

//             $response = Http::withToken($token)
//                 ->timeout(10)
//                 ->post("https://graph.facebook.com/v21.0/{$company->wa_phone_id}/messages", $payload);

//             if ($response->successful()) {
//                 $waId = $response->json('messages.0.id');

//                 MessageLog::create([
//                     'company_id'    => $company->id,
//                     'wa_message_id' => $waId,
//                     'direction'     => 'outbound',
//                     'type'          => $payload['type'],
//                     'phone'         => $payload['to'],
//                     'content'       => $this->extractOutboundContent($payload),
//                     'status'        => 'sent',
//                     'cost'          => 1,
//                 ]);

//                 Log::info("WA message sent: waId={$waId} to={$payload['to']} company={$company->id}");
//             } else {
//                 $error = $response->json('error.message') ?? 'Unknown error';
//                 $code  = $response->json('error.code');
//                 Log::error("WA send failed: [{$code}] {$error}", [
//                     'company'  => $company->id,
//                     'to'       => $payload['to'],
//                     'response' => $response->json(),
//                 ]);
//             }
//         } catch (\Exception $e) {
//             Log::error("WA dispatch exception: " . $e->getMessage(), ['company' => $company->id]);
//         }
//     }

//     private function extractOutboundContent(array $payload): string
//     {
//         return match ($payload['type']) {
//             'text'        => $payload['text']['body'] ?? '',
//             'image'       => '[Image]' . (!empty($payload['image']['caption']) ? ': ' . $payload['image']['caption'] : ''),
//             'video'       => '[Video]' . (!empty($payload['video']['caption']) ? ': ' . $payload['video']['caption'] : ''),
//             'document'    => '[Document]' . (!empty($payload['document']['filename']) ? ': ' . $payload['document']['filename'] : ''),
//             'audio'       => '[Audio message]',
//             'location'    => '[Location]' . (!empty($payload['location']['name']) ? ': ' . $payload['location']['name'] : ''),
//             'interactive' => match ($payload['interactive']['type'] ?? '') {
//                 'button' => $payload['interactive']['body']['text'] ?? '[button message]',
//                 'list'   => $payload['interactive']['body']['text'] ?? '[list message]',
//                 default  => '[interactive]',
//             },
//             default => '[' . $payload['type'] . ']',
//         };
//     }

//     private function isGreeting(?string $text): bool
//     {
//         if (!$text) return false;
//         return in_array(strtolower(trim($text)), self::GREETING_KEYWORDS);
//     }
// }
