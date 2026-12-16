<?php

namespace Tests\Feature\Mcp;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The connector migration itself (the other MCP tests build their tables by hand). */
class McpMigrationTest extends TestCase
{
    public function test_grants_are_unique_per_user_and_client(): void
    {
        Schema::create('companies', fn (Blueprint $t) => $t->id());
        Schema::create('users', fn (Blueprint $t) => $t->id());
        (require database_path('migrations/2027_01_03_000001_create_mcp_connector_tables.php'))->up();

        $unique = collect(Schema::getIndexes('mcp_oauth_grants'))->first(fn ($i) => $i['unique'] && $i['columns'] === ['user_id', 'client_id']);
        $this->assertNotNull($unique, 'mcp_oauth_grants needs a unique (user_id, client_id) index');

        // Refresh-reuse detection looks grants up by prev_refresh_hash under a row lock: it must be an indexed column, not JSON.
        $this->assertTrue(Schema::hasColumns('mcp_oauth_grants', ['prev_refresh_hash', 'rotated_at']));
        $this->assertFalse(Schema::hasColumn('mcp_oauth_grants', 'meta'));
        $prev = collect(Schema::getIndexes('mcp_oauth_grants'))->first(fn ($i) => $i['columns'] === ['prev_refresh_hash']);
        $this->assertNotNull($prev, 'prev_refresh_hash must be indexed');
    }
}
