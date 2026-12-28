<?php

namespace App\Modules\AuthApi\Http\Requests\Api\Owner;

use Illuminate\Foundation\Http\FormRequest;

class OwnerTwoFactorCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'otp' => ['required', 'string', 'digits:6'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'otp.required' => __('Enter the 6-digit code.'),
            'otp.digits' => __('The code has 6 digits.'),
        ];
    }
}
