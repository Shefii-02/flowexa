<?php

namespace App\Modules\BaileysButtons\Services;

use App\Modules\BaileysButtons\Models\BaileysNode;
use Illuminate\Support\Collection;

/**
 * Turns a Baileys flow node into Cloud-style payloads, the shape the button gateway's /send/interactive accepts.
 * Pure: no network or database. A media node comes back as a descriptor (kind=media) for the gateway's /send/media.
 */
class BaileysMessageBuilder
{
    public const FALLBACK_BODY = 'Please choose an option:';

    /** @return list<array<string,mixed>> */
    public function build(BaileysNode $node, Collection $children, string $to): array
    {
        $body = trim((string) $node->message);

        return match ($node->type) {
            'text', 'capture' => $body === '' ? [] : [$this->text($to, $body)],   // a message-less step just carries on
            'media'           => [['kind' => 'media', 'to' => $to, 'type' => $node->media_type, 'url' => $node->media_url, 'caption' => $body !== '' ? $body : null]],
            'button'          => $children->isEmpty() ? [] : [$this->buttons($to, $body, $children->take(3))],
            'list'            => $children->isEmpty() ? [] : [$this->list($to, $body, $children->take(10))],
            default           => [],   // delay: nothing to send
        };
    }

    private function text(string $to, string $body): array
    {
        return ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text', 'text' => ['body' => $body]];
    }

    private function buttons(string $to, string $body, Collection $kids): array
    {
        return $this->interactive($to, [
            'type'   => 'button',
            'body'   => ['text' => $body !== '' ? $body : self::FALLBACK_BODY],
            'action' => ['buttons' => $kids->values()->map(fn ($k) => ['type' => 'reply', 'reply' => ['id' => (string) $k->reply_id, 'title' => mb_substr((string) $k->title, 0, 20)]])->all()],
        ]);
    }

    private function list(string $to, string $body, Collection $kids): array
    {
        return $this->interactive($to, [
            'type'   => 'list',
            'body'   => ['text' => $body !== '' ? $body : self::FALLBACK_BODY],
            'action' => ['button' => 'Options', 'sections' => [['rows' => $kids->values()->map(fn ($k) => ['id' => (string) $k->reply_id, 'title' => mb_substr((string) $k->title, 0, 24)])->all()]]],
        ]);
    }

    private function interactive(string $to, array $interactive): array
    {
        return ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'interactive', 'interactive' => $interactive];
    }
}
