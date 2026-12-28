<?php

namespace App\Modules\Commerce\Http\Requests\Api\Owner;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class OwnerCustomerListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.customers.view') ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'sales' => ['nullable', Rule::in(['sold', 'unsold'])],
            'badge' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array{badge: int|null, search: string|null, from: Carbon|null, to: Carbon|null, sales: string|null}
     */
    public function filters(): array
    {
        return [
            'badge' => $this->integer('badge') ?: null,
            'search' => $this->validated('search'),
            'from' => $this->date('from', 'Y-m-d', display_timezone()),
            'to' => $this->date('to', 'Y-m-d', display_timezone()),
            'sales' => $this->validated('sales'),
        ];
    }
}
