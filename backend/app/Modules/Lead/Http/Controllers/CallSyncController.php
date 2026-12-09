<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * POST /leads/call-sync — the phone's own call history (Android), sent by the mobile app: every call with one of MY leads' numbers becomes a call
 * logged on that lead (direction, how long, answered or not). Numbers that are not my leads are ignored (and never stored). Safe to send twice.
 */
class CallSyncController extends Controller
{
    public function __invoke(Request $r): JsonResponse
    {
        $d = $r->validate([
            'calls' => 'required|array|max:300',
            'calls.*.number' => 'required|string|max:32',
            'calls.*.type' => 'required|in:incoming,outgoing,missed',
            'calls.*.duration' => 'nullable|integer|min:0|max:86400',
            'calls.*.at' => 'required|date',
        ]);
        $u = auth()->user(); $cid = (int) $u->company_id;
        $mine = $u->hasPermission('leads.view_all') ? null : array_map('intval', $u->leadOwnerIds());
        $logged = 0; $skipped = 0;

        foreach ($d['calls'] as $c) {
            $at = Carbon::parse($c['at']);
            if ($at->isFuture() || $at->lt(now()->subDays(7))) { $skipped++; continue; }   // a week back at most — a first sync must not flood old history
            $digits = preg_replace('/\D+/', '', $c['number']);
            if (strlen($digits) < 7) { $skipped++; continue; }
            $tail = substr($digits, -10);

            // my most recent open lead whose contact has this number (the last 10 digits, so +91 / 0 prefixes don't matter)
            $lead = Lead::where('company_id', $cid)->when($mine !== null, fn ($q) => $q->whereIn('assigned_to', $mine))
                ->whereHas('contact', fn ($x) => $x->where('phone', 'like', '%' . $tail))->orderByDesc('id')->first();
            if (!$lead) { $skipped++; continue; }

            $dur = (int) ($c['duration'] ?? 0);
            if (LeadActivity::where('lead_id', $lead->id)->where('user_id', $u->id)->where('kind', 'call')->where('happened_at', $at)->exists()) { $skipped++; continue; }   // already logged

            $answered = $c['type'] !== 'missed' && $dur > 0;
            $first = !LeadActivity::where('lead_id', $lead->id)->where('kind', '!=', 'note')->exists();
            LeadActivity::create([
                'company_id' => $cid, 'lead_id' => $lead->id, 'user_id' => $u->id, 'kind' => 'call', 'direction' => $c['type'],
                'outcome' => $answered ? 'connected' : ($c['type'] === 'missed' ? null : 'not_reachable'), 'is_first_contact' => $first, 'duration_seconds' => $dur,
                'notes' => 'Logged automatically from the phone\'s call history.', 'happened_at' => $at,
            ]);
            $upd = ['followed_up_at' => $at];
            if ($answered && $lead->stage === 'new') { $upd['stage'] = 'contacted'; }
            $lead->forceFill($upd)->saveQuietly();
            $logged++;
        }
        return response()->json(['logged' => $logged, 'skipped' => $skipped]);
    }
}
