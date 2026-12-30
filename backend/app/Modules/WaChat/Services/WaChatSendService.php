<?php

namespace App\Modules\WaChat\Services;

use Illuminate\Support\Facades\Log;
use App\Models\Company;
use App\Modules\WaChat\Exceptions\WaChatGatewayException;
use App\Modules\WaChat\Models\WahaSession;

/**
 * Sends a normal WhatsApp Chat text message from one of the company's sessions, the way a person typing in the inbox does: through
 * the open-wa gateway with the company's own key and origin "manual". Like the portal's inbox send, it is NOT tagged
 * OpenWaMessageService::billedAs(...): only campaign / api / test sends are charged to the wallet (see WaChatBilling); a chat message
 * is free. The gateway stores the message and pushes it to the inbox socket itself (message.sent).
 *
 * Used by the lead page's WhatsApp tab (LeadWaChatController::send) and the AI connector's send_whatsapp_message tool.
 */
class WaChatSendService
{
    public const NOT_SET_UP = 'WhatsApp Chat is not set up for this company.';

    /**
     * @return array{message_id: ?string, status: string}
     * @throws WaChatGatewayException with the portal's sentence when the message was not sent
     */
    public function sendText(Company $company, WahaSession $session, string $chatId, string $text, ?string $quotedMessageId = null): array
    {
        $token = $this->token($company);
        if ((int) $session->company_id !== (int) $company->id) {
            throw new WaChatGatewayException('That WhatsApp session no longer exists.', 422);
        }

        try {
            $res = (new OpenWaMessageService())->sendText($session->session_name, $token, $chatId, $text, null, $quotedMessageId, 'manual');
        } catch (\Throwable $e) {
            // not only "unreachable": any error in the call ends up here, so say which one in the log
            Log::warning('WA Chat text send failed before the gateway answered: ' . get_class($e) . ': ' . $e->getMessage(), ['session' => $session->session_name, 'chat' => $this->chatKind($chatId)]);
            throw new WaChatGatewayException('Could not reach the WhatsApp gateway.', 502);
        }
        if (!$res->successful()) {
            Log::warning("WA Chat text send refused by the gateway (HTTP {$res->status()})", ['session' => $session->session_name, 'chat' => $this->chatKind($chatId), 'reply' => mb_substr((string) $res->body(), 0, 400)]);
            $msg = $res->json('message') ?: "Message not sent (gateway returned HTTP {$res->status()}).";
            throw new WaChatGatewayException(is_string($msg) ? $msg : 'Message not sent.', 422);
        }

        $id = $res->json('messageId') ?? $res->json('data.messageId') ?? $res->json('id') ?? $res->json('data.id');

        return ['message_id' => is_scalar($id) ? (string) $id : null, 'status' => 'sent'];
    }

    /** What kind of chat id this is, for the log (never the number itself): a privacy id (@lid), a normal number (@c.us), a group (@g.us) or something else. */
    private function chatKind(string $chatId): string
    {
        return str_ends_with($chatId, '@lid') ? 'lid' : (str_ends_with($chatId, '@c.us') ? 'c.us' : (str_ends_with($chatId, '@g.us') ? 'group' : 'other'));
    }

    /**
     * Sends an image, video, voice/audio file or document from one of the company's sessions, like attaching a file in the inbox.
     * Free like a normal chat message (only campaign / api / test sends are billed).
     *
     * @param string $type image | video | audio | document
     * @return array{message_id: ?string, status: string}
     * @throws WaChatGatewayException
     */
    public function sendMedia(Company $company, WahaSession $session, string $chatId, string $type, string $url, ?string $caption = null, ?string $filename = null, ?string $quotedMessageId = null, bool $ptt = false): array
    {
        $token = $this->token($company);
        if ((int) $session->company_id !== (int) $company->id) {
            throw new WaChatGatewayException('That WhatsApp session no longer exists.', 422);
        }

        // Audio is tried as a voice message (ptt) first, then as a normal audio file, and finally as a plain document attachment. WhatsApp Web
        // sometimes refuses audio with a bare one-letter error while accepting the very same bytes as a file, so the customer still gets it.
        $modes = $type === 'audio'
            ? array_values(array_filter([$ptt ? ['audio', true] : null, ['audio', false], ['document', false]]))
            : [[$type, false]];
        foreach ($modes as $i => [$sendType, $asVoice]) {
            $last = $i === count($modes) - 1;
            try {
                // no `origin` here: the gateway's media payload does not accept that field (text only) and refuses the whole request
                $res = (new OpenWaMessageService())->sendMediaFromUrl($session->session_name, $token, $chatId, $sendType, $url, array_filter(['caption' => $caption, 'filename' => $filename, 'quotedMessageId' => $quotedMessageId, 'ptt' => $asVoice ?: null], fn ($v) => $v !== null && $v !== ''));
            } catch (\RuntimeException $e) {
                throw new WaChatGatewayException($e->getMessage(), 422);   // the service's own sentences: "link is a web page", "larger than 16 MB" …
            } catch (\Throwable) {
                throw new WaChatGatewayException('Could not reach the WhatsApp gateway.', 502);
            }
            if ($res->successful()) {
                $id = $res->json('messageId') ?? $res->json('data.messageId') ?? $res->json('id') ?? $res->json('data.id');

                return ['message_id' => is_scalar($id) ? (string) $id : null, 'status' => 'sent'];
            }
            if ($last) {
                $msg = $res->json('message') ?: "File not sent (gateway returned HTTP {$res->status()}).";
                $msg = is_array($msg) ? implode(' ', array_map('strval', $msg)) : (string) $msg;
                // a one-or-two-character message is an internal WhatsApp Web error, not something a person can act on
                throw new WaChatGatewayException(mb_strlen(trim($msg)) <= 3 ? "WhatsApp could not send this file (gateway answered \"{$msg}\", HTTP {$res->status()})." : $msg, 422);
            }
        }

        throw new WaChatGatewayException('File not sent.', 422);
    }

    /**
     * React to (or, with an empty emoji, un-react) a message in a chat.
     * @throws WaChatGatewayException
     */
    public function react(Company $company, WahaSession $session, string $chatId, string $messageId, string $emoji): void
    {
        $token = $this->token($company);
        if ((int) $session->company_id !== (int) $company->id) {
            throw new WaChatGatewayException('That WhatsApp session no longer exists.', 422);
        }
        try {
            $res = (new OpenWaMessageService())->react($session->session_name, $token, $chatId, $messageId, $emoji);
        } catch (\Throwable) {
            throw new WaChatGatewayException('Could not reach the WhatsApp gateway.', 502);
        }
        if (!$res->successful()) {
            $msg = $res->json('message') ?: "Reaction not sent (gateway returned HTTP {$res->status()}).";
            throw new WaChatGatewayException(is_string($msg) ? $msg : 'Reaction not sent.', 422);
        }
    }

    /**
     * The chat id to message `$digits` (a phone number with country code) on, as the gateway knows it (`…@c.us` or `…@lid`).
     * Falls back to "<digits>@c.us" when the number check itself is unavailable, like the message sender does.
     *
     * @throws WaChatGatewayException when WhatsApp says the number is not on WhatsApp
     */
    public function chatIdForPhone(Company $company, WahaSession $session, string $digits): string
    {
        $check = (new OpenWaMessageService())->checkNumber($session->session_name, $this->token($company), $digits);
        if ($check !== null && !$check['exists']) {
            throw new WaChatGatewayException('This number is not on WhatsApp.', 422);
        }

        return $check['whatsappId'] ?? "{$digits}@c.us";
    }

    private function token(Company $company): string
    {
        $token = (string) $company->wa_chat_token;
        if ($token === '' || !config('services.open_wa.base_url')) {
            throw new WaChatGatewayException(self::NOT_SET_UP, 409);
        }

        return $token;
    }
}
