<?php

namespace App\Mcp;

use App\Models\McpToolCall;

/** Writes the MCP activity log. Kinds: tool_call, connected, revoked, settings_changed. */
class McpActivity
{
    public static function record(string $kind, array $attrs): void
    {
        if (isset($attrs['arguments']) && is_array($attrs['arguments'])) { $attrs['arguments'] = self::redact($attrs['arguments']); }
        McpToolCall::create(['kind' => $kind] + $attrs);
    }

    /** Values under keys that look like secrets become "***", at any depth. */
    public static function redact(array $args): array
    {
        foreach ($args as $k => $v) {
            if (is_string($k) && preg_match('/token|secret|password|key/i', $k)) { $args[$k] = '***'; }
            elseif (is_array($v)) { $args[$k] = self::redact($v); }
        }
        return $args;
    }
}
