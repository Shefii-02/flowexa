<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(false)]
#[IsDestructive(false)]
class GetSessionQr extends WaChatTool
{
    protected string $name = 'get_session_qr';

    protected string $description = 'Get the QR code to link a disconnected WhatsApp number (scan it in WhatsApp → Linked devices). Anyone with this code can link the number, so only share it with the person who owns the phone.';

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
            $r = $this->gatewayCall($company, 'GET', "sessions/{$session->session_name}/auth/qr");
            $qr = $r['qrCode'] ?? $r['qr'] ?? $r['data']['qrCode'] ?? null;

            return ['session_id' => $session->id, 'status' => $r['status'] ?? null, 'qr' => $qr, 'note' => $qr ? 'Scan with WhatsApp → Linked devices → Link a device.' : 'No QR is available: the number may already be connected, or is still starting. Try reconnect_session.'];
        });
    }

    protected function summarize(array $result): ?string
    {
        return ($result['qr'] ?? null) ? 'QR returned' : 'no QR available';
    }
}
