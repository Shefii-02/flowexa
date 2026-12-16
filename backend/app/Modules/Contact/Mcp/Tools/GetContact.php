<?php

namespace App\Modules\Contact\Mcp\Tools;

use App\Models\User;
use App\Modules\Contact\Services\ContactService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsDestructive(false)]
class GetContact extends ContactTool
{
    protected string $name = 'get_contact';

    protected string $description = 'Get one CRM contact with its labels, custom fields and leads.';

    protected array $permissions = ['contacts.view'];

    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The contact id.')->required()];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $id = (int) $request->validate(['id' => ['required', 'integer']])['id'];

        return $this->translating(function () use ($id, $user) {
            $c = app(ContactService::class)->show($id, (int) $user->company_id);

            return $this->shape($c) + [
                'labels'        => $c->labels->pluck('name')->values()->all(),
                'custom_fields' => $c->custom_fields,
                'assigned_to'   => $c->currentAssignment?->staff ? ['id' => $c->currentAssignment->staff->id, 'name' => $c->currentAssignment->staff->name] : null,
                'leads'         => $c->leads->map(fn ($l) => ['id' => $l->id, 'stage' => $l->stage, 'url' => $this->portalUrl("/crm/leads/{$l->id}")])->values()->all(),
            ];
        });
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['id']) ? "contact {$result['id']}" : null;
    }
}
