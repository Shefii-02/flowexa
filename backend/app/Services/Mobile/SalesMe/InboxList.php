<?php

namespace App\Services\Mobile\SalesMe;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /app/sales/inbox?channel=all|wa_cloud|wa_chat|instagram|messenger|widget&offset&limit — every chat of MY leads on every channel, newest message first.
 * Each row: {channel, conversation_id, lead_id, name, phone, stage, followup_at, preview, at, unread, source_id}. `followup_at` is the lead's next open follow-up
 * (the app shows it instead of the plain stage). The app opens a row by `channel` (WA Cloud thread, Instagram / Messenger thread, widget chat, WA Chat → lead).
 * wa_chat has no message table on this side, so its rows are my WhatsApp-session leads ordered by last update.
 */
class InboxList
{
    public const CHANNELS = ['wa_cloud', 'wa_chat', 'instagram', 'messenger', 'widget'];

    public function page(User $u, Request $r): array
    {
        $only = in_array($r->query('channel'), self::CHANNELS, true) ? $r->query('channel') : null;
        $offset = max(0, (int) $r->query('offset', 0));
        $limit = min(50, max(1, (int) $r->query('limit', 20)));
        $need = $offset + $limit + 1;
        $rows = [];
        foreach (self::CHANNELS as $ch) {
            if ($only && $only !== $ch) {
                continue;
            }
            $rows = array_merge($rows, $this->safe(fn () => $this->{'rows' . str_replace('_', '', ucwords($ch, '_'))}($u, $need), []));
        }
        usort($rows, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));
        $slice = array_slice($rows, $offset, $limit + 1);

        return ['items' => $this->withLead(array_slice($slice, 0, $limit), (int) $u->company_id), 'has_more' => count($slice) > $limit];
    }

    /** Chats of my leads with unread messages, all channels (the Home Inbox badge). */
    public function unreadTotal(User $u): int
    {
        $wa = $this->safe(fn () => (int) DB::table('wa_conversations')->where('company_id', $u->company_id)->where('assigned_to', $u->id)->where('unread_count', '>', 0)->count(), 0);
        $social = $this->safe(fn () => (int) DB::table('instagram_conversations as c')->join('leads as l', 'l.id', '=', 'c.lead_id')
            ->where('c.company_id', $u->company_id)->where('l.assigned_to', $u->id)->whereNull('l.deleted_at')->where('c.unread_count', '>', 0)->count(), 0);

        return $wa + $social;
    }

    private function row(string $ch, $id, $leadId, $name, $phone, $preview, $at, $unread, $sourceId, ?string $stage = null): array
    {
        return ['channel' => $ch, 'conversation_id' => $id, 'lead_id' => $leadId ? (int) $leadId : null, 'name' => $name ?: $phone, 'phone' => $phone, 'stage' => $stage,
            'followup_at' => null, 'preview' => $preview, 'at' => $at, 'unread' => (int) $unread, 'source_id' => $sourceId];
    }

    private function rowsWaCloud(User $u, int $n): array
    {
        return DB::table('wa_conversations as c')->where('c.company_id', $u->company_id)->where('c.assigned_to', $u->id)->whereNotNull('c.last_message_at')
            ->selectRaw("c.id, c.phone, c.contact_name, c.last_message_at, c.unread_count, c.wa_phone_number_id,
                (select ct.name from contacts ct where ct.id = c.contact_id) as cname,
                (select l.id from leads l where l.contact_id = c.contact_id and l.deleted_at is null order by (l.assigned_to = ?) desc, l.id desc limit 1) as lead_id,
                (select m.type from wa_messages m where m.conversation_id = c.id order by m.id desc limit 1) as mtype,
                (select m.content from wa_messages m where m.conversation_id = c.id order by m.id desc limit 1) as mcontent", [$u->id])
            ->orderByDesc('c.last_message_at')->limit($n)->get()
            ->map(function ($c) {
                $j = json_decode((string) $c->mcontent, true);
                $text = is_array($j) ? ($j['body'] ?? $j['text'] ?? $j['caption'] ?? null) : null;

                return $this->row('wa_cloud', $c->id, $c->lead_id, $c->cname ?: $c->contact_name, $c->phone, $text ?: ($c->mtype && $c->mtype !== 'text' ? ucfirst($c->mtype) : ''), $c->last_message_at, $c->unread_count, $c->wa_phone_number_id);
            })->all();
    }

    private function rowsWaChat(User $u, int $n): array
    {
        return DB::table('leads as l')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->where('l.company_id', $u->company_id)->whereNull('l.deleted_at')->where('l.assigned_to', $u->id)
            ->where(fn ($q) => $q->where('l.origin_type', 'wa_session')->orWhere('l.source', 'wa_chat'))->whereNotIn('l.stage', ['enrolled', 'lost'])
            ->orderByDesc('l.updated_at')->limit($n)->get(['l.id', 'l.stage', 'l.updated_at', 'l.origin_id', 'c.name', 'c.phone'])
            ->map(fn ($l) => $this->row('wa_chat', $l->id, $l->id, $l->name, $l->phone, '', $l->updated_at, 0, $l->origin_id, $l->stage))->all();
    }

    private function social(User $u, int $n, string $channel, string $key): array
    {
        return DB::table('instagram_conversations as c')->join('instagram_accounts as a', 'a.id', '=', 'c.instagram_account_id')->join('leads as l', 'l.id', '=', 'c.lead_id')
            ->leftJoin('contacts as ct', 'ct.id', '=', 'l.contact_id')
            ->where('c.company_id', $u->company_id)->where('a.channel', $channel)->where('l.assigned_to', $u->id)->whereNull('l.deleted_at')->whereNotNull('c.last_message_at')
            ->orderByDesc('c.last_message_at')->limit($n)
            ->get(['c.id', 'c.lead_id', 'c.participant_username', 'c.last_message_preview', 'c.last_message_at', 'c.unread_count', 'c.instagram_account_id', 'ct.name', 'ct.phone', 'l.stage'])
            ->map(fn ($c) => $this->row($key, $c->id, $c->lead_id, $c->name ?: $c->participant_username, $c->phone, $c->last_message_preview, $c->last_message_at, $c->unread_count, $c->instagram_account_id, $c->stage))->all();
    }

    private function rowsInstagram(User $u, int $n): array
    {
        return $this->social($u, $n, 'instagram', 'instagram');
    }

    private function rowsMessenger(User $u, int $n): array
    {
        return $this->social($u, $n, 'facebook', 'messenger');
    }

    private function rowsWidget(User $u, int $n): array
    {
        return DB::table('widget_conversations as c')->join('chat_widgets as w', 'w.id', '=', 'c.chat_widget_id')->join('leads as l', 'l.id', '=', 'c.lead_id')
            ->leftJoin('contacts as ct', 'ct.id', '=', 'l.contact_id')
            ->where('w.company_id', $u->company_id)->where('l.assigned_to', $u->id)->whereNull('l.deleted_at')->whereNotNull('c.last_message_at')
            ->orderByDesc('c.last_message_at')->limit($n)
            ->get(['c.id', 'c.lead_id', 'c.visitor_name', 'c.visitor_phone', 'c.last_message_at', 'c.chat_widget_id', 'ct.name', 'ct.phone', 'l.stage'])
            ->map(fn ($c) => $this->row('widget', $c->id, $c->lead_id, $c->name ?: $c->visitor_name, $c->phone ?: $c->visitor_phone, '', $c->last_message_at, 0, $c->chat_widget_id, $c->stage))->all();
    }

    /** Fill stage + next open follow-up from the lead. */
    private function withLead(array $items, int $cid): array
    {
        $ids = array_values(array_unique(array_filter(array_column($items, 'lead_id'))));
        if (!$ids) {
            return $items;
        }
        $stages = $this->safe(fn () => DB::table('leads')->whereIn('id', $ids)->pluck('stage', 'id')->all(), []);
        $fu = $this->safe(fn () => DB::table('crm_tasks')->where('company_id', $cid)->whereIn('lead_id', $ids)->where('type', 'followup')->where('status', 'open')
            ->groupBy('lead_id')->pluck(DB::raw('min(due_at)'), 'lead_id')->all(), []);
        foreach ($items as &$i) {
            $lid = $i['lead_id'];
            $i['stage'] = $lid ? ($stages[$lid] ?? $i['stage']) : $i['stage'];
            $i['followup_at'] = $lid ? ($fu[$lid] ?? null) : null;
        }

        return $items;
    }

    private function safe(callable $f, mixed $fallback): mixed
    {
        try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; }
    }
}
