<?php

namespace App\Modules\Campaign\Mcp\Tools;

use App\Models\User;
use App\Modules\Campaign\Exceptions\CampaignException;
use App\Modules\Campaign\Services\CampaignService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Portal: GET campaigns/{campaign}/stats (permission campaigns.view). */
#[IsReadOnly]
#[IsDestructive(false)]
class GetCampaignStats extends CampaignTool
{
    protected string $name = 'get_campaign_stats';

    protected string $description = 'Delivery results of one campaign: how many were sent, delivered, read, failed and pending, the rates, replies and the leads it brought in.';

    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The campaign id (from list_campaigns).')->required()];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['id' => ['required', 'integer']]);
        $service = app(CampaignService::class);
        $companyId = (int) $user->company_id;

        try {
            // show() applies the company and the caller's allowed sending numbers; stats() then reads the live contact rows
            $campaign = $service->show((int) $data['id'], $companyId, $user->allowedAccountIds('phone_number'));
            $s = $service->stats($campaign->id, $companyId);
        } catch (CampaignException) {
            throw new ModelNotFoundException();
        }

        return [
            'id'             => $campaign->id,
            'name'           => $campaign->name,
            'status'         => $campaign->status,
            'template_name'  => $s['template_name'],
            'sender'         => $s['sender'],
            'total_contacts' => (int) $s['total_contacts'],
            'sent'           => $s['sent'],
            'delivered'      => $s['delivered'],
            'read'           => $s['read'],
            'failed'         => $s['failed'],
            'pending'        => $s['pending'],
            'resendable_failed' => $s['resendable_failed'],
            'delivery_rate'  => $s['delivery_rate'],
            'read_rate'      => $s['read_rate'],
            'fail_rate'      => $s['fail_rate'],
            'responded'      => $s['responded'],
            'responses'      => $s['responses'],
            'response_rate'  => $s['response_rate'],
            'leads_received' => (int) $s['leads_received'],
            'leads_by_stage' => $s['leads_by_stage'],
            'by_status'      => $s['by_status'],
            'starts_at'      => $s['starts_at'],
            'ends_at'        => $s['ends_at'],
            'url'            => $this->portalUrl("/campaigns/{$campaign->id}"),
        ];
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['id']) ? "campaign {$result['id']} stats" : null;
    }
}
