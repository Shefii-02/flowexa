<?php

namespace App\Modules\BaileysButtons\Models;

use Illuminate\Database\Eloquent\Model;

class BaileysWebhookLog extends Model
{
    const UPDATED_AT = null;
    protected $guarded = [];
    protected $casts = ['payload' => 'array'];
}
