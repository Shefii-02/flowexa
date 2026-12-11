<?php

namespace App\Modules\WaChat\Services;

use App\Models\CampaignContact;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\WaPhoneNumber;
use App\Modules\WaChat\Models\WahaMessageLog;
use App\Modules\WaChat\Models\WahaSession;
use App\Services\LeadAssignment\LeadAssignmentEngine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

// Runs on every inbound WhatsApp message — open-wa (WahaSessionController::webhook)
// and WA Cloud (WebhookService::handleInbound) alike — independent of whether the
// company has an AI playbook configured. ConversationalAgentService's own lead
// creation only fires when one exists (see its ensureContactAndLead()), so this is
// the one place that guarantees a lead exists for every WhatsApp conversation.
// Idempotent by design (firstOrCreate + an "already has an open lead" check before
// creating), so it's harmless if it also runs there for the same message.
class WaChatLeadAttributionService
{
    public function __construct(private readonly LeadAssignmentEngine $assignmentEngine) {}

    // ── open-wa: origin = which WA session received it, campaign = message_sender_jobs ──
    /** @return bool true if this reply resulted in a new lead being created. */
    public function handleInboundMessage(int $companyId, string $sessionRef, string $phone, ?Carbon $receivedAt = null, ?string $chatId = null, ?string $text = null, ?string $kind = null): bool
    {
        if (\App\Support\CompanyLock::blocked($companyId)) return false;   // plan ended: no lead from this chat
        return $this->attribute(
            chatId:         $chatId,
            companyId:      $companyId,
            phone:          $phone,
            receivedAt:     $receivedAt ?? now(),
            source:         'wa_chat',
            campaignField:  'wa_open_campaign_id',
            resolveOrigin:  fn() => $this->resolveWaSessionOrigin($companyId, $sessionRef),
            resolveCampaign: fn(Carbon $at) => $this->matchOpenWaCampaign($companyId, $phone, $at),
            text:           $text,
            kind:           $kind,
        );
    }

    // ── WA Cloud: origin = which of the company's phone numbers received it, campaign
    // = the existing Modules/Campaign `campaigns` table (leads.campaign_id already exists) ──
    /** @return bool true if this reply resulted in a new lead being created. */
    public function handleInboundMetaCloudMessage(int $companyId, string $phoneNumberId, string $phone, ?Carbon $receivedAt = null, ?string $text = null, ?string $kind = null): bool
    {
        if (\App\Support\CompanyLock::blocked($companyId)) return false;
        return $this->attribute(
            companyId:      $companyId,
            phone:          $phone,
            receivedAt:     $receivedAt ?? now(),
            source:         'whatsapp_cloud',
            campaignField:  'campaign_id',
            resolveOrigin:  fn() => $this->resolvePhoneNumberOrigin($companyId, $phoneNumberId),
            resolveCampaign: fn(Carbon $at) => $this->matchWaCloudCampaign($companyId, $phone, $at),
            text:           $text,
            kind:           $kind,
        );
    }

    private function attribute(
        int $companyId,
        string $phone,
        Carbon $receivedAt,
        string $source,
        string $campaignField,
        \Closure $resolveOrigin,
        \Closure $resolveCampaign,
        ?string $chatId = null,   // the real WhatsApp chat id ("…@lid" / "…@c.us") when the channel has one
        ?string $text = null,     // what this very message said (a voice note: its transcript) — for the review check
        ?string $kind = null,     // text | voice | audio | image | video | document | sticker | location …
    ): bool {
        if ($phone === '') {
            return false;
        }
        // only a one-to-one chat becomes a lead — never a group, broadcast list, Status or channel (WA Cloud has no chat id: a person)
        if ($chatId !== null && !\App\Support\WaChatId::isIndividual($chatId)) {
            return false;
        }

        $contact = Contact::forPhone($companyId, $phone, ['name' => $phone, 'source' => $source], $chatId);

        // A lead already open for this contact (not enrolled/lost) means this reply is
        // a continuation of an existing conversation — nothing new to create. A contact
        // whose only leads are already closed gets a fresh one below: re-engaging after
        // conversion is a new conversation, not a reopening of the old one.
        $hasOpenLead = Lead::where('company_id', $companyId)
            ->where('contact_id', $contact->id)
            ->whereNotIn('stage', ['enrolled', 'lost', 'disqualified'])
            ->exists();

        if ($hasOpenLead) {
            return false;
        }

        [$originType, $originId, $originLabel] = $resolveOrigin();
        $campaignId = $resolveCampaign($receivedAt);

        // source switched off in Assignment Rules → keep the contact in Held leads instead of creating the lead
        if (\App\Services\LeadSourceGate::intercept($companyId, $contact->id, $source, [
            'origin_type' => $originType, 'origin_id' => $originId, 'origin_label' => $originLabel, $campaignField => $campaignId,
            'text' => $text, 'kind' => $kind,
        ])) {
            return false;
        }

        $lead = Lead::create([
            'company_id'   => $companyId,
            'contact_id'   => $contact->id,
            'stage'        => 'new',
            'source'       => $source,
            'origin_type'  => $originType,
            'origin_id'    => $originId,
            'origin_label' => $originLabel,
            $campaignField => $campaignId,
            'notes'        => $campaignId
                ? "Auto-created from a reply to campaign #{$campaignId}."
                : 'Auto-created on first WhatsApp message.',
        ]);

        // Route it to staff right away — availability-based (StaffScorer/roundRobinPick only
        // ever pick a staff member whose StaffAvailability.is_available is true and who isn't
        // offline/busy), same engine every other lead source uses. Without this, a lead created
        // here would just sit unassigned until the leads:process-unassigned catch-up cron next
        // runs (every 5 minutes) — too slow for a customer waiting on a live reply. Best-effort:
        // a routing failure must never break inbound message processing, since the lead itself
        // is already saved and the 5-minute cron is still there as a safety net.
        try {
            $company = Company::find($companyId);
            if ($company && \App\Models\LeadAssignmentRule::routesInstantly($company->id)) {
                // wa_open_campaign_id (wa_chat) points at message_sender_jobs, a different table
                // from the campaigns entity LeadAssignment.campaign_id/duplicate detection expect
                // — only WA Cloud's campaignField ('campaign_id') is the same entity.
                $assignCampaignId = $campaignField === 'campaign_id' ? $campaignId : null;
                $this->assignmentEngine->assign($company, $contact, $source, $assignCampaignId, null, 'auto', $lead);
            }
        } catch (\Throwable $e) {
            Log::warning('WaChatLeadAttributionService: lead routing failed: ' . $e->getMessage());
        }

        return true;
    }

    /** @return array{0:?string,1:?int,2:?string} [originType, originId, originLabel] */
    private function resolveWaSessionOrigin(int $companyId, string $sessionRef): array
    {
        $session = WahaSession::where('company_id', $companyId)->where('session_name', $sessionRef)->first();
        if (!$session) {
            return [null, null, null];
        }
        return ['wa_session', $session->id, $session->display_name ?: $session->session_name];
    }

    /** @return array{0:?string,1:?int,2:?string} [originType, originId, originLabel] */
    private function resolvePhoneNumberOrigin(int $companyId, string $phoneNumberId): array
    {
        $number = WaPhoneNumber::where('company_id', $companyId)->where('phone_number_id', $phoneNumberId)->first();
        if (!$number) {
            return [null, null, null];
        }
        return ['phone_number', $number->id, $number->label ?: $number->display_number];
    }

    // Attributes the reply to the most recently-sent campaign that (a) actually messaged this
    // phone number and (b) is still within its own run duration — from the moment it started
    // sending (started_at) up to when it finished/was stopped (completed_at), or still open if
    // it's still running. This is what "leads received" on a campaign's run means: replies that
    // land while that campaign is actually running, not a manually-picked date range.
    private function matchOpenWaCampaign(int $companyId, string $phone, Carbon $receivedAt): ?int
    {
        $normalizedPhone = preg_replace('/\D/', '', $phone);
        if (!$normalizedPhone) {
            return null;
        }

        $log = WahaMessageLog::where('company_id', $companyId)
            ->where('status', 'sent')
            ->whereNotNull('job_id')
            ->whereHas('job', fn($q) => $q
                ->whereNotNull('started_at')
                ->where('started_at', '<=', $receivedAt)
                ->where(fn($q2) => $q2
                    ->whereNull('completed_at')
                    ->orWhere('completed_at', '>=', $receivedAt)))
            ->orderByDesc('sent_at')
            ->get()
            ->first(fn($l) => preg_replace('/\D/', '', $l->recipient_phone) === $normalizedPhone);

        return $log?->job_id;
    }

    // Same idea for WA Cloud: attributes the reply to the most recently-sent campaign
    // (Modules/Campaign) that messaged this phone and whose starts_at/ends_at run-time
    // window still covers the moment the reply came in.
    private function matchWaCloudCampaign(int $companyId, string $phone, Carbon $receivedAt): ?int
    {
        $normalizedPhone = preg_replace('/\D/', '', $phone);
        if (!$normalizedPhone) {
            return null;
        }

        $contact = CampaignContact::where('status', 'sent')
            ->whereHas('campaign', fn($q) => $q
                ->where('company_id', $companyId)
                ->whereNotNull('starts_at')
                ->whereNotNull('ends_at')
                ->where('starts_at', '<=', $receivedAt)
                ->where('ends_at', '>=', $receivedAt))
            ->orderByDesc('sent_at')
            ->get()
            ->first(fn($c) => preg_replace('/\D/', '', $c->phone) === $normalizedPhone);

        return $contact?->campaign_id;
    }
}
