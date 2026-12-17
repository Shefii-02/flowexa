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
class ListItems extends GenericTool
{
    protected string $name = 'list_items';

    protected string $description = 'List the items of a resource (for example all templates or campaigns). Pass filters, search text or paging in params, the same way the portal screen does (search, status, page, per_page …). For a single-record resource (settings) use get_item without an id.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->description('Resource key from list_resources, e.g. wa_cloud.templates.')->required(),
            'path'     => $schema->object()->description('Extra ids some resources need, e.g. {"parent": 3} for an Instagram account. list_resources says which.'),
            'params'   => $schema->object()->description('Optional filters: search, status, page, per_page …'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $d = $request->validate(['resource' => ['required', 'string', 'max:80'], 'path' => ['nullable', 'array'], 'params' => ['nullable', 'array']]);

        return $this->execute($user, $d['resource'], 'list', (array) ($d['params'] ?? []), [], null, (array) ($d['path'] ?? []));
    }
}
