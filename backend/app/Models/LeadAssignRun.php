<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadAssignRun extends Model
{
    public $timestamps = false;
    protected $fillable = ['company_id', 'user_id', 'source', 'strategy', 'assigned', 'skipped', 'reasons', 'created_at'];
    protected $casts = ['reasons' => 'array', 'created_at' => 'datetime'];

    /** Records a run; never lets the log break the assignment itself. */
    public static function record(int $companyId, ?int $userId, string $source, ?string $strategy, int $assigned, int $skipped, array $reasons = []): void
    {
        try {
            static::create(['company_id' => $companyId, 'user_id' => $userId, 'source' => $source, 'strategy' => $strategy, 'assigned' => $assigned, 'skipped' => $skipped, 'reasons' => $reasons ?: null, 'created_at' => now()]);
            static::where('company_id', $companyId)->where('created_at', '<', now()->subDays(60))->delete();   // keeps the log short
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Auto-assign run log failed: ' . $e->getMessage());
        }
    }
}
