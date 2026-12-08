<?php

namespace App\Modules\Hr\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Unused leave days paid out. Approved ones are added to the person's next payroll as a "Leave encashment" line. */
class HrLeaveEncashment extends Model
{
    protected $table = 'hr_leave_encashments';
    protected $fillable = ['company_id', 'user_id', 'leave_type_id', 'year', 'days', 'amount', 'status', 'reviewed_by', 'reviewed_at', 'review_note', 'payroll_item_id'];
    protected $casts = ['days' => 'float', 'amount' => 'float', 'reviewed_at' => 'datetime'];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function leaveType(): BelongsTo { return $this->belongsTo(HrLeaveType::class, 'leave_type_id'); }
}
