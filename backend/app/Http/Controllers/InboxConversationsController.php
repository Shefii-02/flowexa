<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /inbox/conversations?channel=&unread=1&search= — ONE list of the latest conversations across WhatsApp Cloud, Instagram, Messenger and Website
 * chat, newest activity first. (WhatsApp Chat is read live from the gateway and is not in this database, so it stays its own page.)
 * Each channel only appears for people who may open it, and a channel that fails is skipped instead of breaking the list. Opening a row goes to that
 * channel's own inbox, where the reply tools live.
 */
class InboxConversationsController extends Controller
{
    private const CHANNELS = [
        'wa_cloud'  => ['WhatsApp Cloud', '/wa-cloud/inbox', ['wa_cloud.view']],
        'instagram' => ['Instagram', '/instagram/inbox', ['instagram.view']],
        'messenger' => ['Messenger', '/messenger/inbox', ['instagram.view']],
        'website'   => ['Website chat', '/website-widget/chats', ['widget_chat.handle', 'widget_chat.review']],
    ];

    public function __invoke(Request $request): JsonResponse
    {
        $u = auth()->user();
        $cid = (int) $u->company_id;
        $only = (string) $request->query('channel', '');
        $unreadOnly = $request->boolean('unread');
        $term = trim((string) $request->query('search', ''));
        $per = 40;

        $channels = array_filter(self::CHANNELS, fn ($c, $k) => ($only === '' || $only === $k) && ($u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission($c[2])), ARRAY_FILTER_USE_BOTH);
        $safe = function (callable $f) { try { return $f(); } catch (\Throwable $e) { report($e); return collect(); } };
        $like = fn ($q, array $cols) => $term === '' ? $q : $q->where(function ($w) use ($cols, $term) { foreach ($cols as $c) { $w->orWhere($c, 'like', "%{$term}%"); } });
        $rows = collect();

        if (isset($channels['wa_cloud'])) {
            $rows = $rows->merge($safe(fn () => $like(DB::table('wa_conversations as c')->leftJoin('users as a', 'a.id', '=', 'c.assigned_to')->where('c.company_id', $cid)->whereIn('c.status', ['open', 'pending'])
                ->when($unreadOnly, fn ($q) => $q->where('c.unread_count', '>', 0)), ['c.contact_name', 'c.phone'])
                ->orderByDesc('c.last_message_at')->limit($per)->get(['c.id', 'c.contact_name', 'c.phone', 'c.unread_count', 'c.last_message_at', 'c.status', 'a.name as assignee'])
                ->map(fn ($r) => ['channel' => 'wa_cloud', 'id' => $r->id, 'name' => $r->contact_name ?: $r->phone, 'sub' => $r->contact_name ? $r->phone : null, 'preview' => null, 'unread' => (int) $r->unread_count, 'at' => $r->last_message_at, 'status' => $r->status, 'assignee' => $r->assignee])));
        }
        foreach (['instagram', 'messenger'] as $ch) {
            if (!isset($channels[$ch])) { continue; }
            $rows = $rows->merge($safe(fn () => $like(DB::table('instagram_conversations as c')->join('instagram_accounts as a', 'a.id', '=', 'c.instagram_account_id')->where('c.company_id', $cid)->where('a.channel', $ch === 'messenger' ? 'facebook' : 'instagram')
                ->where('c.status', 'open')->when($unreadOnly, fn ($q) => $q->where('c.unread_count', '>', 0)), ['c.participant_username', 'c.participant_id', 'c.last_message_preview'])
                ->orderByDesc('c.last_message_at')->limit($per)->get(['c.id', 'c.participant_username', 'c.participant_id', 'c.unread_count', 'c.last_message_preview', 'c.last_message_at', 'c.status', 'a.username as account'])
                ->map(fn ($r) => ['channel' => $ch, 'id' => $r->id, 'name' => $r->participant_username ? '@' . ltrim($r->participant_username, '@') : $r->participant_id, 'sub' => $r->account ? 'via @' . ltrim($r->account, '@') : null, 'preview' => $r->last_message_preview, 'unread' => (int) $r->unread_count, 'at' => $r->last_message_at, 'status' => $r->status, 'assignee' => null])));
        }
        if (isset($channels['website'])) {
            $rows = $rows->merge($safe(fn () => $like(DB::table('widget_conversations as c')->leftJoin('users as a', 'a.id', '=', 'c.assigned_user_id')->where('c.company_id', $cid)->where('c.status', '!=', 'closed')
                ->when($unreadOnly, fn ($q) => $q->where('c.case_status', 'unread')), ['c.visitor_name', 'c.visitor_phone', 'c.visitor_email'])
                ->orderByDesc('c.last_message_at')->limit($per)->get(['c.id', 'c.visitor_name', 'c.visitor_phone', 'c.visitor_email', 'c.case_status', 'c.last_message_at', 'c.status', 'a.name as assignee'])
                ->map(fn ($r) => ['channel' => 'website', 'id' => $r->id, 'name' => $r->visitor_name ?: 'Website visitor', 'sub' => $r->visitor_phone ?: $r->visitor_email, 'preview' => null, 'unread' => $r->case_status === 'unread' ? 1 : 0, 'at' => $r->last_message_at, 'status' => $r->status, 'assignee' => $r->assignee])));
        }

        $rows = $rows->sortByDesc(fn ($r) => (string) $r['at'])->take($per)->values()->map(function ($r) {
            [$label, $to] = self::CHANNELS[$r['channel']]; return $r + ['channel_label' => $label, 'to' => $to . '?c=' . $r['id']];
        });
        return response()->json(['data' => $rows, 'channels' => collect($channels)->map(fn ($c, $k) => ['key' => $k, 'label' => $c[0]])->values(), 'total_unread' => (int) $rows->sum('unread')]);
    }
}
