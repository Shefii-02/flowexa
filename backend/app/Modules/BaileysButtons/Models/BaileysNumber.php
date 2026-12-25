<?php

namespace App\Modules\BaileysButtons\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One normal WhatsApp number linked to the button gateway; its flows, surveys and logs hang off it. */
class BaileysNumber extends Model
{
    protected $guarded = [];

    public function flows(): HasMany { return $this->hasMany(BaileysFlow::class, 'number_id'); }
    public function surveys(): HasMany { return $this->hasMany(BaileysSurvey::class, 'number_id'); }
}
