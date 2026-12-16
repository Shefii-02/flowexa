<?php

namespace App\Modules\Crm\Mcp\Tools;

use App\Models\CrmDeal;
use App\Models\User;
use App\Modules\Crm\Services\DealService;
use App\Support\AccessGate;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/** Portal: PATCH crm/deals/{id}/stage (permission contacts.view + company.wide, module crm). */
#[IsDestructive(false)]
class MoveDealStage extends DealTool
{
    protected string $name = 'move_deal_stage';

    protected string $description = 'Move a CRM deal to another pipeline stage. Moving to lost needs a reason. Managers and admins only.';

    protected string $scope = 'teamzo.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id'          => $schema->integer()->description('The deal id.')->required(),
            'stage'       => $schema->string()->description('new, qualified, proposal, negotiation, won or lost.')->required(),
            'lost_reason' => $schema->string()->description('Why the deal was lost (required when stage is lost).'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        if ($deny = AccessGate::companyWide($user)) {
            return Response::error($deny['message']);
        }
        $data = $request->validate([
            'id'          => ['required', 'integer'],
            'stage'       => ['required', Rule::in(CrmDeal::STAGES)],
            'lost_reason' => ['nullable', 'string', 'max:200'],
        ]);

        $deal = CrmDeal::where('company_id', (int) $user->company_id)->findOrFail((int) $data['id']);
        $deal = app(DealService::class)->moveStage($deal, $data['stage'], $data['lost_reason'] ?? null);

        return $this->shape($deal->load('contact:id,name,phone', 'owner:id,name'));
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['id']) ? "deal {$result['id']} moved to {$result['stage']}" : null;
    }
}
