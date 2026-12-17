<?php

namespace App\Modules\MetaAds\Mcp;

use App\Mcp\TeamzoTool;
use App\Models\McpOAuthGrant;
use App\Modules\MetaAds\Mcp\Tools as T;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * Backs the legacy Meta Ads MCP endpoint (POST /meta-ads/mcp). The tools themselves now live in App\Modules\MetaAds\Mcp\Tools and are
 * served by the Teamzo MCP server at /mcp; this class only adapts them to the old JSON-RPC result shape.
 *
 * Gating on the legacy path: the endpoint authenticates with the portal JWT and has no OAuth grant. Each call therefore builds a
 * transient, in-memory McpOAuthGrant for the signed-in user (scopes teamzo.read + teamzo.write, never saved, no id) and exposes it as the
 * `mcp_grant` request attribute, exactly where the /mcp middleware would. TeamzoTool::handle() then runs every gate as usual (feature
 * switch, scope, plan module, role permission, plan limit), re-reading the user fresh, and logs the call with a null grant_id and client
 * name "Meta Ads MCP (legacy)". Nothing is bypassed; the JWT user simply holds a full-scope grant that is not stored anywhere.
 */
class McpToolRegistry
{
    public const LEGACY_CLIENT = 'Meta Ads MCP (legacy)';

    /** @var array<int, class-string<TeamzoTool>> */
    public const TOOLS = [
        T\ListAdAccounts::class,
        T\ListMetaCampaigns::class,
        T\CreateCampaign::class,
        T\SetCampaignStatus::class,
        T\ListAudienceSets::class,
        T\CreateAdSet::class,
        T\GetCampaignInsights::class,
        T\SyncCampaignInsights::class,
        T\PlanCampaignWithAi::class,
        T\ListLeadForms::class,
        T\ListRecentLeads::class,
    ];

    /**
     * Legacy tool name => name on the Teamzo server (`list_campaigns` is taken there by the WhatsApp campaigns tool; the write tools
     * say "meta" so an AI app can't mistake them for WhatsApp campaigns). The legacy endpoint keeps the old names.
     */
    private const RENAMED = [
        'list_campaigns'      => 'list_meta_campaigns',
        'create_campaign'     => 'create_meta_campaign',
        'set_campaign_status' => 'set_meta_campaign_status',
    ];

    /** @return array<int, array{name:string, description:string, inputSchema:array}> */
    public function list(): array
    {
        $legacy = array_flip(self::RENAMED);

        return array_map(function (TeamzoTool $t) use ($legacy) {
            $a = $t->toArray();
            return ['name' => $legacy[$a['name']] ?? $a['name'], 'description' => $a['description'], 'inputSchema' => $a['inputSchema']];
        }, $this->instances());
    }

    /** @return array{content: array<int, array{type:string, text:string}>, isError?: bool} */
    public function call(string $name, array $args): array
    {
        $name = self::RENAMED[$name] ?? $name;
        $tool = collect($this->instances())->first(fn (TeamzoTool $t) => $t->name() === $name);
        if (!$tool) {
            return $this->err("Unknown tool: {$name}");
        }
        $user = auth()->user();
        if (!$user) {
            return $this->err(TeamzoTool::MSG_NOT_SIGNED_IN);
        }

        // Transient grant: in memory only (never saved, no id), so the log row gets grant_id null.
        $grant = new McpOAuthGrant([
            'user_id' => $user->id, 'company_id' => $user->company_id, 'client_id' => 'meta-ads-legacy',
            'client_name' => self::LEGACY_CLIENT, 'scopes' => ['teamzo.read', 'teamzo.write', 'teamzo.send'],
        ]);
        $attrs = request()->attributes;
        $previous = $attrs->get('mcp_grant');
        $attrs->set('mcp_grant', $grant);
        $attrs->set('mcp_legacy', true);   // list tools answer with plain lists here, not the paged shape
        try {
            $response = $tool->handle(new Request($args));
        } finally {
            $attrs->remove('mcp_legacy');
            $previous === null ? $attrs->remove('mcp_grant') : $attrs->set('mcp_grant', $previous);
        }

        return $this->shape($response);
    }

    /** @return array<int, TeamzoTool> */
    private function instances(): array
    {
        return array_map(fn (string $c) => app($c), self::TOOLS);
    }

    private function shape(Response|ResponseFactory $r): array
    {
        $responses = $r instanceof ResponseFactory ? $r->responses()->all() : [$r];
        $out = ['content' => array_map(fn (Response $x) => ['type' => 'text', 'text' => (string) $x->content()], $responses)];
        if (collect($responses)->contains(fn (Response $x) => $x->isError())) {
            $out['isError'] = true;
        }
        return $out;
    }

    private function err(string $msg): array
    {
        return ['content' => [['type' => 'text', 'text' => $msg]], 'isError' => true];
    }
}
