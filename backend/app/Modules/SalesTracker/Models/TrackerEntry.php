<?php

namespace App\Modules\SalesTracker\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class TrackerEntry extends Model
{
    use SoftDeletes;

    protected $table = 'sales_tracker_entries';
    protected $fillable = ['sheet_id', 'company_id', 'user_id', 'lead_id', 'origin', 'data', 'status', 'dup_hash', 'duplicate_of', 'verification', 'verified_by', 'verified_at', 'verification_note', 'google_row'];
    protected $casts = ['data' => 'array', 'verified_at' => 'datetime'];
}
