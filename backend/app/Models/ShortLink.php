<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShortLink extends Model
{
    protected $fillable = [
        'company_id', 'code', 'target_url', 'title', 'clicks',
        'last_clicked_at', 'is_active', 'expires_at', 'created_by',
    ];

    protected $casts = [
        'is_active'       => 'boolean',
        'clicks'          => 'integer',
        'last_clicked_at' => 'datetime',
        'expires_at'      => 'datetime',
    ];

    protected $appends = ['short_url'];

    private static array $domains = [];

    /** The company's own short domain (Short Links → Short domain) wins, then SHORT_LINK_BASE_URL, then this app's address. */
    public function getShortUrlAttribute(): string
    {
        $domain = self::$domains[$this->company_id] ??= (string) (\App\Models\Company::whereKey($this->company_id)->value('short_link_domain') ?? '');
        $base = $domain !== '' ? 'https://' . $domain : (config('app.short_link_base') ?: config('app.url'));
        return rtrim($base, '/') . '/s/' . $this->code;
    }

    /** Forget a company's cached domain (after it is changed). */
    public static function forgetDomain(int $companyId): void { unset(self::$domains[$companyId]); }
}
