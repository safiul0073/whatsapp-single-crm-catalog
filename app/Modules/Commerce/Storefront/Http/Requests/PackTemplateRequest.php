<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PackTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'published' => ['required', 'boolean'],
            'position' => ['required', 'integer', 'min:0', 'max:10000'],
            'max_weight_kg' => ['required', 'numeric', 'min:0.001', 'max:99999'],
            'min_weight_kg' => ['nullable', 'numeric', 'min:0', 'lt:max_weight_kg'],
            'packaging_weight_kg' => ['nullable', 'numeric', 'min:0', 'lt:max_weight_kg'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'max_weight_kg.required' => 'Set how many kilograms this box can hold.',
            'min_weight_kg.lt' => 'The minimum fill weight must be below the box capacity.',
            'packaging_weight_kg.lt' => 'The packaging weight must be below the box capacity.',
        ];
    }
}
