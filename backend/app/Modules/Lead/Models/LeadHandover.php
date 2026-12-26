<?php

namespace App\Modules\Lead\Models;

use Illuminate\Database\Eloquent\Model;

class LeadHandover extends Model
{
    protected $guarded = [];
    protected $casts = [
        'task_ids' => 'array', 'moved_lead' => 'boolean',
        'starts_at' => 'datetime', 'ends_at' => 'datetime', 'ended_at' => 'datetime',
    ];
}
