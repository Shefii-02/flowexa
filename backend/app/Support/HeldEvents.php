<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Inbound events that arrive while a company's plan has ended are kept here instead of being thrown away, and replayed — oldest first, through the same code that
 * handles them live — once the company is running again (renewal, or an admin reactivating it). Events older than billing.held_events_days (default 7) are marked
 * expired and not replayed: answering a week-old message by automation would do more harm than good. Capped per company so a long lapse can't fill the table.
 */
final class HeldEvents
{
    private const CAP_PER_COMPANY = 5000;

    public static function hold(int $companyId, string $channel, array $payload): void
    {
        try {
            if (DB::table('held_inbound_events')->where('company_id', $companyId)->where('status', 'pending')->count() >= self::CAP_PER_COMPANY) { return; }
            DB::table('held_inbound_events')->insert(['company_id' => $companyId, 'channel' => $channel, 'payload' => json_encode($payload), 'status' => 'pending', 'received_at' => now()]);
        } catch (\Throwable $e) { report($e); }   // never let holding an event break the webhook
    }

    /** Replay one company's held events (up to $limit). Returns [replayed, expired, failed]. */
    public static function replay(int $companyId, int $limit = 200): array
    {
        $out = ['replayed' => 0, 'expired' => 0, 'failed' => 0];
        if (CompanyLock::blocked($companyId)) { return $out; }
        $cutoff = now()->subDays((int) config('billing.held_events_days', 7));
        $out['expired'] = DB::table('held_inbound_events')->where('company_id', $companyId)->where('status', 'pending')->where('received_at', '<', $cutoff)->update(['status' => 'expired']);

        $rows = DB::table('held_inbound_events')->where('company_id', $companyId)->where('status', 'pending')->orderBy('id')->limit($limit)->get();
        foreach ($rows as $row) {
            // claim it first so two overlapping runs never replay the same event twice
            if (!DB::table('held_inbound_events')->where('id', $row->id)->where('status', 'pending')->update(['status' => 'replayed', 'replayed_at' => now()])) { continue; }
            try {
                self::dispatch($row->channel, json_decode($row->payload, true) ?: []);
                $out['replayed']++;
            } catch (\Throwable $e) {
                DB::table('held_inbound_events')->where('id', $row->id)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 250)]);
                Log::warning("HeldEvents: replay failed for #{$row->id} ({$row->channel}): " . $e->getMessage());
                $out['failed']++;
            }
        }
        return $out;
    }

    /** Companies that have pending events and are running again. */
    public static function companiesReady(): array
    {
        return DB::table('held_inbound_events')->where('status', 'pending')->distinct()->pluck('company_id')->map(fn ($i) => (int) $i)->reject(fn ($id) => CompanyLock::blocked($id))->values()->all();
    }

    private static function dispatch(string $channel, array $payload): void
    {
        // an internal request: the signature was checked when Meta first delivered it, so the replay is marked trusted (a real HTTP request can never carry this attribute)
        $req = Request::create('/replay', 'POST', $payload, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload));
        $req->attributes->set('held_replay', true);
        match ($channel) {
            'wa_cloud'  => app(\App\Modules\Webhook\Http\Controllers\WebhookController::class)->handle($req),
            'instagram' => app(\App\Modules\Instagram\Http\Controllers\InstagramWebhookController::class)->handle($req),
            'wa_chat'   => app(\App\Modules\WaChat\Http\Controllers\WahaSessionController::class)->webhook($req),
            'meta_lead' => app(\App\Modules\MetaAds\Services\MetaLeadService::class)->ingestWebhookLead($payload),
            default     => throw new \InvalidArgumentException("Unknown channel {$channel}"),
        };
    }
}
