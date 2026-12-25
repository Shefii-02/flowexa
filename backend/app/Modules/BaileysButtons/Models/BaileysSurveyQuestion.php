<?php

namespace App\Modules\BaileysButtons\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BaileysSurveyQuestion extends Model
{
    protected $guarded = [];
    public $timestamps = false;
    protected $casts = ['options' => 'array', 'required' => 'boolean'];
}
