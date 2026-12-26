<?php

namespace App\Modules\BaileysButtons\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BaileysConversation extends Model
{
    protected $guarded = [];
    protected $casts = ['last_message_at' => 'datetime'];

    public function messages(): HasMany { return $this->hasMany(BaileysMessage::class, 'conversation_id'); }
}
