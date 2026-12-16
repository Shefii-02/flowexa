<?php

namespace App\Modules\Contact\Mcp\Tools;

use App\Models\User;
use App\Modules\Contact\DTOs\ContactFilterDTO;
use App\Modules\Contact\Services\ContactService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsDestructive(false)]
class SearchContacts extends ContactTool
{
    protected string $name = 'search_contacts';

    protected string $description = 'Search the CRM contacts you can see by name, phone or email, newest first. Staff who only see their own leads get the contacts of their leads and ones they added.';

    protected array $permissions = ['contacts.view'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'query'    => $schema->string()->description('Part of a name, phone number or email.'),
            'label_id' => $schema->integer()->description('Only contacts with this label.'),
            ...$this->pageSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'query'    => ['nullable', 'string', 'max:100'],
            'label_id' => ['nullable', 'integer'],
        ]);
        ['page' => $page, 'per_page' => $per] = $this->page($request);

        $paginator = app(ContactService::class)->list((int) $user->company_id, ContactFilterDTO::fromRequest([
            'search'   => $data['query'] ?? null,
            'label_id' => $data['label_id'] ?? null,
            'per_page' => $per,
            'page'     => $page,
        ]));

        return $this->paginated($paginator, fn ($c) => $this->shape($c));
    }
}
