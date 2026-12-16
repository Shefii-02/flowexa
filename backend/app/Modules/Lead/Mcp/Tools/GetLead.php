<?php

namespace App\Modules\Lead\Mcp\Tools;

use App\Models\User;
use App\Modules\Lead\Services\LeadService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsDestructive(false)]
class GetLead extends LeadTool
{
    protected string $name = 'get_lead';

    protected string $description = 'Get one lead you can see, with its details and recent activity (notes, stage changes, assignments).';

    protected array $permissions = ['leads.view'];

    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The lead id.')->required()];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $id = (int) $request->validate(['id' => ['required', 'integer']])['id'];

        return $this->translating(function () use ($id, $user) {
            $l = app(LeadService::class)->show($id, (int) $user->company_id, (int) $user->id, $this->viewAll($user));

            return $this->shape($l) + [
                'email'          => $l->contact?->email,
                'category'       => $l->category,
                'language'       => $l->language,
                'notes'          => $l->notes,
                'followed_up_at' => $l->followed_up_at?->toIso8601String(),
                'close_reason'   => $l->close_reason,
                'recent_activity' => $l->events->take(15)->map(fn ($e) => [
                    'event' => $e->event,
                    'by'    => $e->user?->name,
                    'at'    => $e->created_at?->toIso8601String(),
                    'note'  => $e->event === 'note_added' ? ($e->payload['content'] ?? null) : null,
                ])->values()->all(),
            ];
        });
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['id']) ? "lead {$result['id']}" : null;
    }
}
