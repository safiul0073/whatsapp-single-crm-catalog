<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LiveSalesAssistRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'visitor_key' => ['required', 'uuid'],
            'path' => ['nullable', 'string', 'max:500'],
            'selection' => ['nullable', 'array:product_id,mode,lines'],
            'selection.product_id' => ['required_with:selection', 'integer'],
            'selection.mode' => ['required_with:selection', 'in:retail,wholesale'],
            'selection.lines' => ['nullable', 'array', 'max:60'],
            'selection.lines.*' => ['array:color_id,size,quantity'],
            'selection.lines.*.color_id' => ['nullable', 'integer'],
            'selection.lines.*.size' => ['nullable', 'string', 'max:40'],
            'selection.lines.*.quantity' => ['required', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
