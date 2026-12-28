<?php

namespace App\Modules\Shipping\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The panel checks the amounts; here the shipping method must also belong to this store. */
class OwnerZoneRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'shipping_method_id' => ['required', 'integer', Rule::exists('shipping_methods', 'id')->where('workspace_id', (int) $this->attributes->get('mobile_workspace_id'))],
            'min_weight_kg' => ['required', 'numeric', 'min:0', 'max:99999'],
            'max_weight_kg' => ['nullable', 'numeric', 'gt:min_weight_kg', 'max:99999'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'shipping_method_id.required' => __('Choose a shipping method.'),
            'max_weight_kg.gt' => __('The highest weight must be more than the lowest.'),
        ];
    }
}
