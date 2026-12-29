<?php

namespace App\Modules\Hr\Support;

use App\Models\Listing;
use App\Models\ListingSale;
use App\Modules\Hr\Models\HrIncentive;
use App\Modules\Hr\Models\HrIncentiveRule;
use App\Models\Lead;
use App\Modules\Lead\Services\LeadRules;
use Illuminate\Support\Facades\DB;

/**
 * Records catalog-item sales and posts the resulting staff incentive.
 *
 * Incentive resolution, in order:
 *   1. the listing's own `incentive_percentage` (per-item override), or
 *   2. an active HrIncentiveRule whose category matches the listing type, or
 *   3. any single active HrIncentiveRule (a company-wide default), or
 *   4. nothing — the sale is still recorded, incentive amount 0.
 */
class SalesService
{
    /** listing.type  ->  incentive rule category */
    private const CATEGORY_MAP = [
        'service'  => 'service',
        'course'   => 'course',
        'product'  => 'product',
        'property' => 'other',
    ];

    /**
     * @param array{
     *   listing_id?: int|null, lead_id?: int|null, contact_id?: int|null,
     *   staff_id: int, amount: float|int, currency?: string, sold_at: string,
     *   item_label?: string|null, note?: string|null, created_by?: int|null
     * } $data
     */
    public function record(int $companyId, array $data): ListingSale
    {
        return DB::transaction(function () use ($companyId, $data) {
            $listing = !empty($data['listing_id'])
                ? Listing::where('company_id', $companyId)->find($data['listing_id'])
                : null;

            $amount = round((float) $data['amount'], 2);

            $hold = empty($data['skip_incentive']) && $this->waitsForApproval($companyId, $data['lead_id'] ?? null);   // the incentive waits for the approval

            $sale = ListingSale::create([
                'incentive_deferred' => $hold,
                'company_id' => $companyId,
                'listing_id' => $listing?->id,
                'lead_id'    => $data['lead_id']    ?? null,
                'contact_id' => $data['contact_id'] ?? null,
                'staff_id'   => $data['staff_id'],
                'item_label' => $data['item_label'] ?? $listing?->title,
                'amount'     => $amount,
                'currency'   => $data['currency'] ?? ($listing?->currency ?: 'INR'),
                'sold_at'    => $data['sold_at'],
                'note'       => $data['note'] ?? null,
                'created_by' => $data['created_by'] ?? auth()->id(),
            ]);

            // a one-off payment for an admission is money collected: it feeds the commission engine (instalment payments are posted by the instalment service)
            if (!empty($data['lead_id']) && empty($data['skip_incentive']) && !str_starts_with((string) ($data['note'] ?? ''), 'Installment payment') && ($lead = Lead::where('company_id', $companyId)->find($data['lead_id']))) {
                try { app(\App\Modules\Lead\Services\PayoutService::class)->onPayment($lead, 'sale:' . $sale->id, $amount, $data['created_by'] ?? auth()->id()); }
                catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('Posting commission for a sale failed: ' . $e->getMessage(), ['sale' => $sale->id]); }
            }

            // Instalment sales can count toward the TARGET without earning an incentive (HR chose different bases for the two).
            if (!empty($data['skip_incentive'])) {
                return $sale->fresh(['staff:id,name', 'listing:id,title']);
            }

            // An admission that still waits for approval earns nothing yet (when the company counts approved admissions only)
            if ($hold) { return $sale->fresh(['staff:id,name', 'listing:id,title']); }

            return $this->postIncentive($sale, $listing, $data['note'] ?? null) ?? $sale->fresh(['staff:id,name', 'listing:id,title']);
        });
    }

    /** True when this sale's lead is not approved yet and the company counts approved admissions only. */
    private function waitsForApproval(int $companyId, ?int $leadId): bool
    {
        if (!$leadId || !LeadRules::countApprovedOnly($companyId)) { return false; }
        $lead = Lead::where('company_id', $companyId)->find($leadId);
        return $lead && !$lead->verified_at;
    }

    /** Creates the incentive of a sale from the rules and links it. Null when there is nothing to earn. @return ListingSale|null the refreshed sale */
    private function postIncentive(ListingSale $sale, ?Listing $listing, ?string $note): ?ListingSale
    {
        if (app(\App\Modules\Lead\Services\PayoutPolicy::class)->engineOn((int) $sale->company_id)) { return null; }   // the incentive & commission engine pays this lead
        [$incentiveAmount, $rule] = $this->resolveIncentive((int) $sale->company_id, $listing, (float) $sale->amount);
        if (round($incentiveAmount, 2) <= 0) { return null; }   // nothing earned: the sale stands, with no ₹0 incentive row

        $incentive = HrIncentive::create([
            'company_id'        => $sale->company_id,
            'user_id'           => $sale->staff_id,
            'incentive_rule_id' => $rule?->id,
            'source_type'       => 'listing_sale',
            'source_id'         => $sale->id,
            'title'             => 'Sale: ' . ($sale->item_label ?: 'catalog item'),
            'base_amount'       => (float) $sale->amount,
            'amount'            => round($incentiveAmount, 2),
            'earned_on'         => $sale->sold_at,
            'status'            => 'pending',
            'note'              => $note,
        ]);
        $sale->update(['incentive_id' => $incentive->id, 'incentive_deferred' => false]);

        return $sale->fresh(['staff:id,name', 'listing:id,title', 'incentive']);
    }

    /** The lead was approved: the sales whose incentive was held back for this now earn it. Safe to call twice. Only a lead that is still an admission earns. */
    public function onLeadApproved(Lead $lead): void
    {
        if ($lead->stage !== 'enrolled') { return; }   // a lost lead that gets "approved" is not an admission
        try { app(\App\Modules\Lead\Services\PayoutService::class)->onAdmission($lead, auth()->id()); }   // the allocation is saved and points / fee-based commission are posted once, here
        catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('Posting the admission credit failed: ' . $e->getMessage(), ['lead' => $lead->id]); }
        foreach (ListingSale::where('company_id', $lead->company_id)->where('lead_id', $lead->id)->where('incentive_deferred', true)->whereNull('incentive_id')->get() as $sale) {
            $this->postIncentive($sale, $sale->listing_id ? Listing::where('company_id', $sale->company_id)->find($sale->listing_id) : null, $sale->note);
        }
    }

    /**
     * The approval was taken back or the admission rejected: a pending incentive is withdrawn and goes back on hold (when the company counts approved
     * admissions only). One already paid or already in a payroll run stays.
     * @return bool true when such an incentive had to stay, so someone has to settle it
     */
    public function onLeadUnapproved(Lead $lead): bool
    {
        try { app(\App\Modules\Lead\Services\PayoutService::class)->onAdmissionCancelled($lead, auth()->id()); } catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('Reversing the admission credit failed: ' . $e->getMessage(), ['lead' => $lead->id]); }
        if (!LeadRules::countApprovedOnly((int) $lead->company_id)) { return false; }
        $stays = false;
        foreach (ListingSale::where('company_id', $lead->company_id)->where('lead_id', $lead->id)->whereNotNull('incentive_id')->get() as $sale) {
            $inc = HrIncentive::find($sale->incentive_id);
            if ($inc && (in_array($inc->status, ['paid', 'approved'], true) || $inc->payroll_item_id)) { $stays = true; continue; }
            $inc?->delete();
            $sale->update(['incentive_id' => null, 'incentive_deferred' => true]);
        }
        return $stays;
    }

    /** The company stopped waiting for approvals: every incentive that was on hold is issued now. @return int how many */
    public function releaseHeldIncentives(int $companyId): int
    {
        $n = 0;
        foreach (ListingSale::where('company_id', $companyId)->where('incentive_deferred', true)->whereNull('incentive_id')->get() as $sale) {
            $lead = $sale->lead_id ? Lead::find($sale->lead_id) : null;
            if ($lead && $lead->stage !== 'enrolled') { continue; }
            if ($this->postIncentive($sale, $sale->listing_id ? Listing::where('company_id', $companyId)->find($sale->listing_id) : null, $sale->note)) { $n++; }
        }
        return $n;
    }

    /** What approving would earn, for the approval screen. */
    public function estimateIncentive(int $companyId, ?int $listingId, float $amount): float
    {
        if ($amount <= 0) { return 0.0; }
        $listing = $listingId ? Listing::where('company_id', $companyId)->find($listingId) : null;
        return round($this->resolveIncentive($companyId, $listing, $amount)[0], 2);
    }

    /** An incentive that is not tied to a sale row (instalment payments when HR counts incentives differently from targets). */
    public function recordIncentive(int $companyId, int $userId, ?int $listingId, float $base, string $earnedOn, string $title, string $sourceType, int $sourceId): ?HrIncentive
    {
        if ($base <= 0 || app(\App\Modules\Lead\Services\PayoutPolicy::class)->engineOn($companyId)) { return null; }
        $listing = $listingId ? Listing::where('company_id', $companyId)->find($listingId) : null;
        [$amount, $rule] = $this->resolveIncentive($companyId, $listing, round($base, 2));
        if (round($amount, 2) <= 0) { return null; }   // no rule / 0% for this item: there is no incentive to record (a ₹0 row only got "approved" by payroll)

        return HrIncentive::create([
            'company_id' => $companyId, 'user_id' => $userId, 'incentive_rule_id' => $rule?->id, 'source_type' => $sourceType, 'source_id' => $sourceId,
            'title' => $title, 'base_amount' => round($base, 2), 'amount' => round($amount, 2), 'earned_on' => $earnedOn, 'status' => 'pending',
        ]);
    }

    /** Take back standalone incentives of one source — refuses when one was already paid out. */
    public function voidIncentives(string $sourceType, int $sourceId): void
    {
        $rows = HrIncentive::where('source_type', $sourceType)->where('source_id', $sourceId)->get();
        foreach ($rows as $inc) {
            if ($inc->status === 'paid') { abort(422, 'The incentive for this payment was already paid out — it cannot be reversed.'); }
        }
        foreach ($rows as $inc) { $inc->delete(); }
    }

    /**
     * Correct a recorded sale's amount or date: the old sale is voided (its unpaid incentive and the commission it earned are taken back) and the corrected one is
     * recorded in its place, so the incentive, the target credit and the commission all follow the new figures. A sale whose incentive was already paid out stays.
     */
    public function reissue(ListingSale $sale, array $changes): ListingSale
    {
        $data = [
            'listing_id' => $sale->listing_id, 'lead_id' => $sale->lead_id, 'contact_id' => $sale->contact_id, 'staff_id' => $sale->staff_id,
            'item_label' => $sale->item_label, 'amount' => $changes['amount'] ?? (float) $sale->amount, 'currency' => $sale->currency,
            'sold_at' => $changes['sold_at'] ?? $sale->sold_at->toDateString(), 'note' => $sale->note, 'created_by' => $sale->created_by,
        ];
        return DB::transaction(function () use ($sale, $data) {
            $this->void($sale);
            return $this->record((int) $sale->company_id, $data);
        });
    }

    /** Reverse a sale — removes its incentive unless already paid. */
    public function void(ListingSale $sale): void
    {
        try { app(\App\Modules\Lead\Services\PayoutService::class)->onPaymentVoided('sale:' . $sale->id, auth()->id()); } catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('Reversing commission for a voided sale failed: ' . $e->getMessage()); }
        DB::transaction(function () use ($sale) {
            $incentive = $sale->incentive;
            if ($incentive) {
                if ($incentive->status === 'paid') {
                    abort(422, 'The incentive for this sale was already paid out — it cannot be voided.');
                }
                $incentive->delete();
            }
            $sale->update(['incentive_id' => null]);
            $sale->delete();
        });
    }

    /** @return array{0: float, 1: HrIncentiveRule|null} */
    private function resolveIncentive(int $companyId, ?Listing $listing, float $amount): array
    {
        // 1. Per-item override
        if ($listing && $listing->incentive_percentage !== null) {
            return [$amount * (float) $listing->incentive_percentage / 100, null];
        }

        $rules = HrIncentiveRule::where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        if ($rules->isEmpty()) {
            return [0.0, null];
        }

        // 2. Category-matched rule
        if ($listing) {
            // the item's own type first (a rule for "property" matches property listings), then the older grouping, then the "other" rule
            $match = $rules->firstWhere('category', $listing->type)
                ?? $rules->firstWhere('category', self::CATEGORY_MAP[$listing->type] ?? 'other')
                ?? $rules->firstWhere('category', 'other');
            if ($match) {
                return [$match->amountFor($amount), $match];
            }
        }

        // 3. First active rule as a company-wide default
        $default = $rules->first();

        return [$default->amountFor($amount), $default];
    }
}
