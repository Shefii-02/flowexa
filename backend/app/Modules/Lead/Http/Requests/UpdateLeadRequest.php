<?php

// ─── REQUESTS ─────────────────────────────────────────────────────────────────
namespace App\Modules\Lead\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;


class UpdateLeadRequest extends FormRequest
{
    public function authorize(): bool { return true; }
    public function rules(): array {
        return [
            'stage'          => ['sometimes', \Illuminate\Validation\Rule::in(\App\Modules\Lead\Services\LeadStageService::keys((int) auth()->user()?->company_id))],
            'reason'         => ['nullable', 'string', 'max:500'],   // why — required when closing as lost or reopening a closed lead

            'priority'       => ['sometimes', \Illuminate\Validation\Rule::in(array_merge(\App\Modules\Lead\Services\LeadPriorityService::keys((int) auth()->user()?->company_id)))],
            'category'       => ['nullable', 'string', 'max:100'],
            'language'       => ['nullable', 'string', 'max:30'],
            'lost_reason_category' => ['nullable', 'string', \Illuminate\Validation\Rule::in(array_keys(config('lead_lost_reasons')))],
            'notes'          => ['nullable', 'string', 'max:1000'],
            'followed_up_at' => ['nullable', 'date'],
            // Item + amount the lead converts on — reaching "enrolled" with both
            // set auto-records a sale (and posts the counsellor's incentive).
            'listing_id'     => ['nullable', 'integer'],
            'sale_value'     => ['nullable', 'numeric', 'min:0'],
            'admission_date' => ['nullable', 'date', 'before_or_equal:today'],   // the day it was won / enrolled — defaults to today
        ];
    }
    protected function failedValidation(Validator $v): void {
        throw new HttpResponseException(response()->json(['message' => 'Validation failed', 'errors' => $v->errors()], 422));
    }
}
