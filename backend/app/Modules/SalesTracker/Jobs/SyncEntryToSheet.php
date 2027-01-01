<?php

namespace App\Modules\SalesTracker\Jobs;

use App\Modules\SalesTracker\Support\TrackerSheetSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;

/**
 * Mirrors one entry into the month's Google spreadsheet. Jobs for the same month's sheet run one at a time, so two entries can not both create the
 * spreadsheet or both append to the same row. Transient Google errors (429, 5xx) are retried; after the last attempt the failure is logged and
 * dropped — Google never blocks or loses a sale, and "Resync month" repairs the copy.
 */
class SyncEntryToSheet implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public int $entryId, public int $sheetId = 0) {}

    public function backoff(): array { return [30, 120]; }

    public function middleware(): array
    {
        return [(new WithoutOverlapping("tracker-sheet-{$this->sheetId}"))->releaseAfter(15)->expireAfter(120)];
    }

    public function handle(TrackerSheetSync $sync): void
    {
        try { $sync->sync($this->entryId); }
        catch (\Throwable $e) {
            if ($this->job && $this->attempts() < $this->tries) { throw $e; }
            Log::warning("Sales tracker: entry {$this->entryId} was not copied to Google Sheets — " . $e->getMessage());
        }
    }
}
