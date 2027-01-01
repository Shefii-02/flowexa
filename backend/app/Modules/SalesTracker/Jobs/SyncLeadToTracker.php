<?php

namespace App\Modules\SalesTracker\Jobs;

use App\Modules\SalesTracker\Support\LeadSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;

/**
 * Brings one lead's Sales Tracker row(s) up to date. Jobs for the same lead run one at a time (the 20 s "created" job and an instant "assigned" job
 * could otherwise both insert the row). A failure is retried; after the last attempt it is logged and dropped — the tracker never breaks a lead.
 */
class SyncLeadToTracker implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public int $leadId) {}

    public function backoff(): array { return [30, 120]; }

    public function middleware(): array
    {
        return [(new WithoutOverlapping("tracker-lead-{$this->leadId}"))->releaseAfter(15)->expireAfter(120)];
    }

    public function handle(LeadSync $sync): void
    {
        try { $sync->sync($this->leadId); }
        catch (\Throwable $e) {
            if ($this->job && $this->attempts() < $this->tries) { throw $e; }   // on a real queue: try again
            Log::warning("Sales tracker: lead {$this->leadId} was not synced — " . $e->getMessage());
        }
    }
}
