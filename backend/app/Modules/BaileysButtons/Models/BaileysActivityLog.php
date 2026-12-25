<?php

namespace App\Modules\BaileysButtons\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BaileysActivityLog extends Model
{
    protected $guarded = [];
    const UPDATED_AT = null;
    protected $casts = ['meta' => 'array'];
}
