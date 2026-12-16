<?php

namespace App\Console\Commands;

use App\Models\McpOAuthClient;
use App\Models\McpOAuthCode;
use App\Models\McpToolCall;
use Illuminate\Console\Command;

/**
 * Housekeeping for the MCP connector (Claude and other AI apps): authorization codes (60 s, single use) older than a day, app
 * registrations older than 30 days that never became a connection (dynamic client registration is open, so abandoned ones pile up),
 * and activity-log rows past the 180-day retention.
 */
class PruneMcp extends Command
{
    public const CODE_DAYS = 1;
    public const CLIENT_DAYS = 30;
    public const ACTIVITY_DAYS = 180;

    protected $signature = 'mcp:prune';
    protected $description = 'Delete old MCP authorization codes, unused AI app registrations and AI activity older than 180 days.';

    public function handle(): int
    {
        $codes = McpOAuthCode::where('created_at', '<', now()->subDays(self::CODE_DAYS))->delete();

        $clients = McpOAuthClient::where('created_at', '<', now()->subDays(self::CLIENT_DAYS))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mcp_oauth_grants')->whereColumn('mcp_oauth_grants.client_id', 'mcp_oauth_clients.client_id'))
            ->delete();

        $activity = McpToolCall::where('created_at', '<', now()->subDays(self::ACTIVITY_DAYS))->delete();

        $this->info("Deleted {$codes} authorization code(s), {$clients} unused app registration(s) and {$activity} activity row(s).");
        return self::SUCCESS;
    }
}
