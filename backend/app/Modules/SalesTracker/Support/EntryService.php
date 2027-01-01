<?php

namespace App\Modules\SalesTracker\Support;

use App\Modules\SalesTracker\Events\TrackerEntryChanged;
use App\Modules\SalesTracker\Models\TrackerEntry;
use App\Modules\SalesTracker\Models\TrackerSheet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EntryService
{
    public function __construct(private readonly IncentiveReader $incentives, private readonly InstallmentReader $installments) {}

    /**
     * Add a row. A manual row that duplicates another (same values in the template's duplicate-key columns, whoever entered it) throws
     * DuplicateEntryException unless $allowDuplicate; a lead-fed row is always saved, flagged with `duplicate_of`.
     */
    public function create(TrackerSheet $sheet, ?int $userId, array $data, string $origin = 'manual', ?int $leadId = null, bool $allowDuplicate = false, ?string $status = null, ?int $createdBy = null): TrackerEntry
    {
        $data = $this->clean($sheet->columns, $data);
        $hash = $this->hash($sheet->columns, $data);
        $original = $hash ? $this->original($sheet->id, $hash) : null;
        if ($original && $origin === 'manual' && !$allowDuplicate) { throw $this->duplicate($original); }

        $e = TrackerEntry::create(['sheet_id' => $sheet->id, 'company_id' => $sheet->company_id, 'user_id' => $userId, 'lead_id' => $leadId, 'origin' => $origin, 'data' => $data,
            'status' => $status ?? ($origin === 'lead' ? 'Lead' : 'Converted'), 'dup_hash' => $hash, 'duplicate_of' => $original?->id, 'created_by' => $createdBy]);
        event(new TrackerEntryChanged($e, 'created'));
        return $e;
    }

    /** Change cells. Editing a row into a duplicate is refused the same way as adding one. */
    public function update(TrackerEntry $e, array $data, bool $allowDuplicate = false): TrackerEntry
    {
        $sheet = TrackerSheet::findOrFail($e->sheet_id);
        $merged = $e->data;
        foreach ($this->clean($sheet->columns, $data, true) as $k => $v) {
            if ($v === null) { unset($merged[$k]); } else { $merged[$k] = $v; }
        }
        $hash = $this->hash($sheet->columns, $merged);
        $dupOf = $e->duplicate_of;
        if ($hash !== $e->dup_hash) {
            $original = $hash ? $this->original($sheet->id, $hash, $e->id) : null;
            if ($original && !$allowDuplicate && $e->origin !== 'lead') { throw $this->duplicate($original); }   // a lead-fed row is never refused, only flagged
            $dupOf = $original?->id;
        }
        $e->update(['data' => $merged, 'dup_hash' => $hash, 'duplicate_of' => $dupOf]);
        event(new TrackerEntryChanged($e, 'updated'));
        return $e;
    }

    /** Lead / Converted / Lost (or "Converted in Feb 2027"). */
    public function setStatus(TrackerEntry $e, string $status): TrackerEntry
    {
        $e->update(['status' => $status]);
        event(new TrackerEntryChanged($e, 'updated'));
        return $e;
    }

    /** Move a row to another employee. */
    public function assign(TrackerEntry $e, int $userId): TrackerEntry
    {
        $e->update(['user_id' => $userId]);
        event(new TrackerEntryChanged($e, 'updated'));
        return $e;
    }

    public function delete(TrackerEntry $e): void
    {
        $e->delete();
        event(new TrackerEntryChanged($e, 'deleted'));
    }

    /** The fingerprint of a row: the normalised values of the duplicate-key columns. Null when any of them is still blank (nothing to judge yet). */
    public function hash(array $columns, array $data): ?string
    {
        $parts = [];
        foreach ($columns as $c) {
            if (empty($c['dup_key']) || !empty($c['computed'])) { continue; }
            $n = $this->normalise($c['type'], $data[$c['key']] ?? null);
            if ($n === null) { return null; }
            $parts[] = $c['key'] . '=' . $n;
        }
        return $parts ? sha1(implode('|', $parts)) : null;
    }

    /**
     * Every row of the sheet (oldest first) with the computed columns filled: no, balance, total_due, incentive, target_reduced, and — for a lead with an
     * installment plan — next_amount / next_date / total_due from that plan. Computed values are never stored.
     */
    public function withComputed(TrackerSheet $sheet, ?array $only = null): Collection
    {
        $entries = TrackerEntry::where('sheet_id', $sheet->id)->orderBy('id')->get();
        $num = fn ($v) => is_numeric($v) ? (float) $v : 0.0;
        $customer = fn (TrackerEntry $e) => $this->normalise('text', $e->data['name'] ?? null) . '|' . $this->normalise('text', $e->data['product'] ?? null);

        $due = [];
        foreach ($entries->where('verification', '!=', 'rejected') as $e) {
            $due[$customer($e)] = ($due[$customer($e)] ?? 0) + $num($e->data['original_cost'] ?? 0) - $num($e->data['paid'] ?? 0);
        }

        return $entries->values()->map(function (TrackerEntry $e, int $i) use ($sheet, $num, $customer, $due, $only) {
            if ($only !== null && !in_array($e->id, $only, true)) { return null; }   // the numbers (no, total_due) still come from the whole sheet; the costly lookups only run for these rows
            $d = $e->data;
            $rejected = $e->verification === 'rejected';
            $converted = $e->status === 'Converted' && !$rejected && $e->duplicate_of === null;   // a flagged duplicate counts for nothing until HR says it is not one
            $cost = $num($d['original_cost'] ?? 0);
            $d['no'] = $i + 1;
            $d['balance'] = round($cost - $num($d['paid'] ?? 0), 2);
            $d['total_due'] = $rejected ? 0.0 : round($due[$customer($e)] ?? 0, 2);
            $d['target_reduced'] = $converted ? $cost : 0.0;
            $d['incentive'] = $converted ? $this->incentives->for((int) $sheet->company_id, $cost) : 0.0;
            if ($e->lead_id && ($d['payment_method'] ?? null) === 'Installment' && ($plan = $this->installments->forLead((int) $sheet->company_id, (int) $e->lead_id))) {
                $d['next_amount'] = $plan['next_amount']; $d['next_date'] = $plan['next_date']; $d['total_due'] = $plan['balance'];
            }
            return ['id' => $e->id, 'user_id' => $e->user_id, 'lead_id' => $e->lead_id, 'origin' => $e->origin, 'status' => $e->status, 'verification' => $e->verification,
                'verified_by' => $e->verified_by, 'verified_at' => $e->verified_at, 'verification_note' => $e->verification_note, 'duplicate_of' => $e->duplicate_of,
                'created_at' => $e->created_at, 'data' => $d];
        })->filter()->values();
    }

    private function duplicate(TrackerEntry $original): DuplicateEntryException
    {
        return new DuplicateEntryException($original, $original->user_id ? DB::table('users')->where('id', $original->user_id)->value('name') : null);
    }

    private function original(int $sheetId, string $hash, ?int $exceptId = null): ?TrackerEntry
    {
        return TrackerEntry::where('sheet_id', $sheetId)->where('dup_hash', $hash)->where('verification', '!=', 'rejected')
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->orderBy('id')->first();
    }

    /** Keep only known, non-computed columns, with each value cast to its column's type. $keepNulls: a blank value clears the cell (for edits). */
    private function clean(array $columns, array $data, bool $keepNulls = false): array
    {
        $out = [];
        foreach ($columns as $c) {
            if (!empty($c['computed']) || !array_key_exists($c['key'], $data)) { continue; }
            $v = $data[$c['key']];
            $blank = $v === null || (is_string($v) && trim($v) === '');
            if ($blank) { if ($keepNulls) { $out[$c['key']] = null; } continue; }
            $v = match ($c['type']) {
                'money', 'number' => is_numeric($v) ? (float) $v : null,
                'date' => $this->date($v),
                'select' => (empty($c['options']) || in_array($v, $c['options'], true)) ? (string) $v : null,
                default => trim((string) $v),
            };
            if ($v !== null) { $out[$c['key']] = $v; }
        }
        return $out;
    }

    private function date(mixed $v): ?string
    {
        try { return Carbon::parse((string) $v)->toDateString(); } catch (\Throwable) { return null; }
    }

    private function normalise(string $type, mixed $v): ?string
    {
        if ($v === null || (is_string($v) && trim($v) === '')) { return null; }
        return match ($type) {
            'phone' => ($d = substr(preg_replace('/\D+/', '', (string) $v), -10)) === '' ? null : $d,
            'money', 'number' => is_numeric($v) ? number_format((float) $v, 2, '.', '') : null,
            'date' => $this->date($v),
            default => mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $v))),
        };
    }
}
