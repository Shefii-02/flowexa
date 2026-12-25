<?php

namespace App\Modules\Flow\Support;

use Illuminate\Support\Facades\Http;

/**
 * Thin HTTP client for the Baileys button gateway (button-gateway/). The flow builder's Cloud-style payloads are handed over as they are;
 * the gateway turns them into real buttons / a list, or a numbered text when the number cannot show buttons.
 */
class BaileysGatewayClient
{
    private function http()
    {
        return Http::baseUrl(rtrim((string) config('services.baileys_gateway.url'), '/'))
            ->withHeaders(['X-API-Key' => (string) config('services.baileys_gateway.key')])
            ->acceptJson()->timeout(20);
    }

    /** @return array{ok: bool, messageId: ?string, mode: ?string, error: ?string} */
    public function sendInteractive(string $sessionId, string $to, array $cloudPayload): array
    {
        $res = $this->http()->post("/sessions/{$sessionId}/send/interactive", ['to' => $to, 'payload' => $cloudPayload]);
        return $this->result($res);
    }

    /** @return array{ok: bool, messageId: ?string, mode: ?string, error: ?string} */
    public function sendText(string $sessionId, string $to, string $text): array
    {
        return $this->result($this->http()->post("/sessions/{$sessionId}/send/text", ['to' => $to, 'text' => $text]));
    }

    /** @return array{ok: bool, messageId: ?string, mode: ?string, error: ?string} */
    public function sendMedia(string $sessionId, string $to, string $type, string $url, ?string $caption = null): array
    {
        return $this->result($this->http()->post("/sessions/{$sessionId}/send/media", array_filter(['to' => $to, 'type' => $type, 'url' => $url, 'caption' => $caption], fn ($v) => $v !== null)));
    }

    public function startSession(string $sessionId, ?string $phone = null): bool { return $this->http()->post('/sessions', array_filter(['id' => $sessionId, 'phone' => $phone], fn ($v) => $v !== null))->successful(); }
    public function session(string $sessionId): array { $r = $this->http()->get("/sessions/{$sessionId}"); return $r->successful() ? $r->json() : ['ok' => false, 'state' => 'none', 'qr' => null]; }
    /** Same as session() but gives up after 3 s — for pages that list several numbers and must not hang on a stuck gateway. */
    public function sessionQuick(string $sessionId): array { $r = $this->http()->timeout(3)->get("/sessions/{$sessionId}"); return $r->successful() ? $r->json() : ['ok' => false, 'state' => 'none', 'qr' => null]; }
    public function removeSession(string $sessionId): bool { return $this->http()->delete("/sessions/{$sessionId}")->successful(); }

    private function result($res): array
    {
        return ['ok' => $res->successful() && (bool) $res->json('ok'), 'messageId' => $res->json('messageId'), 'mode' => $res->json('mode'), 'error' => $res->successful() ? null : ($res->json('error') ?? 'gateway error ' . $res->status())];
    }
}
