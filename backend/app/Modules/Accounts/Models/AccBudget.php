<?php

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;

class AccBudget extends Model
{
    protected $table = 'acc_budgets';
    protected $fillable = ['company_id', 'ledger_id', 'month', 'amount'];
    protected $casts = ['month' => 'date:Y-m-d', 'amount' => 'float'];
}
