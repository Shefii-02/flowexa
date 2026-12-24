<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\HeldLead;
use App\Modules\Lead\Services\HeldLeadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Held leads: contacts captured while their source was switched off. Staff move them into Leads (one or many) or discard them. */
class HeldLeadController extends Controller
{
    public function __construct(private readonly HeldLeadService $held) {}

    private function filters(Request $r): array
    {
        return $r->validate(['status' => ['nullable', 'in:held,moved,discarded,all'], 'source' => ['nullable', 'string', 'max:30'], 'search' => ['nullable', 'string', 'max:100'], 'account' => ['nullable', 'regex:/^[a-z_]{3,30}:\d{1,12}$/'], 'reason' => ['nullable', 'in:needs_review,source_off,account_off,campaign_off,flow_other'], 'topic' => ['nullable', 'in:lead_enquiry,technical,billing,complaint,existing_customer,other'], 'assigned' => ['nullable', 'regex:/^(none|me|\d{1,12})$/'], 'per_page' => ['nullable', 'integer', 'min:5', 'max:100']]);
    }

    private function base(array $f)
    {
        return HeldLead::where('company_id', auth()->user()->company_id)
            ->when($f['source'] ?? null, fn ($q, $s) => $q->where('source', $s))
            ->when($f['account'] ?? null, function ($q, $a) {
                [$type, $id] = explode(':', $a);
                // a Meta ad campaign is the lead's ORIGIN; every other account type is the account it came through
                $type === 'ad_campaign' ? $q->where('origin_type', 'ad_campaign')->where('origin_id', (int) $id) : $q->where('account_type', $type)->where('account_id', (int) $id);
            })
            ->when($f['reason'] ?? null, fn ($q, $r) => $q->where('held_reason', $r))
            ->when($f['topic'] ?? null, fn ($q, $t) => $q->where('topic', $t))
            ->when($f['assigned'] ?? null, fn ($q, $a) => $a === 'none' ? $q->whereNull('assigned_to') : $q->where('assigned_to', $a === 'me' ? auth()->id() : (int) $a))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->whereHas('contact', fn ($c) => $c->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%")));
    }

    /** GET /leads/held */
    public function index(Request $request): JsonResponse
    {
        $f = $this->filters($request);
        $status = $f['status'] ?? 'held';
        $summary = (clone $this->base($f))->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');

        $page = $this->base($f)->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->with(['contact:id,name,phone,wa_id,email', 'handler:id,name', 'assignee:id,name'])
            ->orderByDesc('last_captured_at')->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 25));

        $page->getCollection()->transform(fn (HeldLead $h) => [
            'id' => $h->id, 'source' => $h->source, 'status' => $h->status, 'hits' => $h->hits,
            'contact' => ['id' => $h->contact?->id, 'name' => $h->contact?->name, 'phone' => $h->contact?->phone, 'phone_is_real' => $h->contact?->phoneLooksReal()],
            'origin_label' => $h->origin_label, 'held_reason' => $h->held_reason ?? 'source_off', 'account_type' => $h->account_type, 'account_id' => $h->account_id, 'category' => $h->category, 'notes' => $h->notes, 'topic' => $h->topic, 'topic_confidence' => $h->topic_confidence !== null ? (float) $h->topic_confidence : null, 'sample_text' => $h->sample_text,
            'first_captured_at' => $h->first_captured_at?->toIso8601String(), 'last_captured_at' => $h->last_captured_at?->toIso8601String(),
            'lead_id' => $h->lead_id, 'result_note' => $h->result_note, 'handled_by' => $h->handler?->name, 'handled_at' => $h->handled_at?->toIso8601String(),
            'assigned_to' => $h->assigned_to ? ['id' => (int) $h->assigned_to, 'name' => $h->assignee?->name] : null, 'discard_reason' => $h->discard_reason,
            'discard_requested' => (bool) ($h->discard_requested_at ?? null),
        ]);

        return response()->json($page->toArray() + ['summary' => ['held' => (int) ($summary['held'] ?? 0), 'moved' => (int) ($summary['moved'] ?? 0), 'discarded' => (int) ($summary['discarded'] ?? 0)]]);
    }

    /** POST /leads/held/move { ids: [] } or { all_matching: true, source?, search? } */
    public function move(Request $request): JsonResponse
    {
        $assignTo = $request->integer('assign_to') ?: null;
        $rows = $this->selected($request);
        $moved = 0; $dup = 0;
        foreach ($rows as $h) {
            $r = $this->held->move($h, (int) auth()->id(), $assignTo);
            $r['status'] === 'moved' ? $moved++ : $dup++;
        }
        return response()->json(['moved' => $moved, 'skipped' => $dup, 'message' => "{$moved} lead(s) moved into Leads" . ($dup ? ", {$dup} skipped (already have an open lead)." : '.')]);
    }

    /** POST /leads/held/discard { ids: [] } or { all_matching: true, … } */
    public function discard(Request $request): JsonResponse
    {
        $reason = $request->validate(['reason' => ['nullable', 'in:' . implode(',', array_keys(HeldLeadService::REASONS))]])['reason'] ?? null;
        $rows = $this->selected($request);
        foreach ($rows as $h) { $this->held->discard($h, (int) auth()->id(), null, $reason); }
        return response()->json(['count' => count($rows), 'message' => count($rows) . ' held lead(s) discarded.']);
    }

    /** GET /leads/held/{id}/related — the same customer's other leads / held contacts (any number spelling, any source) */
    public function related(int $id): JsonResponse
    {
        $h = HeldLead::where('company_id', auth()->user()->company_id)->findOrFail($id);
        abort_unless(auth()->user()->hasAnyPermission(['leads.manage']) || (int) $h->assigned_to === (int) auth()->id(), 403, 'Not yours to check.');
        return response()->json(['data' => $this->held->related($h)]);
    }

    /** POST /leads/held/reject-discard { ids: [] } — a manager says no to a staff member's "not a lead" request; the contact goes back to waiting normally. */
    public function rejectDiscard(Request $request): JsonResponse
    {
        $rows = $this->selected($request);
        foreach ($rows as $h) { $h->forceFill(['discard_requested_at' => null, 'discard_requested_by' => null, 'discard_reason' => null])->save(); }
        return response()->json(['count' => count($rows), 'message' => count($rows) . ' discard request(s) rejected.']);
    }

    /** POST /leads/held/assign { ids: [], staff_id } — a team head hands waiting contacts to someone to check (staff_id null = back to nobody). */
    public function assign(Request $request): JsonResponse
    {
        $d = $request->validate(['staff_id' => ['nullable', 'integer']]);
        $cid = (int) auth()->user()->company_id;
        $who = !empty($d['staff_id']) ? \App\Models\User::where('company_id', $cid)->where('is_active', true)->find($d['staff_id']) : null;
        abort_if(!empty($d['staff_id']) && !$who, 422, 'That staff member is not available.');
        $rows = $this->selected($request);
        foreach ($rows as $h) { $h->forceFill(['assigned_to' => $who?->id, 'assigned_at' => $who ? now() : null])->save(); }
        return response()->json(['count' => count($rows), 'message' => count($rows) . ($who ? " contact(s) handed to {$who->name}." : ' contact(s) un-assigned.')]);
    }

    // ── Staff: the contacts handed to ME to check — confirm as a lead, or say why it is not one ──────────────────────

    /** GET /leads/held/mine?status=held|moved|discarded */
    public function mine(Request $request): JsonResponse
    {
        $uid = (int) auth()->id(); $cid = (int) auth()->user()->company_id;
        $status = in_array($request->query('status'), ['held', 'moved', 'discarded'], true) ? $request->query('status') : 'held';
        $base = fn () => HeldLead::where('company_id', $cid)->where('assigned_to', $uid);
        $rows = $base()->where('status', $status)->with('contact:id,name,phone,wa_id,email')->orderByDesc('last_captured_at')->limit(200)->get()->map(fn (HeldLead $h) => [
            'id' => $h->id, 'source' => $h->source, 'status' => $h->status, 'hits' => $h->hits, 'origin_label' => $h->origin_label,
            'contact' => ['id' => $h->contact?->id, 'name' => $h->contact?->name, 'phone' => $h->contact?->phone, 'phone_is_real' => $h->contact?->phoneLooksReal()],
            'topic' => $h->topic, 'topic_confidence' => $h->topic_confidence !== null ? (float) $h->topic_confidence : null, 'sample_text' => $h->sample_text,
            'first_captured_at' => $h->first_captured_at?->toIso8601String(), 'last_captured_at' => $h->last_captured_at?->toIso8601String(),
            'lead_id' => $h->lead_id, 'result_note' => $h->result_note, 'discard_reason' => $h->discard_reason, 'handled_at' => $h->handled_at?->toIso8601String(),
        ]);
        $summary = $base()->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');

        return response()->json(['data' => $rows, 'summary' => ['held' => (int) ($summary['held'] ?? 0), 'moved' => (int) ($summary['moved'] ?? 0), 'discarded' => (int) ($summary['discarded'] ?? 0)], 'reasons' => HeldLeadService::REASONS]);
    }

    /** POST /leads/held/mine/move { ids: [] } — make leads of the contacts handed to me; each lead is mine. */
    public function mineMove(Request $request): JsonResponse
    {
        $moved = 0; $skipped = 0;
        foreach ($this->mineSelected($request) as $h) {
            $r = $this->held->move($h, (int) auth()->id(), (int) auth()->id());
            $r['status'] === 'moved' ? $moved++ : $skipped++;
        }
        return response()->json(['moved' => $moved, 'skipped' => $skipped, 'message' => "{$moved} lead(s) created and assigned to you" . ($skipped ? ", {$skipped} already had an open lead." : '.')]);
    }

    /** POST /leads/held/mine/discard { ids: [], reason } — not a lead; the reason is one of the fixed choices. */
    public function mineDiscard(Request $request): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'in:' . implode(',', array_keys(HeldLeadService::REASONS))]])['reason'];
        $rows = $this->mineSelected($request);
        // approval needed (Leads Settings): the staff member only ASKS — the contact stays held until a manager discards (approves) or rejects it
        if (\App\Modules\Lead\Services\LeadRules::get((int) auth()->user()->company_id)['held_discard_approval'] && \Illuminate\Support\Facades\Schema::hasColumn('held_leads', 'discard_requested_at')) {
            foreach ($rows as $h) { $h->forceFill(['discard_reason' => $reason, 'discard_requested_at' => now(), 'discard_requested_by' => auth()->id()])->save(); }
            return response()->json(['count' => count($rows), 'requested' => true, 'message' => count($rows) . ' sent to a manager for approval.']);
        }
        foreach ($rows as $h) { $this->held->discard($h, (int) auth()->id(), null, $reason); }
        return response()->json(['count' => count($rows), 'message' => count($rows) . ' marked "not a lead".']);
    }

    /** Only the ones handed to the signed-in person, and still waiting. */
    private function mineSelected(Request $request)
    {
        $d = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']]);
        return HeldLead::where('company_id', auth()->user()->company_id)->where('assigned_to', auth()->id())->whereIn('id', $d['ids'])->where('status', 'held')->get();
    }

    /** @return \Illuminate\Support\Collection<int,HeldLead> */
    private function selected(Request $request)
    {
        $d = $request->validate(['ids' => ['nullable', 'array', 'max:2000'], 'ids.*' => ['integer'], 'all_matching' => ['nullable', 'boolean']]);
        abort_if(empty($d['ids']) && empty($d['all_matching']), 422, 'Select at least one held lead.');
        $q = !empty($d['all_matching']) ? $this->base($this->filters($request)) : HeldLead::where('company_id', auth()->user()->company_id)->whereIn('id', $d['ids']);
        return $q->where('status', 'held')->orderBy('id')->limit(2000)->get();
    }
}
