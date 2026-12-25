<?php

namespace App\Modules\BaileysButtons\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BaileysFlow extends Model
{
    protected $guarded = [];
    protected $casts = ['trigger_keywords' => 'array'];
    protected $attributes = ['trigger_keywords' => '[]'];

    public function nodes(): HasMany { return $this->hasMany(BaileysNode::class, 'flow_id')->orderBy('sort_order')->orderBy('id'); }
}
