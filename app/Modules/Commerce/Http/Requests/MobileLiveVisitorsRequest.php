<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MobileLiveVisitorsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canAny(['commerce.customers.view', 'commerce.live-sales.view']) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'filter' => ['nullable', Rule::in(['all', 'in_cart', 'returning'])],
        ];
    }
}
