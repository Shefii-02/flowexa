<?php

namespace App\Modules\Catalog;

use App\Models\Company;
use App\Models\Contact;
use App\Models\Lead;
use App\Modules\Lead\DTOs\CreateLeadDTO;
use App\Services\LeadAssignment\LeadAssignmentEngine;
use Illuminate\Support\Facades\Log;

/**
 * The single "we now have a phone number — turn this into a real, routed lead" entry point, used by
 * every AI channel (website widget, Instagram DMs, WhatsApp). It:
 *   1. finds/creates the Contact by phone
 *   2. creates a CRM Lead (source-tagged, with the collected requirements as notes)
 *   3. runs the LeadAssignmentEngine → dedup check, staff routing, staff notification, SLA follow-up,
 *      and out-of-hours AI hand-off — i.e. the same pipeline a manual or campaign lead goes through
 */
class LeadIntake
{
    public function __construct(private readonly LeadAssignmentEngine $assignment) {}

    /**
     * @param array<string,mixed> $fields  collected fields — must contain a usable `phone`
     * @param string|null $originType  which specific number/session/account this came from —
     *   see the leads.origin_type doc-comment in the migration for the vocabulary
     * @return array{contact:Contact, lead:?Lead, assigned:bool}
     */
    public function capture(
        Company $company, array $fields, string $source, ?string $sourceRef = null,
        ?string $originType = null, ?int $originId = null, ?string $originLabel = null,
    ): array {
        if (\App\Support\CompanyLock::blocked($company)) {   // plan ended: no new contacts or leads from any source until renewed
            \App\Support\CompanyLock::skipped((int) $company->id, 'lead capture');
            return ['contact' => null, 'lead' => null, 'assigned' => false, 'blocked' => true];
        }
        $phone = $this->normalizePhone($fields['phone'] ?? '');
        if (!$phone) {
            return ['contact' => null, 'lead' => null, 'assigned' => false];
        }

        $contact = Contact::forPhone($company->id, $phone, ['name' => $fields['name'] ?? null, 'email' => $fields['email'] ?? null]);
        if (!$contact->wasRecentlyCreated) {
            $contact->fill(array_filter([
                'name'  => $contact->name  ?: ($fields['name'] ?? null),
                'email' => $contact->email ?: ($fields['email'] ?? null),
            ]))->save();
        }

        // a new lead from a switched-off source is held for staff instead of created (an open lead continues as usual)
        $hasOpen = (bool) \App\Services\OpenLeadResolver::open($company->id, $contact->id);
        if (!$hasOpen && \App\Services\LeadSourceGate::intercept($company->id, $contact->id, $this->sourceType($source), [
            'origin_type' => $originType, 'origin_id' => $originId, 'origin_label' => $originLabel,
            'notes' => ucfirst(str_replace('_', ' ', $source)) . ' · ' . collect($fields)->except(['name', 'phone', 'email'])->map(fn ($v, $k) => "$k: " . (is_bool($v) ? ($v ? 'yes' : 'no') : $v))->implode(', '),
        ])) {
            return ['contact' => $contact, 'lead' => null, 'assigned' => false, 'held' => true];
        }

        $lead = $this->createLead($company->id, $contact->id, $fields, $source, $originType, $originId, $originLabel);

        // a repeat enquiry on a lead that already has its staff member: it stays with them — no new assignment round
        if ($lead && !$lead->wasRecentlyCreated && $lead->assigned_to) {
            return ['contact' => $contact, 'lead' => $lead, 'assigned' => true, 'repeat' => true];
        }

        $assigned = false;
        try {
            $this->assignment->assign($company, $contact->fresh(), $this->sourceType($source), null, $sourceRef, 'auto', $lead);
            $assigned = true;
        } catch (\Throwable $e) {
            Log::warning('LeadIntake: assignment engine failed', ['source' => $source, 'error' => $e->getMessage()]);
        }

        return ['contact' => $contact, 'lead' => $lead, 'assigned' => $assigned];
    }

    private function createLead(
        int $companyId, int $contactId, array $fields, string $source,
        ?string $originType, ?int $originId, ?string $originLabel,
    ): ?Lead {
        $existing = \App\Services\OpenLeadResolver::open($companyId, $contactId);
        if ($existing) {
            \App\Services\OpenLeadResolver::noteRepeat($existing, $this->sourceType($source), ['origin' => $originLabel]);   // same staff keeps it — only a timeline entry
            return $existing;
        }

        $note = ucfirst(str_replace('_', ' ', $source)) . ' · ' . collect($fields)
            ->except(['name', 'phone', 'email'])
            ->map(fn ($v, $k) => "$k: " . (is_bool($v) ? ($v ? 'yes' : 'no') : $v))
            ->implode(', ');

        // check + create under one per-contact lock: two simultaneous submissions make one lead
        return \App\Services\OpenLeadResolver::createOnce($companyId, $contactId, fn () => $this->insertLead($companyId, $contactId, $source, $note, $originType, $originId, $originLabel))[0];
    }

    private function insertLead(int $companyId, int $contactId, string $source, string $note, ?string $originType, ?int $originId, ?string $originLabel): ?Lead
    {
        try {
            /** @var \App\Modules\Lead\Repositories\Interfaces\LeadRepositoryInterface $repo */
            $repo = app(\App\Modules\Lead\Repositories\Interfaces\LeadRepositoryInterface::class);
            return $repo->create($companyId, new CreateLeadDTO(
                contactId: $contactId,
                source: $this->sourceType($source),
                notes: $note,
                originType: $originType,
                originId: $originId,
                originLabel: $originLabel,
            ));
        } catch (\Throwable $e) {
            Log::warning('LeadIntake: repo create failed, bare Lead', ['error' => $e->getMessage()]);
            return Lead::create([
                'company_id' => $companyId, 'contact_id' => $contactId,
                'stage' => 'new', 'priority' => 'high', 'source' => $this->sourceType($source), 'notes' => $note,
                'origin_type' => $originType, 'origin_id' => $originId, 'origin_label' => $originLabel,
            ]);
        }
    }

    /** Map an internal channel key to the CRM/assignment source vocabulary. */
    private function sourceType(string $source): string
    {
        return match ($source) {
            'website_widget' => 'website_widget',
            'instagram_dm', 'instagram' => 'instagram',
            'facebook_dm', 'facebook' => 'facebook',
            'whatsapp' => 'whatsapp',
            default => $source,
        };
    }

    private function normalizePhone(string $phone): string
    {
        $d = \App\Support\Phone::normalize($phone);
        return strlen($d) >= 8 ? $d : '';
    }
}
