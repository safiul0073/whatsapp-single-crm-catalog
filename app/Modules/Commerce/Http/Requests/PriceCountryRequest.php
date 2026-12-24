<?php

namespace App\Modules\Commerce\Http\Requests;

use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Rules\CountryCode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PriceCountryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.products.manage') ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('country_code'))) {
            $this->merge(['country_code' => strtoupper(trim($this->input('country_code')))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $workspace = app(WorkspaceResolver::class)->current($this->user())->id;

        $percent = ['required', 'numeric', 'decimal:0,2', 'min:-90', 'max:1000'];

        return [
            ...($this->route('id') ? [] : ['country_code' => ['required', new CountryCode, Rule::unique('commerce_price_countries', 'country_code')->where('workspace_id', $workspace)]]),
            'retail_percent' => $percent,
            'wholesale_percent' => $percent,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['country_code.unique' => __('This country already has its own prices.')];
    }
}
