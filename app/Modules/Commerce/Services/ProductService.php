<?php

namespace App\Modules\Commerce\Services;

use App\Modules\AuditLog\Services\AuditLogService;
use App\Modules\Commerce\Models\Audience;
use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductCountryPrice;
use App\Modules\Commerce\Models\ProductMedia;
use App\Modules\Commerce\Models\ProductOption;
use App\Modules\Commerce\Models\ProductOptionValue;
use App\Modules\Commerce\Models\ProductTierPrice;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Media\Models\Media;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductService
{
    public function __construct(
        protected ProductReadinessService $readiness,
        protected AuditLogService $audit,
        protected ProductTypeService $productTypes,
    ) {}

    public function create(int $workspaceId, array $data): Product
    {
        return DB::transaction(function () use ($workspaceId, $data): Product {
            $product = Product::query()->create($this->productData($workspaceId, $data));
            $this->syncColors($product, $data['colors'] ?? []);
            $this->syncOptions($product, $data['options'] ?? []);
            $this->syncVariants($product, $data['variants'] ?? []);
            $this->syncTierPrices($product, $data['tier_prices'] ?? []);
            $this->audit->log($product, 'created');

            return $this->loadProduct($product);
        });
    }

    /**
     * @param  array<string, mixed>|null  $translations
     * @return array<string, array<string, string>>|null
     */
    private function cleanTranslations(?array $translations): ?array
    {
        $clean = [];
        foreach (Product::TRANSLATION_LOCALES as $locale) {
            $fields = array_filter(
                array_intersect_key((array) ($translations[$locale] ?? []), array_flip(Product::TRANSLATABLE_FIELDS)),
                fn (mixed $value): bool => is_string($value) && trim($value) !== '',
            );
            if ($fields !== []) {
                $clean[$locale] = $fields;
            }
        }

        return $clean === [] ? null : $clean;
    }

    public function createDraft(int $workspaceId, array $data): Product
    {
        return DB::transaction(function () use ($workspaceId, $data): Product {
            $product = Product::query()->create(array_replace($this->productData($workspaceId, $data), ['status' => 'draft', 'wizard_step' => 2]));
            $this->syncColors($product, $data['colors'] ?? []);
            $this->syncTierPrices($product, $data['tier_prices'] ?? []);
            $this->audit->log($product, 'created');

            return $this->loadProduct($product);
        });
    }

    /**
     * Creates an independent draft of a product with the same details, photos, colors, sizes, prices and wholesale rules.
     * Stock starts at zero so the same pieces are never counted on two products.
     * As a new color it keeps the details, prices and rules but none of the colors, photos or sizes, which staff add for the new color.
     */
    public function duplicate(Product $source, bool $asNewColor = false): Product
    {
        return DB::transaction(function () use ($source, $asNewColor): Product {
            $source->load(['colors', 'gallery', 'tierPrices', 'options.values', 'variants' => fn ($query) => $query->where('status', '!=', 'archived')->orderBy('id')]);
            $copy = $source->replicate(['published_at', 'rating', 'reviews_count']);
            $copy->fill([
                'retail_source_product_id' => null,
                'slug' => $this->uniqueSlug($source->workspace_id, Str::limit($source->slug, 240, '').'-copy'),
                'status' => 'draft',
            ])->fill($asNewColor ? ['primary_media_id' => null, 'ws_size_ratios' => null] : [])->save();

            $skus = app(RetailTransferService::class);
            $colorIds = [];
            foreach ($asNewColor ? [] : $source->colors as $color) {
                $newColor = $color->replicate()->fill(['product_id' => $copy->id]);
                $newColor->save();
                $colorIds[$color->id] = $newColor->id;
            }
            if (! $asNewColor && ! empty($source->ws_size_ratios)) {
                $copy->update(['ws_size_ratios' => collect($source->ws_size_ratios)->mapWithKeys(fn (mixed $ratios, int|string $colorId): array => [$colorIds[$colorId] ?? $colorId => $ratios])->all()]);
            }
            foreach ($source->tierPrices as $tier) {
                $tier->replicate()->fill(['product_id' => $copy->id])->save();
            }
            foreach (ProductCountryPrice::query()->where('product_id', $source->id)->get() as $countryPrice) {
                $countryPrice->replicate()->fill(['product_id' => $copy->id])->save();
            }
            foreach ($asNewColor ? [] : $source->gallery as $media) {
                $media->replicate()->fill(['product_id' => $copy->id, 'color_id' => $colorIds[$media->color_id] ?? null])->save();
            }
            foreach ($source->options as $option) {
                $newOption = $option->replicate()->fill(['product_id' => $copy->id]);
                $newOption->save();
                foreach ($option->values as $value) {
                    $value->replicate()->fill(['option_id' => $newOption->id])->save();
                }
            }
            foreach ($asNewColor ? [] : $source->variants as $variant) {
                $sku = $skus->uniqueSku($copy->workspace_id, Str::limit($variant->sku, 115, '').'-COPY');
                $variant->replicate(['low_stock_notified_at'])->fill([
                    'product_id' => $copy->id,
                    'color_id' => $colorIds[$variant->color_id] ?? null,
                    'sku' => $sku,
                    'meta_retailer_id' => ProductVariant::metaRetailerId($sku),
                    'stock_quantity' => 0,
                ])->save();
            }

            $this->audit->logCustom('commerce.product.duplicated', ['product_id' => $source->id, 'duplicate_product_id' => $copy->id, 'as_new_color' => $asNewColor]);

            return $this->loadProduct($copy);
        });
    }

    public function update(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data): Product {
            $product->update($this->productData($product->workspace_id, $data, $product));
            if (array_key_exists('colors', $data)) {
                $this->syncColors($product, $data['colors']);
            }
            if (array_key_exists('options', $data)) {
                $this->syncOptions($product, $data['options']);
            }
            if (array_key_exists('variants', $data)) {
                $this->syncVariants($product, $data['variants']);
            }
            if (array_key_exists('tier_prices', $data)) {
                $this->syncTierPrices($product, $data['tier_prices']);
            }
            $this->audit->log($product, 'updated');

            if (($data['status'] ?? null) === 'active') {
                $this->publish($product, 'active');
            }

            return $this->loadProduct($product);
        });
    }

    public function updateDetails(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data): Product {
            $product->update($this->productData($product->workspace_id, $data, $product) + ['wizard_step' => max(2, $product->wizard_step)]);
            if (array_key_exists('ws_pack_prices', $data)) {
                app(CountryPricingService::class)->savePackPrices($product, $data['ws_pack_prices'] ?? []);
            }
            if (array_key_exists('colors', $data)) {
                $this->syncColors($product, $data['colors']);
            }
            if (array_key_exists('tier_prices', $data)) {
                $this->syncTierPrices($product, $data['tier_prices']);
            }
            if (! empty($data['stock_matrix']) && is_array($data['stock_matrix'])) {
                // Keys ignore case and surrounding/repeated whitespace: posted values are trimmed by
                // the TrimStrings middleware while stored option values may not be.
                $matrixKey = fn (mixed $color, mixed $size): string => Str::lower(Str::squish((string) $color)).'|'.Str::lower(Str::squish((string) $size));
                $matrixColors = (array) ($data['stock_matrix_colors'] ?? []);
                $matrixSizes = (array) ($data['stock_matrix_sizes'] ?? []);
                $matrix = [];
                $disabledColors = collect((array) ($data['stock_matrix_disabled'] ?? []))
                    ->filter(fn (mixed $flag, mixed $ci): bool => filter_var($flag, FILTER_VALIDATE_BOOLEAN) && array_key_exists($ci, $matrixColors))
                    ->map(fn (mixed $flag, mixed $ci): string => Str::lower(Str::squish((string) $matrixColors[$ci])))
                    ->values()->all();
                foreach ($data['stock_matrix'] as $ci => $row) {
                    foreach ((array) $row as $si => $qty) {
                        if (! array_key_exists($ci, $matrixColors) || ! array_key_exists($si, $matrixSizes)) {
                            continue;
                        }
                        $matrix[$matrixKey($matrixColors[$ci], $matrixSizes[$si])] = (int) ($qty ?? 0);
                    }
                }
                $variants = $this->variantPreview($product);
                if (! empty($variants)) {
                    foreach ($variants as &$v) {
                        $key = $matrixKey($v['attributes']['color'] ?? '', $v['attributes']['size'] ?? '');
                        $v['stock_quantity'] = $matrix[$key] ?? ($v['stock_quantity'] ?? 0);
                        $v['status'] = in_array(Str::lower(Str::squish((string) ($v['attributes']['color'] ?? ''))), $disabledColors, true) ? 'inactive' : 'active';
                    }
                    unset($v);
                    $this->syncVariants($product, $variants);
                }
            } elseif (isset($data['default_stock'])) {
                $stock = (int) $data['default_stock'];
                if ($product->options()->exists()) {
                    $variants = $this->variantPreview($product);
                    if (! empty($variants)) {
                        foreach ($variants as &$v) {
                            $v['stock_quantity'] = $stock;
                        }
                        $this->syncVariants($product, $variants);
                    }
                } else {
                    $stockBefore = $product->variants()->pluck('stock_quantity', 'id')->all();
                    $product->variants()->update(['stock_quantity' => $stock]);
                    app(InventoryService::class)->recordProductEdits($product->workspace_id, $stockBefore, auth()->id());
                    app(LowStockAlertService::class)->checkProducts([$product->id]);
                }
            }
            $this->audit->log($product, 'updated');

            if (($data['status'] ?? null) === 'active') {
                $this->publish($product, 'active');
            }

            return $this->loadProduct($product);
        });
    }

    public function updateGallery(Product $product, array $items, ?array $colors = null): Product
    {
        return DB::transaction(function () use ($product, $items, $colors): Product {
            // Sync colors first to ensure their IDs exist and get mapping for any index-based colors
            $colorMap = $colors !== null ? $this->syncColors($product, $colors) : [];
            if ($colors !== null) {
                $option = $product->options()->firstOrCreate(['code' => 'color'], ['workspace_id' => $product->workspace_id, 'name' => 'Color', 'position' => 1]);
                $option->values()->delete();
                foreach ($product->colors()->orderBy('position')->get() as $position => $color) {
                    $option->values()->create(['workspace_id' => $product->workspace_id, 'value' => $color->name ?: $color->hex_code, 'position' => $position]);
                }
            }

            $retained = [];
            $primaryMediaId = null;

            foreach (array_values($items) as $position => $item) {
                $record = Media::query()->whereKey($item['id'])
                    ->where(fn ($query) => $query->where('uploaded_by', auth()->id() ?? $product->workspace->owner_id)
                        ->orWhereIn('id', ProductMedia::query()->where('product_id', $product->id)->select('media_id')))
                    ->firstOrFail();

                $rawColorId = $item['color_id'] ?? null;
                $colorId = null;
                if (filled($rawColorId)) {
                    if (isset($colorMap[$rawColorId])) {
                        $colorId = $colorMap[$rawColorId];
                    } elseif (((int) $rawColorId) > 0 && $product->colors()->whereKey((int) $rawColorId)->exists()) {
                        $colorId = (int) $rawColorId;
                    }
                }

                $galleryItem = ProductMedia::query()->updateOrCreate(
                    ['product_id' => $product->id, 'media_id' => $record->id, 'color_id' => $colorId],
                    [
                        'workspace_id' => $product->workspace_id,
                        'media_type' => $record->type,
                        'role' => ($item['is_primary'] ?? false) ? 'primary' : 'gallery',
                        'alt_text' => $item['alt_text'] ?? null,
                        'position' => $position,
                        'is_primary' => (bool) ($item['is_primary'] ?? false),
                    ]
                );
                $retained[] = $galleryItem->id;
                if ($galleryItem->is_primary && $record->type === 'image') {
                    $primaryMediaId = $record->id;
                }
            }

            $product->gallery()->whereNotIn('id', $retained ?: [0])->delete();

            // Set overall primary media fallback
            if (! $primaryMediaId) {
                $firstImage = $product->gallery()->where('media_type', 'image')->orderBy('position')->first();
                $primaryMediaId = $firstImage?->media_id;
                if ($firstImage) {
                    $firstImage->update(['is_primary' => true]);
                }
            }

            // Sync each color's swatch_media_id from its dedicated gallery
            foreach ($product->colors()->get() as $color) {
                $colorPrimary = $color->gallery()->where('is_primary', true)->first()?->media_id
                    ?? $color->gallery()->first()?->media_id;
                $color->update(['swatch_media_id' => $colorPrimary]);
            }

            $product->update(['primary_media_id' => $primaryMediaId, 'wizard_step' => max(4, $product->wizard_step)]);
            $this->audit->logCustom('commerce.product.gallery_updated', ['product_id' => $product->id, 'media_ids' => collect($items)->pluck('id')->all()]);

            return $this->loadProduct($product);
        });
    }

    public function updateOptions(Product $product, array $options, ?array $colors = null): Product
    {
        return DB::transaction(function () use ($product, $options, $colors): Product {
            if ($colors !== null) {
                $this->syncColors($product, $colors);
            }
            if (! collect($options)->contains('code', 'color') && $product->colors()->exists()) {
                $options[] = ['name' => 'Color', 'code' => 'color', 'values' => $product->colors()->orderBy('position')->pluck('name')->all()];
            }
            $this->syncOptions($product, $options);
            $product->update(['wizard_step' => max(3, $product->wizard_step)]);
            $this->audit->logCustom('commerce.product.options_updated', ['product_id' => $product->id]);

            return $this->loadProduct($product);
        });
    }

    /**
     * Save the owner's measurement table (chest, length, ...). Empty columns and
     * rows are dropped; an empty chart is stored as null.
     *
     * @param  array<string, mixed>|null  $chart
     */
    public function updateSizeChart(Product $product, ?array $chart): Product
    {
        $columns = collect($chart['columns'] ?? [])->map(fn (mixed $c): string => trim((string) $c));
        $keep = $columns->filter(fn (string $c): bool => $c !== '')->keys();
        $rows = collect($chart['rows'] ?? [])
            ->map(fn (array $row): array => [
                'size' => trim((string) $row['size']),
                'values' => $keep->map(fn (int $i): string => trim((string) ($row['values'][$i] ?? '')))->values()->all(),
            ])
            ->filter(fn (array $row): bool => collect($row['values'])->contains(fn (string $v): bool => $v !== ''))
            ->values();

        $product->update(['size_chart' => $keep->isEmpty() || $rows->isEmpty() ? null : [
            'unit' => ($chart['unit'] ?? 'cm') === 'inch' ? 'inch' : 'cm',
            ...(filled($chart['measured'] ?? null) ? ['measured' => $chart['measured']] : []),
            'columns' => $keep->map(fn (int $i): string => $columns[$i])->values()->all(),
            'rows' => $rows->all(),
            'note' => filled($chart['note'] ?? null) ? trim((string) $chart['note']) : null,
        ]]);

        return $product;
    }

    /**
     * Save the owner's Smart Fit answers for this product.
     *
     * @param  array{enabled: mixed, group?: ?string, fit: string, stretch: string, elastic_waist: mixed, shift: mixed}  $answers
     */
    public function updateSmartFit(Product $product, array $answers): Product
    {
        $saved = (array) $product->smart_fit;
        $shift = (float) $answers['shift'];
        // Buyers' earlier answers described the old suggestions, so a moved product starts counting again.
        $moved = $shift !== (float) ($saved['shift'] ?? 0);

        $product->update(['smart_fit' => [
            'enabled' => (bool) $answers['enabled'],
            'group' => $answers['group'] ?? null,
            'fit' => $answers['fit'],
            'stretch' => $answers['stretch'],
            'elastic_waist' => (bool) $answers['elastic_waist'],
            'shift' => $shift,
            'adjusted_at' => $moved ? now()->toIso8601String() : ($saved['adjusted_at'] ?? null),
        ]]);

        return $product;
    }

    public function variantPreview(Product $product): array
    {
        $product->load(['options.values', 'variants', 'colors']);
        $combinations = [[]];

        foreach ($product->options as $option) {
            $next = [];
            foreach ($combinations as $combination) {
                foreach ($option->values as $value) {
                    $next[] = $combination + [$option->code => $value->value];
                }
            }
            $combinations = $next;
        }

        return collect($combinations)->map(function (array $attributes, int $index) use ($product): array {
            $existing = $product->variants->sortBy(fn (ProductVariant $variant): int => $variant->status === 'archived' ? 1 : 0)->first(fn (ProductVariant $variant): bool => $this->attributeKey($variant->attributes ?? []) === $this->attributeKey($attributes));
            $suffix = collect($attributes)->map(fn (string $value): string => Str::upper(Str::slug($value, '')))->filter()->implode('-');
            $generated = Str::upper(Str::slug($product->slug, '-')).($suffix ? '-'.$suffix : '-'.($index + 1));

            // Match color if color attribute is present
            $colorId = null;
            $colorMediaId = null;
            if (isset($attributes['color']) && $product->colors->isNotEmpty()) {
                $colorMatch = $product->colors->first(fn (ProductColor $c) => (filled($c->hex_code) && Str::lower(Str::squish($c->hex_code)) === Str::lower(Str::squish($attributes['color']))) || (filled($c->name) && Str::lower(Str::squish($c->name)) === Str::lower(Str::squish($attributes['color']))));
                $colorId = $colorMatch?->id;
                $colorMediaId = $colorMatch?->swatch_media_id;
            }

            // Lookup size option value for weight
            $sizeWeightKg = null;
            if (isset($attributes['size'])) {
                $sizeOption = $product->options->firstWhere('code', 'size');
                $sizeValue = $sizeOption?->values->firstWhere('value', $attributes['size']);
                if ($sizeValue && $sizeValue->weight !== null) {
                    $w = (float) $sizeValue->weight;
                    $unit = strtolower($sizeValue->weight_unit ?? 'kg');
                    if ($unit === 'g') {
                        $w = $w / 1000;
                    } elseif ($unit === 'lb') {
                        $w = $w * 0.453592;
                    } elseif ($unit === 'oz') {
                        $w = $w * 0.0283495;
                    }
                    $sizeWeightKg = $w;
                }
            }

            // Variants are only archived when their color or size was removed (kept for order history).
            // When that combination is back on the product, revive the row and link it to the current color.
            $revived = $existing?->status === 'archived';

            return [
                'id' => $existing?->id,
                'color_id' => $revived ? ($colorId ?? $existing->color_id) : ($existing?->color_id ?? $colorId),
                'size' => $existing?->size ?? ($attributes['size'] ?? null),
                'attributes' => $attributes,
                'sku' => $existing?->sku ?? Str::limit($generated, 120, ''),
                'meta_retailer_id' => $existing?->meta_retailer_id ?? ProductVariant::metaRetailerId($generated),
                'media_id' => $revived ? ($colorMediaId ?? $existing->media_id) : ($existing?->media_id ?? $colorMediaId),
                // Wholesale products have no single piece price; retail sales of them are blocked by selling mode.
                'price' => $existing?->price ?? $product->single_piece_price ?? $product->wholesale_price,
                'compare_at_price' => $existing?->compare_at_price,
                'stock_quantity' => $existing?->stock_quantity ?? 0,
                'weight_kg' => $existing?->weight_kg ?? $sizeWeightKg ?? $product->default_unit_weight_kg,
                'package_dimensions' => $existing?->package_dimensions,
                'status' => $revived ? 'active' : ($existing?->status ?? 'active'),
            ];
        })->values()->all();
    }

    public function updateVariants(Product $product, array $variants, ?array $tierPrices = null): Product
    {
        return DB::transaction(function () use ($product, $variants, $tierPrices): Product {
            if ($tierPrices !== null) {
                $this->syncTierPrices($product, $tierPrices);
            }
            $this->syncVariants($product, $variants);
            $product->update(['wizard_step' => max(5, $product->wizard_step)]);
            $this->audit->logCustom('commerce.product.variants_updated', ['product_id' => $product->id, 'variant_count' => count($variants)]);

            return $this->loadProduct($product);
        });
    }

    public function publish(Product $product, string $status): Product
    {
        if ($status === 'active') {
            $issues = $this->readiness->issues($product);
            if ($issues !== []) {
                throw ValidationException::withMessages(['status' => collect($issues)->pluck('message')->all()]);
            }
        }

        $product->update(['status' => $status, 'published_at' => $status === 'active' ? ($product->published_at ?? now()) : $product->published_at, 'wizard_step' => max(5, $product->wizard_step)]);
        $this->audit->logCustom('commerce.product.status_changed', ['product_id' => $product->id, 'status' => $status]);

        return $this->loadProduct($product);
    }

    public function syncColors(Product $product, array $colors): array
    {
        $retained = [];
        $colorIndexMap = [];

        foreach (array_values($colors) as $position => $colorData) {
            $color = filled($colorData['id'] ?? null)
                ? ProductColor::query()->where('workspace_id', $product->workspace_id)->where('product_id', $product->id)->whereKey($colorData['id'])->firstOrNew()
                : new ProductColor;

            if (! $color->exists && blank($colorData['name'] ?? null) && blank($colorData['hex_code'] ?? null)) {
                continue;
            }

            $color->fill([
                'workspace_id' => $product->workspace_id,
                'product_id' => $product->id,
                'swatch_media_id' => array_key_exists('swatch_media_id', $colorData) ? $colorData['swatch_media_id'] : $color->swatch_media_id,
                'name' => array_key_exists('name', $colorData) ? $colorData['name'] : $color->name,
                'hex_code' => array_key_exists('hex_code', $colorData) ? $colorData['hex_code'] : $color->hex_code,
                'color_family' => array_key_exists('color_family', $colorData) ? $colorData['color_family'] : $color->color_family,
                'position' => $position,
            ])->save();

            $retained[] = $color->id;
            $colorIndexMap['idx_'.$position] = $color->id;
            if (filled($colorData['id'] ?? null)) {
                $colorIndexMap[(string) $colorData['id']] = $color->id;
            }
        }

        $product->colors()->whereNotIn('id', $retained)->delete();

        return $colorIndexMap;
    }

    public function syncTierPrices(Product $product, array $tierPrices): void
    {
        $retained = [];
        foreach ($tierPrices as $tierData) {
            if (empty($tierData['unit_price']) || (float) $tierData['unit_price'] <= 0) {
                continue;
            }

            $minQty = max(1, (int) ($tierData['min_quantity'] ?? 1));
            $tier = ProductTierPrice::query()
                ->where('workspace_id', $product->workspace_id)
                ->where('product_id', $product->id)
                ->where('min_quantity', $minQty)
                ->firstOrNew();

            $tier->fill([
                'workspace_id' => $product->workspace_id,
                'product_id' => $product->id,
                'min_quantity' => $minQty,
                'max_quantity' => filled($tierData['max_quantity'] ?? null) ? (int) $tierData['max_quantity'] : null,
                'unit_price' => $tierData['unit_price'],
                'discount_percentage' => $tierData['discount_percentage'] ?? null,
            ])->save();

            $retained[] = $tier->id;
        }

        $product->tierPrices()->whereNotIn('id', $retained)->delete();
    }

    protected function syncOptions(Product $product, array $options): void
    {
        $product->options()->delete();
        foreach ($options as $position => $optionData) {
            if (blank($optionData['name'] ?? null)) {
                continue;
            }

            $option = ProductOption::query()->create([
                'workspace_id' => $product->workspace_id,
                'product_id' => $product->id,
                'name' => $optionData['name'],
                'code' => Str::snake($optionData['code'] ?? $optionData['name']),
                'position' => $position,
            ]);
            foreach (array_values(array_filter($optionData['values'] ?? [])) as $valuePosition => $value) {
                if (is_array($value)) {
                    $option->values()->create([
                        'workspace_id' => $product->workspace_id,
                        'value' => $value['value'],
                        'weight' => $value['weight'] ?? null,
                        'weight_unit' => $value['weight_unit'] ?? 'kg',
                        'position' => $valuePosition,
                    ]);
                } else {
                    $option->values()->create([
                        'workspace_id' => $product->workspace_id,
                        'value' => $value,
                        'position' => $valuePosition,
                    ]);
                }
            }
        }
    }

    protected function syncVariants(Product $product, array $variants): void
    {
        $stockBefore = $product->variants()->pluck('stock_quantity', 'id')->all();
        $retained = [];
        foreach ($variants as $variantData) {
            if (blank($variantData['sku'] ?? null)) {
                continue;
            }
            if (blank($variantData['price'] ?? null)) {
                throw ValidationException::withMessages(['price' => __('Add a price in Basic Info before saving stock.')]);
            }

            $variant = filled($variantData['id'] ?? null)
                ? ProductVariant::query()->where('workspace_id', $product->workspace_id)->where('product_id', $product->id)->whereKey($variantData['id'])->firstOrNew()
                : (ProductVariant::query()->where('workspace_id', $product->workspace_id)->where('product_id', $product->id)->where('sku', $variantData['sku'])->first() ?: new ProductVariant);

            $variant->fill([
                'workspace_id' => $product->workspace_id,
                'product_id' => $product->id,
                'color_id' => $variantData['color_id'] ?? null,
                'size' => $variantData['size'] ?? ($variantData['attributes']['size'] ?? null),
                'media_id' => $variantData['media_id'] ?? null,
                'sku' => $variantData['sku'],
                'meta_retailer_id' => $variantData['meta_retailer_id'] ?? ProductVariant::metaRetailerId($variantData['sku']),
                'attributes' => $variantData['attributes'] ?? [],
                'price' => $variantData['price'],
                'compare_at_price' => $variantData['compare_at_price'] ?? null,
                'stock_quantity' => $variantData['stock_quantity'] ?? 0,
                'weight_kg' => $variantData['weight_kg'] ?? null,
                'package_dimensions' => $variantData['package_dimensions'] ?? null,
                'status' => $variantData['status'] ?? 'active',
            ])->save();
            $retained[] = $variant->id;
        }

        $removed = $product->variants()->whereNotIn('id', $retained ?: [0])->get();
        foreach ($removed as $variant) {
            $this->retireVariant($variant);
        }
        app(InventoryService::class)->recordProductEdits($product->workspace_id, $stockBefore, auth()->id());
    }

    /**
     * Removes one color from a product: its variants, its color option value and its swatch.
     * Returns how many variants were removed.
     */
    public function removeColor(Product $product, string $color): int
    {
        return DB::transaction(function () use ($product, $color): int {
            $inventory = app(InventoryService::class);
            $variants = $product->variants()->where('status', '!=', 'archived')->with('color:id,name')->lockForUpdate()->get();
            $matching = $variants->filter(fn (ProductVariant $variant): bool => $inventory->colorLabel($variant) === $color);

            if ($matching->isEmpty()) {
                throw ValidationException::withMessages(['color' => __('This color is no longer on the product.')]);
            }
            if ($matching->count() === $variants->count()) {
                throw ValidationException::withMessages(['color' => __('A product needs at least one color. Add another color before removing this one.')]);
            }

            $matching->each(fn (ProductVariant $variant) => $this->retireVariant($variant));

            $stillUsed = $variants->diffKeys($matching)->pluck('color_id')->filter()->all();
            $product->colors()
                ->where(fn ($query) => $query->whereIn('id', $matching->pluck('color_id')->filter()->all())->orWhere('name', $color))
                ->whereNotIn('id', $stillUsed ?: [0])
                ->delete();
            ProductOptionValue::query()
                ->whereIn('option_id', $product->options()->where('code', 'color')->select('id'))
                ->where('value', $color)
                ->delete();

            $this->audit->logCustom('commerce.product.color_removed', ['product_id' => $product->id, 'color' => $color, 'variant_ids' => $matching->pluck('id')->values()->all()]);

            return $matching->count();
        });
    }

    /**
     * Takes a variant off sale: archived when it has order history, otherwise deleted.
     */
    protected function retireVariant(ProductVariant $variant): void
    {
        if ($variant->orderItems()->exists()) {
            $variant->update(['status' => 'archived']);

            return;
        }

        // A removed variant can no longer be bought, so drop it from shopping carts first.
        CartItem::query()->where('variant_id', $variant->id)->delete();
        $variant->delete();
    }

    protected function productData(int $workspaceId, array $data, ?Product $product = null): array
    {
        $categoryId = array_key_exists('category_id', $data)
            ? (filled($data['category_id']) ? Category::query()->where('workspace_id', $workspaceId)->whereKey($data['category_id'])->value('id') : null)
            : $product?->category_id;
        $brandId = array_key_exists('brand_id', $data) ? $data['brand_id'] : $product?->brand_id;
        $audienceId = array_key_exists('audience_id', $data) ? $data['audience_id'] : $product?->audience_id;
        $brandName = $brandId ? Brand::query()->where('workspace_id', $workspaceId)->whereKey($brandId)->value('name') : ($data['brand'] ?? null);
        $audienceName = $audienceId ? Audience::query()->where('workspace_id', $workspaceId)->whereKey($audienceId)->value('name') : ($data['audience'] ?? null);

        $values = [
            'workspace_id' => $workspaceId,
            'category_id' => $categoryId,
            'brand_id' => $brandId,
            'audience_id' => $audienceId,
            'primary_media_id' => $data['primary_media_id'] ?? $product?->primary_media_id,
            'name' => $data['name'],
            'slug' => $this->uniqueSlug($workspaceId, (string) ($data['slug'] ?? $product?->slug ?? $data['name']), $product?->id),
            'sku' => $data['sku'] ?? $product?->sku,
            'visibility' => $data['visibility'] ?? $product?->visibility ?? 'published',
            'brand' => $brandName,
            'short_description' => array_key_exists('short_description', $data) ? $data['short_description'] : $product?->short_description,
            'description' => array_key_exists('description', $data) ? $data['description'] : $product?->description,
            'translations' => array_key_exists('translations', $data) ? $this->cleanTranslations($data['translations']) : $product?->translations,
            'care_information' => array_key_exists('care_information', $data) ? $data['care_information'] : $product?->care_information,
            'features' => array_key_exists('features', $data) ? $data['features'] : $product?->features,
            'feature_highlights' => array_key_exists('feature_highlights', $data) ? $data['feature_highlights'] : $product?->feature_highlights,
            'shipping_countries' => array_key_exists('shipping_countries', $data) ? $data['shipping_countries'] : $product?->shipping_countries,
            'specifications' => array_key_exists('specifications', $data) ? $data['specifications'] : $product?->specifications,
            'fit' => array_key_exists('fit', $data) ? $data['fit'] : ($product?->fit ?? 'USA True-to-Size'),
            'set_includes' => array_key_exists('set_includes', $data) ? $data['set_includes'] : $product?->set_includes,
            'gender' => array_key_exists('gender', $data) ? $data['gender'] : ($product?->gender ?? 'Unisex (Boys & Girls)'),
            'season' => array_key_exists('season', $data) ? $data['season'] : ($product?->season ?? 'All Season'),
            'shipping_info' => array_key_exists('shipping_info', $data) ? $data['shipping_info'] : ($product?->shipping_info ?? 'USA & Canada Shipping'),
            'delivery_time' => array_key_exists('delivery_time', $data) ? $data['delivery_time'] : ($product?->delivery_time ?? '6–10 Working Days Delivery'),
            'moq' => array_key_exists('moq', $data) ? (int) $data['moq'] : ($product?->moq ?? 1),
            'condition' => array_key_exists('condition', $data) ? $data['condition'] : ($product?->condition ?? 'new'),
            'audience' => $audienceName,
            'fabric_gsm' => array_key_exists('fabric_gsm', $data) ? $data['fabric_gsm'] : $product?->fabric_gsm,
            'material' => array_key_exists('material', $data) ? $data['material'] : $product?->material,
            'default_unit_weight_kg' => array_key_exists('default_unit_weight_kg', $data) ? $data['default_unit_weight_kg'] : ($product?->default_unit_weight_kg ?? 0.030),
            'single_piece_price' => array_key_exists('single_piece_price', $data) ? $data['single_piece_price'] : $product?->single_piece_price,
            'wholesale_price' => array_key_exists('wholesale_price', $data) ? $data['wholesale_price'] : $product?->wholesale_price,
            'suggested_resale_price' => array_key_exists('suggested_resale_price', $data) ? $data['suggested_resale_price'] : $product?->suggested_resale_price,
            'referral_commission_type' => array_key_exists('referral_commission_type', $data) ? ($data['referral_commission_type'] ?: null) : $product?->referral_commission_type,
            'referral_commission_value' => array_key_exists('referral_commission_type', $data) ? (($data['referral_commission_type'] ?? null) ? ($data['referral_commission_value'] ?? null) : null) : $product?->referral_commission_value,
            'selling_mode' => array_key_exists('selling_mode', $data) ? $data['selling_mode'] : ($product?->selling_mode ?? 'wholesale'),
            'ws_enabled' => array_key_exists('ws_enabled', $data) ? (bool) $data['ws_enabled'] : ($product?->ws_enabled ?? false),
            'ws_min_sizes' => array_key_exists('ws_min_sizes', $data) ? ($data['ws_min_sizes'] !== null ? (int) $data['ws_min_sizes'] : null) : $product?->ws_min_sizes,
            'ws_color_moq' => array_key_exists('ws_color_moq', $data) ? (int) ($data['ws_color_moq'] ?? 1) : ($product?->ws_color_moq ?? 1),
            'ws_main_moq' => array_key_exists('ws_main_moq', $data) ? (int) ($data['ws_main_moq'] ?? 1) : ($product?->ws_main_moq ?? 1),
            'ws_size_ratios' => array_key_exists('ws_size_ratios', $data) ? $data['ws_size_ratios'] : $product?->ws_size_ratios,
            'ws_moq_unit' => array_key_exists('ws_moq_unit', $data) ? ($data['ws_moq_unit'] ?: 'pcs') : ($product?->ws_moq_unit ?? 'pcs'),
            'ws_pack_prices' => array_key_exists('ws_pack_prices', $data) ? ($data['ws_pack_prices'] === null ? null : array_map(fn (array $row): array => Arr::only($row, ['packs', 'price']), $data['ws_pack_prices'])) : $product?->ws_pack_prices,
            'ws_ratio_multiplier' => array_key_exists('ws_ratio_multiplier', $data) ? (int) ($data['ws_ratio_multiplier'] ?? 1) : ($product?->ws_ratio_multiplier ?? 1),
            'country_of_origin' => strtoupper(array_key_exists('country_of_origin', $data) ? $data['country_of_origin'] : ($product?->country_of_origin ?? 'BD')),
            'status' => array_key_exists('status', $data) ? $data['status'] : ($product?->status ?? 'draft'),
        ];

        if (array_key_exists('attribute_values', $data) || array_key_exists('category_id', $data)) {
            $category = $categoryId ? Category::query()->where('workspace_id', $workspaceId)->find($categoryId) : null;
            $type = $this->productTypes->forCategory($category, $workspaceId);
            $values['attribute_values'] = $this->productTypes->sanitizeValues($type, (array) ($data['attribute_values'] ?? $product?->attribute_values ?? []));
            $retailOnly = $type->layout !== 'apparel';
        }
        $retailOnly ??= false;

        foreach (['short_description', 'description', 'care_information', 'features', 'feature_highlights', 'shipping_countries', 'specifications', 'fit', 'set_includes', 'gender', 'season', 'shipping_info', 'delivery_time', 'fabric_gsm', 'material', 'single_piece_price', 'wholesale_price', 'suggested_resale_price', 'ws_min_sizes', 'ws_size_ratios'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] === null) {
                $values[$field] = null;
            }
        }

        if ($product) {
            $values = array_intersect_key($values, $data);
            if (array_key_exists('brand_id', $data)) {
                $values['brand'] = $brandName;
            }
            if (array_key_exists('audience_id', $data)) {
                $values['audience'] = $audienceName;
            }
        }

        if ($retailOnly) {
            $values['ws_enabled'] = false;
            $values['selling_mode'] = 'retail';
        }

        return $values;
    }

    protected function uniqueSlug(int $workspaceId, string $value, ?int $ignoreId = null): string
    {
        $base = Str::slug($value) ?: 'product';
        $slug = $base;
        $suffix = 2;
        while (Product::query()->where('workspace_id', $workspaceId)->where('slug', $slug)->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    protected function attributeKey(array $attributes): string
    {
        // Ignore case and stray/non-breaking whitespace so edited option values still match their variants.
        $attributes = array_map(fn (mixed $value): string => Str::lower(Str::squish((string) $value)), $attributes);
        ksort($attributes);

        return hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));
    }

    protected function loadProduct(Product $product): Product
    {
        return $product->load(['category', 'primaryMedia', 'gallery.media', 'options.values', 'colors.swatchMedia', 'tierPrices', 'variants.media', 'variants.color']);
    }
}
