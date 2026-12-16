<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Portal: GET meta-ads/accounts (meta_ads.view). */
#[IsReadOnly]
#[IsDestructive(false)]
class ListAdAccounts extends MetaAdsTool
{
    protected string $name = 'list_ad_accounts';

    protected string $description = 'List the Meta ad accounts connected to this company.';

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, User $user): array
    {
        return $this->accounts($user)->get(['id', 'ad_account_id', 'ad_account_name', 'currency', 'is_default', 'account_status'])->toArray();
    }
}
