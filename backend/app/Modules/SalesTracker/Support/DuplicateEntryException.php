<?php

namespace App\Modules\SalesTracker\Support;

use App\Modules\SalesTracker\Models\TrackerEntry;

class DuplicateEntryException extends \RuntimeException
{
    public function __construct(public readonly TrackerEntry $original, public readonly ?string $staffName)
    {
        parent::__construct('This sale is already in the sheet' . ($staffName ? ", entered by {$staffName}" : '') . '.');
    }
}
