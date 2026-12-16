<?php

namespace App\Modules\Lead\Mcp\Tools;

use App\Models\User;
use App\Modules\Lead\DTOs\LeadFilterDTO;
use App\Modules\Lead\Services\LeadService;
use App\Modules\Lead\Services\LeadStageService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsDestructive(false)]
class SearchLeads extends LeadTool
{
    protected string $name = 'search_leads';

    protected string $description = 'Search the leads you can see by customer name or phone, stage, owner or created date. Staff without access to everyone\'s leads only get their own.';

    protected array $permissions = ['leads.view'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'query'       => $schema->string()->description('Part of the customer name or phone number.'),
            'stage'       => $schema->string()->description('Lead stage key, e.g. new, contacted, follow_up, enrolled, lost.'),
            'assigned_to' => $schema->integer()->description('User id of the lead owner.'),
            'from'        => $schema->string()->description('Created on or after this date (YYYY-MM-DD).'),
            'to'          => $schema->string()->description('Created on or before this date (YYYY-MM-DD).'),
            ...$this->pageSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'query'       => ['nullable', 'string', 'max:100'],
            'stage'       => ['nullable', Rule::in(LeadStageService::keys((int) $user->company_id))],
            'assigned_to' => ['nullable', 'integer'],
            'from'        => ['nullable', 'date'],
            'to'          => ['nullable', 'date'],
        ]);
        ['page' => $page, 'per_page' => $per] = $this->page($request);

        $paginator = app(LeadService::class)->list(
            (int) $user->company_id, (int) $user->id, $this->viewAll($user),
            LeadFilterDTO::fromRequest([
                'search'       => $data['query'] ?? null,
                'stage'        => $data['stage'] ?? null,
                'assigned_to'  => $data['assigned_to'] ?? null,
                'created_from' => $data['from'] ?? null,
                'created_to'   => $data['to'] ?? null,
                'per_page'     => $per,
                'page'         => $page,
            ]),
        );

        return $this->paginated($paginator, fn ($l) => $this->shape($l));
    }
}
