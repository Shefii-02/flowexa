<?php

namespace App\Modules\Hr\Models;

use Illuminate\Database\Eloquent\Model;

class HrLeaveType extends Model
{
    protected $table = 'hr_leave_types';

    protected $fillable = [
        'company_id', 'name', 'is_paid', 'max_days_per_year',
        'requires_approval', 'color', 'sort_order', 'is_active',
        'accrual', 'carry_forward_days', 'encashable', 'is_comp_off', 'comp_off_valid_days', 'prorate_joiners', 'eligible_gender',
    ];

    protected $casts = [
        'is_paid'           => 'boolean',
        'requires_approval' => 'boolean',
        'is_active'         => 'boolean',
        'max_days_per_year' => 'integer',
        'encashable'        => 'boolean',
        'is_comp_off'       => 'boolean',
        'prorate_joiners'   => 'boolean',
        'carry_forward_days' => 'integer',
        'comp_off_valid_days' => 'integer',
    ];
}
