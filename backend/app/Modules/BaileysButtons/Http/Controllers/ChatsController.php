<?php

namespace App\Modules\BaileysButtons\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\BaileysButtons\Models\BaileysConversation;
use App\Modules\BaileysButtons\Models\BaileysMessage;
use App\Modules\BaileysButtons\Models\BaileysNumber;
use Illuminate\Http\Request;

/** Flow Chat Button → Chats: the conversations of the company's Baileys numbers (read-only for now). */
class ChatsController extends Controller
{
    private const PAGE = 50;

    private function conversation(Request $r, int $id): BaileysConversation
    {
        return BaileysConversation::where('company_id', $r->user()->company_id)->findOrFail($id);
    }

    public function index(Request $r)
    {
        $cid = $r->user()->company_id;
        $base = BaileysConversation::where('company_id', $cid)->when($r->filled('number_id'), fn ($q) => $q->where('number_id', (int) $r->input('number_id')));
        $term = trim((string) $r->input('search', ''));
        $list = (clone $base)->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('phone', 'like', "%{$term}%")->orWhere('contact_name', 'like', "%{$term}%")))
            ->orderByDesc('last_message_at')->orderByDesc('id')->paginate(30);

        $labels = BaileysNumber::where('company_id', $cid)->pluck('label', 'id');
        $list->getCollection()->transform(fn ($c) => $c->toArray() + ['number_label' => $labels[$c->number_id] ?? null]);

        return response()->json($list->toArray() + ['unread_total' => (int) (clone $base)->sum('unread_count')]);
    }

    public function messages(Request $r, int $id)
    {
        $conv = $this->conversation($r, $id);
        $rows = BaileysMessage::where('conversation_id', $conv->id)
            ->when($r->filled('before'), fn ($q) => $q->where('id', '<', (int) $r->input('before')))
            ->orderByDesc('id')->limit(self::PAGE + 1)->get();
        $more = $rows->count() > self::PAGE;
        return response()->json(['conversation' => $conv, 'messages' => $rows->take(self::PAGE)->reverse()->values(), 'has_more' => $more]);
    }

    public function read(Request $r, int $id)
    {
        $conv = $this->conversation($r, $id);
        $conv->forceFill(['unread_count' => 0])->save();
        return response()->json(['ok' => true]);
    }
}
