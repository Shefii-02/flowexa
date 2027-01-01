<?php

namespace App\Modules\SalesTracker\Jobs;

use App\Modules\SalesTracker\Support\TrackerSheetSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/** Mirrors one entry into the month's Google spreadsheet. A failure is logged and dropped: Google never blocks or loses a sale. */
class SyncEntryToSheet implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public int $entryId) {}

    public function handle(TrackerSheetSync $sync): void
    {
        try { $sync->sync($this->entryId); }
        catch (\Throwable $e) { Log::warning("Sales tracker: entry {$this->entryId} was not copied to Google Sheets — " . $e->getMessage()); }
    }
}
