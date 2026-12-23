<?php

namespace App\Modules\Lead\Services;

use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A person answers a lead on WhatsApp — typed on the phone itself, or in the chat screen — and the lead is still "New": it moves to "Contacted",
 * with a line in its history and a WhatsApp entry on its activity log (under the assigned staff member, so their "contacted" count is right).
 *
 * Only that one step is automatic. "Follow-up" needs a date somebody chooses, and "Enrolled" is a sale a person confirms — a reply alone never
 * proves either, so those stay manual. Replies by the AI agent / chatbot don't count, and neither do groups.
 */
class LeadReplyTracker
{
    /** @param array<string,mixed> $payload the gateway's message.sent event */
    public static function handleOutbound(int $companyId, array $payload): void
    {
        try {
            $to = (string) ($payload['to'] ?? $payload['chatId'] ?? '');
            if ($to === '' || str_ends_with($to, '@g.us') || str_contains($to, 'broadcast')) { return; }
            if (in_array((string) ($payload['origin'] ?? ''), ['ai', 'chatbot'], true)) { return; }   // a bot answering is not a person following up

            $msgId = (string) ($payload['id'] ?? $payload['messageId'] ?? '');
            if ($msgId !== '' && !Cache::add("wa_reply_track:{$companyId}:{$msgId}", 1, now()->addHours(6))) { return; }

            $phone = preg_replace('/@.*/', '', $to);
            $contact = Contact::findByPhone($companyId, $phone) ?? Contact::where('company_id', $companyId)->where('wa_id', $to)->first();
            if (!$contact) { return; }

            $lead = Lead::where('company_id', $companyId)->where('contact_id', $contact->id)->whereNotIn('stage', ['enrolled', 'lost'])->orderByDesc('id')->first();
            if (!$lead || $lead->stage !== 'new') { return; }

            $first = !LeadActivity::where('lead_id', $lead->id)->where('kind', '!=', 'note')->exists();
            $lead->forceFill(['stage' => 'contacted', 'followed_up_at' => now()])->saveQuietly();
            LeadEvent::create([
                'lead_id' => $lead->id, 'company_id' => $companyId, 'user_id' => $lead->assigned_to, 'event' => 'stage_changed',
                'payload' => ['from' => 'new', 'to' => 'contacted', 'reason' => 'Replied on WhatsApp'],
            ]);
            if ($lead->assigned_to) {
                LeadActivity::create([
                    'company_id' => $companyId, 'lead_id' => $lead->id, 'user_id' => $lead->assigned_to, 'kind' => 'whatsapp', 'direction' => 'outgoing',
                    'is_first_contact' => $first, 'notes' => 'Replied on WhatsApp (logged automatically).', 'happened_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('LeadReplyTracker: ' . $e->getMessage());   // never lets lead tracking break the webhook
        }
    }
}
