<?php

namespace App\Modules\Accounts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** A staff member's out-of-pocket expense with receipts: pending → approved (or rejected) → paid when payroll reimburses it. */
class AccExpenseClaim extends Model
{
    protected $table = 'acc_expense_claims';
    protected $fillable = ['company_id', 'user_id', 'claim_date', 'title', 'category', 'amount', 'approved_amount', 'description', 'receipts', 'status', 'expense_ledger_id',
        'reviewed_by', 'reviewed_at', 'review_note', 'payroll_item_id', 'paid_at'];
    protected $casts = ['claim_date' => 'date:Y-m-d', 'amount' => 'float', 'approved_amount' => 'float', 'receipts' => 'array', 'reviewed_at' => 'datetime', 'paid_at' => 'datetime'];

    public function user() { return $this->belongsTo(User::class, 'user_id'); }
    public function reviewer() { return $this->belongsTo(User::class, 'reviewed_by'); }
    public function ledger() { return $this->belongsTo(AccLedger::class, 'expense_ledger_id'); }

    /** What gets reimbursed: the approved amount if the manager changed it, else what was claimed. */
    public function payable(): float { return round((float) ($this->approved_amount ?? $this->amount), 2); }
}
