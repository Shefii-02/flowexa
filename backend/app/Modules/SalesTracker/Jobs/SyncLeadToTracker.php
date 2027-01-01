<?php

namespace App\Modules\SalesTracker\Jobs;

use App\Modules\SalesTracker\Support\LeadSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/** Brings one lead's Sales Tracker row(s) up to date. A failure is logged and dropped — the tracker must never hold up or break a lead. */
class SyncLeadToTracker implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public int $leadId) {}

    public function handle(LeadSync $sync): void
    {
        try { $sync->sync($this->leadId); }
        catch (\Throwable $e) { Log::warning("Sales tracker: lead {$this->leadId} was not synced — " . $e->getMessage()); }
    }
}
