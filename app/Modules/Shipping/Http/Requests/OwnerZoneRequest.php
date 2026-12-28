<?php

namespace App\Modules\Shipping\Http\Requests;

use App\Rules\CountryCode;
use Illuminate\Foundation\Http\FormRequest;

/** Checks the countries before the panel's own zone rules run. */
class OwnerZoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'countries' => ['required', 'array', 'max:250'],
            'countries.*' => ['string', 'size:2', 'distinct', new CountryCode],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['countries.required' => __('Choose at least one country.')];
    }
}
