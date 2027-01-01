<?php

namespace App\Modules\SalesTracker\Events;

use App\Modules\SalesTracker\Models\TrackerEntry;

/** Fired after an entry is created, edited, verified or deleted — the Google sync listens to it. $action: created | updated | verified | deleted */
class TrackerEntryChanged
{
    public function __construct(public readonly TrackerEntry $entry, public readonly string $action) {}
}
