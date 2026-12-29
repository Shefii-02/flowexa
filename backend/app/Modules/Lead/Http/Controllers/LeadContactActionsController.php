<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Which buttons the lead page's Contact details card shows (Phone call, IVR call, Quick message, Check in, Quotation, WA Chat,
 * WA shared inbox). Company-wide, kept in companies.settings.lead_contact_actions; everything is on until an admin switches it off.
 */
class LeadContactActionsController extends Controller
{
    public const KEYS = ['phone_call', 'ivr_call', 'quick_message', 'check_in', 'quotation', 'wa_chat', 'wa_inbox'];

    private function current(): array
    {
        $saved = (array) (auth()->user()->company->settings['lead_contact_actions'] ?? []);
        return collect(self::KEYS)->mapWithKeys(fn ($k) => [$k => (bool) ($saved[$k] ?? true)])->all();
    }

    /** GET /leads/contact-actions — read by every lead viewer (the lead page needs it) */
    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->current()]);
    }

    /** GET /leads/ignored-numbers — numbers that never become a lead (staff one-to-one chats, personal contacts …) */
    public function ignoredIndex(): JsonResponse
    {
        $rows = \App\Models\LeadIgnoredNumber::where('company_id', auth()->user()->company_id)->with('creator:id,name')->orderByDesc('id')->get()
            ->map(fn ($r) => ['id' => $r->id, 'number' => $r->number, 'label' => $r->label, 'sources' => $r->sources ?: [], 'added_by' => $r->creator?->name, 'added_at' => $r->created_at?->toIso8601String()]);
        return response()->json(['data' => $rows]);
    }

    /** POST /leads/ignored-numbers — leads.manage. Body: numbers: [{number, label?}] (one or many). Existing leads of those numbers are left alone. */
    public function ignoredStore(Request $request): JsonResponse
    {
        $d = $request->validate(['numbers' => ['required', 'array', 'min:1', 'max:500'], 'numbers.*.number' => ['required', 'string', 'max:30'], 'numbers.*.label' => ['nullable', 'string', 'max:80'],
            'sources' => ['nullable', 'array'], 'sources.*' => ['string', \Illuminate\Validation\Rule::in(array_keys(\App\Services\LeadSourceGate::SOURCES))]]);
        $sources = array_values(array_unique($d['sources'] ?? [])) ?: null;   // none ticked = every source
        $cid = (int) auth()->user()->company_id; $added = 0; $skipped = 0;
        foreach ($d['numbers'] as $r) {
            $n = \App\Support\Phone::normalize($r['number']);
            if (strlen($n) < 8 || strlen($n) > 15) { $skipped++; continue; }
            $row = \App\Models\LeadIgnoredNumber::firstOrCreate(
                ['company_id' => $cid, 'tail' => \App\Models\LeadIgnoredNumber::tailOf($n)],
                ['number' => $n, 'label' => trim((string) ($r['label'] ?? '')) ?: null, 'sources' => $sources, 'created_by' => auth()->id()],
            );
            $row->wasRecentlyCreated ? $added++ : $skipped++;   // already on the list (any spelling) = skipped
        }
        return response()->json(['message' => "Added {$added}" . ($skipped ? ", skipped {$skipped} (already listed or not a number)" : ''), 'added' => $added, 'skipped' => $skipped]);
    }

    /** PUT /leads/ignored-numbers/{id} — leads.manage. Change which sources a listed number is ignored on (empty = all sources) and its label. */
    public function ignoredUpdate(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['label' => ['nullable', 'string', 'max:80'], 'sources' => ['present', 'array'], 'sources.*' => ['string', \Illuminate\Validation\Rule::in(array_keys(\App\Services\LeadSourceGate::SOURCES))]]);
        $row = \App\Models\LeadIgnoredNumber::where('company_id', auth()->user()->company_id)->findOrFail($id);
        $row->update(['sources' => array_values(array_unique($d['sources'])) ?: null] + (array_key_exists('label', $d) ? ['label' => trim((string) $d['label']) ?: null] : []));
        return response()->json(['message' => 'Saved']);
    }

    /** DELETE /leads/ignored-numbers/{id} — leads.manage */
    public function ignoredDestroy(int $id): JsonResponse
    {
        \App\Models\LeadIgnoredNumber::where('company_id', auth()->user()->company_id)->whereKey($id)->delete();
        return response()->json(['message' => 'Removed']);
    }

    /** PUT /leads/contact-actions — leads.manage */
    public function update(Request $request): JsonResponse
    {
        $d = $request->validate(collect(self::KEYS)->mapWithKeys(fn ($k) => [$k => ['sometimes', 'boolean']])->all());
        $company = auth()->user()->company;
        $settings = (array) $company->settings;
        $settings['lead_contact_actions'] = array_merge($this->current(), $d);
        $company->update(['settings' => $settings]);

        return response()->json(['data' => $this->current(), 'message' => 'Saved']);
    }

    /** GET /leads/wa-reply — what a WhatsApp reply / auto reply does to a "New" lead (see LeadReplyTracker) */
    public function waReplyShow(): JsonResponse
    {
        return response()->json(['data' => \App\Modules\Lead\Services\LeadReplyTracker::settings((int) auth()->user()->company_id)]);
    }

    /** PUT /leads/wa-reply — leads.manage */
    public function waReplyUpdate(Request $request): JsonResponse
    {
        $rules = fn ($p) => [
            "$p.change_status" => 'boolean', "$p.status" => 'string|max:50', "$p.followup" => 'boolean',
            "$p.followup_days" => 'integer|min:0|max:365', "$p.followup_time" => ['string', 'regex:/^([01]?\d|2[0-3]):[0-5]\d$/'],
        ];
        $d = $request->validate($rules('phone') + $rules('auto') + ['phone' => 'array', 'auto' => 'array', 'auto.enabled' => 'boolean', 'auto.message' => 'nullable|string|max:2000']);
        $cid = (int) auth()->user()->company_id;
        foreach (['phone', 'auto'] as $k) {
            if (isset($d[$k]['status']) && !in_array($d[$k]['status'], \App\Modules\Lead\Services\LeadStageService::keys($cid), true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(["$k.status" => 'Pick one of your lead stages.']);
            }
        }
        if (($d['auto']['enabled'] ?? false) && trim((string) ($d['auto']['message'] ?? '')) === '') {
            throw \Illuminate\Validation\ValidationException::withMessages(['auto.message' => 'Type the auto-reply message so it can be recognised.']);
        }
        $company = auth()->user()->company;
        $settings = (array) $company->settings;
        $cur = \App\Modules\Lead\Services\LeadReplyTracker::settings($cid);
        $settings['lead_wa_reply'] = ['phone' => array_merge($cur['phone'], $d['phone'] ?? []), 'auto' => array_merge($cur['auto'], $d['auto'] ?? [])];
        $company->update(['settings' => $settings]);

        return response()->json(['data' => \App\Modules\Lead\Services\LeadReplyTracker::settings($cid), 'message' => 'Saved']);
    }

    /** GET /leads/rules — verification / follow-up cover switches (see LeadRules) */
    public function rulesShow(): JsonResponse
    {
        return response()->json(['data' => \App\Modules\Lead\Services\LeadRules::get((int) auth()->user()->company_id)]);
    }

    /** PUT /leads/rules — leads.manage. Turning verification OFF for an outcome also approves the leads of that outcome already waiting. */
    public function rulesUpdate(Request $request): JsonResponse
    {
        $d = $request->validate(['count_approved_only' => 'sometimes|boolean', 'handover_recall' => 'sometimes|in:auto,manual,approval', 'recall_time' => 'sometimes|nullable|regex:/^([01]\d|2[0-3]):[0-5]\d$/', 'leave_new_leads' => 'sometimes|in:rules,cover', 'leave_extend_allowed' => 'sometimes|boolean', 'reassign_permission' => 'sometimes|in:manage,admin', 'handover_notify_admin' => 'sometimes|boolean', 'cover_approval' => 'sometimes|in:none,required', 'switch_approval' => 'sometimes|in:none,required', 'show_lead_cost' => 'sometimes|boolean', 'show_deal_value' => 'sometimes|boolean', 'show_purchase_amount' => 'sometimes|boolean', 'lost_returns_to_same_staff' => 'sometimes|boolean', 'require_item_on_enroll' => 'sometimes|boolean', 'leave_distribution' => 'sometimes|in:manual,even,least_loaded', 'leave_return' => 'sometimes|in:restore,keep,ask', 'verify_converted' => 'sometimes|boolean', 'verify_closed' => 'sometimes|boolean', 'verify_deleted' => 'sometimes|boolean', 'held_discard_approval' => 'sometimes|boolean', 'held_auto_assign' => 'sometimes|boolean', 'held_staff_ids' => 'sometimes|array|max:200', 'held_staff_ids.*' => 'integer', 'cover_mode' => 'sometimes|in:date,datetime']);
        $company = auth()->user()->company;
        $cid = (int) $company->id;
        $settings = (array) $company->settings;
        $before = \App\Modules\Lead\Services\LeadRules::get($cid);
        if (array_key_exists('recall_time', $d)) { $d['recall_time'] = (string) ($d['recall_time'] ?? ''); }
        $merged = array_merge($before, $d);
        // the day "approved only" began: what was converted before keeps counting as it did
        if (array_key_exists('count_approved_only', $d)) {
            $merged['count_approved_since'] = $d['count_approved_only'] ? ($before['count_approved_only'] ? $before['count_approved_since'] : now()->toDateString()) : null;
        }
        $settings['lead_rules'] = $merged;
        $company->update(['settings' => $settings]);

        $autoApproved = collect();   // converted leads the switch approves now: their held-back incentives are paid
        foreach (['verify_converted' => 'enrolled', 'verify_closed' => 'lost'] as $key => $stage) {
            if (array_key_exists($key, $d) && !$d[$key]) {
                if ($stage === 'enrolled') { $autoApproved = \App\Models\Lead::where('company_id', $cid)->where('stage', 'enrolled')->whereNull('verified_at')->whereNull('verification_rejected_at')->get(); }
                \App\Models\Lead::where('company_id', $cid)->where('stage', $stage)->whereNull('verified_at')->whereNull('verification_rejected_at')->update(['verified_at' => now(), 'verified_by' => null]);
            }
        }
        $sales = app(\App\Modules\Hr\Support\SalesService::class);
        foreach ($autoApproved as $l) { $sales->onLeadApproved($l); }
        if ($before['count_approved_only'] && array_key_exists('count_approved_only', $d) && !$d['count_approved_only']) { $sales->releaseHeldIncentives($cid); }   // nobody waits for an approval that no longer matters
        if (array_key_exists('verify_deleted', $d) && !$d['verify_deleted']) {
            \App\Models\Lead::onlyTrashed()->where('company_id', $cid)->whereNull('deleted_verified_at')->update(['deleted_verified_at' => now(), 'deleted_verified_by' => null]);
        }
        // approval switched off: discard requests already waiting go through now
        if (array_key_exists('held_discard_approval', $d) && !$d['held_discard_approval'] && \Illuminate\Support\Facades\Schema::hasColumn('held_leads', 'discard_requested_at')) {
            $svc = app(\App\Modules\Lead\Services\HeldLeadService::class);
            foreach (\App\Models\HeldLead::where('company_id', $cid)->where('status', 'held')->whereNotNull('discard_requested_at')->get() as $h) { $svc->discard($h, (int) ($h->discard_requested_by ?: auth()->id()), null, $h->discard_reason); }
        }
        return response()->json(['data' => \App\Modules\Lead\Services\LeadRules::get($cid), 'message' => 'Saved']);
    }
}
