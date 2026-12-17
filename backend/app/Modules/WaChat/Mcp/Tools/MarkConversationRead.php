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
class MarkConversationRead extends WaChatTool
{
    protected string $name = 'mark_conversation_read';

    protected string $description = 'Mark a WhatsApp conversation as read (clears its unread count and sends read receipts to the customer). Give the conversation_id from list_conversations.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['wa_chat.chats.manage'];

    public function schema(JsonSchema $schema): array
    {
        return ['conversation_id' => $schema->string()->description('Conversation id from list_conversations.')->required()];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate(['conversation_id' => ['required', 'string', 'max:150', 'regex:' . self::CONVERSATION_ID]]);
        [$sessionId, $chatId] = $this->splitConversationId($data['conversation_id']);
        $session = $this->inbox()->visibleSession($user, $sessionId);
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }

        return $this->gateway(function () use ($company, $session, $chatId, $data) {
            $this->gatewayCall($company, 'POST', "sessions/{$session->session_name}/chats/read", [], ['chatId' => $chatId]);

            return ['conversation_id' => $data['conversation_id'], 'read' => true];
        });
    }

    protected function summarize(array $result): ?string
    {
        return 'marked read';
    }
}
