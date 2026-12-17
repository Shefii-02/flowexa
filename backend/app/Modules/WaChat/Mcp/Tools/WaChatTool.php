<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Mcp\TeamzoTool;
use App\Models\Company;
use App\Models\User;
use App\Modules\WaChat\Exceptions\WaChatGatewayException;
use App\Modules\WaChat\Services\WaChatInboxService;
use App\Modules\WaChat\Services\WaChatSendService;
use Laravel\Mcp\Response;

/**
 * Shared by the WA Chat tools. A conversation is one chat on one of the company's sessions; its id is "{session_id}:{chat_id}",
 * e.g. "12:919800000001@c.us". The session part is checked against the caller's visible sessions on every call, so an id from
 * another company or a session this staff member cannot see is "Not found.".
 */
abstract class WaChatTool extends TeamzoTool
{
    /** "{session id}:{WhatsApp chat id}". */
    public const CONVERSATION_ID = '/^(\d+):([^\s:@]+@[a-z.]+)$/D';

    protected ?string $module = 'wa_chat';

    protected function inbox(): WaChatInboxService
    {
        return app(WaChatInboxService::class);
    }

    /** The company, or a refusal when WA Chat is not connected / its connection expired (what the portal's wa_chat.valid answers). */
    protected function company(User $user): Company|Response
    {
        $company = $user->company;
        if (!$company || !$company->wa_chat_token) {
            return Response::error(WaChatSendService::NOT_SET_UP);
        }
        if ($company->wa_chat_token_expired) {
            return Response::error('Your WA Chat connection has expired. Ask your administrator to renew it from the superadmin panel.');
        }

        return $company;
    }

    /**
     * Can a message be sent to this chat like in the inbox? Only a one-to-one chat (…@c.us, …@lid, …@s.whatsapp.net) or a group
     * (…@g.us). Never Status ("status@broadcast"), a broadcast list (…@broadcast) or a channel (…@newsletter): those are public posts or
     * free fan-outs that would escape the billed campaign path.
     */
    protected function messageable(string $chatId): bool
    {
        if (\App\Support\WaChatId::isIndividual($chatId) && str_contains($chatId, '@')) {
            return true;
        }
        [$user, $server] = array_pad(explode('@', trim($chatId), 2), 2, '');
        return strtolower($server) === 'g.us' && $user !== '' && strtolower($user) !== 'status';
    }

    /** @return array{0: int, 1: string} [session id, chat id] */
    protected function splitConversationId(string $id): array
    {
        preg_match(self::CONVERSATION_ID, $id, $m);
        return [(int) $m[1], $m[2]];
    }

    /**
     * One call to the open-wa gateway with the COMPANY's own key (never the admin key), so a tool can only ever reach this company's numbers.
     * @return array the decoded JSON body
     * @throws WaChatGatewayException with a sentence safe to show when the gateway refused or could not be reached
     */
    protected function gatewayCall(Company $company, string $method, string $path, array $query = [], array $body = [], int $timeout = 20): array
    {
        $base = rtrim((string) config('services.open_wa.base_url'), '/');
        if ($base === '' || !$company->wa_chat_token) {
            throw new WaChatGatewayException(WaChatSendService::NOT_SET_UP, 409);
        }
        try {
            $req = \Illuminate\Support\Facades\Http::withHeaders(['X-API-Key' => (string) $company->wa_chat_token])->timeout($timeout);
            $url = "{$base}/{$path}";
            $res = match ($method) {
                'GET'  => $req->get($url, $query),
                'POST' => $req->withQueryParameters($query)->post($url, $body),
                'PUT'  => $req->withQueryParameters($query)->put($url, $body),
                default => throw new \InvalidArgumentException("Unsupported method {$method}"),
            };
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new WaChatGatewayException('Could not reach the WhatsApp gateway.', 502);
        }
        if (!$res->successful()) {
            $msg = $res->json('message');
            $why = match ($res->status()) {
                403 => 'WhatsApp refused: this number is not an admin of that group.',
                404 => 'The gateway could not find that.',
                503 => 'WhatsApp did not answer in time. Try again in a moment.',
                default => is_string($msg) && $msg !== '' ? $msg : "The WhatsApp gateway could not do this (HTTP {$res->status()}).",
            };
            throw new WaChatGatewayException($why, $res->status());
        }

        return (array) $res->json();
    }

    /** A WhatsApp group id, e.g. 120363012345678901@g.us. */
    public const GROUP_ID = '/^[0-9A-Za-z._\-]+@g\.us$/D';

    /**
     * Runs one action of an existing portal controller as this user, so the portal's own rules and numbers are reused.
     * @return array{0:int,1:array} [HTTP status, decoded JSON body]
     */
    protected function viaController(User $user, string $controller, string $method, array $input = [], string $verb = 'GET', array $args = []): array
    {
        $previousUser = \Illuminate\Support\Facades\Auth::user();
        $previousRequest = app('request');
        $req = \Illuminate\Http\Request::create('/', $verb, $input);
        $req->setUserResolver(fn () => $user);
        \Illuminate\Support\Facades\Auth::setUser($user);
        app()->instance('request', $req);
        try {
            $res = app()->call([app($controller), $method], ['request' => $req] + $args);
        } finally {
            app()->instance('request', $previousRequest);
            $previousUser ? \Illuminate\Support\Facades\Auth::setUser($previousUser) : \Illuminate\Support\Facades\Auth::forgetGuards();
        }

        return [$res->getStatusCode(), (array) $res->getData(true)];
    }

    /**
     * The WhatsApp labels of one number and which chats carry each (WhatsApp Business only; an empty list otherwise).
     * One call for the labels, one per label for its chats (at most 30 labels, short timeouts; a label whose chats cannot be read is
     * marked partial instead of failing the whole call).
     * @return array<string,array{id:string,name:?string,color:?string,chats:array<int,string>,partial:bool}> keyed by label id
     */
    protected function labelIndex(Company $company, \App\Modules\WaChat\Models\WahaSession $session): array
    {
        $rows = $this->gatewayCall($company, 'GET', "sessions/{$session->session_name}/labels", [], [], 15);
        $out = [];
        foreach (array_slice(array_values(array_filter(is_array($rows['data'] ?? null) ? $rows['data'] : $rows, fn ($l) => is_array($l) && isset($l['id']))), 0, 30) as $l) {
            $id = (string) $l['id'];
            $entry = ['id' => $id, 'name' => $l['name'] ?? null, 'color' => $l['hexColor'] ?? null, 'chats' => [], 'partial' => false];
            try {
                $chats = $this->gatewayCall($company, 'GET', "sessions/{$session->session_name}/labels/" . rawurlencode($id) . '/chats', [], [], 10);
                $entry['chats'] = array_values(array_filter(array_map(fn ($c) => is_array($c) ? (string) ($c['id'] ?? '') : '', is_array($chats['data'] ?? null) ? $chats['data'] : $chats)));
            } catch (WaChatGatewayException) {
                $entry['partial'] = true;
            }
            $out[$id] = $entry;
        }

        return $out;
    }

    /** @param callable():(array|Response) $work */
    protected function gateway(callable $work): array|Response
    {
        try {
            return $work();
        } catch (WaChatGatewayException $e) {
            return Response::error($e->getMessage());
        }
    }

    protected function iso(mixed $ts): ?string
    {
        if (!is_numeric($ts) || (int) $ts <= 0) {
            return null;
        }
        $ts = (int) $ts;
        return \Illuminate\Support\Carbon::createFromTimestamp($ts > 100_000_000_000 ? intdiv($ts, 1000) : $ts)->toIso8601String();
    }
}
