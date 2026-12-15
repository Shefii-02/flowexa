<?php

namespace App\Http\Resources\Mobile;

use App\Modules\Lead\Http\Resources\LeadCollection as BaseLeadCollection;

/** A page of the app's leads list: { data, total, per_page, current_page, last_page }. */
class LeadCollection extends BaseLeadCollection
{
    public $collects = LeadResource::class;
}
