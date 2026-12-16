<?php

namespace App\Modules\Lead\Mcp\Tools;

use App\Models\User;
use App\Modules\Lead\DTOs\CreateLeadDTO;
use App\Modules\Lead\Services\LeadPriorityService;
use App\Modules\Lead\Services\LeadService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class CreateLead extends LeadTool
{
    protected string $name = 'create_lead';

    protected string $description = 'Create a lead for an existing contact. Fails if the contact already has an open lead. Someone who only sees their own leads becomes the owner of the lead they add.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['leads.manage'];

    protected ?string $planLimit = 'leads';

    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id'  => $schema->integer()->description('The contact the lead is for (find it with search_contacts, or create_contact).')->required(),
            'category'    => $schema->string()->description('Lead category name.'),
            'priority'    => $schema->string()->description('Priority key, e.g. low, medium, high.'),
            'notes'       => $schema->string()->description('A note about the enquiry (up to 1000 characters).'),
            'assigned_to' => $schema->integer()->description('User id of the owner. Leave out to let Teamzo route it.'),
            'listing_id'  => $schema->integer()->description('The catalog item the customer enquired about.'),
            'language'    => $schema->string()->description('The customer\'s language.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $companyId = (int) $user->company_id;
        $data = $request->validate([
            'contact_id'  => ['required', 'integer', Rule::exists('contacts', 'id')->where('company_id', $companyId)->whereNull('deleted_at')],
            'category'    => ['nullable', 'string', 'max:100'],
            'language'    => ['nullable', 'string', 'max:30'],
            'priority'    => ['nullable', Rule::in(LeadPriorityService::keys($companyId))],
            'notes'       => ['nullable', 'string', 'max:1000'],
            'listing_id'  => ['nullable', 'integer', Rule::exists('listings', 'id')->where('company_id', $companyId)],
            'assigned_to' => ['nullable', 'integer', Rule::exists('users', 'id')->where('company_id', $companyId)],
        ]);
        // someone who only sees their own leads must own the lead they add — otherwise it would vanish from their own list
        if (empty($data['assigned_to']) && ! $this->viewAll($user)) { $data['assigned_to'] = $user->id; }

        return $this->translating(function () use ($companyId, $data) {
            $lead = app(LeadService::class)->create($companyId, CreateLeadDTO::fromRequest($data));

            return $this->shape($lead) + ['assign_note' => $lead->getAttribute('assign_note')];
        });
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['id']) ? "created lead {$result['id']}" : null;
    }
}
