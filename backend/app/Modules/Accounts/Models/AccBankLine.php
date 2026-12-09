<?php

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of an imported bank statement, waiting to be matched to a book entry. */
class AccBankLine extends Model
{
    protected $table = 'acc_bank_lines';
    protected $fillable = ['company_id', 'ledger_id', 'batch', 'line_date', 'description', 'reference', 'debit', 'credit', 'balance', 'status', 'entry_id'];
    protected $casts = ['line_date' => 'date:Y-m-d', 'debit' => 'float', 'credit' => 'float', 'balance' => 'float'];
}
