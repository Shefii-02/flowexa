<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** One tile per integration — connected / error / not connected, the last sync and where to fix it. Used by Admin Home and the Integrations overview page. */
class IntegrationStatus
{
    private static function safe(callable $f, mixed $fallback = null): mixed { try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; } }
    private static function has(string $t): bool { try { return Schema::hasTable($t); } catch (\Throwable) { return false; } }

    /** One tile per integration: connected / error / not connected, the last sync, and where to fix it. */
    public static function tiles(int $cid): array
    {
        $tiles = [];
        $g = self::has('google_integrations') ? self::safe(fn () => DB::table('google_integrations')->where('company_id', $cid)->first(), null) : null;
        foreach ([['google_sheets', 'Google Sheets', '/settings/integrations/google-sheets'], ['google_drive', 'Google Drive', '/settings/integrations/drive'], ['google_calendar', 'Google Calendar', '/settings/integrations/calendar']] as [$k, $label, $to]) {
            $tiles[] = $g ? ['key' => $k, 'label' => $label, 'to' => $to, 'status' => ($g->last_error || !$g->is_active || ($g->token_expires_at && Carbon::parse($g->token_expires_at)->isPast() && !$g->refresh_token)) ? 'error' : 'connected', 'detail' => $g->last_error ?: ($g->google_email ?? null), 'last_sync' => $g->updated_at]
                : ['key' => $k, 'label' => $label, 'to' => $to, 'status' => 'not_connected', 'detail' => null, 'last_sync' => null];
        }
        $e = self::has('email_integrations') ? self::safe(fn () => DB::table('email_integrations')->where('company_id', $cid)->first(), null) : null;
        $tiles[] = $e ? ['key' => 'email', 'label' => 'Email (SMTP)', 'to' => '/settings/integrations/email', 'status' => ($e->last_error || !$e->is_active || !$e->is_verified) ? 'error' : 'connected', 'detail' => $e->last_error ?: $e->from_email, 'last_sync' => $e->last_verified_at]
            : ['key' => 'email', 'label' => 'Email (SMTP)', 'to' => '/settings/integrations/email', 'status' => 'not_connected', 'detail' => null, 'last_sync' => null];
        $m = self::has('meta_ad_accounts') ? self::safe(fn () => DB::table('meta_ad_accounts')->where('company_id', $cid)->whereNull('deleted_at')->orderByDesc('is_default')->first(), null) : null;
        $tiles[] = $m ? ['key' => 'meta', 'label' => 'Meta Ads', 'to' => '/meta-ads/accounts', 'status' => (!$m->is_active || ($m->token_expires_at && Carbon::parse($m->token_expires_at)->isPast())) ? 'error' : 'connected', 'detail' => ($m->token_expires_at && Carbon::parse($m->token_expires_at)->isPast()) ? 'Access token expired' : $m->ad_account_name, 'last_sync' => $m->last_synced_at]
            : ['key' => 'meta', 'label' => 'Meta Ads', 'to' => '/meta-ads/accounts', 'status' => 'not_connected', 'detail' => null, 'last_sync' => null];
        $w = self::has('wa_phone_numbers') ? self::safe(fn () => DB::table('wa_phone_numbers')->where('company_id', $cid)->orderByDesc('is_default')->first(), null) : null;
        $tiles[] = $w ? ['key' => 'whatsapp', 'label' => 'WhatsApp Cloud', 'to' => '/wa-cloud/phone-numbers', 'status' => (!$w->is_active || $w->last_error) ? 'error' : 'connected', 'detail' => $w->last_error ?: $w->display_number, 'last_sync' => $w->last_verified_at]
            : ['key' => 'whatsapp', 'label' => 'WhatsApp Cloud', 'to' => '/wa-cloud/phone-numbers', 'status' => 'not_connected', 'detail' => null, 'last_sync' => null];
        return $tiles;
    }
}
