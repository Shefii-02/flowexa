<?php

namespace App\Modules\WaChat\Services;

use App\Jobs\AnalyzeConversation;
use App\Models\Contact;
use App\Models\MetaAiConfig;
use App\Modules\WaChat\Models\AiAgentSession;
use App\Modules\WaChat\Services\Agent\ConversationFlow;
use App\Modules\WaChat\Models\AutomationRule;
use App\Modules\WaChat\Models\AutomationLog;
use App\Modules\WaChat\Models\FollowUpQueue;
use App\Modules\WaChat\Models\WahaSession;
use App\Modules\WaChat\Jobs\SendAutomationMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class AutomationEngine
{
    /** The chat the message really came from ("…@c.us" or a privacy id "…@lid") — replies go back to exactly this chat. */
    private ?string $replyChatId = null;

    /**
     * Called from the Node.js webhook bridge when a new message arrives.
     * Evaluates all active rules for the session/company and dispatches actions.
     */
    public function handleIncomingMessage(array $event): void
    {
        $sessionId = $event['session'] ?? null;
        $phone     = $event['from']    ?? null;
        $text      = $event['body']    ?? '';
        $isGroup   = str_ends_with((string)$phone, '@g.us');

        if (!$sessionId || !$phone || $isGroup) return;

        // openwa_sessions has no session_id column — the gateway's session is identified by its name
        $session = WahaSession::where('session_name', $sessionId)->first();
        if (!$session) return;

        $companyId = $session->company_id;
        if (\App\Support\CompanyLock::blocked((int) $companyId)) { \App\Support\CompanyLock::skipped((int) $companyId, 'WhatsApp automation'); return; }   // plan ended: no automations, AI or follow-ups
        $this->replyChatId = str_contains((string) $phone, '@') ? (string) $phone : null;
        $phone     = preg_replace('/@.*/', '', $phone);

        // ── Dispatch conversation analysis (non-blocking background job) ──────
        $metaAiConfig = MetaAiConfig::where('company_id', $companyId)
            ->where('is_enabled', true)
            ->where('analyze_on_message', true)
            ->first();

        if ($metaAiConfig) {
            $contact = Contact::where('company_id', $companyId)->where('phone', $phone)->first();
            if ($contact) {
                AnalyzeConversation::dispatch(
                    $companyId, $contact->id, $phone, $text, $sessionId
                )->onQueue('analysis');
            }
        }
        // ─────────────────────────────────────────────────────────────────────

        // session_id is nullable — a rule with no session picked applies to every session of the
        // company (see AutomationController::store()), so it must match here too, not just an
        // exact session_id equal to this webhook's. Mirrors WaCloudAutomationEngine::numberMatches.
        $rules = AutomationRule::where('company_id', $companyId)
            ->where(fn ($q) => $q->whereNull('session_id')->orWhere('session_id', $sessionId))
            ->where('is_active', true)
            ->orderBy('priority', 'desc')
            ->get();

        foreach ($rules as $rule) {
            $this->evaluateRule($rule, $companyId, $sessionId, $phone, $text, $event);
        }

        $this->sendCompanyWelcome($rules, $companyId, $sessionId, $phone);
    }

    /**
     * The welcome message set in WA Chat → Automations → Conversation Flow. It goes out when this message starts a new conversation and
     * nobody else is greeting: no "welcome message" rule exists, and the AI agent is not the one answering (manual mode, or the AI is off for now).
     * A different text can be set for a customer who is coming back after a long silence.
     */
    private function sendCompanyWelcome($rules, int $companyId, string $sessionId, string $phone): void
    {
        $company = \App\Models\Company::find($companyId);
        if (!$company || $rules->contains(fn ($r) => $r->rule_type === 'welcome_message')) { return; }
        // nothing typed in Conversation Flow → the built-in default welcome is used
        $new = trim((string) ConversationFlow::setting($company, 'welcome_message', '')) ?: ConversationFlow::DEFAULT_WELCOME_NEW;
        if ($company->responseModeAllows('wa_chat', 'ai_agent')) { return; }
        if (!ConversationFlow::isFresh($company, $phone, 'wa_chat')) { return; }
        $hours = ConversationFlow::windowHours($company);
        if (AutomationLog::where('company_id', $companyId)->where('contact_phone', $phone)->where('rule_type', 'welcome_message')->where('status', 'success')
            ->where('created_at', '>=', now()->subHours($hours))->exists()) { return; }

        $returning = trim((string) ConversationFlow::setting($company, 'welcome_message_returning', '')) ?: ConversationFlow::DEFAULT_WELCOME_BACK;
        $comingBack = \App\Models\MessageLog::where('company_id', $companyId)->where('channel', 'wa_chat')->where('phone', $phone)->where('created_at', '<', now()->subHours($hours))->exists();
        $contact = Contact::where('company_id', $companyId)->where('phone', $phone)->first();

        dispatch(new SendAutomationMessage(
            companyId: $companyId, sessionId: $sessionId, chatId: $this->replyChatId ?: $phone . '@c.us',
            message: ConversationFlow::personalize($comingBack ? $returning : $new, $company, $contact, $phone),
            ruleId: null, ruleType: 'welcome_message', phone: $phone,
        ));
    }

    private function evaluateRule(
        AutomationRule $rule,
        int $companyId,
        string $sessionId,
        string $phone,
        string $text,
        array $event
    ): void {
        try {
            $matched = match($rule->rule_type) {
                'welcome_message'    => $this->evalWelcome($rule, $phone, $companyId),
                'out_of_office'      => $this->evalOutOfOffice($rule),
                'lead_qualifier'     => $this->evalLeadQualifier($rule, $text),
                'keyword_trigger'    => $this->evalKeyword($rule, $text),
                'inactivity_trigger' => false, // handled by cron
                'follow_up_reminder' => false, // handled by cron
                'follow_up_agent'    => false, // handled by cron
                default              => false,
            };

            if (!$matched) return;

            $this->executeActions($rule, $companyId, $sessionId, $phone, $text);
        } catch (\Exception $e) {
            Log::error("AutomationEngine rule #{$rule->id} error: " . $e->getMessage());
            AutomationLog::create([
                'company_id'    => $companyId,
                'rule_id'       => $rule->id,
                'session_id'    => $sessionId,
                'contact_phone' => $phone,
                'rule_type'     => $rule->rule_type,
                'trigger_data'  => ['text' => $text],
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The welcome message is due when this message STARTS a conversation: nothing was said with this customer for the
     * company's window (default 72 h, Conversation flow settings) or their latest conversation was closed / handed over.
     * It is sent once per conversation, and never when the AI agent has just greeted them itself.
     */
    private function evalWelcome(AutomationRule $rule, string $phone, int $companyId): bool
    {
        $company = \App\Models\Company::find($companyId);
        if (!$company) { return false; }

        // the AI agent's own greeting (it runs just before the rules) already welcomed them — never double up
        if (AutomationLog::where('company_id', $companyId)->where('contact_phone', $phone)->where('rule_type', 'ai_agent')
            ->where('action_taken', 'greeting_sent')->where('created_at', '>=', now()->subMinute())->exists()) {
            return false;
        }
        if (!ConversationFlow::isFresh($company, $phone, 'wa_chat')) {
            return false;
        }

        // already welcomed within this window (a second message of the same opening burst)
        return !AutomationLog::where('rule_id', $rule->id)->where('contact_phone', $phone)->where('status', 'success')
            ->where('created_at', '>=', now()->subHours(ConversationFlow::windowHours($company)))->exists();
    }

    private function evalOutOfOffice(AutomationRule $rule): bool
    {
        if (!$rule->schedule_start || !$rule->schedule_end) return false;

        $now   = Carbon::now();
        $start = Carbon::createFromTimeString($rule->schedule_start);
        $end   = Carbon::createFromTimeString($rule->schedule_end);

        // Check day of week
        if (!empty($rule->schedule_days)) {
            $dayName = strtolower($now->format('l'));
            if (!in_array($dayName, $rule->schedule_days)) return true; // outside working days = OOO
        }

        // If end < start, overnight range
        if ($end->lt($start)) {
            return $now->gte($start) || $now->lte($end);
        }

        return !($now->gte($start) && $now->lte($end));
    }

    private function evalLeadQualifier(AutomationRule $rule, string $text): bool
    {
        $conditions = $rule->conditions ?? [];
        if (empty($conditions['qualifier_keywords'])) return true;

        $keywords = (array) $conditions['qualifier_keywords'];
        $lower    = mb_strtolower($text);

        foreach ($keywords as $kw) {
            if (str_contains($lower, mb_strtolower($kw))) return true;
        }

        return false;
    }

    private function evalKeyword(AutomationRule $rule, string $text): bool
    {
        $keywords = $rule->keywords ?? [];
        if (empty($keywords)) return false;

        $lower = mb_strtolower(trim($text));

        foreach ($keywords as $kw) {
            if (mb_strtolower(trim($kw)) === $lower) return true;
        }

        return false;
    }

    private function executeActions(
        AutomationRule $rule,
        int $companyId,
        string $sessionId,
        string $phone,
        string $text
    ): void {
        $actions = $rule->actions ?? [];
        $chatId  = $this->replyChatId ?: $phone . '@c.us';

        foreach ($actions as $action) {
            $type = $action['type'] ?? 'send_message';

            if ($type === 'send_message' && !empty($action['message'])) {
                // {name} → the customer's saved name, or a neutral default ("there") when only the number is known
                $company = \App\Models\Company::find($companyId);
                $contact = Contact::where('company_id', $companyId)->where('phone', $phone)->first();
                $message = $company ? ConversationFlow::personalize((string) $action['message'], $company, $contact, $phone) : (string) $action['message'];
                dispatch(new SendAutomationMessage(
                    companyId:  $companyId,
                    sessionId:  $sessionId,
                    chatId:     $chatId,
                    message:    $message,
                    ruleId:     $rule->id,
                    ruleType:   $rule->rule_type,
                    phone:      $phone,
                ));
            }

            if ($type === 'schedule_followup' && !empty($action['message'])) {
                $delayHours = $rule->delay_hours ?? 24;
                FollowUpQueue::create([
                    'company_id'      => $companyId,
                    'rule_id'         => $rule->id,
                    'session_id'      => $sessionId,
                    'contact_phone'   => $phone,
                    'message_payload' => ['text' => $action['message']],
                    'scheduled_at'    => now()->addHours($delayHours),
                    'status'          => 'pending',
                ]);
            }
        }

        AutomationLog::create([
            'company_id'    => $companyId,
            'rule_id'       => $rule->id,
            'session_id'    => $sessionId,
            'contact_phone' => $phone,
            'rule_type'     => $rule->rule_type,
            'trigger_data'  => ['text' => $text],
            'action_taken'  => json_encode($actions),
            'status'        => 'success',
        ]);
    }

    /**
     * Process inactivity rules — called from cron.
     */
    public function processInactivityRules(): void
    {
        $rules = AutomationRule::where('rule_type', 'inactivity_trigger')
            ->where('is_active', true)
            ->whereNotIn('company_id', \App\Support\CompanyLock::lockedIds())
            ->get();

        foreach ($rules as $rule) {
            $inactiveHours = $rule->inactivity_hours ?? 24;
            $actions       = $rule->actions ?? [];

            foreach ($actions as $action) {
                if (($action['type'] ?? '') !== 'send_message' || empty($action['message'])) continue;

                // Find contacts who had a log in the rule's session but last log > inactiveHours ago.
                // A rule scoped to one session only looks at that session's activity; an "all
                // sessions" rule (session_id null) covers every session of the company instead —
                // in which case the actual session a contact was last active on (MAX(session_id))
                // is what the reply below sends through, since the rule itself doesn't name one.
                $cutoff = now()->subHours($inactiveHours);

                $contacts = AutomationLog::where('company_id', $rule->company_id)
                    ->when($rule->session_id, fn ($q) => $q->where('session_id', $rule->session_id))
                    ->where('rule_id', '!=', $rule->id)
                    ->where('updated_at', '<', $cutoff)
                    ->whereNotIn('contact_phone', function ($q) use ($rule) {
                        $q->select('contact_phone')
                          ->from('automation_logs')
                          ->where('rule_id', $rule->id)
                          ->where('created_at', '>=', now()->subHours(($rule->inactivity_hours ?? 24) + 1));
                    })
                    ->selectRaw('contact_phone, MAX(session_id) as last_session_id')
                    ->groupBy('contact_phone')
                    ->get();

                foreach ($contacts as $contact) {
                    dispatch(new SendAutomationMessage(
                        companyId: $rule->company_id,
                        sessionId: $rule->session_id ?? $contact->last_session_id,
                        chatId:    $contact->contact_phone . '@c.us',
                        message:   $action['message'],
                        ruleId:    $rule->id,
                        ruleType:  $rule->rule_type,
                        phone:     $contact->contact_phone,
                    ));
                }
            }
        }
    }

    /**
     * Send due follow-up messages — called from cron.
     */
    public function processFollowUpQueue(): void
    {
        $due = FollowUpQueue::where('status', 'pending')
            ->where('scheduled_at', '<=', now())
            ->whereNotIn('company_id', \App\Support\CompanyLock::lockedIds())   // plan ended: queued follow-ups wait (and go out after renewal)
            ->get();

        foreach ($due as $item) {
            try {
                $message = $item->message_payload['text'] ?? '';
                if (!$message) {
                    $item->update(['status' => 'failed', 'executed_at' => now(), 'error_message' => 'Empty message']);
                    continue;
                }

                dispatch(new SendAutomationMessage(
                    companyId: $item->company_id,
                    sessionId: $item->session_id,
                    chatId:    $item->contact_phone . '@c.us',
                    message:   $message,
                    ruleId:    $item->rule_id,
                    ruleType:  'follow_up',
                    phone:     $item->contact_phone,
                ));

                $item->update(['status' => 'sent', 'executed_at' => now()]);
            } catch (\Exception $e) {
                $item->update(['status' => 'failed', 'executed_at' => now(), 'error_message' => $e->getMessage()]);
            }
        }
    }
}
