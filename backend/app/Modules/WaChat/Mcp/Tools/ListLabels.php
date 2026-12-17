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
        return ['session_id' => $schema->integer()->description('Only this WhatsApp number (session id from list_sessions). Leave out for all your numbers.')];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate(['session_id' => ['nullable', 'integer']]);
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }
        $sessions = isset($data['session_id']) ? collect([$this->inbox()->visibleSession($user, (int) $data['session_id'])]) : $this->inbox()->visibleSessions($user);

        return $this->gateway(function () use ($company, $sessions) {
            $items = [];
            $unavailable = [];
            foreach ($sessions as $s) {
                try {
                    foreach ($this->labelIndex($company, $s) as $l) {
                        $items[] = ['session' => ['id' => $s->id, 'name' => $s->display_name ?: $s->session_name], 'label_id' => $l['id'], 'name' => $l['name'], 'color' => $l['color'],
                            'chat_count' => $l['partial'] ? null : count($l['chats'])];
                    }
                } catch (\App\Modules\WaChat\Exceptions\WaChatGatewayException) {
                    $unavailable[] = $s->id;
                }
            }

            return ['items' => $items, 'unavailable_sessions' => $unavailable, 'note' => $items ? null : 'No labels. Labels only exist on WhatsApp Business accounts.'];
        });
    }
}
