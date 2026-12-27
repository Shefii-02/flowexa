<?php

namespace App\Modules\Review\Models;

use Illuminate\Database\Eloquent\Model;

class ReviewAnswer extends Model
{
    protected $guarded = [];
    protected $casts = ['answers' => 'array', 'overall_rating' => 'float'];
}
