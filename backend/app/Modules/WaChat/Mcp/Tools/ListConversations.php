<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use App\Modules\WaChat\Exceptions\WaChatGatewayException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Pagination\LengthAwarePaginator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsDestructive(false)]
class ListConversations extends WaChatTool
{
    protected string $name = 'list_conversations';

    protected string $description = 'List WhatsApp Chat conversations on the WhatsApp numbers (sessions) you can see, most recent first, with unread counts and the last message. Use a conversation_id with get_conversation_messages or send_whatsapp_message.';

    protected array $permissions = ['wa_chat.chats.view'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'session_id' => $schema->integer()->description('Only this WhatsApp session (number).'),
            'query'      => $schema->string()->description('Part of the chat name or phone number.'),
            'label_id'   => $schema->string()->description('Only chats with this WhatsApp label (id from list_labels). Needs session_id when you have several numbers.'),
            'with_labels' => $schema->boolean()->description('Add the labels of each chat to the results (a little slower).'),
            ...$this->pageSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate([
            'session_id' => ['nullable', 'integer'],
            'query'      => ['nullable', 'string', 'max:100'],
            'label_id'   => ['nullable', 'string', 'max:100'],
            'with_labels' => ['nullable', 'boolean'],
        ]);
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }
        $sessions = isset($data['session_id'])
            ? collect([$this->inbox()->visibleSession($user, (int) $data['session_id'])])
            : $this->inbox()->visibleSessions($user);

        $rows = [];
        $unavailable = [];
        foreach ($sessions as $session) {
            try {
                $chats = $this->inbox()->chats($company, $session);
            } catch (WaChatGatewayException) {
                $unavailable[] = ['id' => $session->id, 'name' => $session->display_name ?: $session->session_name];
                continue;
            }
            $labelsByChat = [];
            if (!empty($data['label_id']) || !empty($data['with_labels'])) {
                try {
                    foreach ($this->labelIndex($company, $session) as $l) {
                        foreach ($l['chats'] as $cid) { $labelsByChat[$cid][] = ['id' => $l['id'], 'name' => $l['name']]; }
                    }
                } catch (WaChatGatewayException) {
                    $unavailable[] = ['id' => $session->id, 'name' => $session->display_name ?: $session->session_name];
                    continue;   // a label filter cannot be answered for this number right now
                }
            }
            foreach ($chats as $c) {
                $chatId = (string) ($c['id'] ?? '');
                if ($chatId === '' || ($c['kind'] ?? null) === 'status' || $chatId === 'status@broadcast') {
                    continue;
                }
                if (!empty($data['label_id']) && !in_array((string) $data['label_id'], array_column($labelsByChat[$chatId] ?? [], 'id'), true)) {
                    continue;
                }
                $rows[] = ['session' => $session, 'chat' => $c, 'labels' => $labelsByChat[$chatId] ?? []];
            }
        }

        $q = mb_strtolower(trim((string) ($data['query'] ?? '')));
        if ($q !== '') {
            $rows = array_filter($rows, fn ($r) => str_contains(mb_strtolower((string) ($r['chat']['name'] ?? '')), $q) || str_contains((string) $r['chat']['id'], $q));
        }
        usort($rows, fn ($a, $b) => ((int) ($b['chat']['timestamp'] ?? 0)) <=> ((int) ($a['chat']['timestamp'] ?? 0)));

        ['page' => $page, 'per_page' => $per] = $this->page($request);
        $paginator = new LengthAwarePaginator(array_slice($rows, ($page - 1) * $per, $per), count($rows), $per, $page);

        $withLabels = !empty($data['with_labels']) || !empty($data['label_id']);
        $out = $this->paginated($paginator, function (array $r) use ($withLabels) {
            $s = $r['session'];
            $c = $r['chat'];
            return [
                'conversation_id' => "{$s->id}:{$c['id']}",
                'session'         => ['id' => $s->id, 'name' => $s->display_name ?: $s->session_name],
                'chat_id'         => (string) $c['id'],
                'name'            => $c['name'] ?? null,
                'kind'            => $c['kind'] ?? (!empty($c['isGroup']) ? 'group' : 'individual'),
                'is_group'        => (bool) ($c['isGroup'] ?? false),
                'unread_count'    => (int) ($c['unreadCount'] ?? 0),
                'last_message'    => isset($c['lastMessage']) ? mb_substr((string) $c['lastMessage'], 0, 300) : null,
                'last_message_at' => $this->iso($c['timestamp'] ?? null),
                'url'             => $this->portalUrl('/wa-chat/chats'),
            ] + ($withLabels ? ['labels' => $r['labels']] : []);
        });
        if ($unavailable) {
            $out['unavailable_sessions'] = $unavailable;   // the gateway could not list these right now
        }

        return $out;
    }
}
