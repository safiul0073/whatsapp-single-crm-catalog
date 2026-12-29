<?php

namespace App\Modules\Shipping\Services;

use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingSetting;
use App\Modules\Shipping\Models\ShippingZoneCountry;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

class ShippingCalculatorService
{
    /** Its rates price countries without their own when the store turns that on. */
    public const FALLBACK_COUNTRY = 'US';

    public static function usesUsaFallback(Workspace $workspace): bool
    {
        return (bool) data_get($workspace->settings, 'shipping.usa_fallback', false);
    }

    /**
     * Calculate the weight for a set of cart items.
     *
     * @param  array  $items  Array of ['product_id' => int, 'variant_id' => int|null, 'quantity' => int]
     * @return array ['total_weight_kg' => float, 'items' => array]
     */
    public function calculateCartWeight(Workspace $workspace, array $items, ?float $packagingKg = null): array
    {
        $totalWeight = 0.0;
        $totalVolumetricAir = 0.0;
        $totalVolumetricSea = 0.0;
        $processedItems = [];
        $products = Product::query()->where('workspace_id', $workspace->id)->whereIn('id', array_filter(array_column($items, 'product_id')))->get()->keyBy('id');
        $variants = ProductVariant::query()->where('workspace_id', $workspace->id)->whereIn('id', array_filter(array_column($items, 'variant_id')))->get()->keyBy('id');

        foreach ($items as $item) {
            $productId = $item['product_id'] ?? null;
            $variantId = $item['variant_id'] ?? null;
            $quantity = max(1, (int) ($item['quantity'] ?? 1));

            if (! $productId) {
                continue;
            }

            $product = $products->get($productId);

            if (! $product) {
                continue;
            }

            $unitWeight = (float) $product->default_unit_weight_kg;
            $dimensions = $product->default_package_dimensions ?? [];

            if ($variantId) {
                $variant = $variants->get($variantId);

                if ($variant && $variant->product_id === $product->id) {
                    if ($variant->weight_kg !== null) {
                        $unitWeight = (float) $variant->weight_kg;
                    }
                    if (! empty($variant->package_dimensions)) {
                        $dimensions = $variant->package_dimensions;
                    }
                }
            }

            $lineWeight = $unitWeight * $quantity;
            $totalWeight += $lineWeight;

            // Volumetric calculation: (L x W x H)
            $l = (float) ($dimensions['length_cm'] ?? 0);
            $w = (float) ($dimensions['width_cm'] ?? 0);
            $h = (float) ($dimensions['height_cm'] ?? 0);
            $volumeCm3 = $l * $w * $h;

            $unitVolAir = $volumeCm3 / 5000;
            $unitVolSea = $volumeCm3 / 1000; // 1 CBM = 1,000,000 cm3 => 1,000,000 / 1000 = 1000 kg

            $lineVolAir = $unitVolAir * $quantity;
            $lineVolSea = $unitVolSea * $quantity;

            $totalVolumetricAir += $lineVolAir;
            $totalVolumetricSea += $lineVolSea;

            $processedItems[] = [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'quantity' => $quantity,
                'unit_weight_kg' => $unitWeight,
                'total_weight_kg' => $lineWeight,
                'volumetric_weight_air_kg' => $lineVolAir,
                'volumetric_weight_sea_kg' => $lineVolSea,
            ];
        }

        // Add packaging weight
        $settings = ShippingSetting::query()->where('workspace_id', $workspace->id)->first();
        $packagingWeight = 0.0;
        if ($packagingKg !== null) {
            $packagingWeight = max(0.0, $packagingKg);
        } elseif ($settings && $settings->is_packaging_weight_enabled) {
            $packagingWeight = (float) $settings->default_packaging_weight_kg;
        }

        return [
            'product_weight_kg' => $totalWeight,
            'packaging_weight_kg' => $packagingWeight,
            'total_physical_weight_kg' => $totalWeight + $packagingWeight,
            'total_volumetric_air_kg' => $totalVolumetricAir + $packagingWeight,
            'total_volumetric_sea_kg' => $totalVolumetricSea + $packagingWeight,
            'items' => $processedItems,
        ];
    }

    /**
     * Retrieve applicable shipping options for a destination and weight data.
     *
     * Sample rates (temporary rate sheets) are left out unless $includeSample is set, so they never price a
     * live checkout. Even when included they are only used where the zone has no real rate for the weight.
     *
     * A store can let countries without a real rate for the weight, in its own currency, pay the USA rate. A
     * country in a zone that is switched off gets no rates at all, so the store can still refuse to ship there.
     *
     * @return Collection<ShippingRate>
     */
    public function getAvailableRates(Workspace $workspace, string $countryCode, array $weightData, bool $includeSample = false): Collection
    {
        $own = $this->matchingRates($workspace, $countryCode, $weightData, $includeSample);
        if ($own === null) {
            return collect();
        }
        if (strtoupper($countryCode) === self::FALLBACK_COUNTRY || ! self::usesUsaFallback($workspace)) {
            return $this->realRatesFirst($own);
        }

        $currency = strtoupper((string) StoreOrderSetting::forWorkspace($workspace->id)->currency);
        $chargeable = fn (ShippingRate $rate): bool => ! $rate->is_sample && strtoupper((string) $rate->currency) === $currency;
        if ($own->contains($chargeable)) {
            return $this->realRatesFirst($own);
        }
        $usa = $this->matchingRates($workspace, self::FALLBACK_COUNTRY, $weightData, $includeSample) ?? collect();
        if ($usa->contains($chargeable)) {
            return $usa->filter($chargeable)->values();
        }

        return $this->realRatesFirst($own->isNotEmpty() ? $own : $usa);
    }

    /**
     * @param  Collection<int, ShippingRate>  $rates
     * @return Collection<int, ShippingRate>
     */
    private function realRatesFirst(Collection $rates): Collection
    {
        $real = $rates->reject(fn (ShippingRate $rate): bool => (bool) $rate->is_sample)->values();

        return $real->isNotEmpty() ? $real : $rates;
    }

    /**
     * One country's own rates for the weight; null when its zone is switched off.
     *
     * @return Collection<int, ShippingRate>|null
     */
    private function matchingRates(Workspace $workspace, string $countryCode, array $weightData, bool $includeSample): ?Collection
    {
        // 1. Find the shipping zone for this country
        $zoneCountry = ShippingZoneCountry::query()
            ->where('workspace_id', $workspace->id)
            ->where('country_code', strtoupper($countryCode))
            ->with('zone')
            ->first();

        if (! $zoneCountry || ! $zoneCountry->zone) {
            return collect();
        }
        if (! $zoneCountry->zone->is_active) {
            return null;
        }

        // 2. Fetch ALL active rates for this zone
        $rates = ShippingRate::query()
            ->with(['method', 'zone'])
            ->where('workspace_id', $workspace->id)
            ->where('shipping_zone_id', $zoneCountry->zone->id)
            ->where('is_active', true)
            ->when(! $includeSample, fn ($query) => $query->where('is_sample', false))
            ->whereHas('method', fn ($query) => $query->where('is_active', true))
            ->get();

        // 3. Filter in PHP based on Chargeable Weight for each method type
        return $rates->filter(function (ShippingRate $rate) use ($weightData) {
            $methodType = strtolower($rate->method->type ?? 'air');

            $physicalWeight = $weightData['total_physical_weight_kg'];
            $volumetricWeight = $methodType === 'sea'
                ? $weightData['total_volumetric_sea_kg']
                : $weightData['total_volumetric_air_kg'];

            $chargeableWeight = $this->roundUp(max($physicalWeight, $volumetricWeight), $rate->method?->round_up_to_kg);

            // Temporarily store chargeable weight on the rate for later use
            $rate->chargeable_weight_kg = $chargeableWeight;

            // Check if weight falls in bracket
            if ($chargeableWeight == 0 && $rate->min_weight_kg > 0) {
                return false;
            }
            if ($chargeableWeight != 0 && $chargeableWeight <= $rate->min_weight_kg) {
                return false;
            }
            if ($rate->max_weight_kg !== null && $chargeableWeight > $rate->max_weight_kg) {
                return false;
            }

            return true;
        })->values();
    }

    /**
     * Countries checkout can price shipping to in this currency: an active zone with a real, active rate.
     *
     * @return Collection<int, string>
     */
    public function countriesWithRates(int $workspace, string $currency): Collection
    {
        $zones = ShippingRate::query()->where('workspace_id', $workspace)->where('is_active', true)->where('is_sample', false)->where('currency', $currency)
            ->whereHas('method', fn ($query) => $query->where('is_active', true))
            ->whereHas('zone', fn ($query) => $query->where('is_active', true))
            ->distinct()->pluck('shipping_zone_id');

        return ShippingZoneCountry::query()->where('workspace_id', $workspace)->whereIn('shipping_zone_id', $zones)->pluck('country_code')
            ->map(fn (string $code): string => strtoupper($code))->unique()->values();
    }

    /**
     * Countries in a zone the store switched off: it does not ship there, not even at the USA rate.
     *
     * @return Collection<int, string>
     */
    public function switchedOffCountries(int $workspace): Collection
    {
        return ShippingZoneCountry::query()->where('workspace_id', $workspace)->whereHas('zone', fn ($query) => $query->where('is_active', false))
            ->pluck('country_code')->map(fn (string $code): string => strtoupper($code))->unique()->sort()->values();
    }

    /**
     * Chargeable weight rounded up to the carrier's billing step (DHL bills in 0.5 kg steps).
     */
    public function roundUp(float $kg, mixed $step): float
    {
        $step = (float) $step;
        if ($step <= 0 || $kg <= 0) {
            return $kg;
        }

        return round(ceil(round($kg / $step, 6)) * $step, 3);
    }

    /**
     * Price of a rate for its chargeable weight, in minor units: the slab price, the per-kg part, then the
     * zone's fuel surcharge percent and flat extra charge. Checkout and every estimate use this one formula.
     */
    public function rateMinor(ShippingRate $rate, int $precision = 2, ?float $chargeableKg = null): int
    {
        $weight = (int) ceil(($chargeableKg ?? (float) $rate->chargeable_weight_kg) * 1000);
        $base = OrderMoney::minor($rate->price ?? 0, $precision) + intdiv(OrderMoney::minor($rate->price_per_kg ?? 0, $precision) * $weight + 500, 1000);
        $zone = $rate->zone;
        $surcharge = $zone?->fuel_surcharge_percent ? intdiv($base * OrderMoney::minor($zone->fuel_surcharge_percent, 2) + 5000, 10000) : 0;
        $extra = $zone?->extra_charge ? OrderMoney::minor($zone->extra_charge, $precision) : 0;

        return $base + $surcharge + $extra;
    }

    public function rateTotal(ShippingRate $rate, ?float $chargeableKg = null): float
    {
        return $this->rateMinor($rate, 2, $chargeableKg) / 100;
    }

    /**
     * Generate a full shipping quote.
     */
    public function getQuote(Workspace $workspace, array $cartItems, string $countryCode, ?int $selectedMethodId = null, bool $includeSample = false, ?float $packagingKg = null): array
    {
        $weightData = $this->calculateCartWeight($workspace, $cartItems, $packagingKg);

        $rates = $this->getAvailableRates($workspace, $countryCode, $weightData, $includeSample);

        $selectedRate = null;
        if ($selectedMethodId) {
            $selectedRate = $rates->firstWhere('shipping_method_id', $selectedMethodId);
        }

        // If no method selected or valid, pick the cheapest by default
        if (! $selectedRate && $rates->isNotEmpty()) {
            // Sort by calculated dynamic price
            $selectedRate = $rates->sortBy(fn (ShippingRate $rate): int => $this->rateMinor($rate))->first();
        }

        $shippingPrice = $selectedRate ? $this->rateTotal($selectedRate) : 0.0;

        return [
            'weight_data' => $weightData,
            'available_rates' => $rates,
            'selected_rate' => $selectedRate,
            'shipping_price' => $shippingPrice,
            'shipping_currency' => $selectedRate ? $selectedRate->currency : 'USD',
            'rates_are_sample' => (bool) $selectedRate?->is_sample,
        ];
    }
}
