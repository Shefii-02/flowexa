<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A catalog item the AI agent answers questions about and matches leads against — a property, a
 * clinic service, a course, or a generic product. Vertical-specific fields live in `attributes`,
 * keyed per config/industry_templates.php. One-off extra fields a company adds beyond that fixed
 * schema live in their own `customFields` table instead, so ad-hoc info never gets mixed into the
 * schema-driven attributes the matcher and CSV import/export rely on.
 */
class Listing extends Model
{
    use HasFactory, SoftDeletes;

    /** The only values listings.type / industry_templates.listing_type may hold (the display wording is derived from these in the UI). */
    public const TYPES = ['product', 'service', 'property', 'course'];

    /** Anything free-typed ("products and service", "Courses", "Real estate") → one of TYPES. */
    public static function normalizeType(?string $raw): string
    {
        $t = mb_strtolower(trim((string) $raw));
        if (in_array($t, self::TYPES, true)) return $t;
        return match (true) {
            str_contains($t, 'course') || str_contains($t, 'class') || str_contains($t, 'batch') || str_contains($t, 'educat') || str_contains($t, 'program') => 'course',
            str_contains($t, 'propert') || str_contains($t, 'real') || str_contains($t, 'plot') || str_contains($t, 'flat') => 'property',
            str_contains($t, 'service') => 'service',
            default => 'product',
        };
    }

    protected $table = 'listings';
    protected $guarded = [];

    protected $casts = [
        'attributes' => 'array',
        'media'      => 'array',
        'price'      => 'decimal:2',
        'sort_order' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function customFields(): HasMany { return $this->hasMany(ListingCustomField::class)->orderBy('sort_order'); }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('status', 'active');
    }

    /** A one-line summary the agent can quote. */
    public function summaryLine(): string
    {
        $bits = [$this->title];
        if ($this->location) $bits[] = $this->location;
        if ($this->price) $bits[] = number_format((float) $this->price) . ' ' . $this->currency . ($this->price_unit ? " ({$this->price_unit})" : '');
        return implode(' · ', $bits);
    }
}
