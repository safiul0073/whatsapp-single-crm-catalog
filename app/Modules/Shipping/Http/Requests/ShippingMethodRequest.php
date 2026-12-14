<?php

namespace App\Modules\Shipping\Http\Requests;

use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Services\Carriers\UpsRateClient;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ShippingMethodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['is_active' => $this->boolean('is_active')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $workspaceId = app(WorkspaceResolver::class)->current($this->user())->id;
        $method = $this->route('method');

        return [
            'name' => ['required', 'string', 'max:80', Rule::unique('shipping_methods')->where('workspace_id', $workspaceId)->ignore($method instanceof ShippingMethod ? $method->id : null)],
            'carrier' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:200'],
            'estimated_delivery_min_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'estimated_delivery_max_days' => ['nullable', 'integer', 'min:0', 'max:365', 'gte:estimated_delivery_min_days'],
            'round_up_to_kg' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['boolean'],
            'live_carrier_account_id' => ['nullable', 'integer', Rule::exists('shipping_carrier_accounts', 'id')->where('workspace_id', $workspaceId)->where('carrier', 'ups')],
            'live_service_code' => ['nullable', 'required_with:live_carrier_account_id', Rule::in(array_keys(UpsRateClient::SERVICES))],
            'live_markup_percent' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'live_markup_fixed' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'live_service_code.required_with' => __('Choose which UPS service to price with.'),
            'estimated_delivery_max_days.gte' => __('Max delivery days must be at least the min delivery days.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function methodData(): array
    {
        $live = $this->filled('live_carrier_account_id');

        return [
            'name' => $this->input('name'),
            'carrier' => $this->input('carrier'),
            'description' => $this->input('description'),
            'estimated_delivery_min_days' => $this->input('estimated_delivery_min_days'),
            'estimated_delivery_max_days' => $this->input('estimated_delivery_max_days'),
            'round_up_to_kg' => $this->input('round_up_to_kg'),
            'is_active' => $this->boolean('is_active'),
            'live_carrier_account_id' => $live ? (int) $this->input('live_carrier_account_id') : null,
            'live_service_code' => $live ? $this->input('live_service_code') : null,
            'live_markup_percent' => $this->input('live_markup_percent'),
            'live_markup_fixed' => $this->input('live_markup_fixed'),
        ];
    }
}
