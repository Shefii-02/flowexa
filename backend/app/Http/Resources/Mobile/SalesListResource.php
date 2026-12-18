<?php

namespace App\Http\Resources\Mobile;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One page of any Sales Home list, "for me" or "for team". Sent as-is, with no `data` wrapper (the app reads these keys at the top level):
 *   me   → {tab, items[], has_more, counts}      (counts only for Tasks: {overdue, today, done})
 *   team → {kind, items[], has_more}
 */
class SalesListResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
