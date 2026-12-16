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
