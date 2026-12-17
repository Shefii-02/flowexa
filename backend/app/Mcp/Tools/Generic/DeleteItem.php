<?php

namespace App\Mcp\Tools\Generic;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
class DeleteItem extends GenericTool
{
    protected string $name = 'delete_item';

    protected string $description = 'Delete an item of a resource by id (a template, a campaign, a survey …). This needs the separate Delete permission on the connection, the delete feature switched on for your company, and delete rights in your Teamzo role. Confirm with the person before calling it: it cannot be undone from here. If you do not have the id, call it without one: the answer lists their items to choose from.';

    protected string $scope = 'teamzo.delete';

    public function schema(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->description('Resource key from list_resources, e.g. wa_cloud.templates.')->required(),
            'path'     => $schema->object()->description('Extra ids some resources need, e.g. {"parent": 3} for an Instagram account. list_resources says which.'),
            'id'       => $schema->string()->description('The item id. Leave it out to get the list of items to choose from.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $d = $request->validate(['resource' => ['required', 'string', 'max:80'], 'path' => ['nullable', 'array'], 'id' => ['nullable']]);

        return $this->execute($user, $d['resource'], 'delete', [], [], $d['id'] ?? null, (array) ($d['path'] ?? []));
    }

    protected function summarize(array $result): ?string
    {
        return 'item deleted';
    }
}
