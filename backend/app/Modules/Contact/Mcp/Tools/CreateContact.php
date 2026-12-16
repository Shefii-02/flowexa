<?php

namespace App\Modules\Contact\Mcp\Tools;

use App\Models\User;
use App\Modules\Contact\DTOs\CreateContactDTO;
use App\Modules\Contact\Services\ContactService;
use App\Rules\PhoneNumber;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class CreateContact extends ContactTool
{
    protected string $name = 'create_contact';

    protected string $description = 'Add a contact to the CRM. Fails if a contact with the same phone number already exists.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['contacts.manage'];

    protected ?string $planLimit = 'contacts';

    public function schema(JsonSchema $schema): array
    {
        return [
            'phone' => $schema->string()->description('Phone number with country code, e.g. 919876543210.')->required(),
            'name'  => $schema->string()->description('The contact\'s name.'),
            'email' => $schema->string()->description('Email address.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20', new PhoneNumber],
            'name'  => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:150'],
        ]);

        return $this->translating(function () use ($data, $user) {
            $contact = app(ContactService::class)->create((int) $user->company_id, CreateContactDTO::fromRequest($data), (int) $user->id);

            return $this->shape($contact);
        });
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['id']) ? "created contact {$result['id']}" : null;
    }
}
