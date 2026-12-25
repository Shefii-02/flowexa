<?php

namespace App\Modules\BaileysButtons\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BaileysFlowSession extends Model
{
    protected $guarded = [];
    protected $casts = ['vars' => 'array'];
    public function flow(): BelongsTo { return $this->belongsTo(BaileysFlow::class, 'flow_id'); }
}
