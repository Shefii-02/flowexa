<?php

namespace App\Modules\Lead\Services;

use App\Models\Contact;
use App\Models\CrmTask;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A message goes out to a lead on WhatsApp and the lead is still in its first stage ("New"). What happens is set per company in
 * Leads Settings → WA reply (companies.settings.lead_wa_reply), separately for:
 *   • a person's reply — typed on the phone itself or in the chat screen: the lead can move to a chosen status and get a next follow-up;
 *   • the AUTO reply — recognised by its text (the admin types the exact message): same choices, own status / follow-up time.
 * Every change leaves a line in the lead's history and an automatic note in its activity log with the time it happened.
 *
 * "Enrolled" is a sale a person confirms, so a reply never sets that. Replies by the AI agent / chatbot that are NOT the configured
 * auto-reply text don't count, and neither do groups.
 */
class LeadReplyTracker
{
    public const DEFAULTS = [
        'phone' => ['change_status' => true, 'status' => 'contacted', 'followup' => false, 'followup_days' => 1, 'followup_time' => '10:00'],
        'auto'  => ['enabled' => false, 'message' => '', 'change_status' => true, 'status' => 'contacted', 'followup' => true, 'followup_days' => 1, 'followup_time' => '10:00'],
    ];

    /** The company's WA-reply rules, merged over the defaults. */
    public static function settings(int $companyId): array
    {
        $saved = (array) ((\App\Models\Company::find($companyId)?->settings ?? [])['lead_wa_reply'] ?? []);
        return ['phone' => array_merge(self::DEFAULTS['phone'], (array) ($saved['phone'] ?? [])), 'auto' => array_merge(self::DEFAULTS['auto'], (array) ($saved['auto'] ?? []))];
    }

    private static function norm(string $t): string { return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $t))); }

    /** @param array<string,mixed> $payload the gateway's message.sent event */
    public static function handleOutbound(int $companyId, array $payload): void
    {
        try {
            $to = (string) ($payload['to'] ?? $payload['chatId'] ?? '');
            if ($to === '' || str_ends_with($to, '@g.us') || str_contains($to, 'broadcast')) { return; }

            $cfg = self::settings($companyId);
            $body = self::norm((string) ($payload['body'] ?? $payload['text'] ?? ''));
            $auto = $cfg['auto']['enabled'] && self::norm((string) $cfg['auto']['message']) !== '' && $body !== '' && str_contains($body, self::norm((string) $cfg['auto']['message']));
            if (!$auto && in_array((string) ($payload['origin'] ?? ''), ['ai', 'chatbot'], true)) { return; }   // a bot answering is not a person following up
            $rule = $auto ? $cfg['auto'] : $cfg['phone'];

            $msgId = (string) ($payload['id'] ?? $payload['messageId'] ?? '');
            if ($msgId !== '' && !Cache::add("wa_reply_track:{$companyId}:{$msgId}", 1, now()->addHours(6))) { return; }

            $phone = preg_replace('/@.*/', '', $to);
            $contact = Contact::findByPhone($companyId, $phone) ?? Contact::where('company_id', $companyId)->where('wa_id', $to)->first();
            if (!$contact) { return; }

            $lead = Lead::where('company_id', $companyId)->where('contact_id', $contact->id)->whereNotIn('stage', ['enrolled', 'lost'])->orderByDesc('id')->first();
            if (!$lead || $lead->stage !== 'new') { return; }

            $changeStatus = (bool) $rule['change_status'] && in_array($rule['status'], LeadStageService::keys($companyId), true) && !in_array($rule['status'], LeadStageService::keysOfType($companyId, 'won'), true);
            $now = now();
            $who = $auto ? 'Auto reply sent on WhatsApp' : 'Replied on WhatsApp (phone / chat screen)';
            $lines = [$who . ' at ' . $now->format('j M Y, g:i A') . '.'];

            $first = !LeadActivity::where('lead_id', $lead->id)->where('kind', '!=', 'note')->exists();
            if ($changeStatus) {
                $from = $lead->stage;
                $lead->forceFill(['stage' => $rule['status'], 'followed_up_at' => $auto ? $lead->followed_up_at : $now])->saveQuietly();
                LeadEvent::create([
                    'lead_id' => $lead->id, 'company_id' => $companyId, 'user_id' => $lead->assigned_to, 'event' => 'stage_changed',
                    'payload' => ['from' => $from, 'to' => $rule['status'], 'reason' => $auto ? 'Auto reply sent on WhatsApp' : 'Replied on WhatsApp'],
                ]);
                $lines[] = "Status changed {$from} → {$rule['status']} at " . $now->format('g:i A') . '.';
            }

            if ($rule['followup'] && $lead->assigned_to && !CrmTask::where('lead_id', $lead->id)->where('type', 'followup')->where('status', 'open')->exists()) {
                $due = $now->copy()->addDays(max(0, (int) $rule['followup_days']));
                [$h, $m] = array_pad(array_map('intval', explode(':', (string) $rule['followup_time'])), 2, 0);
                $due->setTime(min(23, $h), min(59, $m));
                if ($due->lte($now)) { $due->addDay(); }
                LeadFollowUpService::replace($lead, $due, null, $auto ? 'Auto-reply follow-up' : 'Follow up after WhatsApp reply', (int) $lead->assigned_to);
                $lines[] = 'Next follow-up set for ' . $due->format('j M Y, g:i A') . '.';
            }

            if (count($lines) === 1) { return; }   // the rules are set to do nothing for this reply — leave no mark
            if ($lead->assigned_to) {
                // a person's reply is logged as a WhatsApp contact (counts as "contacted"); an auto reply is only a note — nobody spoke to the lead
                LeadActivity::create([
                    'company_id' => $companyId, 'lead_id' => $lead->id, 'user_id' => $lead->assigned_to, 'kind' => $auto ? 'note' : 'whatsapp', 'direction' => 'outgoing',
                    'is_first_contact' => !$auto && $first, 'notes' => implode(' ', $lines) . ' (logged automatically)', 'happened_at' => $now,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('LeadReplyTracker: ' . $e->getMessage());   // never lets lead tracking break the webhook
        }
    }
}
