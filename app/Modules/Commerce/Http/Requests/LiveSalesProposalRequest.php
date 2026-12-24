<?php

namespace App\Modules\Commerce\Http\Requests;

use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Rules\CountryCode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            // A line is one retail size, or wholesale packs of one product.
            'items.*.variant_id' => ['required_without:items.*.product_id', 'integer', 'min:1'],
            'items.*.quantity' => ['required_without:items.*.product_id', 'integer', 'min:1', 'max:999'],
            'items.*.product_id' => ['nullable', 'integer', 'min:1'],
            'items.*.colors' => ['required_with:items.*.product_id', 'array', 'min:1', 'max:50'],
            'items.*.colors.*.color_id' => ['required', 'integer', 'min:1'],
            'items.*.colors.*.box_count' => ['required', 'integer', 'min:1', 'max:500'],
            'coupon_code' => ['nullable', 'string', 'max:50', 'prohibits:discount_type'],
            'discount_type' => ['nullable', Rule::in([LiveSalesProposal::PERCENTAGE, LiveSalesProposal::FIXED])],
            'discount_value' => ['nullable', 'required_with:discount_type', 'numeric', 'decimal:0,4', 'gt:0', $this->input('discount_type') === LiveSalesProposal::PERCENTAGE ? 'max:90' : 'max:9999999'],
            'discount_minutes' => ['nullable', 'integer', 'min:5', 'max:10080'],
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

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'coupon_code.prohibits' => __('Use a coupon code or a discount, not both.'),
            'discount_value.required_with' => __('Enter the discount amount.'),
        ];
    }
}
