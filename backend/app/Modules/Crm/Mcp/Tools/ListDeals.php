<?php

namespace App\Modules\Crm\Mcp\Tools;

use App\Models\CrmDeal;
use App\Models\User;
use App\Support\AccessGate;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Portal: GET crm/deals (permission contacts.view + company.wide, module crm). */
#[IsReadOnly]
#[IsDestructive(false)]
class ListDeals extends DealTool
{
    protected string $name = 'list_deals';

    protected string $description = 'List the company\'s CRM deals (the sales pipeline) by stage, status, owner or title. Managers and admins only.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'status'   => $schema->string()->description('open, won or lost.'),
            'stage'    => $schema->string()->description('new, qualified, proposal, negotiation, won or lost.'),
            'owner_id' => $schema->integer()->description('User id of the deal owner.'),
            'query'    => $schema->string()->description('Part of the deal title.'),
            ...$this->pageSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        if ($deny = AccessGate::companyWide($user)) {
            return Response::error($deny['message']);
        }
        $data = $request->validate([
            'status'   => ['nullable', Rule::in(['open', 'won', 'lost'])],
            'stage'    => ['nullable', Rule::in(CrmDeal::STAGES)],
            'owner_id' => ['nullable', 'integer'],
            'query'    => ['nullable', 'string', 'max:100'],
        ]);
        ['page' => $page, 'per_page' => $per] = $this->page($request);

        $p = CrmDeal::where('company_id', (int) $user->company_id)
            ->with(['contact:id,name,phone', 'owner:id,name'])
            ->when(!empty($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(!empty($data['stage']), fn ($q) => $q->where('stage', $data['stage']))
            ->when(!empty($data['owner_id']), fn ($q) => $q->where('owner_id', (int) $data['owner_id']))
            ->when(!empty($data['query']), fn ($q) => $q->where('title', 'like', '%' . $data['query'] . '%'))
            ->orderBy('sort_order')->orderByDesc('id')
            ->paginate($per, ['*'], 'page', $page);

        return $this->paginated($p, fn (CrmDeal $d) => $this->shape($d));
    }
}
