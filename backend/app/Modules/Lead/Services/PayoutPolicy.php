<?php

namespace App\Modules\Lead\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The company's incentive & commission policy. Append-only: publishing writes a new version, so every ledger row keeps the policy it was made under.
 * Mode: points_enabled / commission_enabled → 'points' (A) | 'commission' (B) | 'both' (C) | 'off'.
 */
class PayoutPolicy
{
    public const DEFAULTS = [
        'points_enabled' => false, 'commission_enabled' => false, 'period' => 'monthly', 'override_allowed' => true,
        'ownership' => ['owner_permanent' => true, 'closer_mode' => 'auto', 'receiver_mode' => 'separate', 'follow_up_multiple' => true],
        'roles_enabled' => ['owner' => true, 'follow_up' => true, 'closer' => true, 'receiver' => true],
        'contribution' => ['override_requires_approval' => false, 'split_approval_required' => false],
        'advanced' => ['staff_sees_commission' => true, 'manual_adjustment' => true, 'auto_generate' => true, 'monthly_settlement' => false, 'exports' => true],
        'points' => ['per_admission' => 10, 'per_follow_up' => 0, 'per_course' => [], 'targets' => ['monthly' => 0, 'quarterly' => 0, 'yearly' => 0], 'bonuses' => [], 'reverse_on_refund' => true],
        'commission' => ['basis' => 'collected', 'percent' => 10, 'fixed_amount' => 0, 'installment_wise' => true, 'course_rules' => [], 'staff_rules' => [], 'min_payment_amount' => 0, 'refund_rule' => 'reverse'],
        'approval' => ['commission_required' => true, 'adjustment_requires_admin' => true, 'payout_authorization' => true, 'settlement_period' => 'monthly'],
    ];

    /** The policy in force on a day (default today), or null when none is yet. @return array|null config + id, version, mode */
    public function current(int $companyId, ?string $onDate = null): ?array
    {
        if (!Schema::hasTable('payout_policies')) { return null; }
        $row = DB::table('payout_policies')->where('company_id', $companyId)->whereDate('effective_from', '<=', $onDate ?? today()->toDateString())->orderByDesc('version')->first();
        return $row ? $this->shape($row) : null;
    }

    /** Is the new engine paying for this company? Then the old per-sale HrIncentive is not also posted (nobody is paid twice). */
    public function engineOn(int $companyId): bool
    {
        return ($this->current($companyId)['mode'] ?? 'off') !== 'off';
    }

    /** Latest version first. */
    public function history(int $companyId): array
    {
        return DB::table('payout_policies')->where('company_id', $companyId)->orderByDesc('version')->get()->map(fn ($r) => $this->shape($r))->all();
    }

    /** @throws ValidationException */
    public function publish(int $companyId, array $in, int $by): array
    {
        $c = array_replace_recursive(self::DEFAULTS, $in);
        $c = array_merge($c, ContributionShares::validate($in));   // shares + follow_up_rule: exactly 100%
        $c['points_enabled'] = (bool) $c['points_enabled'];
        $c['commission_enabled'] = (bool) $c['commission_enabled'];
        $err = [];
        if (!in_array($c['period'], ['monthly', 'quarterly', 'yearly'], true)) { $err['period'] = 'Choose monthly, quarterly or yearly.'; }
        if (!in_array($c['commission']['basis'], ['collected', 'course_fee', 'fixed'], true)) { $err['commission.basis'] = 'Unknown commission basis.'; }
        $rules = array_merge([['percent' => $c['commission']['percent']]], array_values((array) $c['commission']['course_rules']), array_values((array) $c['commission']['staff_rules']));
        foreach ($rules as $r) {
            if (isset($r['percent']) && ((float) $r['percent'] < 0 || (float) $r['percent'] > 100)) { $err['commission.percent'] = 'A percentage must be between 0 and 100.'; }
            if (isset($r['fixed']) && (float) $r['fixed'] < 0) { $err['commission.fixed'] = 'A fixed commission cannot be negative.'; }
        }
        if (!in_array($c['commission']['refund_rule'], ['reverse', 'none'], true)) { $err['commission.refund_rule'] = 'Choose reverse or none.'; }
        if (!in_array($c['approval']['settlement_period'], ['weekly', 'monthly'], true)) { $err['approval.settlement_period'] = 'Choose weekly or monthly.'; }
        if (!in_array($c['ownership']['closer_mode'], ['manual', 'auto'], true)) { $err['ownership.closer_mode'] = 'Choose manual or automatic.'; }
        if (!in_array($c['ownership']['receiver_mode'], ['separate', 'same'], true)) { $err['ownership.receiver_mode'] = 'Choose separate or same as closer.'; }
        foreach ((array) $c['points']['targets'] as $k => $v) { if ((float) $v < 0) { $err["points.targets.$k"] = 'A target cannot be negative.'; } }
        if ((float) $c['points']['per_admission'] < 0 || (float) $c['points']['per_follow_up'] < 0) { $err['points'] = 'Points cannot be negative.'; }
        if ($err) { throw ValidationException::withMessages($err); }

        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($c['effective_from'] ?? '')) ? $c['effective_from'] : today()->toDateString();
        unset($c['effective_from']);
        return DB::transaction(function () use ($companyId, $c, $from, $by) {
            $version = (int) DB::table('payout_policies')->where('company_id', $companyId)->lockForUpdate()->max('version') + 1;
            $id = DB::table('payout_policies')->insertGetId(['company_id' => $companyId, 'version' => $version, 'effective_from' => $from, 'config' => json_encode($c), 'created_by' => $by, 'created_at' => now()]);
            return $this->shape(DB::table('payout_policies')->find($id));
        });
    }

    private function shape(object $row): array
    {
        $c = json_decode($row->config, true);
        $mode = ($c['points_enabled'] ?? false) && ($c['commission_enabled'] ?? false) ? 'both' : (($c['points_enabled'] ?? false) ? 'points' : (($c['commission_enabled'] ?? false) ? 'commission' : 'off'));
        return $c + ['id' => (int) $row->id, 'version' => (int) $row->version, 'effective_from' => substr((string) $row->effective_from, 0, 10), 'mode' => $mode];
    }
}
