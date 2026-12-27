<?php

namespace App\Modules\Review\Models;

use Illuminate\Database\Eloquent\Model;

class ReviewForm extends Model
{
    protected $guarded = [];
    protected $casts = ['questions' => 'array', 'is_active' => 'boolean'];
}
