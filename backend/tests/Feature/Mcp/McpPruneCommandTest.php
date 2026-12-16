<?php

namespace Tests\Feature\Mcp;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** php artisan mcp:prune — codes > 1 day, never-connected app registrations > 30 days, activity > 180 days. */
class McpPruneCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('companies', fn (Blueprint $t) => $t->id());
        Schema::create('users', fn (Blueprint $t) => $t->id());
        (require database_path('migrations/2027_01_03_000001_create_mcp_connector_tables.php'))->up();
    }

    private function code(string $hash, $createdAt): void
    {
        DB::table('mcp_oauth_codes')->insert([
            'code_hash' => $hash, 'client_id' => 'c', 'user_id' => 1, 'company_id' => 1, 'redirect_uri' => 'https://claude.ai/cb',
            'code_challenge' => str_repeat('a', 43), 'scopes' => '[]', 'expires_at' => $createdAt, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
    }

    private function client(string $id, $createdAt): void
    {
        DB::table('mcp_oauth_clients')->insert(['client_id' => $id, 'name' => $id, 'redirect_uris' => '[]', 'created_at' => $createdAt, 'updated_at' => $createdAt]);
    }

    private function activity($createdAt): void
    {
        DB::table('mcp_tool_calls')->insert(['kind' => 'tool_call', 'tool' => 'whoami', 'created_at' => $createdAt]);
    }

    public function test_prunes_only_what_is_past_its_retention(): void
    {
        $this->code(str_repeat('1', 64), now()->subDays(2));
        $this->code(str_repeat('2', 64), now()->subHours(2));

        $this->client('old-unused', now()->subDays(31));
        $this->client('old-connected', now()->subDays(90));
        $this->client('old-revoked', now()->subDays(90));
        $this->client('new-unused', now()->subDays(5));
        foreach (['old-connected' => null, 'old-revoked' => now()] as $cid => $revoked) {
            DB::table('mcp_oauth_grants')->insert([
                'user_id' => 1, 'company_id' => 1, 'client_id' => $cid, 'client_name' => $cid, 'scopes' => '[]',
                'revoked_at' => $revoked, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->activity(now()->subDays(181));
        $this->activity(now()->subDays(179));

        $this->artisan('mcp:prune')->assertSuccessful();

        $this->assertSame([str_repeat('2', 64)], DB::table('mcp_oauth_codes')->pluck('code_hash')->all());
        $this->assertEqualsCanonicalizing(['old-connected', 'old-revoked', 'new-unused'], DB::table('mcp_oauth_clients')->pluck('client_id')->all());
        $this->assertSame(1, DB::table('mcp_tool_calls')->count());
        $this->assertSame(2, DB::table('mcp_oauth_grants')->count(), 'grants are never pruned');
    }

    public function test_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'mcp:prune'));
        $this->assertNotNull($event, 'mcp:prune is not scheduled');
        $this->assertSame('45 3 * * *', $event->expression);
    }
}
