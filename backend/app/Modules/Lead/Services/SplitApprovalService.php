<?php

namespace App\Modules\Lead\Services;

use App\Models\Lead;
use App\Models\LeadEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Admission Split Approval: when an admission has several contributors and the company asks for it, the company admin decides each person's share of
 * target credit, incentive points and commission. Nothing is posted until then. A decision is final; asking again opens a new request.
 */
class SplitApprovalService
{
    public function __construct(private ContributionService $contributions, private PayoutPolicy $policies) {}

    /** Does this admission have to wait for a decision? (the company asks for it, it has several contributors and no split is approved yet) */
    public function blocks(Lead $lead): bool
    {
        if (!Schema::hasTable('admission_splits')) { return false; }
        $policy = $this->policies->current((int) $lead->company_id);
        if (!($policy['contribution']['split_approval_required'] ?? false)) { return false; }
        if (DB::table('admission_splits')->where('lead_id', $lead->id)->where('status', 'approved')->exists()) { return false; }
        return count(array_unique(array_column($this->contributions->proposed($lead), 'user_id'))) > 1;
    }

    /** Open a request (one open request per lead; safe to call twice). */
    public function request(Lead $lead, ?int $by = null): object
    {
        return DB::transaction(function () use ($lead, $by) {
            Lead::whereKey($lead->id)->lockForUpdate()->first();
            if ($open = DB::table('admission_splits')->where('lead_id', $lead->id)->where('status', 'pending')->first()) { return $open; }
            $rows = array_map(fn ($r) => ['user_id' => $r['user_id'], 'role' => $r['role'], 'target' => $r['percent'], 'points' => $r['percent'], 'commission' => $r['percent']], $this->contributions->proposed($lead));
            $id = DB::table('admission_splits')->insertGetId(['company_id' => $lead->company_id, 'lead_id' => $lead->id, 'status' => 'pending', 'proposed' => json_encode($rows), 'created_at' => now(), 'updated_at' => now()]);
            $this->event($id, 'requested', $by, null, ['rows' => count($rows)]);
            LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'user_id' => $by, 'event' => 'split_requested', 'payload' => ['split' => $id]]);
            $this->tellAdmins($lead, $id);
            return DB::table('admission_splits')->find($id);
        });
    }

    /** @param array<int, array{user_id:int, role:string, target:float, points:float, commission:float}> $rows */
    public function approve(int $splitId, array $rows, ?string $note, ?int $by): object
    {
        return DB::transaction(function () use ($splitId, $rows, $note, $by) {
            $s = $this->pending($splitId);
            $lead = Lead::whereKey($s->lead_id)->lockForUpdate()->firstOrFail();
            $snap = $this->contributions->approveSplit($lead, $rows, $note, $splitId, $by);
            DB::table('admission_splits')->where('id', $splitId)->update(['status' => 'approved', 'snapshot_id' => $snap->id, 'decided_by' => $by, 'decided_at' => now(), 'decision_note' => $note, 'updated_at' => now()]);
            $this->event($splitId, 'approved', $by, $note, ['snapshot' => $snap->id, 'rows' => $rows]);
            LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'user_id' => $by, 'event' => 'split_approved', 'payload' => ['split' => $splitId, 'note' => $note]]);
            app(PayoutService::class)->postApproved($lead->fresh(), $by);   // target credit, points and commission — including payments already collected
            return DB::table('admission_splits')->find($splitId);
        });
    }

    /**
     * The company admin sets each person's share of an enrolled lead — target credit, incentive points and commission — and approves it in one step, whether or not a
     * split request was open and whether or not credits were already posted. What was posted before is reversed in full (so the earlier holder's target credit
     * goes DOWN) and everything is posted again under the new percentages, including the payments already collected.
     * @param array<int, array{user_id:int, role:string, target:float, points:float, commission:float}> $rows
     */
    public function apply(Lead $lead, array $rows, ?string $note, ?int $by): object
    {
        return DB::transaction(function () use ($lead, $rows, $note, $by) {
            Lead::whereKey($lead->id)->lockForUpdate()->first();
            $ledger = app(LedgerService::class);
            if (Schema::hasTable('staff_ledger')) {
                $why = 'Split changed' . ($note ? ': ' . $note : '');
                foreach (\App\Modules\Lead\Models\StaffLedger::where('lead_id', $lead->id)->where('txn_type', 'credit')->whereNotNull('policy_id')->orderBy('id')->get() as $credit) {
                    try { $ledger->reverse($credit, (int) $by, $why); } catch (ValidationException $e) { /* nothing left on it: already reversed */ }
                }
            }
            $open = DB::table('admission_splits')->where('lead_id', $lead->id)->where('status', 'pending')->orderByDesc('id')->first() ?: $this->request($lead, $by);
            return $this->approve((int) $open->id, $rows, $note, $by);
        });
    }

    public function reject(int $splitId, string $note, ?int $by): object
    {
        if (trim($note) === '') { throw ValidationException::withMessages(['note' => 'Please say why the split is rejected.']); }
        return DB::transaction(function () use ($splitId, $note, $by) {
            $s = $this->pending($splitId);
            DB::table('admission_splits')->where('id', $splitId)->update(['status' => 'rejected', 'decided_by' => $by, 'decided_at' => now(), 'decision_note' => $note, 'updated_at' => now()]);
            $this->event($splitId, 'rejected', $by, $note);
            LeadEvent::create(['lead_id' => $s->lead_id, 'company_id' => $s->company_id, 'user_id' => $by, 'event' => 'split_rejected', 'payload' => ['split' => $splitId, 'note' => $note]]);
            return DB::table('admission_splits')->find($splitId);
        });
    }

    /** The latest request of a lead with its decision history, or null. */
    public function forLead(Lead $lead): ?array
    {
        if (!Schema::hasTable('admission_splits')) { return null; }
        $s = DB::table('admission_splits')->where('lead_id', $lead->id)->orderByDesc('id')->first();
        if (!$s) { return null; }
        $names = DB::table('users')->pluck('name', 'id');
        $events = DB::table('admission_split_events')->whereIn('split_id', DB::table('admission_splits')->where('lead_id', $lead->id)->pluck('id'))->orderBy('id')->get()
            ->map(fn ($e) => ['event' => $e->event, 'by' => $names[$e->by] ?? null, 'note' => $e->note, 'at' => $e->created_at])->all();
        $rows = json_decode($s->status === 'approved' ? (DB::table('admission_split_events')->where('split_id', $s->id)->where('event', 'approved')->value('payload') ?? '{}') : $s->proposed, true);
        $rows = $s->status === 'approved' ? ($rows['rows'] ?? []) : $rows;
        return ['id' => (int) $s->id, 'status' => $s->status, 'note' => $s->decision_note, 'decided_by' => $names[$s->decided_by] ?? null, 'decided_at' => $s->decided_at, 'requested_at' => $s->created_at,
            'rows' => array_map(fn ($r) => $r + ['name' => $names[$r['user_id']] ?? null], $rows), 'events' => $events];
    }

    private function pending(int $id): object
    {
        $s = DB::table('admission_splits')->where('id', $id)->lockForUpdate()->first();
        if (!$s) { abort(404); }
        if ($s->status !== 'pending') { throw ValidationException::withMessages(['status' => 'This split was already ' . $s->status . '.']); }
        return $s;
    }

    private function event(int $splitId, string $event, ?int $by, ?string $note, array $payload = []): void
    {
        DB::table('admission_split_events')->insert(['split_id' => $splitId, 'event' => $event, 'by' => $by, 'note' => $note, 'payload' => json_encode($payload), 'created_at' => now()]);
    }

    private function tellAdmins(Lead $lead, int $splitId): void
    {
        try {
            if (!Schema::hasTable('roles') || !Schema::hasColumn('users', 'role_id')) { return; }
            $ids = DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')->where('users.company_id', $lead->company_id)->where('users.is_active', true)->where('roles.name', 'owner')->pluck('users.id')->all();
            if ($ids) { \App\Services\UserNotifier::record($ids, $lead->company_id, 'admission_split', 'Admission split needs approval', 'Lead #' . $lead->id . ' has several contributors.', ['lead_id' => $lead->id, 'action' => 'lead']); }
        } catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('Telling admins about a split request failed: ' . $e->getMessage()); }
    }
}
