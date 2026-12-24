<?php

namespace App\Modules\Commerce\Http\Requests;

use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Rules\CountryCode;
use App\Rules\InternationalPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OwnerCartOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.orders.create') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $address = $this->input('shipping_address');
        if (is_array($address)) {
            $country = is_string($address['country'] ?? null) ? strtoupper(trim($address['country'])) : '';
            $address['country'] = $country;
            $address['phone'] = InternationalPhone::normalize($address['phone'] ?? null, preg_match('/^[A-Z]{2}$/', $country) ? $country : null) ?? ($address['phone'] ?? null);
            $this->merge(['shipping_address' => $address]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        /** @var Cart $cart */
        $cart = $this->route('cart');
        $typed = $cart->customer_id === null || ! $this->filled('address_id');
        $required = $typed ? 'required' : 'exclude';

        return [
            'address_id' => ['nullable', 'integer', Rule::exists('commerce_customer_addresses', 'id')->where('workspace_id', $cart->workspace_id)->where('customer_id', $cart->customer_id)],
            'email' => ['nullable', 'email', 'max:255'],
            'shipping_address' => [$required, 'array'],
            'shipping_address.name' => [$required, 'string', 'max:150'],
            'shipping_address.phone' => [$required, 'string', 'max:32', new InternationalPhone],
            'shipping_address.line1' => [$required, 'string', 'max:255'],
            'shipping_address.line2' => ['nullable', 'string', 'max:255'],
            'shipping_address.city' => [$required, 'string', 'max:120'],
            'shipping_address.state' => ['nullable', 'string', 'max:120'],
            'shipping_address.postal_code' => ['nullable', 'string', 'max:30'],
            'shipping_address.country' => [$required, new CountryCode],
            'shipping_method_id' => ['nullable', 'integer'],
            'payment_method_id' => ['nullable', 'string', Rule::in(array_column(StoreOrderSetting::paymentMethods($cart->workspace_id, true), 'id'))],
            'expected_total' => [$this->routeIs('*.order.store') ? 'required' : 'exclude', 'numeric', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'address_id.exists' => 'Choose one of this customer\'s saved addresses.',
            'payment_method_id.in' => 'Choose an available payment method.',
            'expected_total.required' => 'Wait for the total, then place the order.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return collect(['name', 'phone', 'line1', 'line2', 'city', 'state', 'postal_code', 'country'])
            ->mapWithKeys(fn (string $field): array => ['shipping_address.'.$field => $field === 'line1' ? 'address' : str_replace('_', ' ', $field)])->all();
    }
}
