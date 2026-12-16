<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Models\MetaAudienceSet;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Portal: GET meta-ads/audience-sets (meta_ads.view; company-wide, like the portal). */
#[IsReadOnly]
#[IsDestructive(false)]
class ListAudienceSets extends MetaAdsTool
{
    protected string $name = 'list_audience_sets';

    protected string $description = 'List the company\'s saved, reusable audience sets.';

    public function schema(JsonSchema $schema): array
    {
        return [...$this->pageSchema($schema)];
    }

    protected function run(Request $request, User $user): array
    {
        return $this->listing(
            MetaAudienceSet::where('company_id', (int) $user->company_id)->orderByDesc('use_count')->orderBy('id'),
            $request,
            ['id', 'name', 'age_min', 'age_max', 'genders', 'use_count', 'reach_min', 'reach_max'],
        );
    }
}
