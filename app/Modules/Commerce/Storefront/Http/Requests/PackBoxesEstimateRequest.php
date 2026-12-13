<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PackBoxesEstimateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('store_workspace');
    }

    public function rules(): array
    {
        return [
            'country' => ['nullable', 'string', 'size:2'],
            'boxes' => ['required', 'array', 'min:1', 'max:20'],
            'boxes.*' => ['array:template_id,pack_count,items'],
            'boxes.*.template_id' => ['required', 'integer', 'min:1'],
            'boxes.*.pack_count' => ['required', 'integer', 'min:1', 'max:100'],
            'boxes.*.items' => ['required', 'array', 'min:1', 'max:200'],
            'boxes.*.items.*' => ['array:variant_id,quantity'],
            'boxes.*.items.*.variant_id' => ['required', 'integer', 'min:1'],
            'boxes.*.items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
        ];
    }
}
