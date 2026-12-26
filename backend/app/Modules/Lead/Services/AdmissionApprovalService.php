<?php

namespace App\Modules\Lead\Services;

use App\Models\Lead;
use App\Models\ListingSale;
use App\Modules\Hr\Support\SalesService;
use Illuminate\Support\Carbon;

/**
 * Where each person's admissions stand: approved (counted), awaiting approval, rejected — and what the waiting ones would earn.
 * The same numbers feed the staff dashboard, the team view and the approval screen.
 */
class AdmissionApprovalService
{
    public function __construct(private SalesService $sales) {}

    /**
     * @param int[] $userIds
     * @return array<int, array{approved: int, awaiting: int, rejected: int, incentive_waiting: float}> keyed by user id
     */
    public function forUsers(int $companyId, array $userIds, Carbon $from, Carbon $to): array
    {
        $out = array_fill_keys($userIds, ['approved' => 0, 'awaiting' => 0, 'rejected' => 0, 'incentive_waiting' => 0.0]);
        if (!$userIds) { return $out; }
        $leads = fn () => Lead::where('company_id', $companyId)->whereIn('assigned_to', $userIds);

        foreach ($leads()->where('stage', 'enrolled')->whereNotNull('verified_at')->whereBetween('enrolled_at', [$from, $to])->selectRaw('assigned_to, COUNT(*) c')->groupBy('assigned_to')->pluck('c', 'assigned_to') as $u => $c) { $out[$u]['approved'] = (int) $c; }
        foreach ($leads()->whereBetween('verification_rejected_at', [$from, $to])->whereNotIn('stage', ['enrolled', 'lost'])->selectRaw('assigned_to, COUNT(*) c')->groupBy('assigned_to')->pluck('c', 'assigned_to') as $u => $c) { $out[$u]['rejected'] = (int) $c; }

        // waiting right now, whatever month they were closed in
        $waiting = $leads()->where('stage', 'enrolled')->whereNull('verified_at')->limit(2000)->get(['id', 'assigned_to', 'listing_id', 'sale_value']);   // waiting again counts even if it was sent back once
        $amounts = ListingSale::where('company_id', $companyId)->whereIn('lead_id', $waiting->pluck('id'))->pluck('amount', 'lead_id');
        $counting = LeadRules::countApprovedOnly($companyId);
        foreach ($waiting as $l) {
            $out[$l->assigned_to]['awaiting']++;
            if ($counting) { $out[$l->assigned_to]['incentive_waiting'] += $this->sales->estimateIncentive($companyId, $l->listing_id, (float) ($amounts[$l->id] ?? $l->sale_value ?? 0)); }
        }
        foreach ($out as &$row) { $row['incentive_waiting'] = round($row['incentive_waiting'], 2); }
        return $out;
    }
}
