<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Mcp\TeamzoTool;
use App\Models\MetaAdAccount;
use App\Models\MetaCampaign;
use App\Models\User;
use App\Modules\MetaAds\Services\MetaAdsService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shared by the Meta Ads tools: module `meta_ads`, the portal's permissions (meta-ads routes: meta_ads.view to read, meta_ads.manage
 * to change) and the portal's per-staff ad-account visibility (User::allowedAccountIds('meta_ads_account'); null = every account).
 * Read tools keep the view permission; the write tools override $permissions and $scope.
 */
abstract class MetaAdsTool extends TeamzoTool
{
    protected ?string $module = 'meta_ads';

    protected array $permissions = ['meta_ads.view'];

    protected function ads(): MetaAdsService
    {
        return app(MetaAdsService::class);
    }

    /** The company's ad accounts this user may see. */
    protected function accounts(User $user): Builder
    {
        $allowed = $user->allowedAccountIds('meta_ads_account');

        return MetaAdAccount::where('company_id', (int) $user->company_id)
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed));
    }

    /** The company's campaigns on ad accounts this user may see. */
    protected function campaigns(User $user): Builder
    {
        $allowed = $user->allowedAccountIds('meta_ads_account');

        return MetaCampaign::where('company_id', (int) $user->company_id)
            ->when($allowed !== null, fn ($q) => $q->whereIn('meta_ad_account_id', $allowed));
    }

    protected function account(User $user, int $id): MetaAdAccount
    {
        return $this->accounts($user)->where('id', $id)->firstOrFail();
    }

    protected function campaign(User $user, int $id): MetaCampaign
    {
        return $this->campaigns($user)->where('id', $id)->firstOrFail();
    }

    protected function summarize(array $result): ?string
    {
        return array_is_list($result) ? count($result) . ' items' : null;
    }
}
