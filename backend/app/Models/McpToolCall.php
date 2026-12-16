<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The MCP activity log. Write rows through App\Mcp\McpActivity::record so secrets are redacted. */
class McpToolCall extends Model
{
    public const UPDATED_AT = null;
    protected $table = 'mcp_tool_calls';
    protected $fillable = [
        'kind', 'grant_id', 'user_id', 'company_id', 'client_name', 'module', 'tool', 'arguments',
        'result_summary', 'ok', 'error', 'duration_ms',
    ];
    protected $casts = ['arguments' => 'array', 'ok' => 'boolean'];
}
