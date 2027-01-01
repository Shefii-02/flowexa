<?php

namespace App\Modules\SalesTracker\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrackerSheet extends Model
{
    protected $table = 'sales_tracker_sheets';
    protected $fillable = ['company_id', 'month', 'template_id', 'columns', 'google_spreadsheet_id', 'google_url', 'sync_state'];
    protected $casts = ['columns' => 'array'];

    public function entries(): HasMany { return $this->hasMany(TrackerEntry::class, 'sheet_id'); }
}
