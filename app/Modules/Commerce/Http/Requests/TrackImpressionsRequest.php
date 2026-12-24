<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TrackImpressionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'visitor_key' => ['required', 'uuid'],
            'product_ids' => ['required', 'array', 'max:60'],
            'product_ids.*' => ['integer', 'min:1'],
        ];
    }
}
