<?php

namespace App\Modules\Lead\Services;

use App\Models\Lead;
use App\Modules\Lead\Models\StaffLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Turns admissions and collected payments into ledger entries, using the policy in force and the admission's SAVED allocation.
 * Never called from a controller's own logic beyond a one-line hook; never recalculates anything already posted.
 * Every public method is safe to call twice (idempotent per payment reference) and serialises per lead.
 */
class PayoutService
{
    public function __construct(private LedgerService $ledger, private ContributionService $contributions, private PayoutPolicy $policies, private SplitApprovalService $splits) {}

    /** The admission was approved: points, and commission for the fee / fixed bases; held-back entries are released. */
    public function onAdmission(Lead $lead, ?int $by = null): void
    {
        $this->run($lead, function ($policy) use ($lead, $by) {
            if ($this->splits->blocks($lead)) { $this->splits->request($lead, $by); return; }   // several contributors: the company admin splits it first
            $this->release($lead, $policy);
            $snap = $this->contributions->snapshot($lead, $by);
            $rows = $snap->contributions()->get();
            $ref = 'adm:' . $lead->id;
            if ($policy['points_enabled']) {
                $total = (float) ($policy['points']['per_course'][$lead->listing_id] ?? $policy['points']['per_admission']);
                foreach ($rows as $r) { $this->emit($lead, $policy, $snap, $r, $ref, 'points', round($total * (float) ($r->points_percent ?? $r->share_percent) / 100, 2), 0.0, $by, 0.0, true); }
            }
            if ($policy['points_enabled'] || $policy['commission_enabled']) {   // the sale credited to each person's target, by the approved target percentages
                foreach ($rows as $r) { $this->emit($lead, $policy, $snap, $r, $ref, 'target', 0.0, 0.0, $by, (float) ($lead->sale_value ?? 0), true, round((float) ($lead->sale_value ?? 0) * (float) ($r->target_percent ?? $r->share_percent) / 100, 2)); }
            }
            $basis = $policy['commission']['basis'];
            if ($policy['commission_enabled']) {   // an amount typed in by the admin when approving the split is paid as it is, whatever the plan's basis
                foreach ($rows as $r) {
                    if ($r->commission_amount !== null) { $this->emit($lead, $policy, $snap, $r, $ref, 'commission', 0.0, round((float) $r->commission_amount, 2), $by, (float) ($lead->sale_value ?? 0), true); }
                }
            }
            if ($policy['commission_enabled'] && in_array($basis, ['course_fee', 'fixed'], true)) {
                $fee = (float) ($lead->sale_value ?? 0);
                foreach ($rows as $r) {
                    if ($r->commission_amount !== null) { continue; }
                    $rule = $this->rule($policy, (int) $r->user_id, $lead->listing_id);
                    $cp = (float) ($r->commission_percent ?? $r->share_percent);
                    $amount = $basis === 'fixed' ? (float) ($rule['fixed'] ?? $policy['commission']['fixed_amount']) * $cp / 100
                        : $fee * (float) ($rule['percent'] ?? $policy['commission']['percent']) / 100 * $cp / 100;
                    $this->emit($lead, $policy, $snap, $r, $ref, 'commission', 0.0, round($amount, 2), $by, $fee, true);   // approval is happening now
                }
            }
        });
    }

    /** Money was collected for an admission ($ref e.g. "inst:12"). Only the `collected` basis pays on payments. */
    public function onPayment(Lead $lead, string $ref, float $received, ?int $by = null): void
    {
        $this->run($lead, function ($policy) use ($lead, $ref, $received, $by) {
            $c = $policy['commission'];
            if (!$policy['commission_enabled'] || $c['basis'] !== 'collected' || $received <= 0 || $received < (float) $c['min_payment_amount']) { return; }
            if ($this->splits->blocks($lead)) { return; }   // waits for the approved split; replayed once it is approved
            $fee = (float) ($lead->sale_value ?? 0);
            if (!$c['installment_wise']) {   // one pool, once the whole fee is in
                $in = Schema::hasTable('lead_installment_payments') ? (float) DB::table('lead_installment_payments')->where('lead_id', $lead->id)->whereNull('reversed_at')->sum('amount') : $received;
                if ($fee <= 0 || $in + 0.009 < $fee) { return; }
                $received = $fee;
            }
            $snap = $this->contributions->snapshot($lead, $by);
            foreach ($snap->contributions()->get() as $r) {
                if ($r->commission_amount !== null) { continue; }   // paid as the fixed amount given with the approval
                $rule = $this->rule($policy, (int) $r->user_id, $lead->listing_id);
                $amount = $received * (float) ($rule['percent'] ?? $c['percent']) / 100 * (float) ($r->commission_percent ?? $r->share_percent) / 100;
                $this->emit($lead, $policy, $snap, $r, $ref, 'commission', 0.0, round($amount, 2), $by, $received);
            }
        });
    }

    /** The split was approved: post everything now — admission credit, then every payment already collected (each exactly once). */
    public function postApproved(Lead $lead, ?int $by): void
    {
        $this->onAdmission($lead, $by);
        foreach ($this->collected($lead) as [$ref, $amount]) { $this->onPayment($lead, $ref, $amount, $by); }
    }

    /** @return array<int, array{0:string,1:float}> payments collected so far for an admission: instalment payments and one-off sales that were not cancelled */
    private function collected(Lead $lead): array
    {
        $out = [];
        if (Schema::hasTable('lead_installment_payments')) {
            foreach (DB::table('lead_installment_payments')->where('lead_id', $lead->id)->whereNull('reversed_at')->orderBy('id')->get(['id', 'amount']) as $p) { $out[] = ['inst:' . $p->id, (float) $p->amount]; }
        }
        foreach (DB::table('listing_sales')->where('lead_id', $lead->id)->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('note')->orWhere(fn ($w) => $w->where('note', 'not like', 'Installment payment%')->where('note', 'not like', 'Full value counted%')))->orderBy('id')->get(['id', 'amount']) as $s) { $out[] = ['sale:' . $s->id, (float) $s->amount]; }
        return $out;
    }

    /** A payment failed or was cancelled: everything earned from it is reversed in full. */
    public function onPaymentVoided(string $ref, ?int $by): void
    {
        foreach ($this->credits($ref) as $e) { $this->undo($e, $by, 'Payment cancelled', null); }
    }

    /** Money was given back: the commission earned from that payment is reversed in proportion (never more than what is left). */
    public function onRefund(string $ref, float $refunded, ?int $by): void
    {
        foreach ($this->credits($ref) as $e) {
            $policy = $this->policies->current((int) $e->company_id);
            if (($policy['commission']['refund_rule'] ?? 'reverse') === 'none') { continue; }
            $ratio = (float) $e->base_amount > 0 ? min(1.0, $refunded / (float) $e->base_amount) : 1.0;
            $this->undo($e, $by, 'Refund', round((float) $e->amount * $ratio, 2));
        }
    }

    /** The admission was rejected, approval taken back or cancelled: points and fee-based commission for it are reversed. */
    public function onAdmissionCancelled(Lead $lead, ?int $by): void
    {
        $policy = $this->policies->current((int) $lead->company_id);
        foreach (StaffLedger::where('lead_id', $lead->id)->where('payment_ref', 'adm:' . $lead->id)->where('txn_type', 'credit')->get() as $e) {
            if ((float) $e->points > 0 && !($policy['points']['reverse_on_refund'] ?? true)) { continue; }
            $this->undo($e, $by, 'Admission cancelled', null);
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @param callable(array):void $fn run inside a transaction with the lead locked, only when a policy with something switched on is in force */
    private function run(Lead $lead, callable $fn): void
    {
        if (!Schema::hasTable('staff_ledger')) { return; }
        $policy = $this->policies->current((int) $lead->company_id);
        if (!$policy || $policy['mode'] === 'off' || !$policy['advanced']['auto_generate']) { return; }
        DB::transaction(function () use ($lead, $policy, $fn) {
            Lead::whereKey($lead->id)->lockForUpdate()->first();   // two payment callbacks for one lead take turns
            $fn($policy);
        });
    }

    private function rule(array $policy, int $userId, ?int $listingId): array
    {
        $c = $policy['commission'];
        return (array) ($c['staff_rules'][$userId] ?? $c['course_rules'][$listingId] ?? []);
    }

    private function emit(Lead $lead, array $policy, $snap, $r, string $ref, string $kind, float $points, float $amount, ?int $by, float $base = 0.0, bool $approvedNow = false, float $target = 0.0): void
    {
        if (($kind === 'points' ? $points : ($kind === 'target' ? $target : $amount)) == 0.0) { return; }
        // already posted — unless that credit has since been reversed in full (a changed split reverses and re-posts; a part-refund still counts as posted)
        $dup = StaffLedger::where('lead_id', $lead->id)->where('payment_ref', $ref)->where('user_id', $r->user_id)->where('role', $r->role)->where('txn_type', 'credit')
            ->when($kind === 'points', fn ($q) => $q->where('points', '>', 0), fn ($q) => $kind === 'target' ? $q->where('target_credit', '>', 0) : $q->where('amount', '>', 0))->get()
            ->contains(function ($c) use ($kind) {
                $done = StaffLedger::where('reverses_id', $c->id)->get();
                $left = $kind === 'points' ? (float) $c->points + $done->sum('points') : ($kind === 'target' ? (float) $c->target_credit + $done->sum('target_credit') : (float) $c->amount + $done->sum('amount'));
                return $left > 0.004;
            });
        if ($dup) { return; }
        $held = !$approvedNow && LeadRules::countApprovedOnly((int) $lead->company_id) && !$lead->verified_at;
        $status = in_array($kind, ['points', 'target'], true) ? 'approved' : ($held ? 'pending' : ($policy['approval']['commission_required'] ? 'earned' : 'approved'));
        $this->ledger->post(['company_id' => $lead->company_id, 'user_id' => $r->user_id, 'lead_id' => $lead->id, 'student_id' => $lead->contact_id, 'role' => $r->role, 'txn_type' => 'credit',
            'points' => $points, 'amount' => $amount, 'target_credit' => $target, 'payment_ref' => $ref, 'base_amount' => $base, 'policy_id' => $policy['id'], 'policy_version' => $policy['version'], 'mode' => $policy['mode'],
            'snapshot_id' => $snap->id, 'txn_date' => today()->toDateString(), 'status' => $status, 'created_by' => $by]);
    }

    /** Held-back commission (admission was awaiting approval) becomes earned / approved now. */
    private function release(Lead $lead, array $policy): void
    {
        $to = $policy['approval']['commission_required'] ? 'earned' : 'approved';
        foreach (StaffLedger::where('lead_id', $lead->id)->where('status', 'pending')->where('txn_type', 'credit')->get() as $e) { $this->ledger->transition($e, $to, auth()->id(), 'Admission approved'); }
    }

    private function credits(string $ref)
    {
        return StaffLedger::where('payment_ref', $ref)->where('txn_type', 'credit')->where('amount', '>', 0)->get();
    }

    private function undo(StaffLedger $e, ?int $by, string $why, ?float $upTo): void
    {
        try { $this->ledger->reverse($e, (int) $by, $why, $upTo); }
        catch (\Illuminate\Validation\ValidationException $x) { /* nothing left to reverse */ }
    }
}
