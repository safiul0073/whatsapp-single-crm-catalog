<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ProductCountryPricesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.products.manage') ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $price = ['nullable', 'numeric', 'decimal:0,4', 'min:0.01', 'max:9999999'];

        return [
            'products' => ['required', 'array', 'max:100'],
            'products.*' => ['array:single_piece_price,wholesale_price,pack_prices'],
            'products.*.single_piece_price' => $price,
            'products.*.wholesale_price' => $price,
            'products.*.pack_prices' => ['nullable', 'array', 'max:100'],
            'products.*.pack_prices.*' => $price,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'products.*.single_piece_price' => __('retail price'),
            'products.*.wholesale_price' => __('wholesale price'),
            'products.*.pack_prices.*' => __('pack price'),
        ];
    }
}
