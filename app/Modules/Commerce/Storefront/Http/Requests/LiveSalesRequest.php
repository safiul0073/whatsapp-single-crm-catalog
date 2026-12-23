<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LiveSalesRequest extends FormRequest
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
        $send = str_ends_with($this->path(), 'live-sales/messages');

        return [
            'visitor_key' => ['required', 'uuid'],
            'path' => ['nullable', 'string', 'max:500'],
            'body' => [$send ? 'required' : 'nullable', 'string', 'max:2000'],
        ];
    }
}
