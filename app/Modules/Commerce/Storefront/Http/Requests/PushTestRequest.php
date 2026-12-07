<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PushTestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9\s\-()]{6,30}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter the phone number the customer signed in with, including the country code, e.g. +12015550123.',
        ];
    }

    /**
     * The phone in the stored `+digits` form.
     */
    public function phone(): string
    {
        return '+'.preg_replace('/\D/', '', (string) $this->validated('phone'));
    }
}
