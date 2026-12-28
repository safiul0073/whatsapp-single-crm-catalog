<?php

namespace App\Modules\Commerce\Http\Requests\Api\Owner;

use Illuminate\Foundation\Http\FormRequest;

class OwnerOrderListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.orders.view') ?? false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:40'],
            'source' => ['nullable', 'string', 'max:40'],
            'payment_state' => ['nullable', 'string', 'max:40'],
            'contact_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        $filters = $this->safe()->except('page');
        if (! $this->user()->can('commerce.orders.payments.view')) {
            unset($filters['payment_state']);
        }

        return $filters;
    }
}
