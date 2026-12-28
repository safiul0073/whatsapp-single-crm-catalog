<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductMedia;
use App\Modules\Commerce\Models\ProductOption;
use App\Modules\Commerce\Models\ProductOptionValue;
use App\Modules\Commerce\Models\ProductTierPrice;
use App\Modules\Commerce\Models\ProductVariant;

/** Products as the owner web app reads them: chosen fields only, prices as decimal text. */
class OwnerProductPresenter
{
    public function __construct(
        protected InventoryService $inventory,
        protected ProductReadinessService $readiness,
        protected ProductFormService $forms,
        protected ProductShowcaseLink $showcase,
    ) {}

    /** @return array<string, mixed> One line of the product list, from ProductListService::query() */
    public function row(Product $product): array
    {
        $isRetail = $product->selling_mode === 'retail';
        $pack = ! $isRetail && $product->usesPackPricing() ? $product->packPrices()[0] : null;

        return [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'status' => $product->status,
            'visibility' => $product->visibility,
            'selling_mode' => $product->selling_mode,
            'image_url' => $product->primaryMedia?->thumbnail_url,
            'category' => $product->category?->name,
            'brand' => $product->brandRecord?->name ?? $product->brand,
            'audience' => $product->audienceRecord?->name ?? $product->audience,
            'price' => $this->amount(($isRetail ? $product->single_piece_price : $product->wholesale_price) ?? $product->starting_price),
            'pack_price' => $pack ? ['packs' => $pack['packs'], 'price' => $this->amount($pack['price'])] : null,
            'minimum' => $this->minimum($product),
            'variants' => (int) $product->live_variants_count,
            'stock' => (int) $product->live_stock_total,
            'out' => (int) $product->out_of_stock_count,
            'low' => (int) $product->low_stock_count,
            'retail_source' => $product->retailSource?->only(['id', 'name']),
            'showcase_url' => $this->showcase->url($product),
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> Everything the product form edits */
    public function detail(Product $product): array
    {
        $product->unsetRelations()->load(['gallery', 'options.values', 'colors', 'tierPrices', 'variants', 'primaryMedia', 'retailSource:id,name', 'retailCopy:id,name,retail_source_product_id']);
        $sizes = $this->option($product, 'size');
        $smartFit = $this->forms->smartFit($product);
        $packs = $this->forms->packCountries($product);

        return [
            ...$product->only(['id', 'name', 'sku', 'status', 'visibility', 'selling_mode', 'category_id', 'brand_id', 'audience_id', 'short_description', 'description', 'material', 'fit', 'set_includes', 'gender', 'season', 'referral_commission_type']),
            'image_url' => $product->primaryMedia?->thumbnail_url,
            'single_piece_price' => $this->amount($product->single_piece_price),
            'wholesale_price' => $this->amount($product->wholesale_price),
            'suggested_resale_price' => $this->amount($product->suggested_resale_price),
            'referral_commission_value' => $this->amount($product->referral_commission_value),
            'attribute_values' => (object) ($product->attribute_values ?? []),
            'translations' => (object) ($product->translations ?? []),
            'specifications' => $this->specifications($product),
            'feature_highlights' => collect($product->feature_highlights ?? [])->filter(fn (mixed $item): bool => is_array($item) && filled($item['label'] ?? null))
                ->map(fn (array $item): array => ['label' => (string) $item['label'], 'icon' => (string) ($item['icon'] ?? '')])->values()->all(),
            'moq' => (int) ($product->moq ?? 1),
            'tier_prices' => $product->tierPrices->map(fn (ProductTierPrice $tier): array => ['min_quantity' => $tier->min_quantity, 'max_quantity' => $tier->max_quantity, 'unit_price' => $this->amount($tier->unit_price), 'discount_percentage' => $this->amount($tier->discount_percentage)])->values()->all(),
            'gallery' => $product->gallery->filter(fn (ProductMedia $item): bool => $item->media !== null)->map(fn (ProductMedia $item): array => [
                'media_id' => $item->media_id,
                'color_id' => $item->color_id,
                'type' => $item->media_type,
                'name' => $item->media->name,
                'url' => $item->media->url,
                'thumbnail_url' => $item->media->thumbnail_url,
                'alt_text' => $item->alt_text,
                'is_primary' => (bool) $item->is_primary,
            ])->values()->all(),
            'colors' => $product->colors->sortBy('position')->map(fn (ProductColor $color): array => $color->only(['id', 'name', 'hex_code']))->values()->all(),
            'sizes' => $sizes?->values->sortBy('position')->map(fn (ProductOptionValue $value): array => ['value' => $value->value, 'weight' => $this->amount($value->weight), 'weight_unit' => $value->weight_unit ?? 'kg'])->values()->all() ?? [],
            'other_options' => $product->options->reject(fn (ProductOption $option): bool => in_array(strtolower($option->code), ['size', 'color'], true))
                ->map(fn (ProductOption $option): array => ['name' => $option->name, 'code' => $option->code, 'values' => $option->values->sortBy('position')->pluck('value')->values()->all()])->values()->all(),
            'size_chart' => $product->size_chart,
            'smart_fit' => $smartFit,
            'stock' => $this->stock($product),
            'can_move_to_retail' => $product->retail_source_product_id === null && $product->isWholesaleEnabled(),
            'wholesale' => [
                'enabled' => (bool) $product->ws_enabled,
                'moq_unit' => $product->ws_moq_unit ?: 'pcs',
                'main_moq' => (int) ($product->ws_main_moq ?? 1),
                'min_sizes' => $product->ws_min_sizes,
                'color_moq' => (int) ($product->ws_color_moq ?? 1),
                'ratio_multiplier' => (int) ($product->ws_ratio_multiplier ?? 1),
                'size_ratios' => (object) ($product->ws_size_ratios ?? []),
                'pack_prices' => $packs['rows'],
                'countries' => $packs['countries'],
            ],
            'retail_source' => $product->retailSource?->only(['id', 'name']),
            'retail_copy' => $product->retailCopy?->only(['id', 'name']),
            'showcase_url' => $this->showcase->url($product),
            'issues' => array_column($this->readiness->issues($product), 'message'),
            'warnings' => array_column($this->readiness->warnings($product), 'message'),
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The color × size stock table of one product.
     *
     * @return array<string, mixed>
     */
    public function matrix(Product $product): array
    {
        $matrix = $this->inventory->matrix($product);
        $matrix['cells'] = array_map(fn (array $row): array => array_map(
            fn (?array $cell): ?array => $cell === null ? null : array_diff_key($cell, ['adjust_url' => true, 'history_url' => true]),
            $row,
        ), $matrix['cells']);

        return [
            'id' => $product->id,
            'name' => $product->name,
            'selling_mode' => $product->selling_mode,
            'threshold' => $this->inventory->threshold($product->workspace_id),
            'can_move_to_retail' => $product->retail_source_product_id === null && $product->isWholesaleEnabled(),
            ...$matrix,
        ];
    }

    /** A saved amount without needless zeros: "25.0000" becomes "25", "9.5000" becomes "9.50". */
    public function amount(string|int|float|null $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        [$whole, $part] = array_pad(explode('.', (string) $value, 2), 2, '');
        $part = rtrim($part, '0');

        return $part === '' ? $whole : $whole.'.'.str_pad($part, 2, '0');
    }

    /** @return array{quantity: int, unit: string} */
    private function minimum(Product $product): array
    {
        return match (true) {
            ! $product->ws_enabled || $product->selling_mode === 'retail' => ['quantity' => max(1, (int) $product->moq), 'unit' => 'pcs'],
            $product->usesPackPricing() => ['quantity' => $product->minimumPacks(), 'unit' => 'packs'],
            default => ['quantity' => max(1, (int) $product->ws_main_moq), 'unit' => 'pcs'],
        };
    }

    /** @return list<array<string, mixed>> Live variants with their stock, by color and size */
    private function stock(Product $product): array
    {
        $variants = $product->variants->where('status', '!=', 'archived');
        $reserved = $variants->isEmpty() ? [] : ProductVariant::reservedQuantities($variants->modelKeys());

        return $variants->map(fn (ProductVariant $variant): array => [
            'color' => $variant->attributes['color'] ?? null,
            'size' => $variant->attributes['size'] ?? $variant->size,
            'stock' => (int) $variant->stock_quantity,
            'reserved' => (int) ($reserved[$variant->id] ?? 0),
            'hidden' => $variant->status === 'inactive',
        ])->values()->all();
    }

    /** @return list<array{attribute: string, value: string}> */
    private function specifications(Product $product): array
    {
        return collect($product->specifications ?? [])->map(fn (mixed $row, int|string $key): ?array => match (true) {
            is_array($row) => ['attribute' => (string) ($row['attribute'] ?? ''), 'value' => (string) ($row['value'] ?? '')],
            is_string($key) => ['attribute' => $key, 'value' => (string) $row],
            default => null,
        })->filter()->values()->all();
    }

    private function option(Product $product, string $code): ?ProductOption
    {
        return $product->options->first(fn (ProductOption $option): bool => strtolower($option->code) === $code);
    }
}
