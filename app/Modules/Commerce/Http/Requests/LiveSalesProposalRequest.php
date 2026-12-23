<?php

namespace App\Modules\Commerce\Http\Requests;

use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Rules\CountryCode;
use Illuminate\Foundation\Http\FormRequest;

class LiveSalesProposalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.live-sales.manage') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $address = $this->input('shipping_address');
        if (is_array($address) && isset($address['country']) && is_string($address['country'])) {
            $address['country'] = strtoupper(trim($address['country']));
            $this->merge(['shipping_address' => $address]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'in:'.LiveSalesProposal::KIND_CART.','.LiveSalesProposal::KIND_ORDER],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.variant_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'coupon_code' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:1000'],
            'shipping_address' => ['nullable', 'array'],
            'shipping_address.name' => ['nullable', 'string', 'max:120'],
            'shipping_address.phone' => ['nullable', 'string', 'max:30'],
            'shipping_address.address' => ['nullable', 'string', 'max:500'],
            'shipping_address.city' => ['nullable', 'string', 'max:120'],
            'shipping_address.postal_code' => ['nullable', 'string', 'max:30'],
            'shipping_address.country' => ['nullable', new CountryCode],
        ];
    }
}
