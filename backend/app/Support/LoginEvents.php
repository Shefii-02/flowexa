<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Sign-in history. Never throws. */
class LoginEvents
{
    public static function record(?int $companyId, ?int $userId, ?string $email, bool $success, string $channel, ?string $reason = null): void
    {
        try {
            DB::table('login_events')->insert([
                'company_id' => $companyId, 'user_id' => $userId, 'email' => $email ? mb_substr($email, 0, 190) : null, 'success' => $success, 'channel' => $channel, 'reason' => $reason,
                'ip' => request()?->ip(), 'user_agent' => mb_substr((string) request()?->userAgent(), 0, 255), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) { report($e); }
    }
}
