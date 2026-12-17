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
#[IsOpenWorld]
class SendWhatsappMedia extends WaChatTool
{
    protected string $name = 'send_whatsapp_media';

    protected string $description = 'Send an image, video, voice note / audio file or document (PDF, Word, Excel …) from one of your WhatsApp Chat numbers. The file must be a public https link straight to the file, up to 16 MB. Give either conversation_id, or session_id plus phone.';

    protected string $scope = 'teamzo.send';

    protected array $permissions = ['wa_chat.chats.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'type'            => $schema->string()->enum(['image', 'video', 'audio', 'document'])->description('image, video, audio (voice note) or document (PDF and other files).')->required(),
            'url'             => $schema->string()->description('Public https link directly to the file.')->required(),
            'caption'         => $schema->string()->max(1024)->description('Optional text shown with an image, video or document.'),
            'filename'        => $schema->string()->max(120)->description('Optional file name shown for a document.'),
            'conversation_id' => $schema->string()->description('Conversation id from list_conversations. Do not combine with session_id/phone.'),
            'session_id'      => $schema->integer()->description('WhatsApp number to send from, together with phone.'),
            'phone'           => $schema->string()->description('Recipient phone with country code, together with session_id.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate([
            'type'            => ['required', 'in:image,video,audio,document'],
            'url'             => ['required', 'string', 'max:2000', 'url:https'],
            'caption'         => ['nullable', 'string', 'max:1024'],
            'filename'        => ['nullable', 'string', 'max:120'],
            'conversation_id' => ['nullable', 'string', 'max:150', 'regex:' . self::CONVERSATION_ID, 'prohibits:session_id,phone', 'required_without_all:session_id,phone'],
            'session_id'      => ['nullable', 'integer', 'required_with:phone'],
            'phone'           => ['nullable', 'string', 'max:25', 'required_with:session_id'],
        ], [
            'url.url'                              => 'The file link must be a public https link.',
            'conversation_id.required_without_all' => 'Give either conversation_id, or session_id and phone.',
            'conversation_id.prohibits'            => 'Give either conversation_id, or session_id and phone, not both.',
        ]);

        // the server downloads this link: never let it reach our own network (private / loopback / metadata addresses)
        if (!$this->publicHost((string) parse_url($data['url'], PHP_URL_HOST))) {
            return Response::error('That file link is not a public address, so it cannot be sent.');
        }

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
            return Response::error(SendWhatsappMessage::MSG_NOT_MESSAGEABLE);
        }
        $session = $this->inbox()->visibleSession($user, $sessionId);
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }
        $sender = app(\App\Modules\WaChat\Services\WaChatSendService::class);

        return $this->gateway(function () use ($sender, $company, $session, $chatId, $digits, $data) {
            $chatId ??= $sender->chatIdForPhone($company, $session, $digits);
            if (!$this->messageable($chatId)) {
                return Response::error(SendWhatsappMessage::MSG_NOT_MESSAGEABLE);
            }

            return $sender->sendMedia($company, $session, $chatId, $data['type'], $data['url'], $data['caption'] ?? null, $data['filename'] ?? null);
        });
    }

    /** True only when the host is a name / address that resolves to public IPs. */
    private function publicHost(string $host): bool
    {
        if ($host === '' || strcasecmp($host, 'localhost') === 0) {
            return false;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (!$ips) {
            return false;
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['message_id']) ? 'sent file ' . $result['message_id'] : null;
    }
}
