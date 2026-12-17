<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsDestructive(false)]
class GetInboxAnalytics extends WaChatTool
{
    protected string $name = 'get_inbox_analytics';

    protected string $description = 'WA Chat Inbox Analytics: messages sent, received, today and failed, how many numbers are connected, a breakdown per WhatsApp number, the busiest hours and the most active chats. Use it to answer questions like "how many messages did we get today?" or "which number is busiest?". Staff limited to some numbers only see those numbers.';

    protected array $permissions = ['wa_chat.chats.view'];

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }
        [, $d] = $this->viaController($user, \App\Modules\WaChat\Http\Controllers\WaChatAnalyticsController::class, 'index');

        $allowed = $user->allowedAccountIds('wa_session');   // null = every number
        $bySession = (array) ($d['by_session'] ?? []);
        if ($allowed !== null) {
            $names = $this->inbox()->visibleSessions($user)->pluck('session_name')->all();
            $bySession = array_values(array_filter($bySession, fn ($s) => in_array($s['id'] ?? null, $names, true)));
        }
        $sum = fn (string $k) => array_sum(array_map(fn ($s) => (int) ($s[$k] ?? 0), $bySession));
        $up = ['ready', 'connected', 'working', 'authenticated'];
        $out = [
            'reachable' => (bool) ($d['connected'] ?? false),
            'overview'  => [
                'numbers' => count($bySession),
                'numbers_connected' => count(array_filter($bySession, fn ($s) => in_array(strtolower((string) ($s['status'] ?? '')), $up, true))),
                'messages_sent' => $sum('sent'), 'messages_received' => $sum('received'), 'messages_today' => $sum('today'), 'messages_failed' => $sum('failed'),
            ],
            'by_number' => array_map(fn ($s) => ['name' => $s['name'] ?? $s['id'], 'status' => $s['status'] ?? null, 'sent' => $s['sent'] ?? 0, 'received' => $s['received'] ?? 0, 'today' => $s['today'] ?? 0, 'failed' => $s['failed'] ?? 0], $bySession),
        ];
        if ($allowed === null) {   // these two are company-wide, so only someone who can see every number gets them
            $out['busiest_hours'] = collect((array) ($d['hourly_activity'] ?? []))
                ->map(fn ($h) => ['hour' => (int) $h['hour'], 'messages' => (int) ($h['sent'] ?? 0) + (int) ($h['received'] ?? 0)])
                ->sortByDesc('messages')->take(5)->values()->all();
            $out['top_chats'] = collect((array) ($d['top_chats'] ?? []))->take(10)->map(fn ($c) => [
                'name' => $c['chat_name'] ?? null, 'chat' => preg_replace('/(\d{3})\d+(\d{2})@/', '$1•••$2@', (string) ($c['chat_id'] ?? '')), 'messages' => $c['count'] ?? 0, 'last_active' => $c['last_active'] ?? null,
            ])->all();
        }

        return $out;
    }

    protected function summarize(array $result): ?string
    {
        return ($result['overview']['messages_today'] ?? 0) . ' messages today';
    }
}
