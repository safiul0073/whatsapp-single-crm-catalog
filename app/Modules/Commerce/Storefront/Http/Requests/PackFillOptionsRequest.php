<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PackFillOptionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('store_workspace');
    }

    public function rules(): array
    {
        return [
            'remaining_kg' => ['required', 'numeric', 'gt:0', 'max:1000'],
            'exclude_variant_ids' => ['nullable', 'array', 'max:200'],
            'exclude_variant_ids.*' => ['integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ];
    }
}
