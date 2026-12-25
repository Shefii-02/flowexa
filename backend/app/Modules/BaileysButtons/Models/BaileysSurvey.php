<?php

namespace App\Modules\BaileysButtons\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BaileysSurvey extends Model
{
    protected $guarded = [];
    protected $casts = ['trigger_keywords' => 'array'];
    protected $attributes = ['trigger_keywords' => '[]'];

    public function questions(): HasMany { return $this->hasMany(BaileysSurveyQuestion::class, 'survey_id')->orderBy('sort_order')->orderBy('id'); }
    public function responses(): HasMany { return $this->hasMany(BaileysSurveyResponse::class, 'survey_id'); }
}
