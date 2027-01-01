<?php

namespace App\Modules\SalesTracker\Support;

use App\Modules\Lead\Services\InstallmentService;

/** The next installment and the balance of a lead's installment plan, or null when the lead has none. */
class InstallmentReader
{
    /** @return array{next_amount:float,next_date:string,balance:float}|null */
    public function forLead(int $companyId, int $leadId): ?array
    {
        try {
            $r = app(InstallmentService::class)->forLead($companyId, $leadId);
            if (!$r['plan']) { return null; }
            $next = collect($r['installments'])->first(fn ($i) => in_array($i['status'], ['pending', 'partial'], true));
            return ['next_amount' => $next ? (float) $next['balance'] : 0.0, 'next_date' => $next ? (string) $next['due_date'] : '', 'balance' => (float) $r['plan']['balance']];
        } catch (\Throwable) {
            return null;
        }
    }
}
