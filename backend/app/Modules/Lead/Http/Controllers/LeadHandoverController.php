<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\User;
use App\Modules\Lead\Exceptions\LeadHandoverException;
use App\Modules\Lead\Models\LeadHandover;
use App\Modules\Lead\Services\LeadHandoverService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Lead Details → Handover: who owns the lead, who has it now, cover for leave (with an end date and recall) and permanent transfers. Needs leads.manage to change anything. */
class LeadHandoverController extends Controller
{
    public const REASONS = ['staff_on_leave', 'staff_absent', 'staff_unavailable', 'workload', 'admin_decision', 'left_company', 'other'];

    public function __construct(private LeadHandoverService $handovers) {}

    private function cid(): int { return (int) auth()->user()->company_id; }
    private function lead(int $id): Lead { return Lead::where('company_id', $this->cid())->findOrFail($id); }
    private function handover(int $id): LeadHandover { return LeadHandover::where('company_id', $this->cid())->findOrFail($id); }

    /** Can this person open leads at all? (a cover who can't would be handed work they can't see) */
    protected function canOpenLeads(int $userId): bool
    {
        return (bool) User::with('role')->find($userId)?->hasAnyPermission(['leads.view', 'leads.manage']);
    }

    /** GET /leads/{lead}/handovers */
    public function index(int $lead): JsonResponse
    {
        return response()->json($this->handovers->history($this->lead($lead)));
    }

    /** POST /leads/{lead}/handovers  { type: temporary|permanent, to_user_id, ends_on (temporary), reason, notes?, move_lead? } */
    public function store(Request $request, int $lead): JsonResponse
    {
        $row = $this->lead($lead);
        $d = $request->validate([
            'type' => ['required', 'in:temporary,permanent'], 'to_user_id' => ['required', 'integer'],
            'ends_on' => ['required_if:type,temporary', 'nullable', 'date'], 'reason' => ['required', 'string', 'in:' . implode(',', self::REASONS)],
            'notes' => ['nullable', 'string', 'max:1000'], 'move_lead' => ['nullable', 'boolean'],
        ]);
        if (!$this->canOpenLeads((int) $d['to_user_id'])) { return response()->json(['message' => 'That person\'s role cannot open leads.'], 422); }
        try {
            $h = $d['type'] === 'temporary'
                ? $this->handovers->temporary($row, (int) $d['to_user_id'], Carbon::parse($d['ends_on']), $d['reason'], $d['notes'] ?? null, auth()->id(), (bool) ($d['move_lead'] ?? true))
                : $this->handovers->permanent($row, (int) $d['to_user_id'], $d['reason'], $d['notes'] ?? null, auth()->id());
        } catch (LeadHandoverException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['handover' => $h, 'message' => $d['type'] === 'temporary' ? 'Lead covered until ' . $h->ends_at->format('d M') . '.' : 'Lead transferred.'], 201);
    }

    /** POST /leads/handovers/{id}/recall */
    public function recall(int $id): JsonResponse
    {
        try { $h = $this->handovers->recall($this->handover($id), auth()->id()); }
        catch (LeadHandoverException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return response()->json(['handover' => $h, 'message' => 'Handed back.']);
    }

    /** POST /leads/handovers/{id}/extend  { ends_on } */
    public function extend(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['ends_on' => ['required', 'date']]);
        try { $h = $this->handovers->extend($this->handover($id), Carbon::parse($d['ends_on']), auth()->id()); }
        catch (LeadHandoverException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return response()->json(['handover' => $h, 'message' => 'Cover extended to ' . $h->ends_at->format('d M') . '.']);
    }

    /** GET /leads/handovers/active — the covers still running, with a flag for the ones past their end date. */
    public function active(Request $request): JsonResponse
    {
        $rows = LeadHandover::where('company_id', $this->cid())->where('type', 'temporary')->where('status', 'active')
            ->when($request->filled('user_id'), fn ($q) => $q->where(fn ($w) => $w->where('original_owner_id', (int) $request->input('user_id'))->orWhere('to_user_id', (int) $request->input('user_id'))))
            ->orderBy('ends_at')->limit(200)->get();
        $names = DB::table('users')->whereIn('id', $rows->flatMap(fn ($h) => [$h->original_owner_id, $h->from_user_id, $h->to_user_id])->filter()->unique())->pluck('name', 'id');
        $contacts = DB::table('leads as l')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->whereIn('l.id', $rows->pluck('lead_id'))->pluck('c.name', 'l.id');
        $who = fn ($id) => $id ? ['id' => (int) $id, 'name' => $names[$id] ?? 'Unknown'] : null;

        return response()->json(['handovers' => $rows->map(fn ($h) => [
            'id' => $h->id, 'lead_id' => $h->lead_id, 'lead_name' => $contacts[$h->lead_id] ?? 'Lead #' . $h->lead_id,
            'original_owner' => $who($h->original_owner_id), 'to' => $who($h->to_user_id), 'reason' => $h->reason, 'moved_lead' => $h->moved_lead,
            'ends_at' => $h->ends_at?->toIso8601String(), 'due' => (bool) ($h->ends_at && $h->ends_at->lte(now())), 'tasks' => count((array) $h->task_ids),
        ])->values()]);
    }
}
