<?php

namespace App\Modules\WaChat\Services;

use App\Models\Company;
use App\Models\User;
use App\Modules\WaChat\Exceptions\WaChatGatewayException;
use App\Modules\WaChat\Models\WahaSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

/**
 * Server-side read of the WA Chat inbox, the same data the portal's Chats page reads from the open-wa gateway with the company key:
 *   sessions → GET /waha/sessions (company's own, narrowed by StaffAccountAccess unless wa_chat.sessions.view_all),
 *   chats    → GET {gateway}/sessions/{session}/chats,
 *   messages → GET {gateway}/sessions/{session}/messages?chatId=…&limit=….
 */
class WaChatInboxService
{
    /** The sessions this user may see, as WahaSessionController::index lists them. @return Collection<int, WahaSession> */
    public function visibleSessions(User $user): Collection
    {
        return $this->visibleQuery($user)->orderBy('id')->get();
    }

    /** One session the user may see; another company's or a hidden one is "not found". @throws \Illuminate\Database\Eloquent\ModelNotFoundException */
    public function visibleSession(User $user, int $id): WahaSession
    {
        return $this->visibleQuery($user)->whereKey($id)->firstOrFail();
    }

    /** @return array<int, array> the gateway's chat summaries (id, name, isGroup, kind, unreadCount, timestamp, lastMessage) */
    public function chats(Company $company, WahaSession $session): array
    {
        $rows = $this->get($company, "sessions/{$session->session_name}/chats", [], 15);
        return array_values(array_filter(is_array($rows['data'] ?? null) ? $rows['data'] : $rows, 'is_array'));
    }

    /** @return array{messages: array<int, array>, total: int} */
    public function messages(Company $company, WahaSession $session, string $chatId, int $limit): array
    {
        $json = $this->get($company, "sessions/{$session->session_name}/messages", ['chatId' => $chatId, 'limit' => $limit], 10);
        $rows = array_values(array_filter((array) ($json['messages'] ?? []), 'is_array'));

        return ['messages' => $rows, 'total' => (int) ($json['total'] ?? count($rows))];
    }

    private function visibleQuery(User $user)
    {
        $allowed = $user->allowedAccountIds('wa_session');

        return WahaSession::where('company_id', $user->company_id)
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed));
    }

    private function get(Company $company, string $path, array $query, int $timeout): array
    {
        $base = rtrim((string) config('services.open_wa.base_url'), '/');
        if ($base === '' || !$company->wa_chat_token) {
            throw new WaChatGatewayException(WaChatSendService::NOT_SET_UP, 409);
        }
        try {
            $res = Http::withHeaders(['X-API-Key' => (string) $company->wa_chat_token])->timeout($timeout)->get("{$base}/{$path}", $query);
        } catch (\Throwable) {
            throw new WaChatGatewayException('Could not reach the WhatsApp gateway.', 502);
        }
        if (!$res->successful()) {
            throw new WaChatGatewayException("The WhatsApp gateway could not read this (HTTP {$res->status()}).", 502);
        }

        return (array) $res->json();
    }
}
