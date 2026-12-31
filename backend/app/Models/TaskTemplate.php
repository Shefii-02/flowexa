<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaskTemplate extends Model
{
    public const FREQUENCIES = ['daily', 'weekly', 'biweekly', 'monthly', 'dates', 'once'];

    protected $fillable = [
        'company_id', 'title', 'description', 'category', 'priority', 'assignee_ids', 'frequency', 'weekdays', 'month_day', 'dates',
        'start_date', 'end_date', 'due_time', 'skip_weekly_off', 'skip_on_leave', 'is_active', 'last_generated_on', 'created_by',
    ];

    protected $casts = [
        'assignee_ids' => 'array', 'weekdays' => 'array', 'dates' => 'array',
        'start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'last_generated_on' => 'date:Y-m-d',
        'skip_weekly_off' => 'boolean', 'skip_on_leave' => 'boolean', 'is_active' => 'boolean',
    ];
}
