<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/** Portal: POST meta-ads/insights/sync/{campaignId} (meta_ads.manage). */
#[IsDestructive(false)]
class SyncCampaignInsights extends MetaAdsTool
{
    protected string $name = 'sync_campaign_insights';

    protected string $description = 'Pull fresh insights for a campaign from Meta (last 7 days by default).';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['meta_ads.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'campaign_id' => $schema->number()->description('local campaign id')->required(),
            'from'        => $schema->string()->description('YYYY-MM-DD'),
            'to'          => $schema->string()->description('YYYY-MM-DD'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $a = $request->validate(['campaign_id' => ['required', 'numeric'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $c = $this->campaign($user, (int) $a['campaign_id']);
        $this->ads()->syncInsights($c, $a['from'] ?? now()->subDays(7)->toDateString(), $a['to'] ?? now()->toDateString());

        return ['synced' => true, 'campaign_id' => $c->id];
    }
}
