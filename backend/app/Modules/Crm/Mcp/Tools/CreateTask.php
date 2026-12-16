<?php

namespace App\Modules\Crm\Mcp\Tools;

use App\Models\CrmTask;
use App\Models\User;
use App\Modules\Crm\Services\TaskService;
use App\Modules\Lead\Services\LeadPriorityService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/** Portal: POST tasks (permission tasks.manage / contacts.view / leads.view, module tasks, plan cap on open to-dos per person). */
#[IsDestructive(false)]
class CreateTask extends TaskTool
{
    protected string $name = 'create_task';

    protected string $description = 'Create a task, to-do or follow-up. It is assigned to you unless you name a colleague of the same company.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['tasks.manage', 'contacts.view', 'leads.view'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'title'       => $schema->string()->description('What needs doing (up to 200 characters).')->required(),
            'description' => $schema->string()->description('More detail.'),
            'type'        => $schema->string()->description('todo (default), call, email, whatsapp, meeting or followup.'),
            'priority'    => $schema->string()->description('low, medium or high (or one of the company\'s own priorities).'),
            'due_at'      => $schema->string()->description('When it is due (ISO 8601). Required for a follow-up on a lead.'),
            'assigned_to' => $schema->integer()->description('User id of the assignee. Defaults to you.'),
            'lead_id'     => $schema->integer()->description('Link the task to this lead.'),
            'contact_id'  => $schema->integer()->description('Link the task to this contact.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $cid = (int) $user->company_id;
        $data = $request->validate([
            'title'       => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'type'        => ['nullable', Rule::in(CrmTask::TYPES)],
            'priority'    => ['nullable', 'string', 'max:10', Rule::in(array_unique(array_merge(['low', 'medium', 'high'], LeadPriorityService::keys($cid))))],
            'due_at'      => [$request->get('type') === 'followup' && $request->get('lead_id') ? 'required' : 'nullable', 'date'],
            'assigned_to' => ['nullable', 'integer', Rule::exists('users', 'id')->where('company_id', $cid)],
            'lead_id'     => ['nullable', 'integer', Rule::exists('leads', 'id')->where('company_id', $cid)],
            'contact_id'  => ['nullable', 'integer', Rule::exists('contacts', 'id')->where('company_id', $cid)],
        ]);
        $data['type'] ??= 'todo';

        try {
            [$task] = app(TaskService::class)->create($user, $data);
        } catch (HttpResponseException $e) {   // the plan's cap on open to-dos per person
            return Response::error((string) ($e->getResponse()->getData(true)['message'] ?? 'Your plan does not allow another task.'));
        }

        return $this->shape($task->fresh()->load('assignee:id,name'));
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['id']) ? "task {$result['id']} created" : null;
    }
}
