<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Mcp\TeamzoTool;
use App\Models\MetaAdAccount;
use App\Models\MetaCampaign;
use App\Models\User;
use App\Modules\MetaAds\Exceptions\MetaAdsException;
use App\Modules\MetaAds\Services\MetaAdsService;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Throwable;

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

    /** True when the call came in on the legacy POST /meta-ads/mcp endpoint (McpToolRegistry flags it), which returns plain lists. */
    protected function isLegacy(): bool
    {
        return (bool) request()->attributes->get('mcp_legacy');
    }

    /**
     * A list result. On /mcp: {items, next_cursor, total} paged by `cursor` + `limit` (20 default, 50 max). On the legacy endpoint: a plain
     * list of at most 50 rows (`limit` honoured up to 50), as before. The query must have a stable order.
     */
    protected function listing(Builder $q, Request $request, array $columns): array
    {
        if ($this->isLegacy()) {
            $limit = is_numeric($request->get('limit')) ? max(1, min(50, (int) $request->get('limit'))) : 50;
            return $q->limit($limit)->get($columns)->toArray();
        }
        ['page' => $page, 'per_page' => $per] = $this->page($request);

        return $this->paginated($q->paginate($per, $columns, 'page', $page), fn ($m) => $m->toArray());
    }

    /** MetaAdsService / MetaCampaignPlanner failures (incl. Meta's own refusal text) and their argument checks reach the user verbatim. */
    protected function userFacingError(Throwable $e): ?string
    {
        if (($e instanceof MetaAdsException || $e instanceof \InvalidArgumentException) && trim($e->getMessage()) !== '') {
            return $e->getMessage();
        }
        return null;
    }

    protected function summarize(array $result): ?string
    {
        if (isset($result['items']) && is_array($result['items'])) { return count($result['items']) . ' items'; }
        return array_is_list($result) ? count($result) . ' items' : null;
    }
}
