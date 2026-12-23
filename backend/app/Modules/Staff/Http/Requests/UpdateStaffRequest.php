<?php

namespace App\Modules\Staff\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

// ─── Update Staff ─────────────────────────────────────────────────────────────
class UpdateStaffRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'name'       => ['sometimes', 'string', 'max:100'],
            // Scoped to the acting user's own company (or a global system role) — see
            // CreateStaffRequest for why a plain exists:roles,id is a cross-tenant leak.
            'role_id'    => ['sometimes', 'integer', Rule::exists('roles', 'id')->where(
                fn ($q) => $q->where('company_id', $this->user()?->company_id)->orWhereNull('company_id')
            )],
            // the login email — must stay unique across all users, ignoring this staff member's own row
            'email'      => ['sometimes', 'email', 'max:150', Rule::unique('users', 'email')->ignore((int) $this->route('staff'))],
            'phone'      => ['nullable', 'string', 'max:20'],
            'department' => ['nullable', 'string', 'max:100'],
            'lead_weight' => ['nullable', 'integer', 'min:1', 'max:10'],   // share of the leads: a weight-2 person gets twice as many as weight 1
            'max_leads'  => ['nullable', 'integer', 'min:0', 'max:4294967295'],   // 0 = not a lead-handling account; no practical cap
            'is_active'  => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['email.unique' => 'A user with this email already exists.'];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Validation failed',
            'errors'  => $validator->errors(),
        ], 422));
    }
}
