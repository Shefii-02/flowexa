<?php

namespace App\Modules\Hr\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A day (or half) of compensatory leave earned by working a weekly off or a holiday. Approved credits become the "Comp Off" balance until they expire. */
class HrCompOff extends Model
{
    protected $table = 'hr_comp_offs';
    protected $fillable = ['company_id', 'user_id', 'worked_on', 'days', 'expires_on', 'status', 'reason', 'reviewed_by', 'reviewed_at', 'review_note'];
    protected $casts = ['worked_on' => 'date:Y-m-d', 'expires_on' => 'date:Y-m-d', 'days' => 'float', 'reviewed_at' => 'datetime'];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
