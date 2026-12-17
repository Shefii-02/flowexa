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
class GetGroup extends WaChatTool
{
    protected string $name = 'get_group';

    protected string $description = 'Show one WhatsApp group: name, description and its members (with who is an admin). Use it to check whether your number is an admin before changing the group or its invite link.';

    protected array $permissions = ['wa_chat.chats.view'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'session_id' => $schema->integer()->description('The WhatsApp number (session id).')->required(),
            'group_id'   => $schema->string()->description('Group id from list_groups, like 120363012345678901@g.us.')->required(),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate(['session_id' => ['required', 'integer'], 'group_id' => ['required', 'string', 'max:80', 'regex:' . self::GROUP_ID]]);
        $session = $this->inbox()->visibleSession($user, (int) $data['session_id']);
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }

        return $this->gateway(function () use ($company, $session, $data) {
            $g = $this->gatewayCall($company, 'GET', "sessions/{$session->session_name}/groups/" . rawurlencode($data['group_id']), [], [], 30);
            $g = is_array($g['data'] ?? null) ? $g['data'] : $g;
            $members = collect($g['participants'] ?? [])->filter('is_array')->map(fn ($p) => [
                'number' => $p['number'] ?? $p['id'] ?? null, 'name' => $p['name'] ?? null,
                'admin' => (bool) ($p['isAdmin'] ?? false) || (bool) ($p['isSuperAdmin'] ?? false),
            ])->values();

            return ['group_id' => $data['group_id'], 'name' => $g['name'] ?? null, 'description' => $g['description'] ?? null, 'member_count' => $members->count(), 'members' => $members->take(300)->all()];
        });
    }
}
