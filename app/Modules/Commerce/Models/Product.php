<?php

namespace App\Modules\Commerce\Models;

use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Media\Models\Media;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Product extends Model
{
    public const STOREFRONT_LOCALES = ['en', 'bn', 'es', 'pt', 'ar'];

    public const TRANSLATION_LOCALES = ['es', 'pt', 'ar'];

    public const TRANSLATABLE_FIELDS = ['name', 'short_description', 'description'];

    protected $table = 'commerce_products';

    protected $fillable = [
        'workspace_id',
        'category_id',
        'brand_id',
        'audience_id',
        'primary_media_id',
        'retail_source_product_id',
        'name',
        'slug',
        'sku',
        'brand',
        'short_description',
        'description',
        'translations',
        'care_information',
        'features',
        'feature_highlights',
        'shipping_countries',
        'specifications',
        'size_chart',
        'smart_fit',
        'attribute_values',
        'fit',
        'set_includes',
        'gender',
        'season',
        'shipping_info',
        'delivery_time',
        'moq',
        'rating',
        'reviews_count',
        'condition',
        'visibility',
        'audience',
        'fabric_gsm',
        'material',
        'default_unit_weight_kg',
        'default_package_dimensions',
        'single_piece_price',
        'suggested_resale_price',
        'wholesale_price',
        'referral_commission_type',
        'referral_commission_value',
        'selling_mode',
        'ws_enabled',
        'ws_min_sizes',
        'ws_color_moq',
        'ws_main_moq',
        'ws_size_ratios',
        'ws_ratio_multiplier',
        'ws_moq_unit',
        'ws_pack_prices',
        'country_of_origin',
        'status',
        'wizard_step',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'wizard_step' => 'integer',
            'published_at' => 'datetime',
            'features' => 'array',
            'translations' => 'array',
            'feature_highlights' => 'array',
            'shipping_countries' => 'array',
            'specifications' => 'array',
            'size_chart' => 'array',
            'smart_fit' => 'array',
            'attribute_values' => 'array',
            'default_package_dimensions' => 'array',
            'moq' => 'integer',
            'rating' => 'decimal:2',
            'reviews_count' => 'integer',
            'default_unit_weight_kg' => 'decimal:3',
            'single_piece_price' => 'decimal:4',
            'suggested_resale_price' => 'decimal:4',
            'wholesale_price' => 'decimal:4',
            'referral_commission_value' => 'decimal:4',
            'selling_mode' => 'string',
            'ws_enabled' => 'boolean',
            'ws_min_sizes' => 'integer',
            'ws_color_moq' => 'integer',
            'ws_main_moq' => 'integer',
            'ws_size_ratios' => 'array',
            'ws_ratio_multiplier' => 'integer',
            'ws_pack_prices' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (Product $product): void {
            // Remove dependent rows first to prevent MySQL foreign key cascade
            // conflicts between commerce_product_colors (SET NULL) and commerce_product_media (CASCADE)
            $product->gallery()->delete();

            if (Schema::hasTable('commerce_cart_items')) {
                DB::table('commerce_cart_items')->where('product_id', $product->id)->delete();
            }

            if (Schema::hasTable('commerce_wishlists')) {
                DB::table('commerce_wishlists')->where('product_id', $product->id)->delete();
            }

            if (Schema::hasTable('commerce_product_reviews')) {
                DB::table('commerce_product_reviews')->where('product_id', $product->id)->delete();
            }

            $product->variants()->delete();
            $product->colors()->delete();
            $product->tierPrices()->delete();

            $product->options()->each(function (ProductOption $option): void {
                $option->values()->delete();
                $option->delete();
            });
        });
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brandRecord(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    public function audienceRecord(): BelongsTo
    {
        return $this->belongsTo(Audience::class, 'audience_id');
    }

    public function primaryMedia(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'primary_media_id');
    }

    public function options(): HasMany
    {
        return $this->hasMany(ProductOption::class)->orderBy('position');
    }

    public function colors(): HasMany
    {
        return $this->hasMany(ProductColor::class)->orderBy('position');
    }

    public function tierPrices(): HasMany
    {
        return $this->hasMany(ProductTierPrice::class)->orderBy('min_quantity');
    }

    /**
     * The wholesale product this retail-only copy received its moved stock from.
     */
    public function retailSource(): BelongsTo
    {
        return $this->belongsTo(self::class, 'retail_source_product_id');
    }

    /**
     * The retail-only copy that sells this product's leftover sizes.
     */
    public function retailCopy(): HasOne
    {
        return $this->hasOne(self::class, 'retail_source_product_id');
    }

    public function isWholesaleEnabled(): bool
    {
        return $this->ws_enabled
            && in_array($this->selling_mode, ['wholesale', 'both'], true)
            && StoreFeatures::wholesaleEnabled($this->workspace_id);
    }

    public function isRetailEnabled(): bool
    {
        return in_array($this->selling_mode, ['retail', 'both'], true)
            && StoreFeatures::retailEnabled($this->workspace_id);
    }

    /**
     * Pack mode: wholesale MOQ is counted in packs (one box of one color) and priced from the pack price list.
     */
    public function usesPackPricing(): bool
    {
        return $this->ws_moq_unit === 'packs' && $this->packPrices() !== [];
    }

    /**
     * @return list<array{packs: int, price: string}>
     */
    public function packPrices(): array
    {
        return collect($this->ws_pack_prices ?? [])
            ->filter(fn ($row): bool => is_array($row) && (int) ($row['packs'] ?? 0) > 0 && (float) ($row['price'] ?? 0) > 0)
            ->map(fn (array $row): array => ['packs' => (int) $row['packs'], 'price' => (string) $row['price']])
            ->sortBy('packs')
            ->unique('packs')
            ->values()
            ->all();
    }

    public function minimumPacks(): int
    {
        return max(1, (int) $this->ws_main_moq, $this->packPrices()[0]['packs'] ?? 1);
    }

    /**
     * Total for $packs packs from the row with the largest pack count not above it, at that row's per-pack rate.
     */
    public function packTotalMinor(int $packs, int $precision): ?int
    {
        $row = collect($this->packPrices())->last(fn (array $row): bool => $row['packs'] <= $packs);
        if (! $row) {
            return null;
        }

        return intdiv(OrderMoney::minor($row['price'], $precision) * $packs * 2 + $row['packs'], $row['packs'] * 2);
    }

    /**
     * Pack sizes per color. A color without saved ratios (e.g. added after the wholesale step was saved) gets the
     * same default the product form shows, so it is never sold as an empty pack.
     */
    public function getEffectiveSizeRatios(): array
    {
        $configured = $this->ws_size_ratios ?? [];
        $this->loadMissing('colors');
        if ($configured !== [] && $this->colors->every(fn (ProductColor $color): bool => array_key_exists($color->id, $configured))) {
            return $configured;
        }

        $this->loadMissing('options.values');
        $sizeOption = $this->options->first(fn ($o) => strtolower($o->code) === 'size' || strtolower($o->name) === 'size');
        if (! $sizeOption) {
            return $configured;
        }

        $colorMoq = max(1, $this->ws_color_moq ?? 1);
        $defaultRatio = $sizeOption->values->pluck('value')->mapWithKeys(fn (string $size) => [$size => $colorMoq])->all();

        $ratios = $configured;
        foreach ($this->colors as $color) {
            $ratios[$color->id] ??= $defaultRatio;
        }

        return $ratios;
    }

    public function calculateMinQtyPerColor(): int
    {
        $ratios = $this->getEffectiveSizeRatios();
        if (empty($ratios)) {
            return max(1, $this->ws_color_moq ?? 1);
        }

        $multiplier = max(1, $this->ws_ratio_multiplier ?? 1);
        $minQty = null;

        foreach ($ratios as $colorRatios) {
            $sum = (int) array_sum($colorRatios) * $multiplier;
            if ($minQty === null || $sum < $minQty) {
                $minQty = $sum;
            }
        }

        return $minQty ?? max(1, $this->ws_color_moq ?? 1);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function gallery(): HasMany
    {
        return $this->hasMany(ProductMedia::class)->with('media')->orderBy('position');
    }

    /**
     * Resolve effective unit price for given quantity or mode (single vs wholesale).
     */
    public function resolveUnitPrice(int $quantity = 1, ?string $mode = null): float
    {
        $quantity = max(1, $quantity);

        if ($mode === 'single' || ($mode === null && $quantity === 1)) {
            if ($this->single_piece_price !== null && (float) $this->single_piece_price > 0) {
                return (float) $this->single_piece_price;
            }
        }

        if ($mode === 'wholesale' || ($mode === null && $quantity > 1)) {
            if ($this->wholesale_price !== null && (float) $this->wholesale_price > 0) {
                return (float) $this->wholesale_price;
            }
        }

        if ($this->single_piece_price !== null && (float) $this->single_piece_price > 0) {
            return (float) $this->single_piece_price;
        }

        $firstVariantPrice = $this->variants->first()?->price;
        if ($firstVariantPrice !== null && (float) $firstVariantPrice > 0) {
            return (float) $firstVariantPrice;
        }

        return 0.0;
    }

    /**
     * Calculate comprehensive garment cost, weight, shipping, and landed per-unit price.
     */
    public function calculateCostBreakdown(
        int $quantity,
        float $baseShippingRatePerKg = 50.00,
        float $minShippingKg = 1.0,
        ?float $unitWeightKg = null
    ): array {
        $quantity = max(1, $quantity);
        $singlePrice = $this->resolveUnitPrice(1, 'single');
        $unitPrice = $quantity === 1 ? $singlePrice : $this->resolveUnitPrice($quantity, 'wholesale');
        $garmentSubtotal = round($unitPrice * $quantity, 2);

        $unitWeightKg = $unitWeightKg !== null ? (float) $unitWeightKg : (float) ($this->default_unit_weight_kg ?: 0.030);
        $totalWeightKg = round(max(0.001, $unitWeightKg * $quantity), 3);

        // International parcel shipping rules:
        // - Minimum chargeable parcel is 1.0 kg = $50.00 base shipping
        // - Additional weight: $50.00 for every additional 1.0 kg (or prorated bracket)
        $chargeableWeightKg = max($minShippingKg, ceil($totalWeightKg));
        $shippingCost = round($chargeableWeightKg * $baseShippingRatePerKg, 2);

        $totalLandedCost = round($garmentSubtotal + $shippingCost, 2);
        $effectivePricePerUnit = round($totalLandedCost / $quantity, 2);

        // Calculate retail 1-pc landed cost for comparison
        $singleShippingCost = round($minShippingKg * $baseShippingRatePerKg, 2);
        $singleLandedCost = round($singlePrice + $singleShippingCost, 2);
        $savingsPerUnit = max(0.0, round($singleLandedCost - $effectivePricePerUnit, 2));
        $totalSavings = round($savingsPerUnit * $quantity, 2);

        return [
            'quantity' => $quantity,
            'total_quantity' => $quantity,
            'unit_price' => $unitPrice,
            'single_price' => $singlePrice,
            'garment_subtotal' => $garmentSubtotal,
            'unit_weight_kg' => $unitWeightKg,
            'total_weight_kg' => $totalWeightKg,
            'chargeable_weight_kg' => $chargeableWeightKg,
            'shipping_cost' => $shippingCost,
            'total_landed_cost' => $totalLandedCost,
            'effective_price_per_unit' => $effectivePricePerUnit,
            'single_landed_cost' => $singleLandedCost,
            'savings_per_unit' => $savingsPerUnit,
            'total_savings' => $totalSavings,
            'is_wholesale' => $quantity >= 10,
        ];
    }

    public function translated(string $field, ?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        $value = $this->translations[$locale][$field] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : $this->getAttribute($field);
    }
}
