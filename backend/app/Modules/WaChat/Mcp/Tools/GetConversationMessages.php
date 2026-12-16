<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Pagination\LengthAwarePaginator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsDestructive(false)]
class GetConversationMessages extends WaChatTool
{
    /** How far back the pages reach (the gateway is asked for at most this many messages). */
    private const MAX_MESSAGES = 200;

    protected string $name = 'get_conversation_messages';

    protected string $description = 'Read the messages of one WhatsApp Chat conversation, newest first (up to the latest 200). Get the conversation_id from list_conversations.';

    protected array $permissions = ['wa_chat.chats.view'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'conversation_id' => $schema->string()->description('Conversation id from list_conversations, e.g. "12:919800000001@c.us".')->required(),
            ...$this->pageSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $request->validate(['conversation_id' => ['required', 'string', 'max:150', 'regex:' . self::CONVERSATION_ID]]);
        [$sessionId, $chatId] = $this->splitConversationId((string) $request->get('conversation_id'));
        $session = $this->inbox()->visibleSession($user, $sessionId);
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }
        ['page' => $page, 'per_page' => $per] = $this->page($request);

        return $this->gateway(function () use ($company, $session, $chatId, $page, $per) {
            $want = min($page * $per, self::MAX_MESSAGES);
            $r = $this->inbox()->messages($company, $session, $chatId, $want);
            $rows = $r['messages'];
            usort($rows, fn ($a, $b) => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
            $total = min(max($r['total'], count($rows)), self::MAX_MESSAGES);

            return $this->paginated(
                new LengthAwarePaginator(array_slice($rows, ($page - 1) * $per, $per), $total, $per, $page),
                fn (array $m) => $this->shape($m),
            );
        });
    }

    private function shape(array $m): array
    {
        $meta = is_array($m['metadata'] ?? null) ? $m['metadata'] : [];
        $media = is_array($meta['media'] ?? null) ? $meta['media'] : null;
        $type = match ($m['type'] ?? 'text') { 'chat' => 'text', 'ptt' => 'voice', 'vcard', 'multi_vcard' => 'contact', default => (string) ($m['type'] ?? 'text') };
        $outbound = ($m['direction'] ?? '') === 'outgoing';

        return [
            'id'         => (string) ($m['id'] ?? $m['waMessageId'] ?? ''),
            'direction'  => $outbound ? 'outbound' : 'inbound',
            'type'       => $type,
            'text'       => (string) ($m['body'] ?? ''),
            'media'      => $media ? ['mimetype' => $media['mimetype'] ?? null, 'filename' => $media['filename'] ?? null] : null,
            'sender'     => $outbound ? null : ($m['chatName'] ?? null),
            'origin'     => $outbound ? ($m['origin'] ?? null) : null,   // ai | manual | chatbot
            'status'     => $m['status'] ?? null,
            'created_at' => $m['createdAt'] ?? $this->iso($m['timestamp'] ?? null),
        ];
    }
}
