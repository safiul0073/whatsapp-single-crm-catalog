<?php

namespace App\Modules\Commerce\Http\Requests\Api\Owner;

use App\Modules\Commerce\Http\Requests\CreateUnifiedOrderRequest;

/** Prices the products while staff are still filling in the customer and the address. */
class OwnerOrderPreviewRequest extends CreateUnifiedOrderRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = parent::rules();
        foreach (['customer.name', 'customer.phone', 'customer.email', 'shipping_address.name', 'shipping_address.phone', 'shipping_address.line1', 'shipping_address.city', 'shipping_address.country'] as $field) {
            $rules[$field] = ['nullable', 'string', 'max:255'];
        }

        return $rules;
    }
}
