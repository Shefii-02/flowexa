<?php

namespace App\Modules\Lead\Services;

use App\Models\HeldLead;
use App\Models\Lead;
use App\Modules\Lead\DTOs\CreateLeadDTO;
use App\Modules\Lead\Exceptions\LeadException;

/** Moves what a switched-off source captured into Leads (the normal lead path, so auto-assign still applies) — or discards it. */
class HeldLeadService
{
    public function __construct(private readonly LeadService $leads) {}

    /** @return array{status:string, lead_id:?int, note:?string} */
    public function move(HeldLead $h, int $userId, ?int $assignTo = null): array
    {
        if ($h->status !== 'held') {
            return ['status' => $h->status, 'lead_id' => $h->lead_id, 'note' => 'Already handled.'];
        }
        try {
            $lead = $this->leads->create($h->company_id, new CreateLeadDTO(
                contactId: (int) $h->contact_id, source: $h->source, category: $h->category, priority: $h->priority ?: 'medium', notes: $h->notes,
                flowNodeId: $h->flow_node_id, campaignId: $h->campaign_id, originType: $h->origin_type, originId: $h->origin_id, originLabel: $h->origin_label,
            ));
            if ($h->wa_open_campaign_id) {
                Lead::whereKey($lead->id)->update(['wa_open_campaign_id' => $h->wa_open_campaign_id]);
            }
            if ($assignTo) {
                // the reviewer picked who gets it — same checks as any assignment (the person must belong to this company)
                $who = \App\Models\User::where('company_id', $h->company_id)->where('is_active', true)->find($assignTo);
                if ($who) { $lead = app(\App\Modules\Lead\Repositories\LeadRepository::class)->assign($lead, $who->id, $userId); }
            }
            if ($h->held_reason === 'needs_review') {
                // the lead's own log shows who let it in — and what it was seen as
                \App\Models\LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $h->company_id, 'user_id' => $userId, 'event' => 'lead_review_approved', 'payload' => [
                    'by' => \App\Models\User::whereKey($userId)->value('name'), 'topic' => $h->topic, 'held_at' => $h->first_captured_at?->toIso8601String(), 'hits' => $h->hits,
                    'assigned_to' => $assignTo ? \App\Models\User::whereKey($assignTo)->value('name') : null,
                ]]);
            }
            $this->finish($h, 'moved', $lead->id, $userId, null);
            return ['status' => 'moved', 'lead_id' => $lead->id, 'note' => null];
        } catch (LeadException $e) {
            // the contact already has an open lead (it may have been created by hand meanwhile) — nothing to move
            $open = Lead::where('company_id', $h->company_id)->where('contact_id', $h->contact_id)->whereNotIn('stage', ['enrolled', 'lost'])->latest()->value('id');
            $this->finish($h, 'discarded', $open, $userId, 'This contact already has an open lead.');
            return ['status' => 'duplicate', 'lead_id' => $open, 'note' => 'Already has an open lead.'];
        }
    }

    /** Why a held contact was not a lead — fixed choices, so they can be counted. */
    public const REASONS = ['doubt' => 'Doubt / general query', 'technical' => 'Technical / support issue', 'wrong_message' => 'Wrong number or message', 'not_admission' => 'Not related to admission', 'other' => 'Other'];

    public function discard(HeldLead $h, int $userId, ?string $note = null, ?string $reason = null): void
    {
        if ($h->status === 'held') {
            if ($reason && isset(self::REASONS[$reason]) && \Illuminate\Support\Facades\Schema::hasColumn('held_leads', 'discard_reason')) {
                $h->forceFill(['discard_reason' => $reason])->save();
            }
            $this->finish($h, 'discarded', null, $userId, $note ?: ($reason && isset(self::REASONS[$reason]) ? 'Not a lead — ' . self::REASONS[$reason] : 'Discarded by staff.'));
        }
    }

    /**
     * Hands a contact that is waiting for review to a staff member, by the company's normal round robin (available, under their lead cap,
     * fewest leads today, longest idle). Nobody free → it stays unassigned and a team head sees it. Never throws: holding must not fail.
     */
    public function autoAssign(HeldLead $h): void
    {
        try {
            if ($h->assigned_to || $h->status !== 'held' || !\Illuminate\Support\Facades\Schema::hasColumn('held_leads', 'assigned_to')) { return; }
            $company = \App\Models\Company::find($h->company_id);
            if (!$company) { return; }
            $staff = app(\App\Services\LeadAssignment\LeadAssignmentEngine::class)->roundRobinPick($company);
            if (!$staff) { return; }
            $h->forceFill(['assigned_to' => $staff->id, 'assigned_at' => now()])->save();
            // count it as "served" for rotation, so the next held contact goes to a different person
            if (\App\Models\StaffAvailability::hasRotationColumn()) {
                \App\Models\StaffAvailability::where('company_id', $h->company_id)->where('staff_id', $staff->id)->update(['last_assigned_at' => now()]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Held lead auto-assign failed: ' . $e->getMessage());
        }
    }

    private function finish(HeldLead $h, string $status, ?int $leadId, int $userId, ?string $note): void
    {
        $h->forceFill(['status' => $status, 'lead_id' => $leadId, 'handled_by' => $userId, 'handled_at' => now(), 'result_note' => $note])->save();
    }
}
