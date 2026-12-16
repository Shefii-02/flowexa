<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Models\MetaLeadForm;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Portal: GET meta-ads/lead-forms (meta_ads.view). */
#[IsReadOnly]
#[IsDestructive(false)]
class ListLeadForms extends MetaAdsTool
{
    protected string $name = 'list_lead_forms';

    protected string $description = 'List Meta Instant (lead) Forms known to this company.';

    public function schema(JsonSchema $schema): array
    {
        return [...$this->pageSchema($schema)];
    }

    protected function run(Request $request, User $user): array
    {
        return $this->listing(
            MetaLeadForm::where('company_id', (int) $user->company_id)->orderBy('id'),
            $request,
            ['id', 'meta_form_id', 'name', 'status', 'leads_count'],
        );
    }
}
