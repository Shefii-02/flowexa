<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Portal: GET meta-ads/insights/campaign/{id} (meta_ads.view). */
#[IsReadOnly]
#[IsDestructive(false)]
class GetCampaignInsights extends MetaAdsTool
{
    protected string $name = 'get_campaign_insights';

    protected string $description = 'Stored daily insights for a campaign over a date range (defaults to last 30 days).';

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

        return $c->insights()
            ->whereBetween('date', [$a['from'] ?? now()->subDays(30)->toDateString(), $a['to'] ?? now()->toDateString()])
            ->orderBy('date')
            ->get(['date', 'impressions', 'reach', 'clicks', 'link_clicks', 'spend', 'leads', 'cost_per_lead', 'ctr', 'cpm'])
            ->toArray();
    }
}
