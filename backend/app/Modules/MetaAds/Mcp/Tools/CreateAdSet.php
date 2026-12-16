<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/** Portal: POST meta-ads/campaigns/{cid}/adsets (meta_ads.manage). */
#[IsDestructive(false)]
class CreateAdSet extends MetaAdsTool
{
    protected string $name = 'create_ad_set';

    protected string $description = 'Create an ad set under a campaign. Provide either audience_set_id (reuse a saved audience) or nothing to fail — this tool does not build targeting from scratch.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['meta_ads.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'campaign_id'     => $schema->number()->description('local campaign id')->required(),
            'name'            => $schema->string()->description('ad set name')->required(),
            'daily_budget'    => $schema->number()->description('daily budget in account currency')->required(),
            'audience_set_id' => $schema->number()->description('id from list_audience_sets')->required(),
            'optimization_goal' => $schema->string()->description('e.g. LEAD_GENERATION, LINK_CLICKS, REACH'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $a = $request->validate([
            'campaign_id' => ['required', 'numeric'], 'name' => ['required', 'string', 'max:150'], 'daily_budget' => ['required', 'numeric'],
            'audience_set_id' => ['required', 'numeric'], 'optimization_goal' => ['nullable', 'string'],
        ]);
        $c = $this->campaign($user, (int) $a['campaign_id']);
        $set = $this->ads()->createAdSet($c, [
            'name' => $a['name'],
            'optimization_goal' => strtoupper($a['optimization_goal'] ?? 'LEAD_GENERATION'),
            'billing_event' => 'IMPRESSIONS',
            'daily_budget' => (float) $a['daily_budget'],
            'audience_set_id' => (int) $a['audience_set_id'],
        ]);

        return $set->only(['id', 'name', 'status', 'meta_adset_id', 'daily_budget']);
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['id']) ? "ad set {$result['id']} created" : null;
    }
}
