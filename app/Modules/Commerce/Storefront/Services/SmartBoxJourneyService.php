<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\OrderReservation;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Shipping\Services\ShippingCalculatorService;
use App\Modules\Workspaces\Models\Workspace;
use Closure;
use Illuminate\Support\Collection;

/**
 * SmartBox Profit Journey: what one custom order box costs per item now, shipping included, and what each
 * item would cost in a full box of every bigger size, using the store's real prices, stock and shipping rates.
 * Savings are only reported where the projected cost per item is actually lower.
 */
class SmartBoxJourneyService
{
    public const DEFAULT_HEADLINE = 'Bigger Box. Lower Cost. More Profit Potential.';

    public const DEFAULT_SUBLINE = 'Buy smart. Save on every item. Grow your business.';

    private const MAX_RECOMMENDATIONS = 8;

    public function __construct(private ShippingCalculatorService $shipping, private PackSelectionService $packs) {}

    /**
     * Promotional copy for the SmartBox bar; the slogan is used until the store writes its own.
     *
     * @return array{enabled: bool, headline: string, subline: string, messages: list<string>, video_url: string, video_embed_url: ?string}
     */
    public static function settings(Workspace $workspace): array
    {
        $saved = (array) data_get($workspace->settings, 'commerce.smartbox', []);

        return [
            'enabled' => (bool) ($saved['enabled'] ?? true),
            'headline' => trim((string) ($saved['headline'] ?? '')) ?: self::DEFAULT_HEADLINE,
            'subline' => trim((string) ($saved['subline'] ?? '')) ?: self::DEFAULT_SUBLINE,
            'messages' => array_values(array_filter(array_map(fn ($message): string => trim((string) $message), (array) ($saved['messages'] ?? [])))),
            'video_url' => trim((string) ($saved['video_url'] ?? '')),
            'video_embed_url' => StoreOrderSetting::videoEmbedUrl($saved['video_url'] ?? null),
        ];
    }

    /**
     * Saves the SmartBox bar copy: headline, subline, promotional messages (one per line) and the how-it-works video.
     *
     * @param  array{enabled: mixed, headline?: ?string, subline?: ?string, messages?: ?string, video_url?: ?string}  $data
     */
    public function saveSettings(Workspace $workspace, array $data): void
    {
        $settings = $workspace->settings ?? [];
        $settings['commerce']['smartbox'] = [
            'enabled' => (bool) $data['enabled'],
            'headline' => trim((string) ($data['headline'] ?? '')),
            'subline' => trim((string) ($data['subline'] ?? '')),
            'messages' => array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($data['messages'] ?? '')) ?: []))),
            'video_url' => trim((string) ($data['video_url'] ?? '')),
        ];
        $workspace->forceFill(['settings' => $settings])->save();
        RevalidateStorefront::dispatch($workspace->id, ['pack-templates']);
    }

    /**
     * @param  array{template_id: int, pack_count: int, items: list<array{variant_id: int, quantity: int}>}  $box
     * @return array<string, mixed>|null
     */
    public function journey(Workspace $workspace, array $box, string $country): ?array
    {
        $templates = PackTemplate::query()->where('workspace_id', $workspace->id)->where('published', true)->whereNotNull('max_weight_kg')
            ->orderBy('max_weight_kg')->orderBy('position')->orderBy('id')->get();
        $current = $templates->firstWhere('id', (int) $box['template_id']);
        if (! $current || $country === '') {
            return null;
        }
        $settings = StoreOrderSetting::forWorkspace($workspace->id);
        $precision = $settings->precision();
        $lines = $this->lines($workspace, $box, $precision);
        if ($lines->isEmpty()) {
            return null;
        }

        $now = $this->scenario($workspace, $lines, $lines->mapWithKeys(fn (array $line): array => [$line['variant_id'] => $line['quantity']])->all(), $current, $country, $settings->currency, $precision);
        $productKg = $now['product_kg'];
        $levels = [];
        $sample = $now['rates_are_sample'];
        foreach ($templates as $template) {
            $capacity = (float) $template->max_weight_kg;
            if ($productKg <= 0 || $capacity + 0.0005 < $productKg) {
                continue;
            }
            [$quantities, $limited] = $this->fill($lines, $capacity, $productKg);
            $level = $this->scenario($workspace, $lines, $quantities, $template, $country, $settings->currency, $precision);
            $sample = $sample || $level['rates_are_sample'];
            $level['template_id'] = $template->id;
            $level['name'] = $template->name;
            $level['max_kg'] = $capacity;
            $level['is_current'] = $template->id === $current->id;
            $level['utilization_percent'] = round(min(100, $level['product_kg'] / $capacity * 100), 1);
            $level['limited_by_stock'] = $limited;
            $level['savings'] = $this->savings($now, $level, $precision);
            $levels[] = $level;
        }
        $next = $templates->first(fn (PackTemplate $template): bool => (float) $template->max_weight_kg > (float) $current->max_weight_kg + 0.0005);
        $remaining = max(0.0, round((float) $current->max_weight_kg - $productKg, 3));

        return [
            'currency' => $settings->currency,
            'country' => $country,
            'rates_are_sample' => $sample,
            'template_id' => $current->id,
            'next_level_id' => $next?->id,
            'remaining_kg' => $remaining,
            'current' => $now,
            'levels' => $levels,
            'recommendations' => $this->withSameShipping($workspace, $lines, $current, $country, $settings->currency, $precision, $now, $this->recommendations($workspace, $lines, $remaining, $precision)),
        ];
    }

    /**
     * Published boxes that checkout cannot price shipping for, per zone: somewhere in the box's weight range
     * (above the next smaller box, up to full, packaging included) no real rate in the store currency applies.
     * Carriers bill bulky items by package size, so each box is also checked filled with the bulkiest product.
     * USA rates count for every zone when the store lets other countries pay them.
     *
     * @return list<array{zone: string, countries: list<string>, boxes: list<string>}>
     */
    public function shippingGaps(Workspace $workspace): array
    {
        $templates = PackTemplate::query()->where('workspace_id', $workspace->id)->where('published', true)->where('max_weight_kg', '>', 0)
            ->orderBy('max_weight_kg')->orderBy('position')->orderBy('id')->get();
        $currency = StoreOrderSetting::forWorkspace($workspace->id)->currency;
        $zones = ShippingZone::query()->where('workspace_id', $workspace->id)->where('is_active', true)->whereHas('countries')
            ->with(['countries', 'rates' => fn ($query) => $query->where('is_active', true)->where('is_sample', false)->where('currency', $currency)
                ->whereHas('method', fn ($method) => $method->where('is_active', true))->with('method')])
            ->orderBy('name')->get();
        $defaultPackaging = (float) $this->shipping->calculateCartWeight($workspace, [])['packaging_weight_kg'];
        $fillings = $templates->isEmpty() ? [] : [['air' => 1.0, 'sea' => 1.0], $this->bulkiest($workspace)];

        $usa = ShippingCalculatorService::usesUsaFallback($workspace)
            ? $zones->first(fn (ShippingZone $zone): bool => $zone->countries->contains('country_code', ShippingCalculatorService::FALLBACK_COUNTRY))
            : null;

        $gaps = [];
        foreach ($zones as $zone) {
            $rates = $usa && ! $usa->is($zone) ? $zone->rates->concat($usa->rates) : $zone->rates;
            $boxes = $templates->filter(function (PackTemplate $template) use ($templates, $rates, $defaultPackaging, $fillings): bool {
                $packaging = $this->packaging($template) ?? $defaultPackaging;
                $smaller = (float) $templates->where('max_weight_kg', '<', $template->max_weight_kg)->max('max_weight_kg');
                $full = (float) $template->max_weight_kg;

                return collect($fillings)->contains(function (array $billedPerKg) use ($rates, $packaging, $smaller, $full): bool {
                    $factor = fn (ShippingRate $rate): float => $billedPerKg[strtolower((string) $rate->method?->type) === 'sea' ? 'sea' : 'air'];

                    // A gap can only begin just above the smaller box or just above where a rate ends.
                    return $rates->whereNotNull('max_weight_kg')
                        ->map(fn (ShippingRate $rate): float => ((float) $rate->max_weight_kg - $packaging) / $factor($rate))
                        ->filter(fn (float $kg): bool => $kg > $smaller)->push($smaller)->map(fn (float $kg): float => $kg + 0.001)
                        ->filter(fn (float $kg): bool => $kg <= $full)->push($full)
                        ->contains(fn (float $kg): bool => ! $rates->contains(fn (ShippingRate $rate): bool => $this->covers($rate, round($kg * $factor($rate) + $packaging, 3))));
                });
            });
            if ($boxes->isNotEmpty()) {
                $gaps[] = ['zone' => $zone->name, 'countries' => $zone->countries->pluck('country_code')->unique()->sort()->values()->all(), 'boxes' => $boxes->pluck('name')->values()->all()];
            }
        }

        return $gaps;
    }

    /**
     * Billed kg per real kg of the store's bulkiest in-stock retail size, by air and by sea; 1 when none is bulky.
     *
     * @return array{air: float, sea: float}
     */
    private function bulkiest(Workspace $workspace): array
    {
        $billedPerKg = ['air' => 1.0, 'sea' => 1.0];
        $variants = ProductVariant::query()->where('workspace_id', $workspace->id)->where('status', 'active')->where('stock_quantity', '>', 0)
            ->whereHas('product', fn ($query) => $query->where('status', 'active')->where('visibility', 'published')->whereIn('selling_mode', ['retail', 'both']))
            ->with('product:id,default_unit_weight_kg,default_package_dimensions')->lazyById(500);
        foreach ($variants as $variant) {
            $unit = $this->packs->unitWeight($variant);
            $size = $variant->package_dimensions ?: ($variant->product->default_package_dimensions ?? []);
            $cm3 = (float) ($size['length_cm'] ?? 0) * (float) ($size['width_cm'] ?? 0) * (float) ($size['height_cm'] ?? 0);
            if ($unit > 0 && $cm3 > 0) {
                $billedPerKg['air'] = max($billedPerKg['air'], $cm3 / 5000 / $unit);
                $billedPerKg['sea'] = max($billedPerKg['sea'], $cm3 / 1000 / $unit);
            }
        }

        return $billedPerKg;
    }

    private function covers(ShippingRate $rate, float $kg): bool
    {
        $billed = $this->shipping->roundUp($kg, $rate->method?->round_up_to_kg);

        return $billed > (float) $rate->min_weight_kg && ($rate->max_weight_kg === null || $billed <= (float) $rate->max_weight_kg);
    }

    /**
     * Marks the suggestions whose pieces ship at the price the box already costs. It prices the billed weight, so
     * bulky items count by package size as they do at checkout. Sample rates are never charged, so they promise nothing.
     *
     * @param  array<string, mixed>  $now
     * @param  list<array<string, mixed>>  $picks
     * @return list<array<string, mixed>>
     */
    private function withSameShipping(Workspace $workspace, Collection $lines, PackTemplate $template, string $country, string $currency, int $precision, array $now, array $picks): array
    {
        $known = $picks !== [] && $now['shipping'] !== null && ! $now['rates_are_sample'];
        $box = $known ? $this->shipping->calculateCartWeight($workspace, $lines->all(), $this->packaging($template)) : [];

        return array_map(function (array $pick) use ($workspace, $country, $currency, $precision, $now, $known, $box): array {
            $variantId = $pick['variant_id'];
            unset($pick['variant_id']);
            if (! $known) {
                return [...$pick, 'same_shipping' => false];
            }
            $added = $this->shipping->calculateCartWeight($workspace, [['product_id' => $pick['product_id'], 'variant_id' => $variantId, 'quantity' => $pick['fits_pieces']]], 0.0);
            $weight = $box;
            foreach (['total_physical_weight_kg', 'total_volumetric_air_kg', 'total_volumetric_sea_kg'] as $key) {
                $weight[$key] += $added[$key];
            }
            $rate = $this->cheapestRate($workspace, $country, $weight, $currency, $precision);

            return [...$pick, 'same_shipping' => $rate !== null && ! $rate->is_sample && $this->shipping->rateMinor($rate, $precision) === OrderMoney::minor($now['shipping'], $precision)];
        }, $picks);
    }

    private function packaging(PackTemplate $template): ?float
    {
        return $template->packaging_weight_kg !== null ? (float) $template->packaging_weight_kg : null;
    }

    /** @param  array<string, mixed>  $weight */
    private function cheapestRate(Workspace $workspace, string $country, array $weight, string $currency, int $precision): ?ShippingRate
    {
        return $this->shipping->getAvailableRates($workspace, $country, $weight, true)
            ->filter(fn (ShippingRate $rate): bool => strtoupper((string) $rate->currency) === strtoupper($currency))
            ->sortBy(fn (ShippingRate $rate): int => $this->shipping->rateMinor($rate, $precision))->first();
    }

    /**
     * The box's sizes with their price, weight, suggested resale price and the stock one box may use when it
     * is ordered `pack_count` times.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function lines(Workspace $workspace, array $box, int $precision): Collection
    {
        $quantities = collect($box['items'])->mapWithKeys(fn (array $item): array => [(int) $item['variant_id'] => (int) $item['quantity']]);
        $variants = ProductVariant::query()->where('workspace_id', $workspace->id)->whereIn('id', $quantities->keys())->where('status', 'active')
            ->with(['product', 'color'])->get()
            ->filter(fn (ProductVariant $v): bool => $v->product && $v->product->status === 'active' && $v->product->visibility === 'published' && $v->product->isRetailEnabled())
            ->map(fn (ProductVariant $v): ProductVariant => app(CountryPricingService::class)->variant($v));
        $held = $this->held($variants->modelKeys());
        $copies = max(1, (int) ($box['pack_count'] ?? 1));

        return $variants->map(fn (ProductVariant $v): array => [
            'variant_id' => $v->id,
            'product_id' => $v->product_id,
            'category_id' => $v->product->category_id,
            'name' => $v->product->name,
            'size' => $v->size,
            'color' => $v->color?->name,
            'quantity' => $quantities[$v->id],
            'unit_kg' => $this->packs->unitWeight($v),
            'price_minor' => OrderMoney::minor($v->product->single_piece_price ?? $v->price ?? 0, $precision),
            'available' => intdiv(max(0, (int) $v->stock_quantity - (int) ($held[$v->id] ?? 0)), $copies),
            'suggested_resale_price' => $v->product->suggested_resale_price !== null ? OrderMoney::decimal(OrderMoney::minor($v->product->suggested_resale_price, $precision), $precision) : null,
        ])->sortBy('variant_id')->values();
    }

    /**
     * Scales the current mix up to fill `capacity` kg, keeping its proportions and never passing stock.
     *
     * @return array{0: array<int, int>, 1: bool}
     */
    private function fill(Collection $lines, float $capacity, float $productKg): array
    {
        $factor = $capacity / $productKg;
        $limited = false;
        $quantities = [];
        foreach ($lines as $line) {
            $wanted = max($line['quantity'], (int) floor($line['quantity'] * $factor + 1e-9));
            $quantities[$line['variant_id']] = min($wanted, max($line['quantity'], $line['available']));
            $limited = $limited || $wanted > $quantities[$line['variant_id']];
        }

        return [$quantities, $limited];
    }

    /**
     * Cost of one box holding `quantities`: weight, the cheapest shipping rate in the store currency, and each
     * size's cost per item with shipping split by product weight.
     *
     * @param  array<int, int>  $quantities
     * @return array<string, mixed>
     */
    private function scenario(Workspace $workspace, Collection $lines, array $quantities, PackTemplate $template, string $country, string $currency, int $precision): array
    {
        $rows = $lines->map(fn (array $line): array => ['product_id' => $line['product_id'], 'variant_id' => $line['variant_id'], 'quantity' => $quantities[$line['variant_id']]])->all();
        $weight = $this->shipping->calculateCartWeight($workspace, $rows, $this->packaging($template));
        $rate = $this->cheapestRate($workspace, $country, $weight, $currency, $precision);
        $shipping = $rate ? $this->shipping->rateMinor($rate, $precision) : null;

        $grams = $lines->mapWithKeys(fn (array $line): array => [$line['variant_id'] => (int) round($line['unit_kg'] * 1000 * $quantities[$line['variant_id']])])->all();
        if (array_sum($grams) <= 0) {
            $grams = $quantities;
        }
        $shares = $shipping !== null ? OrderMoney::allocate($shipping, $grams) : [];
        $pieces = array_sum($quantities);
        $merchandise = 0;
        $skus = [];
        foreach ($lines as $line) {
            $quantity = $quantities[$line['variant_id']];
            $merchandise += $line['price_minor'] * $quantity;
            $share = $shares[$line['variant_id']] ?? null;
            $skus[] = [
                'variant_id' => $line['variant_id'],
                'product_id' => $line['product_id'],
                'name' => $line['name'],
                'color' => $line['color'],
                'size' => $line['size'],
                'quantity' => $quantity,
                'unit_price' => OrderMoney::decimal($line['price_minor'], $precision),
                'shipping_share' => $share !== null ? OrderMoney::decimal($share, $precision) : null,
                'unit_cost' => $share !== null ? OrderMoney::decimal($line['price_minor'] + intdiv($share + intdiv($quantity, 2), $quantity), $precision) : null,
                'suggested_resale_price' => $line['suggested_resale_price'],
            ];
        }

        return [
            'pieces' => $pieces,
            'product_kg' => round((float) $weight['product_weight_kg'], 3),
            'packaging_kg' => round((float) $weight['packaging_weight_kg'], 3),
            'chargeable_kg' => $rate ? round((float) $rate->chargeable_weight_kg, 3) : null,
            'method' => $rate?->method?->name,
            'rates_are_sample' => (bool) $rate?->is_sample,
            'merchandise' => OrderMoney::decimal($merchandise, $precision),
            'shipping' => $shipping !== null ? OrderMoney::decimal($shipping, $precision) : null,
            'order_cost' => $shipping !== null ? OrderMoney::decimal($merchandise + $shipping, $precision) : null,
            'unit_cost' => $shipping !== null && $pieces > 0 ? OrderMoney::decimal(intdiv($merchandise + $shipping + intdiv($pieces, 2), $pieces), $precision) : null,
            'skus' => $skus,
        ];
    }

    /**
     * Savings per item against the box as it is now; null unless the projected cost per item is lower.
     *
     * @return array{per_item: string, percent: float, total: string}|null
     */
    private function savings(array $now, array $level, int $precision): ?array
    {
        if ($now['unit_cost'] === null || $level['unit_cost'] === null) {
            return null;
        }
        $before = OrderMoney::minor($now['unit_cost'], $precision);
        $saved = $before - OrderMoney::minor($level['unit_cost'], $precision);
        if ($saved <= 0 || $before <= 0) {
            return null;
        }

        return [
            'per_item' => OrderMoney::decimal($saved, $precision),
            'percent' => round($saved / $before * 100, 1),
            'total' => OrderMoney::decimal($saved * $level['pieces'], $precision),
        ];
    }

    /**
     * In-stock retail products with a size that still fits the box, closest fill first; products already in the
     * box come first, then products from the same categories.
     *
     * @return list<array<string, mixed>>
     */
    private function recommendations(Workspace $workspace, Collection $lines, float $remainingKg, int $precision): array
    {
        if ($remainingKg <= 0) {
            return [];
        }
        $inBox = $lines->pluck('variant_id')->all();
        $productIds = $lines->pluck('product_id')->unique()->all();
        $categoryIds = $lines->pluck('category_id')->filter()->unique()->all();
        $fits = $this->fits($remainingKg, $inBox);
        $products = Product::query()->where('workspace_id', $workspace->id)->where('status', 'active')->where('visibility', 'published')
            ->whereIn('selling_mode', ['retail', 'both'])
            ->whereHas('variants', $fits)
            ->with(['primaryMedia', 'variants' => $fits])
            ->orderByRaw($productIds !== [] ? 'CASE WHEN id IN ('.implode(',', array_map('intval', $productIds)).') THEN 0 ELSE 1 END' : '1')
            ->orderByRaw($categoryIds !== [] ? 'CASE WHEN category_id IN ('.implode(',', array_map('intval', $categoryIds)).') THEN 0 ELSE 1 END' : '1')
            ->orderByDesc('id')->limit(120)->get()
            ->filter(fn (Product $product): bool => $product->isRetailEnabled());
        $held = $this->held($products->flatMap(fn (Product $product) => $product->variants->modelKeys())->all());

        $picks = [];
        foreach ($products as $rank => $product) {
            $pick = $this->pick($product, $remainingKg, $inBox, $held, $precision);
            if ($pick) {
                $picks[] = [...$pick, 'in_box' => in_array($product->id, $productIds, true), 'rank' => $rank];
            }
        }
        usort($picks, fn (array $a, array $b): int => [$b['in_box'], $b['fill_percent'], $a['rank']] <=> [$a['in_box'], $a['fill_percent'], $b['rank']]);

        return array_map(fn (array $pick): array => collect($pick)->except('rank')->all(), array_slice($picks, 0, self::MAX_RECOMMENDATIONS));
    }

    /**
     * Every in-stock retail product with a size light enough for the weight still left in a box, for the
     * "fill this box" search: paged and optionally filtered by name, newest first.
     *
     * @param  list<int>  $excludeVariantIds
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    public function fillOptions(Workspace $workspace, float $remainingKg, array $excludeVariantIds, ?string $search, int $page, int $perPage = 24): array
    {
        $precision = StoreOrderSetting::forWorkspace($workspace->id)->precision();
        $fits = $this->fits($remainingKg, $excludeVariantIds);
        $paginator = Product::query()->where('workspace_id', $workspace->id)->where('status', 'active')->where('visibility', 'published')
            ->whereIn('selling_mode', ['retail', 'both'])
            ->when($search !== null && trim($search) !== '', fn ($query) => $query->where('name', 'like', '%'.addcslashes(trim((string) $search), '%_\\').'%'))
            ->whereHas('variants', $fits)
            ->with(['primaryMedia', 'variants' => $fits])
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', max(1, $page));
        $held = $this->held($paginator->getCollection()->flatMap(fn (Product $product) => $product->variants->modelKeys())->all());
        $items = $paginator->getCollection()->map(fn (Product $product): ?array => $this->pick($product, $remainingKg, $excludeVariantIds, $held, $precision))->filter()->values()->all();

        return ['data' => $items, 'meta' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]];
    }

    /**
     * Limits variants to in-stock sizes with a known weight that still fits, except the given ones.
     *
     * @param  list<int>  $excludeVariantIds
     */
    private function fits(float $remainingKg, array $excludeVariantIds): Closure
    {
        return fn ($query) => $query->where('status', 'active')->where('stock_quantity', '>', 0)
            ->whereNotIn('id', $excludeVariantIds === [] ? [0] : $excludeVariantIds)
            ->whereRaw('COALESCE(weight_kg, (SELECT default_unit_weight_kg FROM commerce_products WHERE commerce_products.id = commerce_product_variants.product_id), 0) + 0 > 0')
            ->whereRaw('COALESCE(weight_kg, (SELECT default_unit_weight_kg FROM commerce_products WHERE commerce_products.id = commerce_product_variants.product_id), 0) + 0 <= CAST(? AS DECIMAL(10,4))', [$remainingKg + 0.0005]);
    }

    /**
     * The product's size that fills the most of the weight left, skipping sizes already in the box.
     *
     * @param  list<int>  $skipVariantIds
     * @param  Collection<int, int>  $held
     * @return array<string, mixed>|null
     */
    private function pick(Product $product, float $remainingKg, array $skipVariantIds, Collection $held, int $precision): ?array
    {
        $product = app(CountryPricingService::class)->product($product);
        $best = null;
        foreach ($product->variants as $variant) {
            $unit = $this->packs->unitWeight($variant);
            $available = (int) $variant->stock_quantity - (int) ($held[$variant->id] ?? 0);
            if (in_array($variant->id, $skipVariantIds, true) || $unit <= 0 || $unit > $remainingKg + 0.0005 || $available < 1) {
                continue;
            }
            $pieces = min($available, (int) floor(($remainingKg + 0.0005) / $unit));
            $fill = $pieces * $unit / $remainingKg;
            if (! $best || $fill > $best['fill']) {
                $best = ['fill' => $fill, 'pieces' => $pieces, 'unit' => $unit, 'variant' => $variant];
            }
        }
        if (! $best) {
            return null;
        }

        return [
            'product_id' => $product->id,
            'variant_id' => $best['variant']->id,
            'slug' => $product->slug,
            'name' => $product->name,
            'image' => $best['variant']->image ?: $product->primaryMedia?->url,
            'price' => OrderMoney::decimal(OrderMoney::minor($product->single_piece_price ?? $best['variant']->price ?? 0, $precision), $precision),
            'unit_kg' => round($best['unit'], 3),
            'fits_pieces' => $best['pieces'],
            'fill_percent' => round(min(100, $best['fill'] * 100), 1),
            'in_box' => false,
        ];
    }

    /**
     * @param  list<int>  $variantIds
     * @return Collection<int, int>
     */
    private function held(array $variantIds): Collection
    {
        if ($variantIds === []) {
            return collect();
        }

        return OrderReservation::query()->whereIn('variant_id', $variantIds)->where('state', 'reserved')->where('expires_at', '>', now())
            ->selectRaw('variant_id, SUM(quantity) AS quantity')->groupBy('variant_id')->pluck('quantity', 'variant_id');
    }
}
