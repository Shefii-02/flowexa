<?php

namespace App\Modules\Lead\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A company's lead stages. The five built-in stages are prefilled the first time they are needed; the company then manages the list
 * (labels, colours, order, extra "open" stages). Built-ins keep their key and type so conversion / lost reporting keeps working.
 */
class LeadStageService
{
    public const DEFAULTS = [
        ['key' => 'new',       'label' => 'New',       'color' => '#6366f1', 'type' => 'open'],
        ['key' => 'contacted', 'label' => 'Contacted', 'color' => '#0ea5e9', 'type' => 'open'],
        ['key' => 'follow_up', 'label' => 'Follow up', 'color' => '#f59e0b', 'type' => 'open'],
        ['key' => 'enrolled',  'label' => 'Enrolled',  'color' => '#16a34a', 'type' => 'won'],
        ['key' => 'lost',      'label' => 'Lost',      'color' => '#dc2626', 'type' => 'lost'],
    ];

    /** Fills the built-in stages for a company that has none yet. */
    public static function ensure(int $companyId): void
    {
        if (DB::table('lead_stages')->where('company_id', $companyId)->exists()) {
            return;
        }
        $now = now();
        DB::table('lead_stages')->insertOrIgnore(array_map(fn ($d, $i) => $d + [
            'company_id' => $companyId, 'sort' => $i + 1, 'is_default' => true, 'created_at' => $now, 'updated_at' => $now,
        ], self::DEFAULTS, array_keys(self::DEFAULTS)));
    }

    /** @return Collection<int, object> in the company's order */
    public static function all(int $companyId): Collection
    {
        self::ensure($companyId);

        return DB::table('lead_stages')->where('company_id', $companyId)->orderBy('sort')->orderBy('id')->get();
    }

    /** @return string[] every stage key the company may use */
    public static function keys(int $companyId): array
    {
        return self::all($companyId)->pluck('key')->all();
    }

    /** @return string[] keys of a type: 'won' (enrolled), 'lost', 'open' */
    public static function keysOfType(int $companyId, string $type): array
    {
        return self::all($companyId)->where('type', $type)->pluck('key')->values()->all();
    }
}
