<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Models\User;
use App\Modules\MetaAds\Services\MetaCampaignPlanner;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/** Portal: POST meta-ads/ai/plan (meta_ads.manage). Drafts only; nothing is created. */
#[IsDestructive(false)]
class PlanCampaignWithAi extends MetaAdsTool
{
    protected string $name = 'plan_campaign_with_ai';

    protected string $description = 'Draft a full campaign (objective, budget, audience, ad copy) from a plain-language brief. Returns an editable draft — it does NOT create anything.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['meta_ads.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'account_id' => $schema->number()->description('id from list_ad_accounts')->required(),
            'goal' => $schema->string()->description('what the campaign should achieve')->required(),
            'business_name' => $schema->string()->description(''),
            'business_description' => $schema->string()->description(''),
            'audience_description' => $schema->string()->description('who to target, free text'),
            'locations' => $schema->string()->description('cities / regions'),
            'daily_budget' => $schema->number()->description('optional'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $request->validate(['account_id' => ['required', 'numeric'], 'goal' => ['required', 'string']]);
        $account = $this->account($user, (int) $request->get('account_id'));

        return app(MetaCampaignPlanner::class)->plan($user->company, $account, $request->all());
    }
}
