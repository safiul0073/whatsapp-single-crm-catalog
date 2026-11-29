<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReceiverAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.orders.payments.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'service' => ['required', 'string', 'max:100'],
            'account_name' => ['required', 'string', 'max:120', 'regex:/[\pL\pN]/u'],
        ];
    }

    public function messages(): array
    {
        return ['account_name.regex' => 'Enter the name shown on this account.'];
    }
}
