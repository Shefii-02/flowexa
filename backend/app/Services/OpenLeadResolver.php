<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadEvent;
use Illuminate\Support\Facades\Cache;

/**
 * One place that answers "does this customer already have a lead?" for every channel that creates leads on its own
 * (WA Chat / WA Cloud first message, the AI agent, the flow builder). A customer has at most ONE open lead: a repeat
 * enquiry is recorded as an activity on it and keeps its staff member — it never creates a second lead.
 * Creation runs under a per-contact lock so two handlers of the same inbound message cannot both create one.
 */
class OpenLeadResolver
{
    public const CLOSED = ['enrolled', 'lost', 'disqualified'];

    /**
     * Every contact row that is THIS customer: the contact itself plus any other row holding the same number under another spelling
     * (9876543210 / 919876543210 / +91…) — older data can hold one customer twice, and a lead sitting on the other row is still their lead.
     * @return int[]
     */
    public static function customerContactIds(int $companyId, int $contactId): array
    {
        $ids = [$contactId];
        try {
            $c = \App\Models\Contact::where('company_id', $companyId)->find($contactId);
            if ($c && \App\Models\Contact::isRealPhone((string) $c->phone, $c->wa_id)) {
                $ids = array_merge($ids, \App\Models\Contact::sameNumberIds($companyId, (string) $c->phone));
            }
        } catch (\Throwable) { /* no contacts table / column here: the contact on its own */ }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** One key per customer (their number, whatever the spelling) for the creation lock; a chat id that is not a number falls back to the contact. */
    private static function customerKey(int $companyId, int $contactId): string
    {
        try {
            $c = \App\Models\Contact::where('company_id', $companyId)->find($contactId);
            if ($c && \App\Models\Contact::isRealPhone((string) $c->phone, $c->wa_id)) { return 'p' . \App\Support\Phone::normalize((string) $c->phone); }
        } catch (\Throwable) { /* fall through */ }

        return 'c' . $contactId;
    }

    /** The customer's newest open lead (any category / source / contact row of the same number), or null. */
    public static function open(int $companyId, int $contactId): ?Lead
    {
        return Lead::where('company_id', $companyId)->whereIn('contact_id', self::customerContactIds($companyId, $contactId))
            ->whereNotIn('stage', array_values(array_unique(array_merge(self::CLOSED, \App\Modules\Lead\Services\LeadFollowUpService::closedStages($companyId)))))   // incl. the company's own won / lost stages
            ->orderByDesc('id')->first();
    }

    /**
     * Returns [lead, created]. If the contact already has an open lead it is returned untouched (created = false);
     * otherwise $create() runs and its lead is returned. Check + create happen inside one lock.
     * @return array{0: ?Lead, 1: bool}
     */
    public static function createOnce(int $companyId, int $contactId, \Closure $create): array
    {
        $run = function () use ($companyId, $contactId, $create): array {
            $existing = self::open($companyId, $contactId);
            if ($existing) {
                return [$existing, false];
            }
            $lead = $create();
            return [$lead, (bool) $lead];
        };

        try {
            return Cache::lock("lead-create:{$companyId}:" . self::customerKey($companyId, $contactId), 15)->block(8, $run);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return $run();   // never lose a lead because the lock was busy — the re-check inside still guards
        } catch (\BadMethodCallException) {
            return $run();   // cache driver without locks
        }
    }

    /**
     * The customer came in again (another number, the website, an ad form, a flow click …) while their lead is still open. Same staff keeps it, no second lead —
     * but the new request is recorded: a timeline event, and a line in the lead's activity table saying which channel it came through (and which one the lead
     * first came through). The same channel + detail repeating within ten minutes is recorded once.
     */
    public static function noteRepeat(Lead $lead, string $channel, array $payload = []): void
    {
        $detail = collect($payload)->only(['origin', 'campaign', 'form', 'node', 'category', 'product', 'note'])->filter()->map(fn ($v) => is_scalar($v) ? (string) $v : null)->filter()->values()->all();
        $where = trim(str_replace('_', ' ', $channel)) . ($detail ? ' (' . implode(' · ', array_slice($detail, 0, 3)) . ')' : '');
        $recent = LeadEvent::where('lead_id', $lead->id)->where('event', 'repeat_enquiry')->where('created_at', '>=', now()->subMinutes(10))->get()
            ->contains(fn ($e) => ($e->payload['where'] ?? null) === $where);
        if ($recent) { return; }

        LeadEvent::create([
            'lead_id'    => $lead->id,
            'company_id' => $lead->company_id,
            'user_id'    => null,
            'event'      => 'repeat_enquiry',
            'payload'    => ['channel' => $channel, 'where' => $where, 'first_source' => $lead->source] + $payload,
        ]);
        $first = str_replace('_', ' ', (string) $lead->source);
        $differs = $lead->source && trim(str_replace('_', ' ', $channel)) !== $first;
        \App\Models\LeadActivity::logNote((int) $lead->company_id, (int) $lead->id, $lead->assigned_to ? (int) $lead->assigned_to : null,
            "New request from the same customer via {$where}" . ($differs ? " — the lead first came in via {$first}" : '') . '. Kept on this lead, no second lead created.');
        $lead->touch();
    }
}
