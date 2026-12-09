<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A staff member's request to hand some of their leads to a colleague — a manager approves (the leads move) or rejects it. */
class LeadSwitchRequest extends Model
{
    protected $fillable = ['company_id', 'requested_by', 'to_user_id', 'lead_ids', 'lead_count', 'reason', 'status', 'reviewed_by', 'reviewed_at', 'review_note', 'moved_count'];
    protected $casts = ['lead_ids' => 'array', 'reviewed_at' => 'datetime'];

    public function requester() { return $this->belongsTo(User::class, 'requested_by'); }
    public function target() { return $this->belongsTo(User::class, 'to_user_id'); }
    public function reviewer() { return $this->belongsTo(User::class, 'reviewed_by'); }
}
