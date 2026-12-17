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
class ListResources extends GenericTool
{
    protected string $name = 'list_resources';

    protected string $description = 'List the areas of Teamzo you can manage with the generic tools (WA Cloud templates, campaigns, phone numbers, surveys, automations …), with what you may do on each: list, get, create, update, delete and named actions. Call this first, then use list_items, get_item, create_item, update_item, delete_item and run_item_action with the resource key.';

    public function schema(JsonSchema $schema): array
    {
        return ['resource' => $schema->string()->description('Only this resource.')];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $only = $request->get('resource');
        $grant = $this->grant();
        $items = [];
        foreach (\App\Mcp\Registry\Resources::all() as $key => $r) {
            if (is_string($only) && $only !== '' && $only !== $key) { continue; }
            if (!empty($r['module']) && \App\Support\AccessGate::module($user, $r['module'])) { continue; }   // not in the plan
            $can = function (string $op, array $def) use ($key, $user, $grant) {
                return \App\Models\McpToolSetting::isEnabled((int) $user->company_id, "{$key}.{$op}");
            };
            $ops = []; $actions = [];
            foreach ($r['ops'] as $op => $def) { if ($can($op, $def)) { $ops[$op] = ['needs' => $def[2], 'allowed_by_connection' => $grant->hasScope('teamzo.' . $def[2])]; } }
            foreach (($r['actions'] ?? []) as $op => $def) { if ($can($op, $def)) { $actions[$op] = ['needs' => $def[2], 'allowed_by_connection' => $grant->hasScope('teamzo.' . $def[2]), 'needs_id' => !(($def[3] ?? null) === 'collection') && str_contains($def[1], '{id}')]; } }
            if ($ops || $actions) { $items[] = ['resource' => $key, 'label' => $r['label'], 'about' => $r['hint'], 'single' => !empty($r['singleton']), 'path' => $r['path'] ?? null, 'file_actions' => $r['uploads'] ?? null, 'operations' => $ops, 'actions' => $actions]; }
        }

        return ['items' => $items, 'note' => 'Operations need the permission shown (read / write / send / delete) on the connection AND the same permission in your Teamzo role. Create and update take the portal\'s own fields: when something is missing the answer is needs_input listing what to ask the person (with choices from their own data). Never guess a missing value.'];
    }

    protected function summarize(array $result): ?string
    {
        return count($result['items'] ?? []) . ' resources';
    }
}
