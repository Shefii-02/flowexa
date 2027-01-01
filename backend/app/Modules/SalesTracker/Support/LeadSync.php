<?php

namespace App\Modules\SalesTracker\Support;

use App\Models\Company;
use App\Models\Lead;
use App\Modules\Lead\Services\LeadStageService;
use App\Modules\SalesTracker\Jobs\SyncLeadToTracker;
use App\Modules\SalesTracker\Models\TrackerEntry;
use App\Modules\SalesTracker\Models\TrackerSheet;
use Illuminate\Support\Carbon;

/**
 * Feeds the Sales Tracker from leads. A lead gets one row in the month it was created (status Lead). When it converts in the same month that row
 * becomes Converted; in a later month a new Converted row is added to that month's sheet and the old row reads "Converted in <Mon YYYY>" — sales
 * belong to the month they closed, and the old row carries no price, so nothing is counted twice. Lost and reopened leads only change status:
 * rows are never deleted. Syncing is idempotent and only fills cells that are still blank, so a person's edits are never overwritten.
 */
class LeadSync
{
    public function __construct(protected readonly EntryService $entries, protected readonly SheetService $sheets) {}

    /** Every new lead (bulk imports excepted): a short delay lets auto-assignment and categorisation land first, so the row is complete. */
    public function onCreated(Lead $lead): void
    {
        if ($lead->source === 'import' || !$this->enabled((int) $lead->company_id)) { return; }
        SyncLeadToTracker::dispatch((int) $lead->id)->delay(now()->addSeconds(20));
    }

    public function onChanged(Lead $lead): void
    {
        if ($lead->source === 'import' || !$lead->wasChanged(['stage', 'assigned_to']) || !$this->enabled((int) $lead->company_id)) { return; }
        SyncLeadToTracker::dispatch((int) $lead->id);
    }

    public function sync(int $leadId): void
    {
        $lead = Lead::with('contact:id,name,phone')->find($leadId);
        if (!$lead || $lead->source === 'import' || !$this->enabled((int) $lead->company_id)) { return; }
        $cid = (int) $lead->company_id;
        $won = in_array($lead->stage, $this->stageKeys($cid, 'won'), true);
        $lost = in_array($lead->stage, $this->stageKeys($cid, 'lost'), true);
        $created = ($lead->created_at ?? now())->format('Y-m');

        if (!$won) {
            $status = $lost ? 'Lost' : 'Lead';   // reopening a won lead lands here too: its Converted rows go back to Lead, they are never deleted
            $home = $this->ensure($lead, $created, $this->rowIn($lead, $created), $status, false);
            foreach (TrackerEntry::where('lead_id', $lead->id)->where('origin', 'lead')->where('id', '!=', $home->id)->get() as $other) {
                if ($other->status !== $status) { $this->entries->setStatus($other, $status); }
            }
            return;
        }

        $closed = ($lead->enrolled_at ?? now())->format('Y-m');
        if ($closed === $created) { $this->ensure($lead, $created, $this->rowIn($lead, $created), 'Converted', true); return; }
        $this->ensure($lead, $created, $this->rowIn($lead, $created), 'Converted in ' . Carbon::createFromFormat('!Y-m', $closed)->format('M Y'), false);
        $this->ensure($lead, $closed, $this->rowIn($lead, $closed), 'Converted', true);
    }

    /** Stage keys of a type ('won' | 'lost') for the company. */
    protected function stageKeys(int $companyId, string $type): array
    {
        return LeadStageService::keysOfType($companyId, $type);
    }

    /** The tracker is a CRM feature: companies without CRM get no rows. Anything unclear counts as on — an extra row is harmless. */
    protected function enabled(int $companyId): bool
    {
        try {
            $company = Company::find($companyId);
            if (!$company) { return true; }
            $e = \App\Support\Entitlements::forCompany($company);
            return !empty($e['all']) || in_array('crm', $e['modules'] ?? [], true);
        } catch (\Throwable) {
            return true;
        }
    }

    private function rowIn(Lead $lead, string $month): ?TrackerEntry
    {
        $sheet = TrackerSheet::where('company_id', $lead->company_id)->where('month', $month)->first();
        return $sheet ? TrackerEntry::where('sheet_id', $sheet->id)->where('lead_id', $lead->id)->where('origin', 'lead')->orderBy('id')->first() : null;
    }

    /** Make sure the lead has a row in $month with $status; fill blank cells from the lead and follow its current assignee (unless the row is verified). */
    private function ensure(Lead $lead, string $month, ?TrackerEntry $row, string $status, bool $conversion): TrackerEntry
    {
        $data = $this->cells($lead, $conversion);
        if (!$row) {
            return $this->entries->create($this->sheets->forMonth((int) $lead->company_id, $month), $lead->assigned_to ? (int) $lead->assigned_to : null, $data, 'lead', (int) $lead->id, false, $status);
        }
        $blank = array_filter($data, fn ($v, $k) => !isset($row->data[$k]) || $row->data[$k] === '', ARRAY_FILTER_USE_BOTH);
        if ($blank) { $row = $this->entries->update($row, $blank); }
        if ($row->status !== $status) { $row = $this->entries->setStatus($row, $status); }
        if ($lead->assigned_to && (int) $row->user_id !== (int) $lead->assigned_to && $row->verification === 'pending') { $row = $this->entries->assign($row, (int) $lead->assigned_to); }
        return $row;
    }

    private function cells(Lead $lead, bool $conversion): array
    {
        $d = [
            'name' => $lead->contact?->name, 'mobile' => $lead->contact?->phone,
            'product' => $lead->category ?: ($lead->listing_id ? $lead->listing?->title : null),
            'date' => ($conversion ? ($lead->enrolled_at ?? now()) : ($lead->created_at ?? now()))->toDateString(),
        ];
        if ($conversion && $lead->sale_value) { $d['original_cost'] = (float) $lead->sale_value; }
        return array_filter($d, fn ($v) => $v !== null && $v !== '');
    }
}
