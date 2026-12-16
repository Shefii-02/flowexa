<?php

namespace App\Mcp\Methods;

use App\Mcp\TeamzoTool;
use App\Models\McpOAuthGrant;
use App\Models\McpToolSetting;
use Laravel\Mcp\Server\Methods\ListTools;
use Laravel\Mcp\Server\Pagination\CursorPaginator;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * tools/list for TeamzoServer: the package's listing minus the tools this company has switched off (mcp_tool_settings), read fresh on
 * every request. Only the listing is filtered — tools/call still finds a switched-off tool so TeamzoTool can refuse it with its own sentence.
 */
class ListTeamzoTools extends ListTools
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $request->validate([
            'cursor' => ['nullable', 'string'],
            'per_page' => ['nullable', 'integer:strict', 'min:1'],
        ]);

        $grant = request()->attributes->get('mcp_grant');
        $companyId = $grant instanceof McpOAuthGrant ? (int) $grant->company_id : 0;
        McpToolSetting::forgetCache();

        $tools = $context->tools()->filter(
            fn (Tool $tool): bool => ! $tool instanceof TeamzoTool || $tool->enabledFor($companyId)
        );

        $paginator = new CursorPaginator(
            items: $tools,
            perPage: $context->perPage($request->get('per_page')),
            cursor: $request->cursor(),
        );

        return JsonRpcResponse::result($request->id, $paginator->paginate('tools'));
    }
}
