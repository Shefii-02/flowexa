<?php

namespace App\Services\LeadAssignment;

use App\Models\Company;
use App\Models\LeadAssignment;
use App\Models\LeadAssignmentNotification;
use App\Models\LeadAssignmentRule;
use App\Models\StaffAvailability;
use App\Models\User;
use App\Modules\WaChat\Models\AiAgentSession;

class AiStaffHandoffService
{
    public function __construct(private readonly StaffScorer $scorer) {}

    /**
     * The AI hand-off queue. A lead the AI is handling is offered to ONE staff member at a time, best-ranked first.
     *  - never to someone who already had it (declined, ignored, or took too long) — so it is never repeated to the same person;
     *  - if they decline, or do not answer within the rule's timeout, it moves to the next person who has not had it;
     *  - when everyone eligible has had a turn, the AI simply keeps the chat.
     * Runs from the scheduler as a safety net; the real-time hops come from ExpireAiHandoffOffer and declineOffer().
     */
    public function offerToAvailableStaff(Company $company): void
    {
        $rule = LeadAssignmentRule::where('company_id', $company->id)->first();
        if (!$rule || !$rule->auto_assign_enabled) return;   // "Auto-assign new leads" off: nobody is offered anything, nobody is notified

        $this->expireStaleOffers($company, $rule);

        $aiAssignments = LeadAssignment::where('company_id', $company->id)
            ->where('status', 'ai_handling')
            ->whereNull('ai_offered_at')
            ->with(['contact'])
            ->get();

        $offered = [];   // contact ids already offered in this run
        foreach ($aiAssignments as $assignment) {
            // one offer per person: a second AI-held row for the same contact (or one already out for answer) is the same conversation
            if (in_array($assignment->contact_id, $offered, true)
                || LeadAssignment::where('company_id', $company->id)->where('contact_id', $assignment->contact_id)->where('status', 'ai_offered')->where('id', '!=', $assignment->id)->exists()) {
                $assignment->update(['status' => 'dropped', 'transfer_reason' => 'Duplicate of an open AI hand-off offer for the same person.']);
                continue;
            }
            if ($this->offerNext($assignment, $company, $rule)) {
                $offered[] = $assignment->contact_id;
            }
        }
    }

    /** Why this AI-held row should not be offered to anyone any more (null = it still should). */
    private function noLongerOffered(LeadAssignment $assignment): ?string
    {
        $lead = ($id = $this->leadIdFor($assignment)) ? \App\Models\Lead::withTrashed()->find($id) : null;
        if ($lead?->trashed()) { return 'The lead was deleted — no AI hand-off offer.'; }
        if ($lead && $lead->assigned_to) { return 'The lead already has an owner — no AI hand-off offer.'; }
        if ($lead && in_array($lead->stage, ['enrolled', 'lost'], true)) { return 'The lead is closed — no AI hand-off offer.'; }
        // another assignment for the same person is already with staff
        $owned = LeadAssignment::where('company_id', $assignment->company_id)->where('contact_id', $assignment->contact_id)->where('id', '!=', $assignment->id)
            ->whereIn('status', ['assigned', 'accepted'])->whereNotNull('staff_id')->exists();
        return $owned ? 'Another assignment for this person is already with staff — no AI hand-off offer.' : null;
    }

    /** Is the source (or the single account / campaign) this conversation came through switched off on Lead Assignment → Sources? */
    private function sourceIsOff(LeadAssignment $assignment): bool
    {
        return \App\Services\LeadSourceGate::assignmentIsOff($assignment);
    }

    public function offerTimeout(?LeadAssignmentRule $rule): int
    {
        return max(10, (int) ($rule?->notification_timeout_seconds ?: 60));
    }

    /** Offers this lead to the best-ranked staff member who has not had it yet. False = nobody left (the AI keeps the chat). */
    public function offerNext(LeadAssignment $assignment, Company $company, ?LeadAssignmentRule $rule = null): bool
    {
        $rule ??= LeadAssignmentRule::where('company_id', $company->id)->first();
        if (!$rule || !$rule->auto_assign_enabled) return false;   // auto-assign off = no offers, no notifications

        // a lead that has an owner already (assigned by hand, by a rule, or switched meanwhile), was closed or was deleted is nobody's to "take over from the AI"
        if ($why = $this->noLongerOffered($assignment)) {
            $assignment->update(['status' => 'dropped', 'transfer_reason' => $why]);
            return false;
        }

        // a source / account switched OFF captures nothing and notifies nobody. Not dropped: switching it back on resumes the offers.
        if ($this->sourceIsOff($assignment)) return false;

        // "Take over from the AI?" only makes sense once the AI has actually said something. A chat where it has handled 0 messages is not offered
        // (it is looked at again on the next run, after the AI replies). If the messages cannot be read at all the offer still goes out.
        $recent = $this->recentMessages($assignment);
        if ($recent && !array_filter($recent, fn ($m) => $m['from'] === 'ai')) return false;

        $picked = \Illuminate\Support\Facades\DB::transaction(function () use ($assignment, $company, $rule) {
            // lock: only one offer can be out for a lead at any time (two runs / a decline racing a timeout cannot both hand it out)
            $a = LeadAssignment::where('id', $assignment->id)->lockForUpdate()->first();
            if (!$a || $a->status !== 'ai_handling') return null;

            $already = LeadAssignmentNotification::where('assignment_id', $a->id)->where('notification_type', 'ai_offer')->pluck('staff_id')->all();
            $ranked = $this->scorer->rankStaff($company, $rule, null, $already);
            if ($ranked->isEmpty()) return null;

            $staff = $ranked->first()->staff;
            $a->update(['status' => 'ai_offered', 'ai_offered_at' => now()]);
            $note = LeadAssignmentNotification::create([
                'company_id' => $company->id, 'assignment_id' => $a->id, 'staff_id' => $staff->id,
                'notification_type' => 'ai_offer', 'channel' => 'both', 'sent_at' => now(),
            ]);
            return [$a, $staff, $note];
        });
        if (!$picked) return false;

        [$a, $staff, $note] = $picked;
        $timeout = $this->offerTimeout($rule);
        $this->sendHandoffOffer($a->load('contact'), $staff, $timeout);
        \App\Jobs\ExpireAiHandoffOffer::dispatch($a->id, $note->id)->delay(now()->addSeconds($timeout + 3));   // no answer by then → next person
        return true;
    }

    /** Time is up for one offer: if that person never answered, mark it ignored and pass the lead to the next in the queue. */
    public function expireOffer(int $assignmentId, int $notificationId): void
    {
        $expired = \Illuminate\Support\Facades\DB::transaction(function () use ($assignmentId, $notificationId) {
            $a = LeadAssignment::where('id', $assignmentId)->lockForUpdate()->first();
            $note = LeadAssignmentNotification::find($notificationId);
            // already taken / declined / answered, or a newer offer is out — nothing to do
            if (!$a || !$note || $a->status !== 'ai_offered' || $note->responded_at) return null;
            $note->update(['response' => 'no_response', 'responded_at' => now(), 'response_delay_seconds' => $note->sent_at ? $note->sent_at->diffInSeconds(now()) : null]);
            $a->update(['status' => 'ai_handling', 'ai_offered_at' => null]);
            return $a;
        });
        if ($expired) {
            $this->offerNext($expired, $expired->company ?? Company::find($expired->company_id));
        }
    }

    /** Scheduler safety net: offers whose delayed job never ran (queue down, restart) are expired here. */
    private function expireStaleOffers(Company $company, LeadAssignmentRule $rule): void
    {
        $cutoff = now()->subSeconds($this->offerTimeout($rule) + 30);
        LeadAssignment::where('company_id', $company->id)->where('status', 'ai_offered')->where('ai_offered_at', '<', $cutoff)->get()
            ->each(function (LeadAssignment $a) {
                $noteId = LeadAssignmentNotification::where('assignment_id', $a->id)->where('notification_type', 'ai_offer')->whereNull('responded_at')->latest('id')->value('id');
                if ($noteId) $this->expireOffer($a->id, $noteId);
                else { $a->update(['status' => 'ai_handling', 'ai_offered_at' => null]); }
            });
    }

    /** A staff member pressed "No, keep AI": the next person in the queue gets it (never the same one again). */
    public function declineOffer(LeadAssignment $assignment): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($assignment) {
            $a = LeadAssignment::where('id', $assignment->id)->lockForUpdate()->first();
            if ($a && $a->status === 'ai_offered') $a->update(['status' => 'ai_handling', 'ai_offered_at' => null]);
        });
        $this->offerNext($assignment->fresh(), Company::find($assignment->company_id));
    }

    public function handleStaffResponse(LeadAssignment $assignment, User $staff, string $response): void
    {
        if (strtolower(trim($response)) === 'yes') {
            $assignment->update([
                'staff_id'           => $staff->id,
                'status'             => 'assigned',
                'staff_confirmed_at' => now(),
                'transfer_reason'    => 'Staff took over from AI agent',
            ]);

            if ($assignment->ai_agent_session_id) {
                AiAgentSession::find($assignment->ai_agent_session_id)?->update([
                    'status' => 'handed_off',
                ]);
            }

            $availability = StaffAvailability::ensureExists($assignment->company_id, $staff->id);
            $availability->increment('current_leads_count');
        } else {
            LeadAssignmentNotification::where('assignment_id', $assignment->id)
                ->where('staff_id', $staff->id)
                ->whereNull('responded_at')
                ->latest()
                ->update(['response' => 'declined', 'responded_at' => now()]);

            // Reset so another offer can go out
            $assignment->update([
                'status'        => 'ai_handling',
                'ai_offered_at' => null,
            ]);
            $this->offerNext($assignment->fresh(), Company::find($assignment->company_id));   // straight on to the next person in the queue
        }
    }

    public function detectStaffResponseFromWhatsApp(Company $company, string $staffPhone, string $message): void
    {
        $staff = User::where('company_id', $company->id)->where('phone', $staffPhone)->first();
        if (!$staff) return;

        $pendingOffer = LeadAssignment::where('company_id', $company->id)
            ->where('status', 'ai_offered')
            ->whereHas('notifications', fn($q) =>
                $q->where('staff_id', $staff->id)->where('notification_type', 'ai_offer')
            )
            ->first();

        if ($pendingOffer) {
            $this->handleStaffResponse($pendingOffer, $staff, trim($message));
        }
    }

    /** The website-widget chat this person is in right now (their newest open one), so taking the offer can open it. */
    private function widgetConversationId(LeadAssignment $assignment): ?int
    {
        try {
            $contact = $assignment->contact;
            if (!$contact) { return null; }
            $digits = preg_replace('/\D+/', '', (string) $contact->phone);
            $q = \App\Models\WidgetConversation::where('company_id', $assignment->company_id)
                ->where(fn ($w) => $w->where('contact_id', $contact->id)->when(strlen($digits) >= 8, fn ($x) => $x->orWhere('visitor_phone', 'like', '%' . substr($digits, -10))))
                ->orderByRaw("status = 'closed'")->orderByDesc('last_message_at')->orderByDesc('id');
            return $q->value('id');
        } catch (\Throwable) {
            return null;   // no widget tables / columns — the offer still works, it just does not redirect
        }
    }

    /** The lead this conversation belongs to (so taking the offer can open it when there is no website-widget chat). */
    private function leadIdFor(LeadAssignment $assignment): ?int
    {
        if ($assignment->lead_id) { return (int) $assignment->lead_id; }
        return \App\Models\Lead::where('company_id', $assignment->company_id)->where('contact_id', $assignment->contact_id)
            ->whereNotIn('stage', ['enrolled', 'lost'])->latest('id')->value('id');
    }

    /**
     * The last few messages of the conversation the AI is handling, oldest → newest, for a chat-bubble preview in the offer.
     * Looks in the website-widget chat first, then WhatsApp Cloud, then the WA Chat gateway; empty when none can be read.
     * @return array<int,array{from:string,text:string}>  from = customer | ai | staff
     */
    /** Where the last recentMessages() read its conversation from, so the offer can say so. */
    private ?string $channel = null;

    private function recentMessages(LeadAssignment $assignment, int $limit = 6): array
    {
        $this->channel = null;
        $clip = fn (string $t) => mb_strimwidth(trim($t), 0, 140, '…');
        try {
            if ($wid = $this->widgetConversationId($assignment)) {
                $rows = \App\Models\WidgetMessage::where('widget_conversation_id', $wid)->whereIn('role', ['visitor', 'agent', 'staff'])->orderByDesc('id')->limit($limit)->get(['role', 'text', 'created_at'])->reverse();
                $out = $rows->filter(fn ($m) => trim((string) $m->text) !== '')->map(fn ($m) => ['from' => $m->role === 'visitor' ? 'customer' : ($m->role === 'agent' ? 'ai' : 'staff'), 'text' => $clip((string) $m->text), 'at' => $m->created_at?->toIso8601String()])->values()->all();
                if ($out) { $this->channel = 'Website chat'; return $out; }
            }
            $contact = $assignment->contact;
            if (!$contact) { return []; }
            $rows = \Illuminate\Support\Facades\DB::table('wa_messages as m')->join('wa_conversations as c', 'c.id', '=', 'm.conversation_id')
                ->where('m.company_id', $assignment->company_id)->where('c.contact_id', $contact->id)->where('m.type', 'text')
                ->orderByDesc('m.id')->limit($limit)->get(['m.direction', 'm.sender_type', 'm.content', 'm.created_at'])->reverse();
            $out = $rows->map(function ($m) use ($clip) {
                $a = json_decode((string) $m->content, true) ?: [];
                $t = (string) ($a['body'] ?? $a['text']['body'] ?? '');
                return $t === '' ? null : ['from' => $m->direction === 'inbound' ? 'customer' : ($m->sender_type === 'bot' ? 'ai' : 'staff'), 'text' => $clip($t), 'at' => $m->created_at ? \Carbon\Carbon::parse($m->created_at)->toIso8601String() : null];
            })->filter()->values()->all();
            if ($out) { $this->channel = 'WhatsApp Cloud'; return $out; }
            $session = \App\Modules\WaChat\Models\WahaSession::where('company_id', $assignment->company_id)->first();
            if ($session) {
                $chatId = $contact->wa_id ?: preg_replace('/\D+/', '', (string) $contact->phone) . '@c.us';
                $hist = \App\Services\Topics\GatewayChatHistory::recent($assignment->company, $session, (string) $chatId, $limit);
                if ($hist) { $this->channel = 'WhatsApp'; return array_map(fn ($m) => ['from' => $m['from'] === 'us' ? 'staff' : 'customer', 'text' => $clip($m['text']), 'at' => $m['at'] ?? null], $hist); }   // the gateway cannot say who wrote an outgoing message (the AI, a person, or the phone itself) — never counted as AI
            }
        } catch (\Throwable) {
            // the preview is a nicety — the offer goes out without it
        }
        return [];
    }

    /** Where the lead came from: the channel (Website Widget, WhatsApp Cloud …) and the specific account / number / sub-account / campaign within it. */
    private function sourceInfo(LeadAssignment $assignment): array
    {
        $lead = ($id = $this->leadIdFor($assignment)) ? \App\Models\Lead::find($id) : null;
        $src = $lead?->source ?: null;
        $cfg = $src ? (config('lead_sources')[$src] ?? null) : null;
        return [
            'source_label'  => $cfg['label'] ?? ($src ? ucfirst(str_replace('_', ' ', $src)) : ($assignment->source_type ? ucfirst(str_replace('_', ' ', (string) $assignment->source_type)) : null)),
            'source_icon'   => $cfg['icon'] ?? null,
            'origin_label'  => $lead?->origin_label ?: null,   // e.g. the WhatsApp number / Instagram account / flow node
            'origin_type'   => $lead?->origin_type ?: null,
            'campaign_name' => $assignment->campaign?->name,
        ];
    }

    private function sendHandoffOffer(LeadAssignment $assignment, User $staff, int $timeout = 60): void
    {
        $source = $this->sourceInfo($assignment);
        // what the offer shows: the last few messages as chat bubbles, and where taking the chat leads (computed once for both the socket and the push)
        $messages = $this->recentMessages($assignment);
        $aiCount = count(array_filter($messages, fn ($m) => $m['from'] === 'ai'));
        $widgetChat = $this->widgetConversationId($assignment);
        $leadId = $this->leadIdFor($assignment);

        // Emit via Node.js socket — fire and forget
        try {
            $internalKey = config('services.internal.key', '');
            $nodeUrl = config('services.chat.url', 'http://localhost:3005');
            $contact = $assignment->contact;

            \Illuminate\Support\Facades\Http::withHeaders(['X-Internal-Key' => $internalKey])
                ->post("{$nodeUrl}/api/internal/emit-notification", [
                    'type'     => 'ai_handoff_offer',
                    'staff_id' => $staff->id,
                    'data'     => [
                        'assignment_id'  => $assignment->id,
                        'contact_name'   => $contact?->name ?? 'Unknown',
                        'contact_phone'  => $contact?->phone ?? '',
                        'conversation_summary' => $contact?->conversation_summary ?? 'AI is handling this conversation.',
                        'ai_message_count' => $aiCount,
                        'messages_channel' => $this->channel,
                        'widget_conversation_id' => $widgetChat,
                        'lead_id' => $leadId,
                        'messages' => $messages,
                        'timeout_seconds' => $timeout,
                    ] + $source,
                ]);
        } catch (\Throwable) {
            // Non-critical — continue
        }

        // the same offer as a mobile push; tapping it (or having the app open) shows the Yes / No card
        $contact = $assignment->contact;
        \App\Services\StaffPush::toStaff($staff->id, 'ai_handoff_offers', 'ai_handoff_offer', '🤖 AI Agent offer',
            ($contact?->name ?: 'A customer') . ' — AI is handling this chat. Want to take over?', [
                'action' => 'ai_handoff_offer', 'assignment_id' => $assignment->id,
                'contact_name' => $contact?->name ?? 'Unknown', 'contact_phone' => $contact?->phone ?? '',
                'conversation_summary' => $contact?->conversation_summary ?? 'AI is handling this conversation.', 'ai_message_count' => $aiCount, 'messages_channel' => $this->channel ?? '',
                'widget_conversation_id' => $widgetChat, 'lead_id' => $leadId,
                'timeout_seconds' => $timeout, 'source_label' => $source['source_label'], 'origin_label' => $source['origin_label'], 'campaign_name' => $source['campaign_name'],
                'messages' => json_encode(array_slice($messages, -5), JSON_UNESCAPED_UNICODE),   // FCM data is text: the bubbles travel as JSON (kept short)
            ]);
    }
}
