<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Portal: GET meta-ads/campaigns (meta_ads.view). Called list_campaigns on the legacy endpoint; on /mcp that name already belongs
 * to the WhatsApp campaigns tool, so this one is list_meta_campaigns (McpToolRegistry maps the old name onto it).
 */
#[IsReadOnly]
#[IsDestructive(false)]
class ListMetaCampaigns extends MetaAdsTool
{
    protected string $name = 'list_meta_campaigns';

    protected string $description = 'List this company\'s Meta (Facebook/Instagram ads) campaigns, newest first. Optional status filter (ACTIVE, PAUSED, ARCHIVED).';

    public function schema(JsonSchema $schema): array
    {
        return ['status' => $schema->string()->description('ACTIVE | PAUSED | ARCHIVED'), ...$this->pageSchema($schema)];
    }

    protected function run(Request $request, User $user): array
    {
        return $this->listing(
            $this->campaigns($user)
                ->when($request->get('status'), fn ($q, $s) => $q->where('status', strtoupper((string) $s)))
                ->latest()->orderByDesc('id'),
            $request,
            ['id', 'name', 'objective', 'status', 'meta_campaign_id', 'created_at'],
        );
    }
}
