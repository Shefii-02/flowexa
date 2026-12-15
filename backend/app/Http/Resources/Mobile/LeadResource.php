<?php

namespace App\Http\Resources\Mobile;

use App\Modules\Lead\Http\Resources\LeadResource as BaseLeadResource;

/** One lead as the app reads it. Same fields as the web's LeadResource today; the place to add or drop app-only fields without touching the web. */
class LeadResource extends BaseLeadResource
{
}
