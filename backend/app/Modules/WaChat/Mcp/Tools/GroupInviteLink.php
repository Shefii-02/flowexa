<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive(false)]
class GroupInviteLink extends WaChatTool
{
    protected string $name = 'group_invite_link';

    protected string $description = 'Get a WhatsApp group\'s invite link, or reset it (action "reset") when people say it says "can\'t join" / the link is revoked or full. Resetting kills the old link and makes a new one. Your number must be a group admin.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['wa_chat.chats.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'session_id' => $schema->integer()->description('The WhatsApp number (session id).')->required(),
            'group_id'   => $schema->string()->description('Group id from list_groups.')->required(),
            'action'     => $schema->string()->enum(['get', 'reset'])->description('get = show the current link (default). reset = invalidate it and create a new one.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate(['session_id' => ['required', 'integer'], 'group_id' => ['required', 'string', 'max:80', 'regex:' . self::GROUP_ID], 'action' => ['nullable', 'in:get,reset']]);
        $session = $this->inbox()->visibleSession($user, (int) $data['session_id']);
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }
        $reset = ($data['action'] ?? 'get') === 'reset';
        $path = "sessions/{$session->session_name}/groups/" . rawurlencode($data['group_id']) . '/invite-code' . ($reset ? '/revoke' : '');

        return $this->gateway(function () use ($company, $path, $reset, $data) {
            $r = $this->gatewayCall($company, $reset ? 'POST' : 'GET', $path, [], [], 30);

            return ['group_id' => $data['group_id'], 'reset' => $reset, 'invite_link' => $r['inviteLink'] ?? null, 'invite_code' => $r['inviteCode'] ?? null];
        });
    }

    protected function summarize(array $result): ?string
    {
        return ($result['reset'] ?? false) ? 'invite link reset' : 'invite link read';
    }
}
