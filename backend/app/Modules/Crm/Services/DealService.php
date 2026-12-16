<?php

namespace App\Modules\Crm\Services;

use App\Models\CrmDeal;
use App\Modules\Hr\Models\HrIncentive;
use App\Modules\Hr\Models\HrIncentiveRule;
use Illuminate\Validation\ValidationException;

/** Deal rules shared by the portal's DealController and the MCP deal tools: stage moves and the HR incentive that follows a won deal. */
class DealService
{
    /** Move a deal to `$stage` (a lost deal must say why). Keeps status, closed_at and the HR incentive in step. */
    public function moveStage(CrmDeal $deal, string $stage, ?string $lostReason = null): CrmDeal
    {
        if ($stage === 'lost' && trim((string) ($lostReason ?? $deal->lost_reason)) === '') {
            throw ValidationException::withMessages(['lost_reason' => 'Say why the deal was lost.']);
        }

        $wasWon = $deal->status === 'won';
        $status = CrmDeal::statusForStage($stage);
        $deal->update([
            'stage'       => $stage,
            'status'      => $status,
            'lost_reason' => $stage === 'lost' ? ($lostReason ?? $deal->lost_reason) : null,
            'closed_at'   => in_array($status, ['won', 'lost'], true) ? ($deal->closed_at ?? now()) : null,
        ]);
        $this->syncIncentive($deal->fresh(), $wasWon);

        return $deal->fresh();
    }

    /** The deal's incentive rows that have not been approved or paid yet. */
    private function pendingIncentives(CrmDeal $deal)
    {
        return HrIncentive::where('company_id', $deal->company_id)->where('source_type', 'deal')->where('source_id', $deal->id)->where('status', 'pending');
    }

    /**
     * Keep the HR incentive in step with the deal: won → award it; no longer won (reopened or lost) → withdraw it while it is
     * still pending; still won but the value / owner / rule changed → refresh the pending amount. Approved or paid incentives are
     * never touched — that money is already committed.
     */
    public function syncIncentive(CrmDeal $deal, bool $wasWon): void
    {
        if ($wasWon && $deal->status !== 'won') {
            $this->pendingIncentives($deal)->delete();
            return;
        }
        if ($wasWon && $deal->status === 'won') {
            $pending = $this->pendingIncentives($deal)->first();
            $rule = $deal->incentive_rule_id ? HrIncentiveRule::where('company_id', $deal->company_id)->find($deal->incentive_rule_id) : null;
            if ($pending && $rule && $deal->owner_id && (float) $deal->value > 0) {
                $pending->update(['user_id' => $deal->owner_id, 'incentive_rule_id' => $rule->id, 'base_amount' => (float) $deal->value, 'amount' => $rule->amountFor((float) $deal->value), 'title' => "{$deal->title} — {$rule->name}"]);
            } elseif ($pending) {
                $pending->delete();   // owner, rule or value was removed — nothing left to pay on
            }
            return;
        }
        $this->awardIncentiveIfWon($deal, $wasWon);
    }

    /** Pending incentives of a deal that is going away (never approved or paid ones). */
    public function dropPendingIncentives(CrmDeal $deal): void
    {
        $this->pendingIncentives($deal)->delete();
    }

    /**
     * When a deal first becomes "won" and carries an incentive rule + owner + value, drop a pending incentive into the HR ledger
     * for that staff member.
     */
    public function awardIncentiveIfWon(CrmDeal $deal, bool $wasWon): void
    {
        if ($wasWon || $deal->status !== 'won' || !$deal->incentive_rule_id || !$deal->owner_id || (float) $deal->value <= 0) {
            return;
        }
        if (HrIncentive::where('source_type', 'deal')->where('source_id', $deal->id)->exists()) {
            return;
        }

        $rule = HrIncentiveRule::where('company_id', $deal->company_id)->find($deal->incentive_rule_id);
        if (!$rule) {
            return;
        }

        HrIncentive::create([
            'company_id'        => $deal->company_id,
            'user_id'           => $deal->owner_id,
            'incentive_rule_id' => $rule->id,
            'source_type'       => 'deal',
            'source_id'         => $deal->id,
            'title'             => "{$deal->title} — {$rule->name}",
            'base_amount'       => (float) $deal->value,
            'amount'            => $rule->amountFor((float) $deal->value),
            'earned_on'         => now()->toDateString(),
            'status'            => 'pending',
        ]);
    }
}
