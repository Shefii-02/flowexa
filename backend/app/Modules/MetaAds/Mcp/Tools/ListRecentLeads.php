<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Models\MetaLead;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Portal: GET meta-ads/leads (meta_ads.view). */
#[IsReadOnly]
#[IsDestructive(false)]
class ListRecentLeads extends MetaAdsTool
{
    protected string $name = 'list_recent_leads';

    protected string $description = 'The most recent lead-ad leads and their CRM processing status.';

    public function schema(JsonSchema $schema): array
    {
        return ['limit' => $schema->number()->description('default 20, max 100')];
    }

    protected function run(Request $request, User $user): array
    {
        return MetaLead::where('company_id', (int) $user->company_id)
            ->with(['campaign:id,name'])
            ->latest()->limit(min((int) ($request->get('limit') ?? 20), 100))
            ->get(['id', 'full_name', 'phone', 'email', 'process_status', 'meta_campaign_id', 'meta_created_time'])
            ->toArray();
    }
}
