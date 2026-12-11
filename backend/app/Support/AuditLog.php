<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Company audit trail. Never throws — a failure to write a log line must not break the action being logged. */
class AuditLog
{
    public static function record(string $module, string $action, string $summary, array $meta = [], ?int $companyId = null, ?int $userId = null): void
    {
        try {
            $user = auth()->user();
            $companyId ??= $user?->company_id;
            if (!$companyId) { return; }
            DB::table('audit_logs')->insert([
                'company_id' => $companyId, 'user_id' => $userId ?? $user?->id, 'module' => $module, 'action' => $action, 'summary' => mb_substr($summary, 0, 255),
                'meta' => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null, 'ip' => request()?->ip(), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) { report($e); }
    }
}
