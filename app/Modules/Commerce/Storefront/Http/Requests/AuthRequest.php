<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use App\Rules\InternationalPhone;
use Illuminate\Foundation\Http\FormRequest;

class AuthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('store_workspace');
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $this->merge(['phone' => InternationalPhone::normalize($this->input('phone')) ?? $this->input('phone')]);
        }
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'challenge','resend' => ['phone' => ['required', 'string', 'max:32', new InternationalPhone], 'session_binding' => ['required', 'string', 'min:32', 'max:128'], 'consent' => ['accepted']],
            'linkPhone' => ['code' => ['required', 'digits:6'], 'session_binding' => ['required', 'string', 'min:32', 'max:128']],
            'verify' => ['code' => ['required', 'digits:6'], 'session_binding' => ['required', 'string', 'min:32', 'max:128'], 'referral_code' => ['nullable', 'string', 'max:32']],
            'register' => ['challenge_id' => ['required', 'uuid'], 'registration_grant' => ['required', 'string', 'size:64'], 'session_binding' => ['required', 'string', 'min:32', 'max:128'], 'name' => ['required', 'string', 'max:150'], 'email' => ['nullable', 'email', 'max:255'], 'referral_code' => ['nullable', 'string', 'max:32']],
            'passwordLogin' => ['phone' => ['required', 'string', 'max:32', new InternationalPhone], 'password' => ['required', 'string', 'max:255']],
            'facebookRedirect' => ['state' => ['required', 'string', 'min:32', 'max:128'], 'redirect_uri' => ['required', 'url:https,http', 'max:500']],
            'facebookCallback' => ['code' => ['required', 'string', 'max:2048'], 'redirect_uri' => ['required', 'url:https,http', 'max:500'], 'referral_code' => ['nullable', 'string', 'max:32']],
            'staffLogin' => ['code' => ['required', 'string', 'size:64', 'alpha_num:ascii']],
            'password' => ['password' => ['required', 'string', 'min:12', 'max:255', 'confirmed']],
            default => [],
        };
    }
}
