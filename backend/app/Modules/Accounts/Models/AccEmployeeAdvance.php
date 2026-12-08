<?php

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money advanced to an employee (a salary advance or a loan), recovered a fixed amount at a time through payroll. */
class AccEmployeeAdvance extends Model
{
    protected $table = 'acc_employee_advances';
    protected $fillable = ['company_id', 'employee_id', 'kind', 'given_on', 'amount', 'monthly_recovery', 'recovered', 'status', 'account_ledger_id', 'voucher_id', 'notes'];
    protected $casts = ['given_on' => 'date:Y-m-d', 'amount' => 'float', 'monthly_recovery' => 'float', 'recovered' => 'float'];

    public function employee(): BelongsTo { return $this->belongsTo(AccEmployee::class, 'employee_id'); }
    public function outstanding(): float { return round($this->amount - $this->recovered, 2); }
}
