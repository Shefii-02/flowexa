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
}
