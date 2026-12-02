<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class LeadApiToken extends Model
{
    public const SCOPES = ['leads:read', 'leads:write'];

    protected $fillable = [
        'company_id', 'name', 'token_hash', 'token_prefix', 'scopes', 'default_source', 'default_category', 'default_priority',
        'default_country_code', 'default_assign_to', 'is_active', 'expires_at', 'last_used_at', 'usage_count', 'created_by',
    ];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['scopes' => 'array', 'is_active' => 'boolean', 'expires_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    /** A fresh token: [the plain text (shown once), its hash, its display prefix]. */
    public static function generate(): array
    {
        $plain = 'tzl_' . Str::random(40);

        return [$plain, self::hash($plain), substr($plain, 0, 10)];
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    public function can(string $scope): bool
    {
        return in_array($scope, (array) $this->scopes, true);
    }

    public function isUsable(): bool
    {
        return $this->is_active && (! $this->expires_at || $this->expires_at->isFuture());
    }
}
