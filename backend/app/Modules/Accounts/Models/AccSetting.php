<?php

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;

class AccSetting extends Model
{
    protected $table = 'acc_settings';
    protected $fillable = ['company_id', 'legal_name', 'gstin', 'pan', 'state_code', 'address', 'pincode', 'city', 'invoice_prefix', 'fy_start_month', 'gst_registered', 'chart_version', 'locked_until', 'petty_cash_limit', 'quotation_validity_days',
        'gst_filing', 'gstr1_due_day', 'gstr3b_due_day', 'gst_lock_on_filing', 'upi_id', 'approval_threshold'];
    protected $casts = ['gst_registered' => 'boolean', 'fy_start_month' => 'integer', 'locked_until' => 'date:Y-m-d', 'petty_cash_limit' => 'float', 'gst_lock_on_filing' => 'boolean', 'approval_threshold' => 'float'];
}
