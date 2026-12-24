<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A number that is never captured as a lead (Leads Settings → Ignored numbers). */
class LeadIgnoredNumber extends Model
{
    protected $fillable = ['company_id', 'number', 'tail', 'label', 'sources', 'created_by'];

    protected $casts = ['sources' => 'array'];

    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }

    /** The last 10 digits — 9876543210, 09876543210, +91 98765 43210 and 919876543210 all give the same tail. */
    public static function tailOf(?string $raw): string
    {
        $d = \App\Support\Phone::normalize($raw);
        return strlen($d) >= 10 ? substr($d, -10) : $d;
    }
}
