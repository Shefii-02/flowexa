<?php

namespace App\Modules\Lead\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** A company's lead priorities, listed in the company's own order (High → Low by default). Low / Medium / High are prefilled the first time they are needed; the company manages the list from there. */
class LeadPriorityService
{
    public const DEFAULTS = [
        ['key' => 'high',   'label' => 'High',   'color' => '#dc2626'],
        ['key' => 'medium', 'label' => 'Medium', 'color' => '#f59e0b'],
        ['key' => 'low',    'label' => 'Low',    'color' => '#6b7280'],
    ];

    public static function ensure(int $companyId): void
    {
        if (DB::table('lead_priorities')->where('company_id', $companyId)->exists()) {
            return;
        }
        $now = now();
        DB::table('lead_priorities')->insertOrIgnore(array_map(fn ($d, $i) => $d + [
            'company_id' => $companyId, 'sort' => $i + 1, 'is_default' => true, 'created_at' => $now, 'updated_at' => $now,
        ], self::DEFAULTS, array_keys(self::DEFAULTS)));
    }

    /** @return Collection<int, object> */
    public static function all(int $companyId): Collection
    {
        self::ensure($companyId);

        return DB::table('lead_priorities')->where('company_id', $companyId)->orderBy('sort')->orderBy('id')->get();
    }

    /** @return string[] */
    public static function keys(int $companyId): array
    {
        return self::all($companyId)->pluck('key')->all();
    }
}
