<?php

namespace Tests\Unit;

use App\Mcp\McpActivity;
use App\Models\McpOAuthGrant;
use App\Models\McpToolCall;
use App\Models\McpToolSetting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class McpConnectorModelsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('mcp_tool_settings', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('tool', 80); $t->boolean('enabled')->default(true);
            $t->unsignedBigInteger('updated_by')->nullable(); $t->timestamps(); $t->unique(['company_id', 'tool']);
        });
        Schema::create('mcp_tool_calls', function (Blueprint $t) {
            $t->id(); $t->string('kind', 20); $t->unsignedBigInteger('grant_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable(); $t->string('client_name')->nullable(); $t->string('module', 40)->nullable();
            $t->string('tool', 80)->nullable(); $t->json('arguments')->nullable(); $t->string('result_summary', 500)->nullable();
            $t->boolean('ok')->default(true); $t->string('error', 500)->nullable(); $t->unsignedInteger('duration_ms')->nullable(); $t->timestamp('created_at')->nullable();
        });
        McpToolSetting::forgetCache();
    }

    public function test_missing_setting_row_means_enabled_and_off_row_disables(): void
    {
        $this->assertTrue(McpToolSetting::isEnabled(1, 'search_leads'));
        McpToolSetting::create(['company_id' => 1, 'tool' => 'search_leads', 'enabled' => false]);
        McpToolSetting::forgetCache();
        $this->assertFalse(McpToolSetting::isEnabled(1, 'search_leads'));
        $this->assertTrue(McpToolSetting::isEnabled(2, 'search_leads'));
        $this->assertTrue(McpToolSetting::isEnabled(1, 'get_lead'));
    }

    public function test_record_redacts_secret_arguments_recursively(): void
    {
        McpActivity::record('tool_call', [
            'company_id' => 1, 'tool' => 'x',
            'arguments' => ['name' => 'Ann', 'api_key' => 'abc', 'nested' => ['Password' => 'p', 'list' => [['access_token' => 't', 'ok' => 1]]]],
        ]);
        $row = McpToolCall::first();
        $this->assertSame('tool_call', $row->kind);
        $this->assertSame(['name' => 'Ann', 'api_key' => '***', 'nested' => ['Password' => '***', 'list' => [['access_token' => '***', 'ok' => 1]]]], $row->arguments);
    }

    public function test_grant_scopes_and_state(): void
    {
        $g = new McpOAuthGrant(['scopes' => ['teamzo.write']]);
        $this->assertTrue($g->hasScope('teamzo.write'));
        $this->assertTrue($g->hasScope('teamzo.read'));
        $this->assertFalse($g->hasScope('teamzo.send'));
        $this->assertTrue($g->isActive());
        $g->revoked_at = now();
        $this->assertFalse($g->isActive());
    }
}
