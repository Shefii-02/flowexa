<?php

namespace App\Modules\SalesTracker\Models;

use Illuminate\Database\Eloquent\Model;

class TrackerTemplate extends Model
{
    protected $table = 'sales_tracker_templates';
    protected $fillable = ['company_id', 'name', 'columns', 'industry', 'is_default', 'created_by'];
    protected $casts = ['columns' => 'array', 'is_default' => 'boolean'];
}
