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
class UpdateItem extends GenericTool
{
    protected string $name = 'update_item';

    protected string $description = 'Change an item of a resource by id, or the settings of a single-record resource (leave the id out). data holds the fields to change, in the portal\'s own field names. Read the item first with get_item when you are not sure which fields exist. If the answer is needs_input, ask the person for the listed details (never guess) and call again.';

    protected string $scope = 'teamzo.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->description('Resource key from list_resources, e.g. wa_cloud.templates.')->required(),
            'files'    => $schema->object()->description('Files to upload, as {"file": "https://…"}: a public https link per upload field (up to 16 MB). Only for actions that take a file; list_resources shows which.'),
            'path'     => $schema->object()->description('Extra ids some resources need, e.g. {"parent": 3} for an Instagram account. list_resources says which.'),
            'id'       => $schema->string()->description('The item id. Not needed for single-record resources.'),
            'data'     => $schema->object()->description('The fields to change.')->required(),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $d = $request->validate(['resource' => ['required', 'string', 'max:80'], 'path' => ['nullable', 'array'], 'files' => ['nullable', 'array'], 'id' => ['nullable'], 'data' => ['present', 'array']]);

        return $this->execute($user, $d['resource'], 'update', [], $d['data'], $d['id'] ?? null, (array) ($d['path'] ?? []), (array) ($d['files'] ?? []));
    }

    protected function summarize(array $result): ?string
    {
        return 'item updated';
    }
}
