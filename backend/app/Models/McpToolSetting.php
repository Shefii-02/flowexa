<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Per-company switch for one MCP tool. A missing row means the tool is enabled. */
class McpToolSetting extends Model
{
    protected $table = 'mcp_tool_settings';
    protected $fillable = ['company_id', 'tool', 'enabled', 'updated_by'];
    protected $casts = ['enabled' => 'boolean'];

    /** @var array<int, array<string, bool>> company id => tool => enabled (only rows that exist), memoised per request */
    private static array $cache = [];

    public static function isEnabled(int $companyId, string $tool): bool
    {
        self::$cache[$companyId] ??= static::where('company_id', $companyId)->pluck('enabled', 'tool')->map(fn ($v) => (bool) $v)->all();
        return self::$cache[$companyId][$tool] ?? true;
    }

    public static function forgetCache(): void { self::$cache = []; }

    protected static function booted(): void
    {
        static::saved(fn () => self::forgetCache());
        static::deleted(fn () => self::forgetCache());
    }
}
