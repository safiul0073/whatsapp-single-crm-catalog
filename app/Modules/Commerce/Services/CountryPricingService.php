<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\PriceCountry;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductCountryPrice;
use App\Modules\Commerce\Models\ProductTierPrice;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use Closure;
use WeakMap;

/**
 * Prices products for the customer's country: the owner's exact price for that country, otherwise the base
 * price changed by the country's retail or wholesale percentage. A country the owner did not set up pays the base prices.
 *
 * Bound as `scoped`, so the current country lives for one request or job. Products are never changed in
 * place: priced copies are returned, so a country price cannot be saved over the base price.
 */
class CountryPricingService
{
    private ?string $country = null;

    /** @var array<string, PriceCountry|null> */
    private array $countries = [];

    /** @var array<string, ProductCountryPrice|null> */
    private array $overrides = [];

    /** @var array<int, int> */
    private array $precisions = [];

    /** @var WeakMap<Product, array<string, Product>> */
    private WeakMap $priced;

    public function __construct()
    {
        $this->priced = new WeakMap;
    }

    public static function normalize(mixed $country): ?string
    {
        $code = is_string($country) ? strtoupper(trim($country)) : '';

        return preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
    }

    /** The country prices are shown for in this request. */
    public function country(): ?string
    {
        return $this->country;
    }

    public function useCountry(?string $country): void
    {
        $this->country = self::normalize($country);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function during(?string $country, Closure $callback): mixed
    {
        $previous = $this->country;
        $this->useCountry($country);
        try {
            return $callback();
        } finally {
            $this->country = $previous;
        }
    }

    public function setup(int $workspace, ?string $country): ?PriceCountry
    {
        $country = self::normalize($country);
        if ($country === null) {
            return null;
        }
        $key = $workspace.':'.$country;
        if (! array_key_exists($key, $this->countries)) {
            $this->countries[$key] = PriceCountry::query()->where('workspace_id', $workspace)->where('country_code', $country)->first();
        }

        return $this->countries[$key];
    }

    /** Loads the exact prices of many products at once, so pricing a list does not query per product. */
    public function preload(int $workspace, iterable $productIds): void
    {
        $setup = $this->setup($workspace, $this->country);
        $missing = $setup ? collect($productIds)->unique()->reject(fn ($id): bool => array_key_exists($setup->id.':'.$id, $this->overrides)) : collect();
        if ($missing->isEmpty()) {
            return;
        }
        $rows = $setup->productPrices()->whereIn('product_id', $missing)->get()->keyBy('product_id');
        foreach ($missing as $id) {
            $this->overrides[$setup->id.':'.$id] = $rows->get($id);
        }
    }

    /** The product as the current country buys it. */
    public function product(Product $product): Product
    {
        return $this->productFor($product, $this->country);
    }

    public function productFor(Product $product, ?string $country): Product
    {
        $setup = $this->setup((int) $product->workspace_id, $country);
        if (! $setup) {
            return $product;
        }
        $known = $this->priced[$product] ?? [];
        if (isset($known[$setup->country_code])) {
            return $known[$setup->country_code];
        }
        $override = $this->override($setup, $product);
        $retailPoints = $this->basisPoints($setup->retail_percent);
        $wholesalePoints = $this->basisPoints($setup->wholesale_percent);
        if ($retailPoints === 0 && $wholesalePoints === 0 && ! $override) {
            return $product;
        }

        $product->loadMissing('tierPrices');
        $precision = $this->precision((int) $product->workspace_id);
        $baseWholesale = $product->wholesale_price !== null ? OrderMoney::minor($product->wholesale_price, $precision) : 0;
        // An exact wholesale price moves the quantity discounts and pack prices by the same proportion.
        $wholesale = fn (string|int|float $price): string => $override?->wholesale_price !== null && $baseWholesale > 0
            ? $this->scale($price, OrderMoney::minor($override->wholesale_price, $precision), $baseWholesale, $precision)
            : $this->adjust($price, $wholesalePoints, $precision);

        $copy = clone $product;
        $copy->single_piece_price = $override?->single_piece_price ?? ($product->single_piece_price === null ? null : $this->adjust($product->single_piece_price, $retailPoints, $precision));
        $copy->wholesale_price = $override?->wholesale_price ?? ($product->wholesale_price === null ? null : $this->adjust($product->wholesale_price, $wholesalePoints, $precision));
        $copy->ws_pack_prices = $product->ws_pack_prices === null ? null : array_map(fn (array $row): array => [
            ...$row,
            'price' => (string) ($override?->pack_prices[$row['packs']] ?? $wholesale($row['price'])),
        ], $product->packPrices());
        $copy->setRelation('tierPrices', $product->tierPrices->map(function (ProductTierPrice $tier) use ($wholesale): ProductTierPrice {
            $tierCopy = clone $tier;
            $tierCopy->unit_price = $wholesale($tier->unit_price);

            return $tierCopy->syncOriginal();
        }));
        if ($product->relationLoaded('variants')) {
            $copy->setRelation('variants', $product->variants->map(fn (ProductVariant $variant): ProductVariant => $this->variantCopy($variant, $retailPoints, $precision)));
        }
        $copy->syncOriginal();
        $known[$setup->country_code] = $copy;
        $this->priced[$product] = $known;

        return $copy;
    }

    /** The variant, and its product, as the current country buys them. */
    public function variant(ProductVariant $variant): ProductVariant
    {
        $setup = $this->setup((int) $variant->workspace_id, $this->country);
        if (! $setup || ! $variant->product) {
            return $variant;
        }
        $copy = $this->variantCopy($variant, $this->basisPoints($setup->retail_percent), $this->precision((int) $variant->workspace_id));

        return $copy->setRelation('product', $this->product($variant->product));
    }

    /**
     * SQL for a product's retail price in the current country, for sorting and price filters.
     *
     * @return array{0: string, 1: list<string|int>}
     */
    public function retailPriceSql(int $workspace): array
    {
        $base = "COALESCE(commerce_products.single_piece_price, (SELECT MIN(price) FROM commerce_product_variants WHERE product_id = commerce_products.id AND status = 'active'))";
        $setup = $this->setup($workspace, $this->country);
        if (! $setup) {
            return [$base, []];
        }

        return [
            "COALESCE((SELECT cp.single_piece_price FROM commerce_product_country_prices cp WHERE cp.product_id = commerce_products.id AND cp.price_country_id = ?), {$base} * ? / 10000.0)",
            [$setup->id, 10000 + $this->basisPoints($setup->retail_percent)],
        ];
    }

    /** A base retail price changed by the country's retail percentage, rounded to the store currency. */
    public function retailPercentPrice(PriceCountry $setup, string|int|float $price): string
    {
        return $this->adjust($price, $this->basisPoints($setup->retail_percent), $this->precision($setup->workspace_id));
    }

    /** A base wholesale or pack price changed by the country's wholesale percentage, rounded to the store currency. */
    public function wholesalePercentPrice(PriceCountry $setup, string|int|float $price): string
    {
        return $this->adjust($price, $this->basisPoints($setup->wholesale_percent), $this->precision($setup->workspace_id));
    }

    /**
     * Stores the owner's exact prices of one product in a country; without any, the country's percentages apply again.
     *
     * @param  array{single_piece_price?: mixed, wholesale_price?: mixed, pack_prices?: ?array<int|string, mixed>}  $prices
     */
    public function saveExactPrices(PriceCountry $setup, int $productId, array $prices): void
    {
        if (array_filter($prices, fn (mixed $price): bool => $price !== null && $price !== []) === []) {
            $setup->productPrices()->where('product_id', $productId)->delete();

            return;
        }
        $setup->productPrices()->updateOrCreate(['product_id' => $productId], $prices);
    }

    /**
     * Saves the country prices entered in a product's pack price list. A pack or country that was not sent keeps
     * its price, packs no longer in the list lose theirs, and a new country starts with normal prices elsewhere.
     *
     * @param  list<array{packs: int|string, countries?: ?array<string, mixed>}>  $rows
     */
    public function savePackPrices(Product $product, array $rows): void
    {
        $setups = PriceCountry::query()->where('workspace_id', $product->workspace_id)->get()->keyBy('country_code');
        $sent = collect($rows)->flatMap(fn (array $row): array => array_filter($row['countries'] ?? [], fn (mixed $price): bool => filled($price)));
        foreach ($sent->keys()->diff($setups->keys()) as $code) {
            $setups[$code] = PriceCountry::query()->create(['workspace_id' => $product->workspace_id, 'country_code' => $code, 'retail_percent' => 0, 'wholesale_percent' => 0]);
        }
        $saved = ProductCountryPrice::query()->where('product_id', $product->id)->whereIn('price_country_id', $setups->pluck('id'))->get()->keyBy('price_country_id');
        foreach ($setups as $code => $setup) {
            $current = $saved->get($setup->id);
            $packs = [];
            foreach ($rows as $row) {
                $price = array_key_exists($code, $row['countries'] ?? []) ? $row['countries'][$code] : ($current?->pack_prices[$row['packs']] ?? null);
                if (filled($price)) {
                    $packs[(int) $row['packs']] = (string) $price;
                }
            }
            $this->saveExactPrices($setup, $product->id, [
                'single_piece_price' => $current?->single_piece_price,
                'wholesale_price' => $current?->wholesale_price,
                'pack_prices' => $packs !== [] ? $packs : null,
            ]);
        }
    }

    private function override(PriceCountry $setup, Product $product): ?ProductCountryPrice
    {
        $key = $setup->id.':'.$product->id;
        if (! array_key_exists($key, $this->overrides)) {
            $this->overrides[$key] = $setup->productPrices()->where('product_id', $product->id)->first();
        }

        return $this->overrides[$key];
    }

    private function basisPoints(string|int|float|null $percent): int
    {
        return (int) round((float) $percent * 100);
    }

    private function precision(int $workspace): int
    {
        return $this->precisions[$workspace] ??= StoreOrderSetting::forWorkspace($workspace)->precision();
    }

    private function adjust(string|int|float $price, int $basisPoints, int $precision): string
    {
        return $this->scale($price, 10000 + $basisPoints, 10000, $precision);
    }

    private function scale(string|int|float $price, int $numerator, int $denominator, int $precision): string
    {
        return OrderMoney::decimal(intdiv(OrderMoney::minor($price, $precision) * $numerator * 2 + $denominator, $denominator * 2), $precision);
    }

    private function variantCopy(ProductVariant $variant, int $basisPoints, int $precision): ProductVariant
    {
        $copy = clone $variant;
        foreach (['price', 'compare_at_price'] as $field) {
            if ($variant->{$field} !== null) {
                $copy->{$field} = $this->adjust($variant->{$field}, $basisPoints, $precision);
            }
        }

        return $copy->syncOriginal();
    }
}
