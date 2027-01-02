<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Lead\Services\LeadAttendRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LeadAttendRulesController extends Controller
{
    private function cid(): int { return (int) auth()->user()->company_id; }

    public function show(): JsonResponse { return response()->json(['data' => LeadAttendRules::for($this->cid())]); }

    public function save(Request $request): JsonResponse
    {
        $request->validate(['rules' => 'required|array']);
        return response()->json(['data' => LeadAttendRules::save($this->cid(), $request->input('rules'))]);
    }

    /** Latest automatic moves, for the small log under the settings. */
    public function moves(): JsonResponse
    {
        $rows = \App\Models\LeadEvent::where('company_id', $this->cid())->where('event', 'attend_rule_moved')->latest('id')->limit(30)->get();
        $names = DB::table('users')->whereIn('id', $rows->flatMap(fn ($e) => [$e->payload['from'] ?? null, $e->payload['to'] ?? null])->filter()->unique())->pluck('name', 'id');
        $leads = DB::table('leads as l')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->whereIn('l.id', $rows->pluck('lead_id'))->pluck('c.name', 'l.id');
        return response()->json(['data' => $rows->map(fn ($e) => ['id' => $e->id, 'lead_id' => $e->lead_id, 'lead' => $leads[$e->lead_id] ?? 'Lead #' . $e->lead_id, 'rule' => $e->payload['rule'] ?? null,
            'from' => $names[$e->payload['from'] ?? 0] ?? null, 'to' => $names[$e->payload['to'] ?? 0] ?? null, 'at' => $e->created_at?->toIso8601String()])->values()]);
    }
}
