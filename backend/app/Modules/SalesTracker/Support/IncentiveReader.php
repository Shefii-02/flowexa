<?php

namespace App\Modules\SalesTracker\Support;

use App\Modules\Hr\Support\SalesService;

/** Reads (never creates) the incentive HR's rules give for a sale amount. Any failure reads as 0 — the tracker must never break over it. */
class IncentiveReader
{
    public function for(int $companyId, float $amount): float
    {
        try { return app(SalesService::class)->estimateIncentive($companyId, null, $amount); }
        catch (\Throwable) { return 0.0; }
    }
}
