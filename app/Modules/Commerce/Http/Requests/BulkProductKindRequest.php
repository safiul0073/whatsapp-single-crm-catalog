<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BulkProductKindRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.products.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['required', 'integer', 'distinct'],
            'selling_mode' => ['required', 'in:retail,wholesale'],
        ];
    }

    public function messages(): array
    {
        return [
            'ids.required' => __('Select at least one product.'),
            'ids.max' => __('You can move up to 100 products at a time.'),
        ];
    }
}
