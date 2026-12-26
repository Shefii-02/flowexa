<?php

namespace App\Modules\BaileysButtons\Services;

use App\Modules\BaileysButtons\Models\BaileysConversation;
use App\Modules\BaileysButtons\Models\BaileysMessage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Writes the Flow Chat Button → Chats history. Logging is additive: it must NEVER break receiving or sending a message,
 * so every failure is swallowed (and noted in the Laravel log).
 */
class ChatLog
{
    private const MAX_CONTENT = 4000;

    /** A customer's message (typed text, or a tapped button / list row) on a Baileys number. Safe to call twice with the same message id. */
    public function inbound(int $companyId, ?int $numberId, string $chatId, string $content, string $type, string $messageId, ?string $name = null): void
    {
        if (!$this->isOneToOne($chatId)) { return; }
        try {
            $conv = $this->conversation($companyId, $numberId, $chatId);
            $key = $messageId !== '' ? mb_substr($messageId, 0, 100) : null;
            if ($key !== null && BaileysMessage::where('conversation_id', $conv->id)->where('direction', 'in')->where('wa_message_id', $key)->exists()) { return; }

            try {
                BaileysMessage::create([
                    'conversation_id' => $conv->id, 'company_id' => $companyId, 'number_id' => $numberId, 'direction' => 'in', 'sender' => 'customer',
                    'type' => mb_substr($type, 0, 20), 'content' => mb_substr($content, 0, self::MAX_CONTENT), 'wa_message_id' => $key, 'inbound_key' => $key, 'status' => 'received',
                ]);
            } catch (QueryException $e) {
                if ($key !== null && BaileysMessage::where('number_id', $numberId)->where('inbound_key', $key)->exists()) { return; }   // a concurrent copy of the same message won the race
                throw $e;
            }
            // one atomic statement: two simultaneous messages both count, and a "mark read" in between is not overwritten with a stale number
            $update = ['last_message_at' => now(), 'last_message_preview' => $this->preview($content), 'unread_count' => DB::raw('unread_count + 1'), 'updated_at' => now()];
            if ($name) { $update['contact_name'] = mb_substr($name, 0, 150); }
            BaileysConversation::whereKey($conv->id)->update($update);
        } catch (\Throwable $e) {
            Log::warning('[baileys-chats] could not store an inbound message: ' . $e->getMessage());
        }
    }

    /** A message a flow or survey sent from the number (Cloud-style payload, or a media descriptor). */
    public function outbound(int $companyId, ?int $numberId, string $chatId, array $payload, bool $ok, ?string $error = null, ?string $waMessageId = null): void
    {
        if (!$this->isOneToOne($chatId)) { return; }
        try {
            $conv = $this->conversation($companyId, $numberId, $chatId);
            $content = mb_substr($this->describe($payload), 0, self::MAX_CONTENT);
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

    /** Chats with a person: not groups, status updates, broadcast lists or newsletters (their captions would pile up as fake conversations). */
    private function isOneToOne(string $chatId): bool
    {
        return (bool) preg_match('/@(s\.whatsapp\.net|lid)$/', $chatId);
    }

    private function conversation(int $companyId, ?int $numberId, string $chatId): BaileysConversation
    {
        $keys = ['company_id' => $companyId, 'number_id' => $numberId, 'chat_id' => $chatId];
        try {
            return BaileysConversation::firstOrCreate($keys, ['phone' => mb_substr(preg_replace('/\D/', '', explode('@', $chatId)[0]), 0, 40)]);
        } catch (QueryException $e) {   // two first messages from a new chat at once: the other request created it
            return BaileysConversation::where($keys)->first() ?? throw $e;
        }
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
