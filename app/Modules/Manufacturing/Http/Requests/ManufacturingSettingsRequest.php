<?php

namespace App\Modules\Manufacturing\Http\Requests;

use App\Modules\Manufacturing\Models\ManufacturingSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ManufacturingSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manufacturing.settings.manage');
    }

    /**
     * The settings form sends option lists as comma-separated text.
     */
    protected function prepareForValidation(): void
    {
        foreach (['fabrics', 'gsm_options', 'sizes'] as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => array_values(array_filter(array_map('trim', explode(',', (string) $this->input($key))), fn (string $value): bool => $value !== ''))]);
            }
        }
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'update' => [
                'enabled' => ['boolean'],
                'inquiry_prefix' => ['required', 'string', 'max:12', 'regex:/^[A-Z0-9\-]+$/'],
                'quotation_prefix' => ['required', 'string', 'max:12', 'regex:/^[A-Z0-9\-]+$/', 'different:inquiry_prefix'],
                'default_margin_percent' => ['required', 'numeric', 'min:0', 'max:500'],
                'default_min_qty' => ['required', 'integer', 'min:1', 'max:1000000'],
                'quotation_valid_days' => ['required', 'integer', 'min:1', 'max:365'],
                'advance_percent' => ['required', 'integer', 'min:0', 'max:100'],
                'whatsapp_notifications' => ['boolean'],
                'fabrics' => ['nullable', 'array', 'max:50'],
                'fabrics.*' => ['string', 'max:120'],
                'gsm_options' => ['nullable', 'array', 'max:30'],
                'gsm_options.*' => ['integer', 'between:60,800'],
                'sizes' => ['nullable', 'array', 'max:30'],
                'sizes.*' => ['string', 'max:20'],
                'customizations' => ['nullable', 'array'],
                'customizations.*' => [Rule::in(ManufacturingSetting::DEFAULT_OPTIONS['customizations'])],
            ],
            'storeProductType', 'updateProductType' => [
                'name' => ['required', 'string', 'max:120'],
                'description' => ['nullable', 'string', 'max:500'],
                'image' => ['nullable', 'string', 'max:500', 'regex:#^(?:/(?!/)|https?://)#'],
                'min_qty' => ['required', 'integer', 'min:1', 'max:1000000'],
                'fabrics' => ['nullable', 'array', 'max:50'],
                'fabrics.*' => ['string', 'max:120'],
                'gsm_options' => ['nullable', 'array', 'max:30'],
                'gsm_options.*' => ['integer', 'between:60,800'],
                'active' => ['boolean'],
                'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
            ],
            default => [],
        };
    }
}
