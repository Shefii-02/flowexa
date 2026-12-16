<?php

namespace App\Modules\Lead\Mcp\Tools;

use App\Models\User;
use App\Modules\Lead\DTOs\CreateNoteDTO;
use App\Modules\Lead\Services\LeadService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class AddLeadNote extends LeadTool
{
    protected string $name = 'add_lead_note';

    protected string $description = 'Add a note to the activity of a lead you can see.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['leads.view'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'id'      => $schema->integer()->description('The lead id.')->required(),
            'content' => $schema->string()->description('The note (up to 2000 characters).')->required(),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate([
            'id'      => ['required', 'integer'],
            'content' => ['required', 'string', 'max:2000'],
        ]);

        return $this->translating(function () use ($data, $user) {
            app(LeadService::class)->addNote((int) $data['id'], (int) $user->company_id, (int) $user->id, $this->viewAll($user), new CreateNoteDTO($data['content']));

            return ['lead_id' => (int) $data['id'], 'added' => true, 'url' => $this->portalUrl("/crm/leads/{$data['id']}")];
        });
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['lead_id']) ? "note added to lead {$result['lead_id']}" : null;
    }
}
