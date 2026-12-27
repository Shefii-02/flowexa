<?php

namespace App\Modules\Review\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ReviewRequest extends Model
{
    public const OPEN = ['sent', 'opened'];

    protected $guarded = [];
    protected $casts = ['questions' => 'array', 'staff_ids' => 'array', 'opened_at' => 'datetime', 'submitted_at' => 'datetime', 'expires_at' => 'datetime'];

    public function answer(): HasOne { return $this->hasOne(ReviewAnswer::class); }
    public function primaryStaff() { return $this->belongsTo(\App\Models\User::class, 'primary_staff_id')->select('id', 'name'); }
    public function isExpired(): bool { return $this->expires_at !== null && $this->expires_at->isPast(); }
}
