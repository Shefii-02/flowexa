<?php

namespace App\Modules\Lead\Models;

use Illuminate\Database\Eloquent\Model;

/** The saved allocation of an admission's credit. Immutable: a correction is a new version with a reason. */
class AdmissionSnapshot extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = ['shares' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('An admission snapshot cannot be changed — save a new version instead.'));
        static::deleting(fn () => throw new \LogicException('An admission snapshot cannot be deleted.'));
    }

    public function contributions() { return $this->hasMany(AdmissionContribution::class, 'snapshot_id'); }
}
