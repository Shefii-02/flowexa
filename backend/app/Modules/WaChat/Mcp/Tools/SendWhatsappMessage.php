<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use App\Modules\WaChat\Services\WaChatSendService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsDestructive(false)]
#[IsOpenWorld]
class SendWhatsappMessage extends WaChatTool
{
    protected string $name = 'send_whatsapp_message';

    protected string $description = 'Send a WhatsApp text message from one of your WhatsApp Chat numbers, like typing it in the inbox. Give either conversation_id (from list_conversations) or session_id plus phone (with country code). Returns the message id.';

    protected string $scope = 'teamzo.send';

    public const MSG_NOT_MESSAGEABLE = "That chat can't be messaged.";

    protected array $permissions = ['wa_chat.chats.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'text'            => $schema->string()->min(1)->max(4096)->description('The message text.')->required(),
            'conversation_id' => $schema->string()->description('Conversation id from list_conversations. Do not combine with session_id/phone.'),
            'session_id'      => $schema->integer()->description('WhatsApp session (number) to send from, together with phone.'),
            'phone'           => $schema->string()->description('Recipient phone number with country code, e.g. 919800000001, together with session_id.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        // whitespace-only text is no message (the MCP request does not go through the trim middleware)
        $request->merge(['text' => is_string($request->get('text')) ? trim($request->get('text')) : $request->get('text')]);
        $data = $request->validate([
            'text'            => ['required', 'string', 'min:1', 'max:4096'],
            'conversation_id' => ['nullable', 'string', 'max:150', 'regex:' . self::CONVERSATION_ID, 'prohibits:session_id,phone', 'required_without_all:session_id,phone'],
            'session_id'      => ['nullable', 'integer', 'required_with:phone'],
            'phone'           => ['nullable', 'string', 'max:25', 'required_with:session_id'],
        ], [
            'conversation_id.required_without_all' => 'Give either conversation_id, or session_id and phone.',
            'conversation_id.prohibits'            => 'Give either conversation_id, or session_id and phone, not both.',
        ]);

        $chatId = null;
        $digits = null;
        if (isset($data['conversation_id'])) {
            [$sessionId, $chatId] = $this->splitConversationId($data['conversation_id']);
        } else {
            $sessionId = (int) $data['session_id'];
            $digits = preg_replace('/\D+/', '', (string) $data['phone']);
            if (strlen($digits) < 7 || strlen($digits) > 15) {
                return Response::error('Enter the phone number with its country code, 7 to 15 digits.');
            }
        }
        if ($chatId !== null && !$this->messageable($chatId)) {
            return Response::error(self::MSG_NOT_MESSAGEABLE);
        }
        $session = $this->inbox()->visibleSession($user, $sessionId);   // another company's or a hidden session: "Not found."
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }
        $sender = app(WaChatSendService::class);

        return $this->gateway(function () use ($sender, $company, $session, $chatId, $digits, $data) {
            $chatId ??= $sender->chatIdForPhone($company, $session, $digits);
            if (!$this->messageable($chatId)) {
                return Response::error(self::MSG_NOT_MESSAGEABLE);
            }
            return $sender->sendText($company, $session, $chatId, $data['text']);
        });
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['message_id']) ? 'sent ' . $result['message_id'] : null;
    }
}
