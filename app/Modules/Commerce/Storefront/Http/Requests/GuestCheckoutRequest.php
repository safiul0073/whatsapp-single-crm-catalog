<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Rules\CountryCode;
use App\Rules\InternationalPhone;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Checkout without a customer account, allowed only when the store enables guest checkout.
 */
class GuestCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        $workspace = $this->attributes->get('store_workspace');

        return $workspace && (bool) (StorefrontSetting::query()->where('workspace_id', $workspace->id)->first()?->config['guest_checkout'] ?? false);
    }

    protected function prepareForValidation(): void
    {
        $address = $this->input('shipping_address');
        if (is_array($address)) {
            $address['country'] = strtoupper(trim((string) ($address['country'] ?? '')));
            $region = preg_match('/^[A-Z]{2}$/', $address['country']) ? $address['country'] : null;
            $address['phone'] = InternationalPhone::normalize($address['phone'] ?? null, $region) ?? ($address['phone'] ?? null);
            $this->merge(['shipping_address' => $address]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'email' => ['nullable', 'email', 'max:255'],
            'shipping_address' => ['required', 'array'],
            'shipping_address.name' => ['required', 'string', 'max:150'],
            'shipping_address.phone' => ['required', 'string', 'max:32', new InternationalPhone],
            'shipping_address.line1' => ['required', 'string', 'max:255'],
            'shipping_address.line2' => ['nullable', 'string', 'max:255'],
            'shipping_address.city' => ['required', 'string', 'max:120'],
            'shipping_address.state' => ['nullable', 'string', 'max:120'],
            'shipping_address.postal_code' => ['nullable', 'string', 'max:30'],
            'shipping_address.country' => ['required', new CountryCode],
            'shipping_method_id' => ['nullable', 'integer'],
            'hold' => ['sometimes', 'boolean'],
            'marketing_consent' => ['sometimes', 'boolean'],
            'payment_method_id' => [$this->route()->getActionMethod() === 'guestStore' && ! $this->boolean('hold') ? 'required' : 'nullable', 'string', 'max:60'],
        ];
    }
}
