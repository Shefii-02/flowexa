<?php

namespace App\Modules\Lead\Mcp\Tools;

use App\Models\User;
use App\Modules\Lead\DTOs\UpdateLeadDTO;
use App\Modules\Lead\Services\LeadService;
use App\Modules\Lead\Services\LeadStageService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class UpdateLeadStage extends LeadTool
{
    protected string $name = 'update_lead_stage';

    protected string $description = 'Move a lead you can see to another stage. Closing a lead as lost, or reopening a closed lead, needs a reason.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['leads.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'id'     => $schema->integer()->description('The lead id.')->required(),
            'stage'  => $schema->string()->description('The new stage key, e.g. contacted, follow_up, enrolled, lost.')->required(),
            'reason' => $schema->string()->description('Why (up to 500 characters). Required when closing as lost or reopening a closed lead.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate([
            'id'     => ['required', 'integer'],
            'stage'  => ['required', Rule::in(LeadStageService::keys((int) $user->company_id))],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->translating(function () use ($data, $user) {
            $lead = app(LeadService::class)->update(
                (int) $data['id'], (int) $user->company_id, (int) $user->id, $this->viewAll($user),
                UpdateLeadDTO::fromRequest(['stage' => $data['stage'], 'reason' => $data['reason'] ?? null]),
            );

            return $this->shape($lead);
        });
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['id']) ? "lead {$result['id']} moved to {$result['stage']}" : null;
    }
}
