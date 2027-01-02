<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Expire stale QR / PIN device-login challenges + prune old ones.
Schedule::call(function () {
    \App\Models\DeviceLoginToken::where('status', 'pending')
        ->where('expires_at', '<', now())
        ->update(['status' => 'expired']);
    \App\Models\DeviceLoginToken::where('created_at', '<', now()->subDays(7))->delete();
})->everyFiveMinutes()->name('device-login:prune')->withoutOverlapping();

// WA Cloud (Meta Cloud API) time-based automation rules
Schedule::command('wa-cloud:run-automations')->everyFifteenMinutes()->withoutOverlapping();

// WA Chat (open-wa) — server-side session health sweep across every company, independent of
// whether anyone has a browser tab open. Fires each company's own registered webhooks
// (WahaWebhookConfigController) on a connected→disconnected transition.
Schedule::command('wa-chat:check-health')->everyFiveMinutes()->withoutOverlapping();

// WA Chat gateway webhooks — re-point any hook still saved as http:// (the gateway refuses the https redirect) or with an old URL.
Schedule::command('wa-chat:repair-webhooks')->hourly()->withoutOverlapping();
// contacts that only have a WhatsApp privacy id (@lid): find their real number (also done right when they first write in)
Schedule::command('wa-chat:resolve-real-numbers')->hourly()->withoutOverlapping();

// Subscriptions — expire trials + lapsed paid plans past their grace window
Schedule::command('accounts:post-reversals')->dailyAt('00:10')->withoutOverlapping();
Schedule::command('team-chat:purge-deleted')->dailyAt('03:20')->withoutOverlapping();   // a team chat deleted more than 30 days ago is removed for good
Schedule::command('subscriptions:sweep')->dailyAt('00:30')->withoutOverlapping();

// Lead Assignment
Schedule::command('events:replay-held')->everyMinute()->withoutOverlapping();   // inbound events held during an expired plan, once the company runs again
Schedule::command('accounts:run-recurring')->dailyAt('01:15')->withoutOverlapping();   // recurring invoices and bills that are due
Schedule::command('hr:mark-absent')->everyFifteenMinutes()->withoutOverlapping();   // no clock-in after shift end + grace → absent
Schedule::command('leads:handover-on-leave')->hourly()->withoutOverlapping();   // companies that turned it on: leads of people on approved leave go to colleagues
Schedule::command('reports:morning')->dailyAt('09:30');   // day start: today's follow-ups, overdue and new leads, per person
Schedule::command('reports:daily')->dailyAt('20:30');   // staff who worked and sent no day report: sent for them (marked auto)
Schedule::command('tasks:generate-recurring')->hourly()->withoutOverlapping();   // routine tasks (daily / weekly / monthly / chosen dates) → each person's tasks for today
Schedule::command('tasks:remind')->everyMinute()->withoutOverlapping();   // a push 10 minutes before a timed follow-up / task
Schedule::command('attendance:auto-clock-out')->everyFifteenMinutes()->withoutOverlapping();   // close days left open past the scheduled end (companies that enabled it)
Schedule::command('leads:check-sla')->everyMinute();
// Catches leads that never went through the routing engine (manual/CSV-created) — sweeps
// "Unassigned" and routes them via the same round-robin / weighted engine as any other lead.
Schedule::command('leads:recount-workload')->hourly()->withoutOverlapping();   // heal drifted open-lead counters
Schedule::command('leads:process-unassigned')->everyMinute()->withoutOverlapping();   // each company runs on its own interval / window (Assignment rules → schedule)
Schedule::command('leads:sweep-not-attended')->everyMinute()->withoutOverlapping();   // Assignment rules → Not attended: new / transferred / missed leads nobody picked up go to someone available
Schedule::command('leads:process-handoffs')->everyFiveMinutes();
Schedule::command('leads:update-performance')->dailyAt('01:00');
Schedule::command('leads:reset-daily-counts')->dailyAt('00:00');

// Instagram Login long-lived tokens (60 days) — refresh those expiring within 10 days.
Schedule::command('push:prune-stale')->dailyAt('03:15')->withoutOverlapping();
Schedule::command('instagram:refresh-tokens')->dailyAt('03:00')->withoutOverlapping();

// Keep 30 days of Instagram webhook deliveries for the Activity view.
Schedule::call(fn () => \Illuminate\Support\Facades\DB::table('instagram_webhook_events')->where('created_at', '<', now()->subDays(30))->delete())->dailyAt('03:30')->name('instagram:prune-webhook-events');

// AutoDMs held back by the hourly DM cap are sent oldest-first as soon as the window frees up.
Schedule::command('instagram:drain-queue')->everyMinute()->withoutOverlapping();

// MCP connector (AI apps): old authorization codes, app registrations that never connected (30 days), AI activity past 180 days.
Schedule::command('mcp:prune')->dailyAt('03:45')->withoutOverlapping();

// Keep 30 days of cron-run history for Superadmin → Cron Jobs.
Schedule::call(fn () => \Illuminate\Support\Facades\DB::table('scheduler_runs')->where('started_at', '<', now()->subDays(30))->delete())->dailyAt('04:00')->name('scheduler-history:prune');

// A temporary lead cover ends by itself the day after its end date (companies set to "manual recall" press Recall instead).
Schedule::command('leads:close-stale-followups')->dailyAt('02:30')->withoutOverlapping();   // safety net: follow-ups still open on enrolled / lost leads are cancelled (the lists also ignore them meanwhile)
Schedule::command('leads:recall-handovers')->hourly()->withoutOverlapping();
