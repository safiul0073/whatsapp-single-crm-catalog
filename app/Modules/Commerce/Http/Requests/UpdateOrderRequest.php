<?php

namespace App\Modules\Commerce\Http\Requests;

/**
 * Owners edit only an order's products; customer, address and shipping method always come from the order.
 */
class UpdateOrderRequest extends CreateUnifiedOrderRequest
{
    protected function prepareForValidation(): void {}

    public function authorize(): bool
    {
        return $this->user()?->can('commerce.orders.update') ?? false;
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['draft'] = ['prohibited'];
        $rules['adjustments'] = ['prohibited'];
        $rules['groups'] = ['required_without:boxes', 'array', 'max:50'];
        $rules['groups.*.keep_group_id'] = ['nullable', 'integer', 'min:1'];
        // Custom order boxes: retail pieces packed together, re-checked against the box size when saved.
        $rules['boxes'] = ['sometimes', 'array', 'max:5'];
        $rules['boxes.*.template_id'] = ['required', 'integer', 'min:1'];
        $rules['boxes.*.pack_count'] = ['required', 'integer', 'min:1', 'max:500'];
        $rules['boxes.*.items'] = ['required', 'array', 'min:1', 'max:200'];
        $rules['boxes.*.items.*.variant_id'] = ['required', 'integer', 'min:1'];
        $rules['boxes.*.items.*.quantity'] = ['required', 'integer', 'min:1', 'max:10000'];
        foreach (array_keys($rules) as $field) {
            if (in_array($field, ['contact_id', 'shipping_method_id', 'customer_reference'], true) || str_starts_with($field, 'customer.') || str_starts_with($field, 'shipping_address.')) {
                $rules[$field] = ['exclude'];
            }
        }
        foreach (['groups.*.variant_id', 'groups.*.quantity', 'groups.*.color_id', 'groups.*.box_count'] as $field) {
            $rules[$field] = array_merge(['exclude_with:groups.*.keep_group_id'], $rules[$field]);
        }

        return $rules;
    }

    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'groups.required_without' => 'An order needs at least one product line or box.',
            'boxes.*.items.required' => 'A box needs at least one piece. Remove the box instead.',
            'boxes.*.items.min' => 'A box needs at least one piece. Remove the box instead.',
        ]);
    }
}
