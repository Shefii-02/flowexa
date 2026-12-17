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
class ReconnectSession extends WaChatTool
{
    protected string $name = 'reconnect_session';

    protected string $description = 'Start or restart a WhatsApp number that is stopped or disconnected. It uses the saved login when there is one, otherwise get_session_qr gives the QR to scan. Does not log the number out.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['wa_chat.sessions.manage'];

    public function schema(JsonSchema $schema): array
    {
        return ['session_id' => $schema->integer()->description('The WhatsApp number (session id from list_sessions).')->required()];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate(['session_id' => ['required', 'integer']]);
        $session = $this->inbox()->visibleSession($user, (int) $data['session_id']);
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }

        return $this->gateway(function () use ($company, $session) {
            $this->gatewayCall($company, 'POST', "sessions/{$session->session_name}/start");
            $session->update(['status' => 'starting']);

            return ['session_id' => $session->id, 'status' => 'starting', 'note' => 'Starting. Check list_sessions in a few seconds; if it stays disconnected, use get_session_qr.'];
        });
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['session_id']) ? "session {$result['session_id']} starting" : null;
    }
}
