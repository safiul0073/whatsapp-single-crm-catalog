<?php

namespace App\Panels\User\Requests\Api;

use App\Panels\User\Requests\UpdateProfileRequest;
use Closure;
use Illuminate\Validation\Rule;

/** The panel's profile rules. The email address has its own step, with a code. */
class OwnerProfileRequest extends UpdateProfileRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['section'] = ['required', Rule::in($this->isAvatar() ? ['avatar'] : ['details', 'security', 'preferences'])];
        unset($rules['avatar']);

        if (isset($rules['phone'])) {
            $rules['phone'][] = function (string $attribute, mixed $value, Closure $fail): void {
                $user = $this->user();
                if ($user->hasTwoFactorEnabled() && $user->otp_two_factor_channel === 'sms' && (string) $value !== (string) $user->phone) {
                    $fail(__('Your sign-in codes go to this number. Turn off two-step sign-in before you change it.'));
                }
            };
        }

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        $this->merge($this->isAvatar() ? ['section' => 'avatar'] : []);

        if ($this->input('section') === 'details') {
            $this->merge(['email' => $this->user()->email]);
        }
    }

    protected function isAvatar(): bool
    {
        return $this->routeIs('api.v1.owner.profile.avatar');
    }
}
