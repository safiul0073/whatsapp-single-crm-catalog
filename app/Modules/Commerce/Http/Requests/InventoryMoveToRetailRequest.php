<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InventoryMoveToRetailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.products.manage') ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'color' => ['present', 'nullable', 'string', 'max:255'],
            'idempotency_key' => ['required', 'uuid'],
            'sizes' => ['required', 'array', 'min:1', 'max:50'],
            'sizes.*.variant_id' => ['required', 'integer', 'distinct'],
            'sizes.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'sizes.*.price' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'sizes.*.weight_kg' => ['required', 'numeric', 'min:0.001', 'max:999'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'sizes.required' => 'Choose at least one size to move to retail.',
            'sizes.*.quantity.min' => 'Move at least one piece of each chosen size.',
            'sizes.*.price.gt' => 'Set a retail price above zero for each size.',
            'sizes.*.weight_kg.min' => 'Set a weight for each size.',
        ];
    }
}
