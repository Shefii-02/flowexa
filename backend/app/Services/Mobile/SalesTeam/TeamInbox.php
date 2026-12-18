<?php

namespace App\Services\Mobile\SalesTeam;

use App\Models\Company;
use App\Models\User;
use App\Modules\WaChat\Exceptions\WaChatGatewayException;
use App\Modules\WaChat\Services\WaChatInboxService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Unread inbox numbers for the Team Home, one block per channel: WA Chat · WA Cloud · Instagram · Messenger · Website widget.
 *   unit "messages"      unread messages (WA Chat, WA Cloud, Instagram, Messenger keep a counter)
 *   unit "conversations" chats waiting for staff (the website widget keeps no message counter, only the "unread: waiting for staff" case state)
 * Scope: WA Cloud / Instagram / Messenger / widget = conversations of the people I lead (the whole company for an owner / admin);
 * WA Chat = the sessions I am allowed to open (its unread counts live in the WhatsApp gateway, per chat, not per staff).
 * A channel that cannot be read right now comes back `available: false` instead of failing the panel. Cached for a minute.
 */
class TeamInbox
{
    public const CACHE_SECONDS = 60;

    /** @return array{total_unread:int, channels:list<array<string,mixed>>} */
    public function summary(User $u, TeamScope $s): array
    {
        return Cache::remember("sales-team-inbox:{$u->company_id}:{$u->id}", self::CACHE_SECONDS, fn () => $this->build($u, $s));
    }

    public function build(User $u, TeamScope $s): array
    {
        $ids = $s->ids();                 // null = everyone
        $staffIds = $s->staffIds();
        $cid = $s->companyId();

        $channels = [
            $this->waChat($u, $cid),
            $this->channel('wa_cloud', 'WA Cloud', 'messages', fn () => $this->waCloud($cid, $ids, $staffIds)),
            $this->channel('instagram', 'Instagram', 'messages', fn () => $this->social($cid, 'instagram', $ids, $staffIds)),
            $this->channel('messenger', 'Messenger', 'messages', fn () => $this->social($cid, 'facebook', $ids, $staffIds)),
            $this->channel('widget', 'Website widget', 'conversations', fn () => $this->widget($cid, $ids, $staffIds)),
        ];

        return ['total_unread' => (int) array_sum(array_column($channels, 'unread')), 'channels' => $channels];
    }

    /** @param callable():list<array{id:mixed,label:string,unread:int,chats:int}> $sources */
    private function channel(string $key, string $label, string $unit, callable $sources): array
    {
        try {
            $src = $sources();
            $available = true;
        } catch (\Throwable $e) {
            report($e);
            $src = [];
            $available = false;
        }

        return $this->pack($key, $label, $unit, $src, $available);
    }

    private function pack(string $key, string $label, string $unit, array $sources, bool $available): array
    {
        return ['key' => $key, 'label' => $label, 'unit' => $unit, 'available' => $available,
            'unread' => (int) array_sum(array_column($sources, 'unread')), 'chats' => (int) array_sum(array_column($sources, 'chats')), 'sources' => $sources];
    }

    private function waCloud(int $cid, ?array $ids, array $staffIds): array
    {
        return DB::table('wa_conversations as c')->leftJoin('wa_phone_numbers as p', 'p.id', '=', 'c.wa_phone_number_id')
            ->where('c.company_id', $cid)->where('c.unread_count', '>', 0)
            ->when($ids !== null, fn ($q) => $q->whereIn('c.assigned_to', $staffIds ?: [0]))
            ->groupBy('c.wa_phone_number_id', 'p.label', 'p.display_number')
            ->get(['c.wa_phone_number_id as id', 'p.label', 'p.display_number', DB::raw('sum(c.unread_count) as unread'), DB::raw('count(*) as chats')])
            ->map(fn ($r) => ['id' => $r->id, 'label' => $r->label ?: ($r->display_number ?: 'WhatsApp number'), 'unread' => (int) $r->unread, 'chats' => (int) $r->chats])->all();
    }

    /** Instagram and Messenger share a table; `channel` is instagram | facebook. A conversation counts for the team when its lead is theirs. */
    private function social(int $cid, string $channel, ?array $ids, array $staffIds): array
    {
        return DB::table('instagram_conversations as c')->join('instagram_accounts as a', 'a.id', '=', 'c.instagram_account_id')
            ->leftJoin('leads as l', 'l.id', '=', 'c.lead_id')
            ->where('c.company_id', $cid)->where('a.channel', $channel)->where('c.unread_count', '>', 0)
            ->when($ids !== null, fn ($q) => $q->whereIn('l.assigned_to', $staffIds ?: [0])->whereNull('l.deleted_at'))
            ->groupBy('c.instagram_account_id', 'a.username')
            ->get(['c.instagram_account_id as id', 'a.username', DB::raw('sum(c.unread_count) as unread'), DB::raw('count(*) as chats')])
            ->map(fn ($r) => ['id' => $r->id, 'label' => $r->username ?: 'Account', 'unread' => (int) $r->unread, 'chats' => (int) $r->chats])->all();
    }

    /** Website widget: chats whose case is "unread" = a visitor is waiting for staff. */
    private function widget(int $cid, ?array $ids, array $staffIds): array
    {
        return DB::table('widget_conversations as c')->join('chat_widgets as w', 'w.id', '=', 'c.chat_widget_id')
            ->leftJoin('leads as l', 'l.id', '=', 'c.lead_id')
            ->where('w.company_id', $cid)->where('c.case_status', 'unread')
            ->when($ids !== null, fn ($q) => $q->whereIn('l.assigned_to', $staffIds ?: [0])->whereNull('l.deleted_at'))
            ->groupBy('c.chat_widget_id', 'w.name')
            ->get(['c.chat_widget_id as id', 'w.name', DB::raw('count(*) as chats')])
            ->map(fn ($r) => ['id' => $r->id, 'label' => $r->name ?: 'Website widget', 'unread' => (int) $r->chats, 'chats' => (int) $r->chats])->all();
    }

    /** WA Chat: read from the gateway session by session. When the gateway is unreachable the rest are skipped and the channel is `available: false`. */
    private function waChat(User $u, int $cid): array
    {
        $sources = [];
        $available = true;
        try {
            $inbox = app(WaChatInboxService::class);
            $company = Company::find($cid);
            foreach ($inbox->visibleSessions($u) as $session) {
                $chats = $inbox->chats($company, $session);
                $unread = (int) array_sum(array_map(fn ($c) => max(0, (int) ($c['unreadCount'] ?? 0)), $chats));
                $sources[] = ['id' => $session->id, 'label' => $session->display_name ?: $session->session_name, 'unread' => $unread,
                    'chats' => count(array_filter($chats, fn ($c) => (int) ($c['unreadCount'] ?? 0) > 0))];
            }
        } catch (WaChatGatewayException) {
            $available = false;   // not set up, or the gateway did not answer: no point asking the other sessions
        } catch (\Throwable $e) {
            report($e);
            $available = false;
        }

        return $this->pack('wa_chat', 'WA Chat', 'messages', array_values(array_filter($sources, fn ($x) => $x['unread'] > 0)), $available);
    }
}
