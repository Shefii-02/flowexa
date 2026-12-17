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
class SetGroupDescription extends WaChatTool
{
    protected string $name = 'set_group_description';

    protected string $description = 'Change a WhatsApp group\'s description (the "about" text). Your number must be a group admin.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['wa_chat.chats.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'session_id'  => $schema->integer()->description('The WhatsApp number (session id).')->required(),
            'group_id'    => $schema->string()->description('Group id from list_groups.')->required(),
            'description' => $schema->string()->max(2048)->description('The new description.')->required(),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate(['session_id' => ['required', 'integer'], 'group_id' => ['required', 'string', 'max:80', 'regex:' . self::GROUP_ID], 'description' => ['required', 'string', 'max:2048']]);
        $session = $this->inbox()->visibleSession($user, (int) $data['session_id']);
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }

        return $this->gateway(function () use ($company, $session, $data) {
            $this->gatewayCall($company, 'PUT', "sessions/{$session->session_name}/groups/" . rawurlencode($data['group_id']) . '/description', [], ['description' => $data['description']], 30);

            return ['group_id' => $data['group_id'], 'updated' => true];
        });
    }
}
