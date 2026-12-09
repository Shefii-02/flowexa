<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** GET /inbox/counts — messages waiting per channel, for the Inbox hub cards. Company-wide numbers (cached briefly); a channel that fails shows no count. */
class InboxCountsController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $cid = (int) auth()->user()->company_id;
        return response()->json(Cache::remember("inbox_counts:{$cid}", 20, function () use ($cid) {
            $safe = function (callable $f) { try { return (int) $f(); } catch (\Throwable) { return null; } };
            $ig = fn (string $ch) => DB::table('instagram_conversations as c')->join('instagram_accounts as a', 'a.id', '=', 'c.instagram_account_id')
                ->where('c.company_id', $cid)->where('a.channel', $ch)->where('c.status', 'open')->sum('c.unread_count');
            return [
                'wa_cloud' => $safe(fn () => DB::table('wa_conversations')->where('company_id', $cid)->whereIn('status', ['open', 'pending'])->sum('unread_count')),
                'instagram' => $safe(fn () => $ig('instagram')),
                'messenger' => $safe(fn () => $ig('facebook')),
                'website' => $safe(fn () => DB::table('widget_conversations')->where('company_id', $cid)->where('case_status', 'unread')->count()),
            ];
        }));
    }
}
