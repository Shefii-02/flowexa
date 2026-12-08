<?php

namespace App\Modules\Hr\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request to correct a day's punches (forgot to clock in / out). A manager approves it and the attendance record is corrected. */
class HrRegularization extends Model
{
    protected $table = 'hr_regularizations';
    protected $fillable = ['company_id', 'user_id', 'work_date', 'clock_in_time', 'clock_out_time', 'reason', 'status', 'reviewed_by', 'reviewed_at', 'review_note', 'attendance_id'];
    protected $casts = ['work_date' => 'date:Y-m-d', 'reviewed_at' => 'datetime'];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
