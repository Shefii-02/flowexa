<?php

// ─── REQUESTS ─────────────────────────────────────────────────────────────────
namespace App\Modules\Lead\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;


class LeadFilterRequest extends FormRequest
{
    public function authorize(): bool { return true; }
    public function rules(): array {
        return [
            'stage'       => ['nullable', \Illuminate\Validation\Rule::in(\App\Modules\Lead\Services\LeadStageService::keys((int) auth()->user()?->company_id))],
            'stages'      => ['nullable', 'string', 'max:200'],   // comma-separated stage keys; unknown ones simply match nothing
            'priority'    => ['nullable', \Illuminate\Validation\Rule::in(array_merge(\App\Modules\Lead\Services\LeadPriorityService::keys((int) auth()->user()?->company_id)))],
            'category'    => ['nullable', 'string', 'max:100'],
            'assigned_to' => ['nullable', 'integer'],
            'source'      => ['nullable', 'string'],
            'search'      => ['nullable', 'string', 'max:100'],
            'created_from'=> ['nullable', 'date'],
            'transferred' => ['nullable', 'boolean'],
            'starred'     => ['nullable', 'boolean'],
            'unassigned'  => ['nullable', 'boolean'],
            'no_owner'    => ['nullable', 'boolean'],   // no owner at all, lost leads included (the "Lost, no owner" tile part)
            'ids'         => ['nullable', 'array', 'max:5000'],   // only these leads (export of a ticked selection)
            'ids.*'       => ['integer'],
            'assigned'    => ['nullable', 'boolean'],
            'open'        => ['nullable', 'boolean'],         // only leads still being worked (not enrolled / lost)
            'contact_from' => ['nullable', 'date'],           // leads contacted (a call / message logged) between these dates …
            'contact_to'   => ['nullable', 'date'],
            'due_from'     => ['nullable', 'date'],           // … or with an open follow-up due between these dates
            'due_to'       => ['nullable', 'date'],   // only leads that have an owner
            'contacted'   => ['nullable', 'boolean'],   // 1 = already contacted (a call / message logged, or past New) · 0 = not yet
            'followup'    => ['nullable', 'in:' . implode(',', \App\Modules\Lead\Services\LeadFollowUpService::BUCKETS)],   // only leads nobody owns yet
            'created_to'  => ['nullable', 'date'],
            'closed_from' => ['nullable', 'date'],
            'closed_to'   => ['nullable', 'date'],
            'per_page'    => ['nullable', 'integer', 'min:5', 'max:100'],
            'page'        => ['nullable', 'integer', 'min:1'],
        ];
    }
    protected function failedValidation(Validator $v): void {
        throw new HttpResponseException(response()->json(['message' => 'Validation failed', 'errors' => $v->errors()], 422));
    }
}
