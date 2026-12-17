<?php

namespace App\Mcp\Tools\Generic;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsDestructive(false)]
class GetItem extends GenericTool
{
    protected string $name = 'get_item';

    protected string $description = 'Read one item of a resource by id (a template, a campaign …). For a single-record resource such as settings or analytics, leave the id out.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->description('Resource key from list_resources, e.g. wa_cloud.templates.')->required(),
            'path'     => $schema->object()->description('Extra ids some resources need, e.g. {"parent": 3} for an Instagram account. list_resources says which.'),
            'id'       => $schema->string()->description('The item id. Not needed for single-record resources.'),
            'params'   => $schema->object()->description('Optional query values.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $d = $request->validate(['resource' => ['required', 'string', 'max:80'], 'path' => ['nullable', 'array'], 'id' => ['nullable'], 'params' => ['nullable', 'array']]);

        return $this->execute($user, $d['resource'], 'get', (array) ($d['params'] ?? []), [], $d['id'] ?? null, (array) ($d['path'] ?? []));
    }
}
