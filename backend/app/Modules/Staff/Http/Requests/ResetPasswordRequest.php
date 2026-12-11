<?php

namespace App\Modules\Staff\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

// ─── Reset Password ───────────────────────────────────────────────────────────
class ResetPasswordRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** The company's password policy (Security → minimum length / complexity) on top of the basic rules. */
    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            $pw = (string) $this->input('password', '');
            if ($pw !== '' && ($problem = \App\Support\SecurityPolicy::passwordProblem(auth()->user()?->company_id, $pw))) { $v->errors()->add('password', $problem); }
        });
    }

    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ];
    }

    public function messages(): array
    {
        return [
            'password.min'       => 'Password must be at least 8 characters.',
            'password.confirmed' => 'Passwords do not match.',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Validation failed',
            'errors'  => $validator->errors(),
        ], 422));
    }
}
