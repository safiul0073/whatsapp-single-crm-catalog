<?php

namespace App\Modules\Commerce\Http\Requests\Api\Owner;

use Illuminate\Foundation\Http\FormRequest;

class OwnerProductStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.products.manage') ?? false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'cells' => ['present', 'array', 'max:1000'],
            'cells.*' => ['array:color,size,stock'],
            'cells.*.color' => ['nullable', 'string', 'max:255'],
            'cells.*.size' => ['nullable', 'string', 'max:255'],
            'cells.*.stock' => ['required', 'integer', 'min:0', 'max:100000'],
            'hidden_colors' => ['present', 'array', 'max:100'],
            'hidden_colors.*' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'cells.*.stock.min' => __('Stock cannot be below zero.'),
            'cells.*.stock.max' => __('Enter at most 100,000 pieces for one size.'),
        ];
    }
}
