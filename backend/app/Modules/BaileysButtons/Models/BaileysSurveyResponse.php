<?php

namespace App\Modules\BaileysButtons\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BaileysSurveyResponse extends Model
{
    protected $guarded = [];
    public function survey(): BelongsTo { return $this->belongsTo(BaileysSurvey::class, 'survey_id'); }
    public function answers(): HasMany { return $this->hasMany(BaileysSurveyAnswer::class, 'response_id'); }
}
