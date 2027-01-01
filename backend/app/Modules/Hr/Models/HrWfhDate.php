<?php

namespace App\Modules\Hr\Models;

use Illuminate\Database\Eloquent\Model;

class HrWfhDate extends Model
{
    protected $table = 'hr_wfh_dates';
    protected $fillable = ['request_id', 'company_id', 'user_id', 'date', 'status'];
    protected $casts = ['date' => 'date:Y-m-d'];
}
