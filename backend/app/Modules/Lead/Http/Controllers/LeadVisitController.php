<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Modules\Hr\Support\Geo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Field visits: a GPS check-in at the customer's place (logged on the lead as a visit), and the day's route. */
class LeadVisitController extends Controller
{
    // POST /leads/{lead}/visits { lat, lng, accuracy?, note? }
    public function store(Request $r, int $lead): JsonResponse
    {
        $d = $r->validate(['lat' => 'required|numeric|between:-90,90', 'lng' => 'required|numeric|between:-180,180', 'accuracy' => 'nullable|numeric|min:0|max:100000', 'note' => 'nullable|string|max:500']);
        $u = auth()->user(); $cid = (int) $u->company_id;
        $l = Lead::where('company_id', $cid)->findOrFail($lead);
        abort_unless($u->hasPermission('leads.view_all') || in_array((int) $l->assigned_to, array_map('intval', $u->leadOwnerIds()), true), 403, 'This lead is not yours to visit.');

        $id = DB::table('lead_visits')->insertGetId(['company_id' => $cid, 'lead_id' => $l->id, 'user_id' => $u->id, 'lat' => $d['lat'], 'lng' => $d['lng'], 'accuracy_m' => isset($d['accuracy']) ? (int) round($d['accuracy']) : null,
            'note' => $d['note'] ?? null, 'visited_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        // it also counts as a logged contact: a visit on the lead's timeline (and in Sales Activity)
        try {
            LeadActivity::create(['company_id' => $cid, 'lead_id' => $l->id, 'user_id' => $u->id, 'kind' => 'visit', 'outcome' => 'connected', 'is_first_contact' => !LeadActivity::where('lead_id', $l->id)->exists(), 'notes' => trim('📍 Checked in at the customer\'s location. ' . ($d['note'] ?? '')), 'happened_at' => now()]);
        } catch (\Throwable $e) { \Log::warning('Visit activity not logged: ' . $e->getMessage()); }
        return response()->json(['message' => 'Visit checked in.', 'id' => $id], 201);
    }

    // GET /leads/visits/route?date= — my visits of the day in order, with the straight-line distance between stops
    public function route(Request $r): JsonResponse
    {
        $u = auth()->user(); $day = $r->filled('date') ? Carbon::parse($r->query('date')) : today();
        $own = !($u->hasPermission('leads.view_all') && $r->filled('user_id'));
        $uid = $own ? (int) $u->id : (int) $r->query('user_id');
        $rows = DB::table('lead_visits as v')->join('leads as l', 'l.id', '=', 'v.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')
            ->where('v.company_id', $u->company_id)->where('v.user_id', $uid)->whereDate('v.visited_at', $day)->orderBy('v.visited_at')
            ->get(['v.id', 'v.lead_id', 'v.lat', 'v.lng', 'v.accuracy_m', 'v.note', 'v.visited_at', 'c.name', 'c.phone', 'l.stage']);
        $prev = null; $total = 0; $out = [];
        foreach ($rows as $x) {
            $leg = $prev ? Geo::meters((float) $prev->lat, (float) $prev->lng, (float) $x->lat, (float) $x->lng) : 0; $total += $leg; $prev = $x;
            $out[] = ['id' => $x->id, 'lead_id' => $x->lead_id, 'name' => $x->name ?: ($x->phone ?: 'Lead #' . $x->lead_id), 'phone' => $x->phone, 'stage' => $x->stage, 'note' => $x->note, 'at' => Carbon::parse($x->visited_at)->toIso8601String(),
                'lat' => (float) $x->lat, 'lng' => (float) $x->lng, 'leg_m' => $leg, 'map' => "https://www.google.com/maps?q={$x->lat},{$x->lng}"];
        }
        return response()->json(['date' => $day->toDateString(), 'visits' => $out, 'total_m' => $total]);
    }
}
