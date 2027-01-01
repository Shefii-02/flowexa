<?php

namespace App\Modules\Hr\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HrWfhRequest extends Model
{
    protected $table = 'hr_wfh_requests';
    protected $fillable = ['company_id', 'user_id', 'status', 'reason', 'reviewed_by', 'reviewed_at', 'review_note'];
    protected $casts = ['reviewed_at' => 'datetime'];

    public function dates(): HasMany { return $this->hasMany(HrWfhDate::class, 'request_id')->orderBy('date'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}
