<?php

namespace App\Modules\WaChat\Services;

use App\Models\Company;
use App\Models\Contact;
use App\Modules\WaChat\Exceptions\WaChatGatewayException;
use App\Modules\WaChat\Models\WahaSession;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp labels (the coloured tags of a WhatsApp Business number) on a contact's chat, in each of the company's WA Chat sessions — read and
 * changed through the chat gateway, so what staff tick in Teamzo is the same label on the phone. Labels belong to a session (a number): the same
 * contact can sit in several sessions and carry different labels in each.
 *
 * The gateway can only CREATE a label on its Baileys engine; on whatsapp-web.js it can list, add and remove the ones that already exist.
 */
class WaLabelService
{
    private function base(): string
    {
        return rtrim(preg_replace('#/api/?$#', '', (string) config('services.open_wa.base_url')), '/');
    }

    private function http(Company $company)
    {
        $token = (string) $company->wa_chat_token;
        if ($token === '' || !config('services.open_wa.base_url')) {
            throw new WaChatGatewayException(WaChatSendService::NOT_SET_UP, 409);
        }

        return Http::withHeaders(['X-API-Key' => $token])->timeout(8)->connectTimeout(4);
    }

    private function url(WahaSession $s, string $path = ''): string
    {
        return "{$this->base()}/api/sessions/{$s->session_name}/labels{$path}";
    }

    /** Every label of the session. @return array<int,array{id:string,name:string,color:?string}> */
    public function labels(Company $company, WahaSession $session): array
    {
        $res = $this->http($company)->get($this->url($session));
        $this->check($res, 'The labels could not be loaded');

        return $this->shape((array) $res->json());
    }

    /** The labels one chat carries, or null when the gateway has no such chat. @return array<int,array{id:string,name:string,color:?string}>|null */
    public function chatLabels(Company $company, WahaSession $session, string $chatId): ?array
    {
        try {
            $res = $this->http($company)->get($this->url($session, '/chat/' . rawurlencode($chatId)));
        } catch (\Throwable) {
            return null;
        }

        return $res->successful() ? $this->shape((array) $res->json()) : null;
    }

    /** The chat id this contact is under in this session (the first candidate the gateway knows), with its labels. @return array{0:string,1:array}|null */
    public function findChat(Company $company, WahaSession $session, Contact $contact): ?array
    {
        foreach ($this->chatCandidates($contact) as $chatId) {
            $labels = $this->chatLabels($company, $session, $chatId);
            if ($labels !== null) { return [$chatId, $labels]; }
        }

        return null;
    }

    public function add(Company $company, WahaSession $session, string $chatId, string $labelId): void
    {
        $this->check($this->http($company)->post($this->url($session, '/chat/' . rawurlencode($chatId)), ['labelId' => $labelId]), 'The label could not be added');
    }

    public function remove(Company $company, WahaSession $session, string $chatId, string $labelId): void
    {
        $this->check($this->http($company)->delete($this->url($session, '/chat/' . rawurlencode($chatId) . '/' . rawurlencode($labelId))), 'The label could not be removed');
    }

    /** Creates a label (Baileys engine only) and returns its id. @param array<int,array{id:string}> $existing */
    public function create(Company $company, WahaSession $session, string $name, array $existing): string
    {
        $next = 1 + max(0, ...array_map(fn ($l) => (int) $l['id'], $existing ?: [['id' => 0]]));
        $res = $this->http($company)->put($this->url($session, '/' . $next), ['name' => mb_substr($name, 0, 100)]);
        if ($res->status() === 501) {
            throw new WaChatGatewayException('This WhatsApp connection cannot create new labels. Create the label in the WhatsApp Business app on the phone, then tick it here.', 422);
        }
        $this->check($res, 'The label could not be created');

        return (string) $next;
    }

    /** @return string[] */
    public function chatCandidates(Contact $c): array
    {
        $digits = preg_replace('/\D+/', '', (string) $c->phone);
        $ids = [];
        if ($c->wa_id) { $ids[] = $c->wa_id; }
        if ($digits !== '') {
            $ids = array_merge($ids, $c->phoneLooksReal() ? ["{$digits}@c.us", "{$digits}@lid"] : ["{$digits}@lid", "{$digits}@c.us"]);
        }
        foreach ((array) ($c->phone_aliases ?? []) as $a) {
            $ids[] = preg_replace('/\D+/', '', (string) $a) . '@lid';
        }

        return array_values(array_unique(array_filter($ids)));
    }

    private function check($res, string $fallback): void
    {
        if ($res->successful()) { return; }
        $msg = $res->json('message');
        $msg = is_array($msg) ? implode(' ', array_map('strval', $msg)) : (string) $msg;
        throw new WaChatGatewayException(trim($msg) !== '' && mb_strlen(trim($msg)) > 3 ? $msg : "{$fallback} (gateway answered HTTP {$res->status()}).", $res->status() === 501 ? 422 : 422);
    }

    /** @return array<int,array{id:string,name:string,color:?string}> */
    private function shape(array $rows): array
    {
        return array_values(array_map(fn ($l) => ['id' => (string) ($l['id'] ?? ''), 'name' => (string) ($l['name'] ?? ''), 'color' => $l['hexColor'] ?? $l['color'] ?? null], array_filter($rows, 'is_array')));
    }
}
