<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/** Portal: POST meta-ads/campaigns (meta_ads.manage). */
#[IsDestructive(false)]
class CreateCampaign extends MetaAdsTool
{
    protected string $name = 'create_meta_campaign';

    protected string $description = 'Create a Meta campaign (starts PAUSED). Returns the new campaign.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['meta_ads.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'account_id' => $schema->number()->description('id from list_ad_accounts')->required(),
            'name'       => $schema->string()->description('campaign name')->required(),
            'objective'  => $schema->string()->description('LEAD_GENERATION | LINK_CLICKS | CONVERSIONS | REACH | VIDEO_VIEWS | MESSAGES | BRAND_AWARENESS')->required(),
            'special_ad_categories' => $schema->array()->items($schema->string())->description('HOUSING/EMPLOYMENT/CREDIT/ISSUES_ELECTIONS_POLITICS/ONLINE_GAMBLING_AND_GAMING, or omit'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $a = $request->validate([
            'account_id' => ['required', 'numeric'],
            'name'       => ['required', 'string', 'max:150'],
            'objective'  => ['required', 'string'],
            'special_ad_categories' => ['nullable', 'array'],
        ]);
        $account = $this->account($user, (int) $a['account_id']);
        $c = $this->ads()->createCampaign($account, [
            'name' => $a['name'],
            'objective' => strtoupper($a['objective']),
            'special_ad_categories' => $a['special_ad_categories'] ?? [],
        ]);

        return $c->only(['id', 'name', 'objective', 'status', 'meta_campaign_id']);
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['id']) ? "campaign {$result['id']} created" : null;
    }
}
