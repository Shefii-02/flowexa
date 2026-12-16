<?php

namespace App\Modules\Campaign\Mcp\Tools;

use App\Models\User;
use App\Modules\Campaign\DTOs\CampaignFilterDTO;
use App\Modules\Campaign\Http\Resources\CampaignResource;
use App\Modules\Campaign\Services\CampaignService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Portal: GET campaigns (permission campaigns.view), limited to the sending numbers the caller may use. */
#[IsReadOnly]
#[IsDestructive(false)]
class ListCampaigns extends CampaignTool
{
    protected string $name = 'list_campaigns';

    protected string $description = 'List the company\'s WhatsApp broadcast campaigns, newest first, with live sent / delivered / read / failed counts. Optionally filter by status.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->description('draft, scheduled, running, paused, completed or failed.'),
            ...$this->pageSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['draft', 'scheduled', 'running', 'paused', 'completed', 'failed', 'cancelled'])]]);
        ['page' => $page, 'per_page' => $per] = $this->page($request);

        $p = app(CampaignService::class)->list(
            (int) $user->company_id,
            new CampaignFilterDTO(status: $data['status'] ?? null, perPage: $per, page: $page),
            $user->allowedAccountIds('phone_number'),
        );

        return $this->paginated($p, function ($c) {
            $r = (new CampaignResource($c))->resolve();
            return [
                'id'           => $r['id'],
                'name'         => $r['name'],
                'status'       => $r['status'],
                'template'     => $r['template'] ?? null,
                'sender'       => $r['wa_phone_number'] ?? null,
                'created_by'   => isset($r['creator']) ? $r['creator']['name'] : null,
                'scheduled_at' => $r['scheduled_at'],
                'launched_at'  => $r['launched_at'],
                'completed_at' => $r['completed_at'],
                'created_at'   => $r['created_at'],
                'stats'        => collect($r['stats'])->only(['total_contacts', 'sent', 'delivered', 'read', 'failed', 'pending', 'delivery_rate', 'read_rate'])->all(),
                'url'          => $this->portalUrl("/campaigns/{$r['id']}"),
            ];
        });
    }
}
