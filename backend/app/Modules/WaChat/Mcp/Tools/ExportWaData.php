<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive(false)]
class ExportWaData extends WaChatTool
{
    protected string $name = 'export_wa_data';

    protected string $description = 'Start a WA Chat data export (a CSV) for one WhatsApp number: chats, contacts, groups, group_participants (every member of every group), label_chats (all chats under one label, needs label_id from list_labels) or group_members (members of one group, needs group_id from list_groups). Only one export runs at a time. When it finishes (see list_export_history) use get_export_file for the download link.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['reports.manage'];

    private const ROUTES = [
        'chats' => ['exportChats', []], 'contacts' => ['exportContacts', []], 'groups' => ['exportGroups', []],
        'group_participants' => ['exportGroups', ['include_participants' => true]],
        'label_chats' => ['exportLabelChats', []], 'group_members' => ['exportGroupMembers', []],
    ];

    public function schema(JsonSchema $schema): array
    {
        return [
            'session_id' => $schema->integer()->description('The WhatsApp number (session id from list_sessions).')->required(),
            'type'       => $schema->string()->enum(array_keys(self::ROUTES))->description('What to export.')->required(),
            'label_id'   => $schema->string()->description('For label_chats: the label id from list_labels.'),
            'group_id'   => $schema->string()->description('For group_members: the group id from list_groups.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate([
            'session_id' => ['required', 'integer'],
            'type'       => ['required', 'in:' . implode(',', array_keys(self::ROUTES))],
            'label_id'   => ['required_if:type,label_chats', 'nullable', 'string', 'max:100'],
            'group_id'   => ['required_if:type,group_members', 'nullable', 'string', 'max:80', 'regex:' . self::GROUP_ID],
        ], ['label_id.required_if' => 'label_chats needs a label_id (see list_labels).', 'group_id.required_if' => 'group_members needs a group_id (see list_groups).']);
        $session = $this->inbox()->visibleSession($user, (int) $data['session_id']);   // another company's / hidden number: "Not found."

        [$method, $extra] = self::ROUTES[$data['type']];
        $input = ['session_id' => $session->session_name] + $extra + array_filter(['label_id' => $data['label_id'] ?? null, 'group_id' => $data['group_id'] ?? null]);
        [$status, $body] = $this->viaController($user, \App\Modules\WaChat\Http\Controllers\WaExportController::class, $method, $input, 'POST');
        if ($status >= 400) {
            return Response::error((string) ($body['message'] ?? 'The export could not be started.'));
        }
        $job = (array) ($body['data'] ?? []);

        return ['export_id' => $job['id'] ?? null, 'type' => $data['type'], 'status' => $job['status'] ?? 'processing', 'note' => 'Started. Check list_export_history; when it says done, use get_export_file with this export_id.'];
    }

    protected function summarize(array $result): ?string
    {
        return 'export ' . ($result['type'] ?? '') . ' started';
    }
}
