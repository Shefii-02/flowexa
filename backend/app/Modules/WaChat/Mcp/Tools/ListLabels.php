<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsDestructive(false)]
class ListLabels extends WaChatTool
{
    protected string $name = 'list_labels';

    protected string $description = 'List the WhatsApp labels on a number (WhatsApp Business labels like "New customer" or "Paid"), with their ids. Use a label id with export_wa_data to export every chat under that label.';

    protected array $permissions = ['wa_chat.chats.view'];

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
            $rows = $this->gatewayCall($company, 'GET', "sessions/{$session->session_name}/labels", [], [], 20);
            $items = collect(is_array($rows['data'] ?? null) ? $rows['data'] : $rows)->filter(fn ($l) => is_array($l) && isset($l['id']))
                ->map(fn ($l) => ['label_id' => (string) $l['id'], 'name' => $l['name'] ?? null, 'color' => $l['hexColor'] ?? null])->values()->all();

            return ['session_id' => $session->id, 'items' => $items, 'note' => $items ? null : 'No labels. Labels only exist on WhatsApp Business accounts.'];
        });
    }
}
