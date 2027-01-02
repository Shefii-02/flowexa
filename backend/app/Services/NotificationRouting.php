<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Who receives a company-wide notification type: the staff an admin ticked for it, else the people who manage company settings. */
class NotificationRouting
{
    /** @return int[] active user ids of this company */
    public static function recipients(int $companyId, string $type): array
    {
        $picked = DB::table('company_notification_recipients')->where('company_id', $companyId)->where('type', $type)->pluck('user_id')->all();
        if ($picked) {
            $ids = User::where('company_id', $companyId)->where('is_active', true)->whereIn('id', $picked)->pluck('id')->all();
            if ($ids) { return $ids; }   // every ticked person was removed / disabled → fall back rather than silently dropping the alert
        }
        return User::with('role')->where('company_id', $companyId)->where('is_active', true)->limit(500)->get()
            ->filter(fn ($u) => $u->isOwner() || in_array('settings.manage', $u->effectivePermissions(), true))
            ->pluck('id')->values()->all();
    }
}
