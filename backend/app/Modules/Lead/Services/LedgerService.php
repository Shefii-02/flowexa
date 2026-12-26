<?php

namespace App\Modules\Lead\Services;

use App\Modules\Lead\Models\Payout;
use App\Modules\Lead\Models\StaffLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The staff ledger. Rows are never deleted or edited: a refund or correction is a new row that points back at the original.
 * Status moves pending → earned → approved → paid (paid only through a payout); every move leaves a ledger_status_events row.
 */
class LedgerService
{
    private const NEXT = ['pending' => ['earned', 'approved'], 'earned' => ['approved'], 'approved' => []];

    public function post(array $row): StaffLedger
    {
        return DB::transaction(function () use ($row) {
            $e = StaffLedger::create($row + ['status' => 'pending', 'points' => 0, 'amount' => 0]);
            $this->event($e, null, $e->status, $row['created_by'] ?? null, $row['note'] ?? null);
            return $e;
        });
    }

    public function transition(StaffLedger $e, string $to, ?int $by, ?string $note): StaffLedger
    {
        if (!in_array($to, self::NEXT[$e->status] ?? [], true)) { throw ValidationException::withMessages(['status' => "A {$e->status} entry cannot become {$to}."]); }
        return $this->move($e, $to, $by, $note);
    }

    /** Take back all or part of an entry (a refund, a cancelled payment, a correction). Never more than what is left. */
    public function reverse(StaffLedger $e, int $by, string $why, ?float $upTo = null): StaffLedger
    {
        if (trim($why) === '') { throw ValidationException::withMessages(['reason' => 'Please give a reason.']); }
        return DB::transaction(function () use ($e, $by, $why, $upTo) {
            $e = StaffLedger::whereKey($e->id)->lockForUpdate()->firstOrFail();
            $done = StaffLedger::where('reverses_id', $e->id)->get();
            $moneyLeft = round((float) $e->amount + $done->sum('amount'), 2);
            $pointsLeft = round((float) $e->points + $done->sum('points'), 2);
            $targetLeft = round((float) $e->target_credit + $done->sum('target_credit'), 2);
            if ($moneyLeft <= 0 && $pointsLeft <= 0 && $targetLeft <= 0) { throw ValidationException::withMessages(['amount' => 'There is nothing left to reverse on this entry.']); }
            $take = $upTo === null ? $moneyLeft : min(round($upTo, 2), $moneyLeft);
            $ratio = (float) $e->amount > 0 ? $take / (float) $e->amount : 1.0;
            $pts = $upTo === null || (float) $e->amount <= 0 ? $pointsLeft : min($pointsLeft, round((float) $e->points * $ratio, 2));
            $tgt = $upTo === null || (float) $e->amount <= 0 ? $targetLeft : min($targetLeft, round((float) $e->target_credit * $ratio, 2));
            $r = StaffLedger::create(['company_id' => $e->company_id, 'user_id' => $e->user_id, 'lead_id' => $e->lead_id, 'student_id' => $e->student_id, 'role' => $e->role, 'txn_type' => 'reversal',
                'points' => -$pts, 'amount' => -$take, 'target_credit' => -$tgt, 'payment_ref' => $e->payment_ref, 'policy_id' => $e->policy_id, 'policy_version' => $e->policy_version, 'mode' => $e->mode, 'snapshot_id' => $e->snapshot_id,
                'txn_date' => today(), 'status' => 'reversed', 'reverses_id' => $e->id, 'note' => $why, 'created_by' => $by]);
            $this->event($r, null, 'reversed', $by, $why);
            if (round($moneyLeft - $take, 2) <= 0 && round($pointsLeft - $pts, 2) <= 0 && round($targetLeft - $tgt, 2) <= 0) { $this->move($e, 'reversed', $by, $why); }
            return $r;
        });
    }

    /** A manual correction. With the policy's "admin approval for adjustments", only an admin may post one. */
    public function adjust(int $companyId, int $userId, float $points, float $amount, string $reason, int $by, bool $byAdmin): StaffLedger
    {
        if (trim($reason) === '') { throw ValidationException::withMessages(['reason' => 'Please give a reason.']); }
        $policy = app(PayoutPolicy::class)->current($companyId);
        if (($policy['approval']['adjustment_requires_admin'] ?? true) && !$byAdmin) { throw ValidationException::withMessages(['adjustment' => 'Only an administrator can post a manual adjustment.']); }
        return $this->post(['company_id' => $companyId, 'user_id' => $userId, 'txn_type' => 'adjustment', 'points' => $points, 'amount' => $amount, 'policy_id' => $policy['id'] ?? null,
            'policy_version' => $policy['version'] ?? null, 'mode' => $policy['mode'] ?? null, 'txn_date' => today(), 'status' => 'approved', 'note' => $reason, 'created_by' => $by]);
    }

    /** Group approved entries for settlement. */
    public function createPayout(int $companyId, array $entryIds, int $by): Payout
    {
        return DB::transaction(function () use ($companyId, $entryIds, $by) {
            $rows = StaffLedger::where('company_id', $companyId)->whereIn('id', $entryIds)->lockForUpdate()->get();
            if (!$rows->count() || $rows->count() !== count(array_unique($entryIds)) || $rows->contains(fn ($r) => $r->status !== 'approved' || $r->payout_id)) {
                throw ValidationException::withMessages(['entries' => 'Only approved entries that are not already in a payout can be paid.']);
            }
            $p = Payout::create(['company_id' => $companyId, 'reference' => 'PO-' . now()->format('Ym') . '-' . strtoupper(\Illuminate\Support\Str::random(5)), 'period_from' => $rows->min('txn_date'), 'period_to' => $rows->max('txn_date'),
                'status' => 'draft', 'total' => round($rows->sum('amount'), 2), 'created_by' => $by]);
            StaffLedger::whereIn('id', $rows->pluck('id'))->update(['payout_id' => $p->id]);
            return $p;
        });
    }

    public function authorizePayout(Payout $p, int $by): Payout
    {
        if ($p->status !== 'draft') { throw ValidationException::withMessages(['payout' => 'Only a draft payout can be authorized.']); }
        $p->update(['status' => 'authorized', 'authorized_by' => $by]);
        return $p;
    }

    public function markPayoutPaid(Payout $p, int $by): Payout
    {
        $policy = app(PayoutPolicy::class)->current((int) $p->company_id);
        $needs = $policy['approval']['payout_authorization'] ?? true;
        if ($p->status === 'paid' || ($needs && $p->status !== 'authorized')) { throw ValidationException::withMessages(['payout' => $p->status === 'paid' ? 'Already paid.' : 'Authorize this payout first.']); }
        return DB::transaction(function () use ($p, $by) {
            foreach (StaffLedger::where('payout_id', $p->id)->get() as $e) { $this->move($e, 'paid', $by, $p->reference); }
            $p->update(['status' => 'paid', 'paid_by' => $by]);
            return $p;
        });
    }

    private function move(StaffLedger $e, string $to, ?int $by, ?string $note): StaffLedger
    {
        return DB::transaction(function () use ($e, $to, $by, $note) {
            $from = $e->status;
            $e->update(['status' => $to]);
            $this->event($e, $from, $to, $by, $note);
            return $e;
        });
    }

    private function event(StaffLedger $e, ?string $from, string $to, ?int $by, ?string $note): void
    {
        DB::table('ledger_status_events')->insert(['ledger_id' => $e->id, 'from_status' => $from, 'to_status' => $to, 'by' => $by, 'note' => $note ? mb_substr($note, 0, 255) : null, 'created_at' => now()]);
    }
}
