<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A staff member's end-of-day report: the day's numbers (worked out when it is sent) plus their own note. */
class DailyReport extends Model
{
    protected $fillable = ['company_id', 'user_id', 'report_date', 'stats', 'note', 'auto', 'sent_at'];
    protected $casts = ['report_date' => 'date:Y-m-d', 'stats' => 'array', 'auto' => 'boolean', 'sent_at' => 'datetime'];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
