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
}
