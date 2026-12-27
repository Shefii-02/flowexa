<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceRequest extends Model
{
    public const STATUSES = ['new', 'contacted', 'won', 'lost'];
    public const KINDS    = ['service', 'combo', 'addon'];

    protected $fillable = ['company_id', 'requested_by', 'kind', 'item_id', 'item_name', 'billing', 'quoted_price', 'phone', 'preferred_time', 'message', 'status', 'assigned_to', 'notes', 'last_contacted_at'];
    protected $casts    = ['quoted_price' => 'float', 'last_contacted_at' => 'datetime'];

    public function company(): BelongsTo   { return $this->belongsTo(Company::class); }
    public function requester(): BelongsTo { return $this->belongsTo(User::class, 'requested_by'); }
    public function assignee(): BelongsTo  { return $this->belongsTo(User::class, 'assigned_to'); }
}
