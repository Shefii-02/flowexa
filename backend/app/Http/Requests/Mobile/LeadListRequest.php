<?php

namespace App\Http\Requests\Mobile;

use App\Modules\Lead\Http\Requests\LeadFilterRequest;

/** Filters of the app's leads list (stage, priority, source, assigned_to, created / contact / due dates, followup bucket, contacted, transferred, search, page …). */
class LeadListRequest extends LeadFilterRequest
{
}
