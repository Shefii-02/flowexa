<?php

namespace App\Modules\Lead\Mcp\Tools;

use App\Models\User;
use App\Modules\Lead\DTOs\AssignLeadDTO;
use App\Modules\Lead\Services\LeadService;
use App\Support\AccessGate;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class AssignLead extends LeadTool
{
    protected string $name = 'assign_lead';

    protected string $description = 'Assign a lead to a staff member. Company-wide action: only owners, admins and people who can see every lead may do it.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['leads.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'id'      => $schema->integer()->description('The lead id.')->required(),
            'user_id' => $schema->integer()->description('The staff member (user id) to give the lead to.')->required(),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        // the portal route also sits behind the company.wide middleware
        if ($deny = AccessGate::companyWide($user)) { return Response::error($deny['message']); }

        $data = $request->validate([
            'id'      => ['required', 'integer'],
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('company_id', (int) $user->company_id)],
        ]);

        return $this->translating(function () use ($data, $user) {
            $lead = app(LeadService::class)->assign((int) $data['id'], (int) $user->company_id, new AssignLeadDTO((int) $data['user_id']));

            return $this->shape($lead);
        });
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['id']) ? "lead {$result['id']} assigned" : null;
    }
}
