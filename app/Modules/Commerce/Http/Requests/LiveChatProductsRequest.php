<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LiveChatProductsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.live-sales.manage') ?? false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'product_ids' => ['required', 'array', 'min:1', 'max:10'],
            'product_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ];
    }
}
