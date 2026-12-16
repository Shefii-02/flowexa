<?php

namespace App\Modules\Crm\Mcp\Tools;

use App\Models\User;
use App\Modules\Crm\Services\TaskService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Portal: GET tasks (permission tasks.view / contacts.view / leads.view, module tasks). Admins, owners and team leads see every task; others their own. */
#[IsReadOnly]
#[IsDestructive(false)]
class ListTasks extends TaskTool
{
    protected string $name = 'list_tasks';

    protected string $description = 'List tasks, to-dos and follow-ups you can see (your own, or everyone\'s if you are an admin or team lead), open ones first by due date.';

    protected array $permissions = ['tasks.view', 'contacts.view', 'leads.view'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'status'      => $schema->string()->description('open, done or cancelled.'),
            'mine'        => $schema->boolean()->description('Only tasks assigned to you.'),
            'assigned_to' => $schema->integer()->description('User id of the assignee.'),
            'lead_id'     => $schema->integer()->description('Only tasks of this lead.'),
            ...$this->pageSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'status'      => ['nullable', Rule::in(['open', 'done', 'cancelled'])],
            'mine'        => ['nullable', 'boolean'],
            'assigned_to' => ['nullable', 'integer'],
            'lead_id'     => ['nullable', 'integer'],
        ]);
        ['page' => $page, 'per_page' => $per] = $this->page($request);

        $p = app(TaskService::class)->scopedFor($user)
            ->with(['assignee:id,name'])
            ->when(!empty($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(!empty($data['mine']), fn ($q) => $q->where('assigned_to', $user->id))
            ->when(!empty($data['assigned_to']), fn ($q) => $q->where('assigned_to', (int) $data['assigned_to']))
            ->when(!empty($data['lead_id']), fn ($q) => $q->where('lead_id', (int) $data['lead_id']))
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
            ->orderByRaw('due_at IS NULL, due_at ASC')
            ->orderByDesc('id')
            ->paginate($per, ['*'], 'page', $page);

        return $this->paginated($p, fn ($t) => $this->shape($t));
    }
}
