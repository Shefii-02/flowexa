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

    /** The contact's newest open lead (any category / source), or null. */
    public static function open(int $companyId, int $contactId): ?Lead
    {
        return Lead::where('company_id', $companyId)->where('contact_id', $contactId)
            ->whereNotIn('stage', self::CLOSED)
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
            return Cache::lock("lead-create:{$companyId}:{$contactId}", 15)->block(8, $run);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return $run();   // never lose a lead because the lock was busy — the re-check inside still guards
        } catch (\BadMethodCallException) {
            return $run();   // cache driver without locks
        }
    }

    /** Record on the lead's timeline that the customer came in again (flow click, campaign reply …). Same staff keeps it. */
    public static function noteRepeat(Lead $lead, string $channel, array $payload = []): void
    {
        LeadEvent::create([
            'lead_id'    => $lead->id,
            'company_id' => $lead->company_id,
            'user_id'    => null,
            'event'      => 'repeat_enquiry',
            'payload'    => ['channel' => $channel] + $payload,
        ]);
        $lead->touch();
    }
}
