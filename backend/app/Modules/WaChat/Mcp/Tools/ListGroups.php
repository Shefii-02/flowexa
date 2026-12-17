<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsDestructive(false)]
class ListGroups extends WaChatTool
{
    protected string $name = 'list_groups';

    protected string $description = 'List the WhatsApp groups a WhatsApp number is in (name, id and member count). Use the group id with get_group and group_invite_link.';

    protected array $permissions = ['wa_chat.chats.view'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'session_id' => $schema->integer()->description('The WhatsApp number (session id from list_sessions).')->required(),
            'query'      => $schema->string()->description('Part of the group name.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate(['session_id' => ['required', 'integer'], 'query' => ['nullable', 'string', 'max:100']]);
        $session = $this->inbox()->visibleSession($user, (int) $data['session_id']);
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }

        return $this->gateway(function () use ($company, $session, $data) {
            $rows = $this->gatewayCall($company, 'GET', "sessions/{$session->session_name}/groups", [], [], 30);
            $q = mb_strtolower(trim((string) ($data['query'] ?? '')));
            $items = collect(is_array($rows['data'] ?? null) ? $rows['data'] : $rows)->filter(fn ($g) => is_array($g) && isset($g['id']))
                ->filter(fn ($g) => $q === '' || str_contains(mb_strtolower((string) ($g['name'] ?? '')), $q))
                ->map(fn ($g) => ['group_id' => $g['id'], 'name' => $g['name'] ?? null, 'members' => $g['participantsCount'] ?? null])
                ->values()->take(100)->all();

            return ['session_id' => $session->id, 'items' => $items];
        });
    }
}
