<?php

namespace App\Modules\BaileysButtons\Services;

use App\Modules\BaileysButtons\Models\BaileysConversation;
use App\Modules\BaileysButtons\Models\BaileysMessage;
use Illuminate\Support\Facades\Log;

/**
 * Writes the Flow Chat Button → Chats history. Logging is additive: it must NEVER break receiving or sending a message,
 * so every failure is swallowed (and noted in the Laravel log).
 */
class ChatLog
{
    /** A customer's message (typed text, or a tapped button / list row) on a Baileys number. Safe to call twice with the same message id. */
    public function inbound(int $companyId, ?int $numberId, string $chatId, string $content, string $type, string $messageId, ?string $name = null): void
    {
        if ($chatId === '' || str_ends_with($chatId, '@g.us')) { return; }
        try {
            $conv = $this->conversation($companyId, $numberId, $chatId);
            if ($messageId !== '' && BaileysMessage::where('conversation_id', $conv->id)->where('direction', 'in')->where('wa_message_id', $messageId)->exists()) { return; }

            BaileysMessage::create([
                'conversation_id' => $conv->id, 'company_id' => $companyId, 'number_id' => $numberId, 'direction' => 'in', 'sender' => 'customer',
                'type' => mb_substr($type, 0, 20), 'content' => $content, 'wa_message_id' => $messageId !== '' ? mb_substr($messageId, 0, 100) : null, 'status' => 'received',
            ]);
            $conv->forceFill([
                'last_message_at' => now(), 'last_message_preview' => $this->preview($content), 'unread_count' => $conv->unread_count + 1,
                'contact_name' => $name ? mb_substr($name, 0, 150) : $conv->contact_name,
            ])->save();
        } catch (\Throwable $e) {
            Log::warning('[baileys-chats] could not store an inbound message: ' . $e->getMessage());
        }
    }

    /** A message a flow or survey sent from the number (Cloud-style payload, or a media descriptor). */
    public function outbound(int $companyId, ?int $numberId, string $chatId, array $payload, bool $ok, ?string $error = null, ?string $waMessageId = null): void
    {
        if ($chatId === '' || str_ends_with($chatId, '@g.us')) { return; }
        try {
            $conv = $this->conversation($companyId, $numberId, $chatId);
            $content = $this->describe($payload);
            BaileysMessage::create([
                'conversation_id' => $conv->id, 'company_id' => $companyId, 'number_id' => $numberId, 'direction' => 'out', 'sender' => 'bot',
                'type' => ($payload['kind'] ?? null) === 'media' ? 'media' : (($payload['type'] ?? 'text') === 'interactive' ? 'interactive' : 'text'),
                'content' => $content, 'wa_message_id' => $waMessageId ? mb_substr($waMessageId, 0, 100) : null,
                'status' => $ok ? 'sent' : 'failed', 'failure' => $ok ? null : mb_substr((string) $error, 0, 500),
            ]);
            $conv->forceFill(['last_message_at' => now(), 'last_message_preview' => $this->preview($content)])->save();
        } catch (\Throwable $e) {
            Log::warning('[baileys-chats] could not store an outbound message: ' . $e->getMessage());
        }
    }

    private function conversation(int $companyId, ?int $numberId, string $chatId): BaileysConversation
    {
        return BaileysConversation::firstOrCreate(
            ['company_id' => $companyId, 'number_id' => $numberId, 'chat_id' => $chatId],
            ['phone' => preg_replace('/\D/', '', explode('@', $chatId)[0])],
        );
    }

    private function preview(string $content): string
    {
        return mb_substr(trim(preg_replace('/\s+/', ' ', $content)), 0, 120);
    }

    /** What an agent should read for a payload: the text, the question with its options, or the media with its caption. */
    public function describe(array $payload): string
    {
        if (($payload['kind'] ?? null) === 'media') {
            return "🖼️ {$payload['type']}: {$payload['url']}" . (filled($payload['caption'] ?? null) ? "\n{$payload['caption']}" : '');
        }
        if (($payload['type'] ?? '') === 'interactive') {
            $i = $payload['interactive'] ?? [];
            $rows = $i['type'] === 'list'
                ? collect($i['action']['sections'] ?? [])->flatMap(fn ($s) => $s['rows'] ?? [])->pluck('title')
                : collect($i['action']['buttons'] ?? [])->pluck('reply.title');
            return trim(($i['body']['text'] ?? '') . $rows->map(fn ($t) => "\n• {$t}")->implode(''));
        }
        return (string) ($payload['text']['body'] ?? '');
    }
}
