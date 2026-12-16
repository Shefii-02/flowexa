<?php

namespace App\Modules\Crm\Mcp\Tools;

use App\Models\User;
use App\Modules\Crm\Services\TaskService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/** Portal: POST tasks/{id}/toggle (permission tasks.manage / contacts.view / leads.view, module tasks), limited to tasks the caller can see. */
#[IsDestructive(false)]
class CompleteTask extends TaskTool
{
    protected string $name = 'complete_task';

    protected string $description = 'Mark one of your tasks (or any task, if you are an admin or team lead) as done.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['tasks.manage', 'contacts.view', 'leads.view'];

    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The task id.')->required()];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['id' => ['required', 'integer']]);

        $service = app(TaskService::class);
        $task = $service->complete($service->scopedFor($user)->findOrFail((int) $data['id']));

        return $this->shape($task->fresh()->load('assignee:id,name'));
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['id']) ? "task {$result['id']} " . $result['status'] : null;
    }
}
