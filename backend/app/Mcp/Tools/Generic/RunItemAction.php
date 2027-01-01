<?php

namespace App\Mcp\Tools\Generic;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive(false)]
#[IsOpenWorld]
class RunItemAction extends GenericTool
{
    protected string $name = 'run_item_action';

    protected string $description = 'Run a named action on a resource, for example launch or pause a campaign, submit a template to Meta, duplicate a survey, toggle an automation, or fetch campaign stats. list_resources shows each resource\'s actions and whether they need an id. Actions that send messages need the Send permission and cost wallet credits. If the answer is needs_input, ask the person for the listed details or to pick one item, then call again.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->description('Resource key from list_resources, e.g. wa_cloud.templates.')->required(),
            'files'    => $schema->object()->description('Files to upload, as {"file": "https://…"} (a public https link) or {"file": "upload:<token>"} (a file you uploaded with request_file_upload — use this for images on the person\'s computer). Up to 16 MB per field. Only for actions that take a file; list_resources shows which.'),
            'path'     => $schema->object()->description('Extra ids some resources need, e.g. {"parent": 3} for an Instagram account. list_resources says which.'),
            'action'   => $schema->string()->description('The action name from list_resources.')->required(),
            'id'       => $schema->string()->description('The item id, when the action needs one.'),
            'data'     => $schema->object()->description('Fields for the action, if it takes any.'),
            'params'   => $schema->object()->description('Query values for a read action (page, per_page …).'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $d = $request->validate(['resource' => ['required', 'string', 'max:80'], 'path' => ['nullable', 'array'], 'files' => ['nullable', 'array'], 'action' => ['required', 'string', 'max:40'], 'id' => ['nullable'], 'data' => ['nullable', 'array'], 'params' => ['nullable', 'array']]);

        return $this->execute($user, $d['resource'], $d['action'], (array) ($d['params'] ?? []), (array) ($d['data'] ?? []), $d['id'] ?? null, (array) ($d['path'] ?? []), (array) ($d['files'] ?? []));
    }

    protected function summarize(array $result): ?string
    {
        return 'action run';
    }
}
