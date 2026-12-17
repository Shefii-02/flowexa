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
class CreateItem extends GenericTool
{
    protected string $name = 'create_item';

    protected string $description = 'Create an item in a resource (a template, a campaign, an automation …). data holds the same fields the portal form sends. If something is missing or invalid the answer is needs_input with the exact fields to ask the person for (and a pick-list when the value is one of their own records): ask them, never guess, then call again. Plan limits (for example the number of templates) apply.';

    protected string $scope = 'teamzo.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->description('Resource key from list_resources, e.g. wa_cloud.templates.')->required(),
            'files'    => $schema->object()->description('Files to upload, as {"file": "https://…"}: a public https link per upload field (up to 16 MB). Only for actions that take a file; list_resources shows which.'),
            'path'     => $schema->object()->description('Extra ids some resources need, e.g. {"parent": 3} for an Instagram account. list_resources says which.'),
            'data'     => $schema->object()->description('The fields of the new item.')->required(),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $d = $request->validate(['resource' => ['required', 'string', 'max:80'], 'path' => ['nullable', 'array'], 'files' => ['nullable', 'array'], 'data' => ['present', 'array']]);

        return $this->execute($user, $d['resource'], 'create', [], $d['data'], null, (array) ($d['path'] ?? []), (array) ($d['files'] ?? []));
    }

    protected function summarize(array $result): ?string
    {
        return 'item created';
    }
}
