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

    protected string $description = 'Start a WA Chat data export (a CSV) for one WhatsApp number: chats, contacts, groups, group_participants (every member of every group), label_chats (all chats under one label, needs label_id from list_labels) or group_members (members of one group, needs group_id from list_groups). For chats you can pick ONE or SEVERAL numbers (session_ids) and get one combined file; hidden privacy numbers (…@lid) are looked up live and written as a real number plus the hidden id in separate columns. If you give no number, this returns the list of numbers so you can ask which to export: ask the person to choose one or more, then call again. Only one export runs at a time. When it finishes (see list_export_history) use get_export_file for the download link.';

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
            'session_id' => $schema->integer()->description('One WhatsApp number (session id from list_sessions). Leave out to get the list to choose from.'),
            'session_ids' => $schema->array()->items($schema->integer())->description('Several numbers for a combined chats export (type chats only).'),
            'resolve_hidden_numbers' => $schema->boolean()->description('Chats only: look up the real number behind each hidden …@lid chat (default true).'),
            'type'       => $schema->string()->enum(array_keys(self::ROUTES))->description('What to export.')->required(),
            'label_id'   => $schema->string()->description('For label_chats: the label id from list_labels.'),
            'group_id'   => $schema->string()->description('For group_members: the group id from list_groups.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate([
            'session_id'  => ['nullable', 'integer'],
            'session_ids' => ['nullable', 'array', 'min:1', 'max:20'],
            'session_ids.*' => ['integer'],
            'type'        => ['required', 'in:' . implode(',', array_keys(self::ROUTES))],
            'resolve_hidden_numbers' => ['nullable', 'boolean'],
            'label_id'    => ['required_if:type,label_chats', 'nullable', 'string', 'max:100'],
            'group_id'    => ['required_if:type,group_members', 'nullable', 'string', 'max:80', 'regex:' . self::GROUP_ID],
        ], ['label_id.required_if' => 'label_chats needs a label_id (see list_labels).', 'group_id.required_if' => 'group_members needs a group_id (see list_groups).']);

        $wanted = array_values(array_unique(array_map('intval', $data['session_ids'] ?? (isset($data['session_id']) ? [$data['session_id']] : []))));
        if (!$wanted) {
            // nothing chosen yet: hand back the numbers so the person can pick one or several
            $options = $this->inbox()->visibleSessions($user)->map(fn ($s) => ['session_id' => $s->id, 'name' => $s->display_name ?: $s->session_name, 'phone' => $s->phone, 'status' => $s->status])->values()->all();

            return ['choose_sessions' => $options, 'note' => 'Ask the person which number(s) to export: one or several. Then call export_wa_data again with session_id (one) or session_ids (several, chats only).'];
        }
        if (count($wanted) > 1 && $data['type'] !== 'chats') {
            return Response::error('Only the chats export can combine several numbers. Choose one number for this export.');
        }
        $sessions = array_map(fn ($id) => $this->inbox()->visibleSession($user, $id), $wanted);   // another company's / hidden number: "Not found."

        [$method, $extra] = self::ROUTES[$data['type']];
        $input = ['session_id' => $sessions[0]->session_name] + $extra + array_filter(['label_id' => $data['label_id'] ?? null, 'group_id' => $data['group_id'] ?? null]);
        if ($data['type'] === 'chats') {
            $input['session_ids'] = array_map(fn ($s) => $s->session_name, $sessions);
            $input['resolve_hidden'] = (bool) ($data['resolve_hidden_numbers'] ?? true);
        }
        [$status, $body] = $this->viaController($user, \App\Modules\WaChat\Http\Controllers\WaExportController::class, $method, $input, 'POST');
        if ($status >= 400) {
            return Response::error((string) ($body['message'] ?? 'The export could not be started.'));
        }
        $job = (array) ($body['data'] ?? []);

        return ['export_id' => $job['id'] ?? null, 'type' => $data['type'], 'status' => $job['status'] ?? 'processing', 'sessions' => array_map(fn ($s) => $s->display_name ?: $s->session_name, $sessions), 'note' => 'Started. Check list_export_history; when it says done, use get_export_file with this export_id.'];
    }

    protected function summarize(array $result): ?string
    {
        return 'export ' . ($result['type'] ?? '') . ' started';
    }
}
