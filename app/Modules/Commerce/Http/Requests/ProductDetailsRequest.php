<?php

namespace App\Modules\Commerce\Http\Requests;

use App\Modules\Commerce\Storefront\Services\FeatureIconCatalog;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use libphonenumber\PhoneNumberUtil;

class ProductDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.products.manage') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merges = [];

        foreach (['tier_prices', 'colors', 'specifications', 'shipping_countries'] as $field) {
            if ($this->exists($field) && $this->input($field) === null) {
                $merges[$field] = [];
            }
        }

        if ($this->exists('category_id') && ! $this->exists('attribute_values')) {
            $merges['attribute_values'] = [];
        }

        if ($this->exists('features')) {
            $features = $this->input('features');
            if (is_string($features)) {
                $features = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $features))));
            }
            $merges['features'] = $features ?? [];
        }

        if ($this->exists('feature_highlights')) {
            $featureHighlights = $this->input('feature_highlights');
            if (is_string($featureHighlights)) {
                $featureHighlights = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $featureHighlights))));
            }
            $merges['feature_highlights'] = $featureHighlights ?? [];
        }

        if ($this->has('ws_enabled')) {
            $merges['ws_enabled'] = $this->boolean('ws_enabled');
        }

        if ($this->exists('ws_size_ratios')) {
            $wsRatios = $this->input('ws_size_ratios');
            if (is_array($wsRatios)) {
                foreach ($wsRatios as $colorName => $ratios) {
                    if (is_array($ratios)) {
                        $wsRatios[$colorName] = array_filter($ratios, fn ($v) => $v !== null && $v !== '');
                    }
                }
                $wsRatios = array_filter($wsRatios);
            }
            $merges['ws_size_ratios'] = ! empty($wsRatios) ? $wsRatios : null;
        }

        if ($this->exists('ws_pack_prices')) {
            $rows = collect((array) $this->input('ws_pack_prices'))
                ->filter(fn ($row): bool => is_array($row) && filled($row['packs'] ?? null)
                    && (filled($row['price'] ?? null) || array_filter((array) ($row['countries'] ?? []), fn ($price): bool => filled($price)) !== []))
                ->sortBy(fn (array $row): int => (int) $row['packs'])
                ->values()
                ->all();
            $merges['ws_pack_prices'] = $rows !== [] ? $rows : null;
        }

        if ($this->has('moq')) {
            $merges['moq'] = max(1, (int) $this->input('moq', 1));
        }

        if ($this->has('condition')) {
            $merges['condition'] = $this->input('condition', 'new') ?: 'new';
        }

        if ($this->has('country_of_origin')) {
            $merges['country_of_origin'] = $this->input('country_of_origin', 'BD') ?: 'BD';
        }

        if ($this->has('visibility')) {
            $merges['visibility'] = $this->input('visibility', 'published') ?: 'published';
        }

        if ($this->has('status')) {
            $merges['status'] = $this->input('status', 'active') ?: 'active';
        }

        if (! empty($merges)) {
            $this->merge($merges);
        }
    }

    public function rules(): array
    {
        $workspaceId = app(WorkspaceResolver::class)->current($this->user())?->id;
        $productId = $this->route('product')?->id;

        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'alpha_dash', 'max:255', Rule::unique('commerce_products')->where('workspace_id', $workspaceId)->ignore($productId)],
            'sku' => ['nullable', 'string', 'max:120'],
            'visibility' => ['nullable', 'in:published,hidden'],
            'category_id' => ['nullable', 'integer', Rule::exists('commerce_categories', 'id')->where('workspace_id', $workspaceId)],
            'brand_id' => ['nullable', 'integer', Rule::exists('commerce_brands', 'id')->where('workspace_id', $workspaceId)->where('is_active', true)],
            'audience_id' => ['nullable', 'integer', Rule::exists('commerce_audiences', 'id')->where('workspace_id', $workspaceId)->where('is_active', true)],
            'brand' => ['nullable', 'string', 'max:120'],
            'short_description' => ['nullable', 'string', 'max:1000'],
            'description' => ['nullable', 'string', 'max:16777215'],
            'translations' => ['nullable', 'array:es,pt,ar'],
            'translations.*' => ['nullable', 'array:name,short_description,description'],
            'translations.*.name' => ['nullable', 'string', 'max:255'],
            'translations.*.short_description' => ['nullable', 'string', 'max:1000'],
            'translations.*.description' => ['nullable', 'string', 'max:16777215'],
            'care_information' => ['nullable', 'string', 'max:2000'],
            'features' => ['nullable', 'array'],
            'features.*' => ['nullable', 'string', 'max:255'],
            'feature_highlights' => ['nullable', 'array', 'max:12'],
            'feature_highlights.*.icon' => ['nullable', 'string', 'max:80', FeatureIconCatalog::ICON_RULE],
            'feature_highlights.*.label' => ['nullable', 'string', 'max:80'],
            'shipping_countries' => ['nullable', 'array'],
            'specifications' => ['nullable', 'array'],
            'attribute_values' => ['nullable', 'array'],
            'attribute_values.*' => ['nullable'],
            'fit' => ['nullable', 'string', 'max:120'],
            'set_includes' => ['nullable', 'string', 'max:200'],
            'gender' => ['nullable', 'string', 'max:100'],
            'season' => ['nullable', 'string', 'max:100'],
            'shipping_info' => ['nullable', 'string', 'max:200'],
            'delivery_time' => ['nullable', 'string', 'max:200'],
            'moq' => ['nullable', 'integer', 'min:1'],
            'default_stock' => ['nullable', 'integer', 'min:0'],
            'stock_matrix' => ['nullable', 'array'],
            'stock_matrix.*' => ['array'],
            'stock_matrix.*.*' => ['nullable', 'integer', 'min:0'],
            'stock_matrix_colors' => ['nullable', 'array'],
            'stock_matrix_colors.*' => ['required', 'string', 'max:255'],
            'stock_matrix_disabled' => ['nullable', 'array'],
            'stock_matrix_disabled.*' => ['nullable', 'boolean'],
            'stock_matrix_sizes' => ['nullable', 'array'],
            'stock_matrix_sizes.*' => ['required', 'string', 'max:255'],
            'condition' => ['nullable', 'in:new,refurbished,used'],
            'status' => ['nullable', 'in:active,draft,archived'],
            'audience' => ['nullable', 'string', 'max:80'],
            'fabric_gsm' => ['nullable', 'string', 'max:80'],
            'material' => ['nullable', 'string', 'max:120'],
            'default_unit_weight_kg' => ['nullable', 'numeric', 'min:0.001', 'max:100'],
            'single_piece_price' => ['nullable', 'numeric', 'min:0.01', 'max:9999999'],
            'wholesale_price' => ['nullable', 'numeric', 'min:0.01', 'max:9999999'],
            'suggested_resale_price' => ['nullable', 'numeric', 'min:0.01', 'max:9999999'],
            'referral_commission_type' => ['nullable', 'in:fixed,percent'],
            'referral_commission_value' => ['nullable', 'required_with:referral_commission_type', 'numeric', 'min:0', $this->input('referral_commission_type') === 'percent' ? 'max:100' : 'max:9999999'],
            'selling_mode' => [Rule::requiredIf($this->routeIs('user.commerce.products.store', 'api.v1.owner.commerce.products.store')), 'nullable', 'in:retail,wholesale'],
            'ws_enabled' => ['nullable', 'boolean'],
            'ws_min_sizes' => ['nullable', 'integer', 'min:1', 'max:20'],
            'ws_color_moq' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'ws_main_moq' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'ws_size_ratios' => ['nullable', 'array'],
            'ws_size_ratios.*' => ['nullable', 'array'],
            'ws_size_ratios.*.*' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'ws_ratio_multiplier' => ['nullable', 'integer', 'min:1', 'max:100'],
            'ws_moq_unit' => ['nullable', 'in:pcs,packs'],
            'ws_pack_prices' => ['nullable', 'array', 'max:100'],
            'ws_pack_prices.*.packs' => ['required', 'integer', 'min:1', 'max:500', 'distinct'],
            'ws_pack_prices.*.price' => ['required', 'numeric', 'min:0.01', 'max:9999999'],
            'ws_pack_prices.*.countries' => ['nullable', 'array:'.implode(',', PhoneNumberUtil::getInstance()->getSupportedRegions())],
            'ws_pack_prices.*.countries.*' => ['nullable', 'numeric', 'decimal:0,4', 'min:0.01', 'max:9999999'],
            'country_of_origin' => ['nullable', 'string', 'max:2'],
            'tier_prices' => ['nullable', 'array'],
            'tier_prices.*.min_quantity' => ['nullable', 'integer', 'min:1', 'distinct'],
            'tier_prices.*.max_quantity' => ['nullable', 'integer', 'min:1', 'gte:tier_prices.*.min_quantity'],
            'tier_prices.*.unit_price' => ['nullable', 'numeric', 'min:0.01'],
            'tier_prices.*.discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'colors' => ['nullable', 'array'],
            'colors.*.id' => ['nullable', 'integer', Rule::exists('commerce_product_colors', 'id')->where('product_id', $productId)->where('workspace_id', $workspaceId)],
            'colors.*.name' => ['nullable', 'string', 'max:100'],
            'colors.*.hex_code' => ['nullable', 'string', 'max:30'],
            'colors.*.color_family' => ['nullable', 'string', 'max:50'],
            'colors.*.swatch_media_id' => ['nullable', 'integer', Rule::exists('media', 'id')->where('uploaded_by', $this->user()?->id)->where('type', 'image')],
            'next_step' => ['sometimes', 'integer', 'between:1,9'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'ws_pack_prices.*.packs' => __('number of packs'),
            'ws_pack_prices.*.price' => __('normal pack price'),
            'ws_pack_prices.*.countries.*' => __('country pack price'),
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! $this->route('product')) {
                return;
            }
            $product = $this->route('product');
            $colors = $product->colors()->pluck('id')->map(fn ($id): string => (string) $id)->all();
            $sizes = $product->options()->where('code', 'size')->first()?->values()->pluck('value')->all() ?? [];
            foreach ($this->input('ws_size_ratios', []) ?? [] as $colorId => $ratios) {
                if (! in_array((string) $colorId, $colors, true) || array_diff(array_keys($ratios ?? []), $sizes) !== []) {
                    $validator->errors()->add('ws_size_ratios', 'Size ratios must reference this product’s colors and sizes.');
                } elseif (array_sum(array_map('intval', $ratios ?? [])) < 1) {
                    $validator->errors()->add('ws_size_ratios', 'Each color needs at least one size with quantity above 0.');
                }
            }
        }];
    }
}
