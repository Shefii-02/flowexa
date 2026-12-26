<?php

namespace App\Modules\Lead\Models;

use Illuminate\Database\Eloquent\Model;

class LeadRole extends Model
{
    public const ROLES = ['owner', 'follow_up', 'closer', 'receiver'];

    protected $guarded = [];
    protected $casts = ['is_primary' => 'boolean', 'ended_at' => 'datetime'];

    public function user() { return $this->belongsTo(\App\Models\User::class)->select('id', 'name'); }

    public function scopeActive($q) { return $q->whereNull('ended_at'); }
}
