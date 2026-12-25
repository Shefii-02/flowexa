<?php

namespace App\Modules\BaileysButtons\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BaileysNode extends Model
{
    protected $guarded = [];
    public function flow(): BelongsTo { return $this->belongsTo(BaileysFlow::class, 'flow_id'); }
    public function children(): HasMany { return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('id'); }
}
