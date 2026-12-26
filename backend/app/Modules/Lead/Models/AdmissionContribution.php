<?php

namespace App\Modules\Lead\Models;

use Illuminate\Database\Eloquent\Model;

class AdmissionContribution extends Model
{
    public $timestamps = false;
    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('A contribution row cannot be changed.'));
        static::deleting(fn () => throw new \LogicException('A contribution row cannot be deleted.'));
    }
}
