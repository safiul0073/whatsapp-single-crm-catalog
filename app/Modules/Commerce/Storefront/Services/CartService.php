<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\OrderSectionTotals;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CartGroup;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerBadge;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Services\ShippingCalculatorService;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CartService
{
    public function create(int $workspace, ?int $customer = null): array
    {
        $token = Str::random(64);
        $cart = Cart::query()->create(['workspace_id' => $workspace, 'customer_id' => $customer, 'token_hash' => hash('sha256', $token), 'currency' => StoreOrderSetting::catalogCurrency($workspace), 'expires_at' => now()->addDays(30)]);

        return [$cart, $token];
    }

    public function resolve(Request $r, bool $lock = false): Cart
    {
        $q = Cart::query()->where('workspace_id', $r->attributes->get('store_workspace')->id)->where('token_hash', hash('sha256', (string) $r->header('X-Cart-Token')))->where('expires_at', '>', now())->whereNull('completed_at');
        if ($lock) {
            $q->lockForUpdate();
        }
        $cart = $q->firstOrFail();
        $customer = $r->attributes->get('store_customer');
        abort_if($cart->customer_id && $cart->customer_id !== $customer?->id, 404);
        if ($cart->customer_id === null && $customer) {
            $cart->update(['customer_id' => $customer->id]);
        }

        return $cart;
    }

    /**
     * Runs a staff change under the same lock the storefront uses.
     *
     * @param  Closure(Cart): mixed  $change
     */
    public function change(Cart $cart, Closure $change): void
    {
        DB::transaction(function () use ($cart, $change): void {
            $change(Cart::query()->whereKey($cart->id)->whereNull('completed_at')->lockForUpdate()->firstOrFail());
        });
    }

    /**
     * Adds retail units of a variant to the cart, merging into its existing retail line.
     * Call inside a transaction with the cart row locked.
     */
    public function addRetail(Cart $cart, int $variantId, int $quantity): CartItem
    {
        $v = ProductVariant::query()->where('workspace_id', $cart->workspace_id)->whereIn('status', ['active', 'out_of_stock'])->with('product')->lockForUpdate()->findOrFail($variantId);
        abort_unless($v->product->status === 'active' && $v->product->visibility === 'published' && $v->product->isRetailEnabled(), 422, 'Product unavailable.');
        $group = CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->get()->first(fn ($g) => $g->selection['type'] === 'retail' && (int) $g->selection['variant_id'] === $v->id);
        $group ??= CartGroup::query()->create(['workspace_id' => $cart->workspace_id, 'cart_id' => $cart->id, 'selection' => ['type' => 'retail', 'variant_id' => $v->id, 'quantity' => 0]]);
        $item = CartItem::query()->firstOrNew(['cart_id' => $cart->id, 'group_id' => $group->id, 'variant_id' => $v->id], ['workspace_id' => $cart->workspace_id, 'product_id' => $v->product_id, 'quantity' => 0]);
        abort_if(CartItem::query()->where('cart_id', $cart->id)->count() >= 50 && ! $item->exists, 422, 'Cart is full.');
        $item->quantity += $quantity;
        abort_if($item->quantity > 10000, 422);
        $available = $v->availableQuantity(ProductVariant::reservedQuantities([$v->id])[$v->id] ?? 0);
        if ($item->quantity > $available) {
            $this->outOfStock($available);
        }
        $priced = app(CountryPricingService::class)->variant($v);
        $item->price_snapshot = $priced->product->single_piece_price ?? $priced->price;
        $item->save();
        $group->update(['selection' => ['type' => 'retail', 'variant_id' => $v->id, 'quantity' => $item->quantity]]);

        return $item;
    }

    /**
     * Sets the quantity of a retail line. Only increases are checked against available stock.
     * Call inside a transaction with the cart row locked.
     */
    public function setRetailQuantity(Cart $cart, int $itemId, int $quantity): CartItem
    {
        $item = CartItem::query()->where('cart_id', $cart->id)->findOrFail($itemId);
        $group = $item->group_id ? CartGroup::query()->where('cart_id', $cart->id)->findOrFail($item->group_id) : null;
        abort_if($group && $group->selection['type'] !== 'retail', 422, 'Edit the complete pack instead.');
        $variant = ProductVariant::query()->where('workspace_id', $cart->workspace_id)->with('product')->findOrFail($item->variant_id);
        abort_unless($variant->product->isRetailEnabled(), 422, 'Remove this selection and rebuild a wholesale pack.');
        if ($quantity > $item->quantity) {
            $available = $variant->availableQuantity(ProductVariant::reservedQuantities([$variant->id])[$variant->id] ?? 0);
            if ($quantity > $available) {
                $this->outOfStock($available);
            }
        }
        $group ??= CartGroup::query()->create(['workspace_id' => $cart->workspace_id, 'cart_id' => $cart->id, 'selection' => []]);
        $item->update(['quantity' => $quantity, 'group_id' => $group->id]);
        $group->update(['selection' => ['type' => 'retail', 'variant_id' => $item->variant_id, 'quantity' => $item->quantity]]);

        return $item;
    }

    /**
     * Removes a retail line. Lines inside a wholesale pack are removed with the whole pack.
     */
    public function removeLine(Cart $cart, int $itemId): void
    {
        $item = CartItem::query()->where('cart_id', $cart->id)->findOrFail($itemId);
        $group = $item->group_id ? CartGroup::query()->where('cart_id', $cart->id)->findOrFail($item->group_id) : null;
        abort_if($group && $group->selection['type'] !== 'retail', 422, 'Remove the complete pack instead.');
        $item->delete();
        $group?->update(['removed_at' => now()]);
    }

    /**
     * Removes a cart group (a wholesale pack or a retail selection) with all its lines.
     */
    public function removeGroup(Cart $cart, int $groupId): void
    {
        $group = CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->findOrFail($groupId);
        CartItem::query()->where('cart_id', $cart->id)->where('group_id', $groupId)->delete();
        $group->update(['removed_at' => now()]);
    }

    /** A whole lot buys all of a product's stock, so it replaces every line of that product already in the cart. */
    public function clearProduct(Cart $cart, int $productId): void
    {
        $items = CartItem::query()->where('cart_id', $cart->id)->where('product_id', $productId)->get(['id', 'group_id']);
        foreach ($items->pluck('group_id')->filter()->unique() as $groupId) {
            if (CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->whereKey($groupId)->exists()) {
                $this->removeGroup($cart, (int) $groupId);
            }
        }
        CartItem::query()->where('cart_id', $cart->id)->where('product_id', $productId)->whereNull('group_id')->delete();
    }

    public function clear(Cart $cart): void
    {
        CartItem::query()->where('cart_id', $cart->id)->delete();
        CartGroup::query()->where('cart_id', $cart->id)->update(['removed_at' => now()]);
        $cart->update(['coupon_code' => null]);
    }

    /**
     * @throws HttpResponseException
     */
    private function outOfStock(int $available): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $available > 0 ? "Only {$available} left in stock." : 'This item is out of stock.',
            'code' => 'out_of_stock',
            'available' => $available,
        ], 422));
    }

    /**
     * Rebuild wholesale pack lines whose saved selection now expands to different contents
     * (the owner changed the product's pack configuration after it was added).
     *
     * @return list<array{group_id: int, name: string, before: array<string, int>, after: array<string, int>}>
     */
    public function refreshStalePacks(Cart $cart): array
    {
        return DB::transaction(function () use ($cart): array {
            $notices = [];
            $packs = app(PackSelectionService::class);
            $groups = CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->lockForUpdate()->get();
            $lines = CartItem::query()->where('cart_id', $cart->id)->get();

            foreach ($groups as $group) {
                if (($group->selection['type'] ?? 'retail') === 'retail') {
                    continue;
                }
                try {
                    $expanded = $packs->validate($cart->workspace_id, $group->selection);
                } catch (ValidationException) {
                    continue;
                }
                $expected = collect($expanded['rows'])->groupBy('variant_id')->map(fn ($r) => $r->sum('quantity'))->sortKeys()->all();
                $groupLines = $lines->where('group_id', $group->id);
                $actual = $groupLines->groupBy('variant_id')->map(fn ($r) => $r->sum('quantity'))->sortKeys()->all();
                if ($expected === $actual) {
                    continue;
                }

                CartItem::query()->where('cart_id', $cart->id)->where('group_id', $group->id)->delete();
                foreach ($expanded['rows'] as $row) {
                    CartItem::query()->create(['workspace_id' => $cart->workspace_id, 'cart_id' => $cart->id, 'group_id' => $group->id, ...collect($row)->except('mode')->all()]);
                }
                $notices[] = [
                    'group_id' => $group->id,
                    'name' => (string) ($expanded['name'] ?? ''),
                    'before' => $this->sizeQuantities($cart->workspace_id, $actual),
                    'after' => $this->sizeQuantities($cart->workspace_id, $expected),
                ];
            }

            return $notices;
        });
    }

    /**
     * @param  array<int, int>  $byVariant
     * @return array<string, int>
     */
    private function sizeQuantities(int $workspace, array $byVariant): array
    {
        $sizes = ProductVariant::query()->where('workspace_id', $workspace)->whereIn('id', array_keys($byVariant))->pluck('size', 'id');
        $out = [];
        foreach ($byVariant as $variantId => $qty) {
            $label = (string) ($sizes[$variantId] ?? $variantId);
            $out[$label] = ($out[$label] ?? 0) + (int) $qty;
        }

        return $out;
    }

    public function summary(Cart $cart): array
    {
        $settings = StoreOrderSetting::forWorkspace($cart->workspace_id);
        $precision = $settings->precision();
        $lines = CartItem::query()->where('cart_id', $cart->id)->get();
        $variants = ProductVariant::query()
            ->where('workspace_id', $cart->workspace_id)
            ->whereIn('id', $lines->pluck('variant_id'))
            ->with([
                'product.primaryMedia',
                'product.colors.swatchMedia',
                'product.gallery.media',
                'product.options.values',
                'product.tierPrices',
                'color.swatchMedia',
                'media',
            ])
            ->get()
            ->keyBy('id');
        $pricing = app(CountryPricingService::class);
        $pricing->preload($cart->workspace_id, $variants->pluck('product_id'));
        $variants = $variants->map(fn (ProductVariant $variant): ProductVariant => $pricing->variant($variant));

        $groups = [];
        $orderGroups = [];
        $groupErrors = [];
        $modes = [];
        foreach (CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->get() as $group) {
            $mode = match ($group->selection['type']) {
                'retail', 'custom_pack' => 'retail',
                'whole_lot' => $this->lotMode($cart->workspace_id, (int) ($group->selection['product_id'] ?? 0)),
                default => 'wholesale',
            };
            $modes[$group->id] = $mode;
            $errors = [];
            $expanded = null;
            try {
                $expanded = app(PackSelectionService::class)->validate($cart->workspace_id, $group->selection);
                foreach ($expanded['orders'] as $orderGroup) {
                    if (isset($orderGroup['pack_snapshot'])) {
                        $orderGroup['pack_snapshot']['cart_group_id'] = $group->id;
                    }
                    $orderGroups[] = $orderGroup;
                }
                $expected = collect($expanded['rows'])->groupBy('variant_id')->map(fn ($r) => $r->sum('quantity'))->sortKeys()->all();
                $actual = $lines->where('group_id', $group->id)->groupBy('variant_id')->map(fn ($r) => $r->sum('quantity'))->sortKeys()->all();
                if ($expected !== $actual) {
                    $errors[] = 'Pack contents have changed. Edit this pack to confirm the new contents.';
                }
            } catch (ValidationException $e) {
                $errors = array_merge(...array_values($e->errors()));
            }
            $groups[] = ['id' => $group->id, 'type' => $group->selection['type'], 'mode' => $mode, 'selection' => $group->selection, 'name' => $expanded['name'] ?? 'Pack needs attention', 'requirements' => $expanded['requirements'] ?? [], 'violations' => $errors];
            foreach ($errors as $error) {
                $groupErrors[] = ['item_id' => 'group-'.$group->id, 'group_id' => $group->id, 'message' => $error];
            }
        }
        $prices = $this->linePrices($lines, CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->get(), $variants, $modes, $precision);
        $reserved = ProductVariant::reservedQuantities($variants->keys());
        $requiredStock = $lines->groupBy('variant_id')->map(fn ($rows) => $rows->sum('quantity'));

        if (app(PackSelectionService::class)->physicalBoxCount($orderGroups) > 500) {
            $groupErrors[] = ['item_id' => 'cart', 'message' => 'An order can contain at most 500 boxes.'];
        }
        $items = [];
        $warnings = $groupErrors;
        foreach ($lines as $line) {
            $variant = $variants->get($line->variant_id);
            $p = $variant?->product;
            $mode = $modes[$line->group_id] ?? 'unconfirmed';
            $ws = $mode === 'wholesale';
            if ($mode === 'unconfirmed') {
                $warnings[] = ['item_id' => $line->id, 'message' => 'Confirm this legacy selection as retail, or remove it and rebuild a wholesale pack.'];
            }
            ['available' => $available, 'price' => $price, 'total' => $lineTotal] = $prices[$line->id];
            $stock = $available ? $variant->availableQuantity((int) ($reserved[$variant->id] ?? 0)) : 0;
            if ($ws && $price <= 0) {
                $warnings[] = ['item_id' => $line->id, 'message' => 'Wholesale price is unavailable.'];
            }
            if (! $available || ($requiredStock[$line->variant_id] ?? 0) > $stock) {
                $warnings[] = ['item_id' => $line->id, 'message' => 'This selection is unavailable or exceeds current stock.'];
            }

            $colorImage = $variant?->media?->url
                ?? $variant?->color?->swatchMedia?->url
                ?? ($p && $variant?->color_id ? $p->gallery->firstWhere('color_id', $variant->color_id)?->media?->url : null)
                ?? $p?->primaryMedia?->url;
            $productImage = $p?->primaryMedia?->url ?? $colorImage;
            $orderedRatio = $p && $variant?->color_id ? $this->orderedColorRatio($p, (int) $variant->color_id) : [];
            $piecesPerPack = $orderedRatio !== [] ? array_sum($orderedRatio) : null;

            $items[] = [
                'id' => $line->id,
                'product_id' => $line->product_id,
                'variant_id' => $line->variant_id,
                'category_id' => $p?->category_id,
                'name' => $p?->name ?? 'Unavailable product',
                'slug' => $p?->slug,
                'image' => $colorImage,
                'product_image' => $productImage,
                'color_id' => $variant?->color_id,
                'color_name' => $variant?->color?->display_name ?? $variant?->color?->name,
                'color_hex' => $variant?->color?->hex_code,
                'color_image' => $colorImage,
                'size' => $variant?->size,
                'sku' => $variant?->sku,
                'retailer_id' => $variant?->meta_retailer_id,
                'quantity' => $line->quantity,
                'price' => OrderMoney::decimal($price, $precision),
                'minor_total' => $lineTotal,
                'line_total' => OrderMoney::decimal($lineTotal, $precision),
                'shipping_included' => $ws,
                'stock' => $stock,
                'mode' => $mode,
                'group_id' => $line->group_id,
                'box_count' => null,
                'pieces_per_pack' => $piecesPerPack,
                'store_ratio' => $orderedRatio !== [] ? $orderedRatio : null,
            ];
        }
        $subtotal = array_sum(array_column($items, 'minor_total'));
        $badges = app(CustomerBadgeService::class);
        $badge = $cart->customer_id ? $badges->current(Customer::query()->where('workspace_id', $cart->workspace_id)->findOrFail($cart->customer_id)) : null;
        $badgeDiscount = $badges->discountMinor($badge, $items, $precision);
        [$discount, $couponCode, $discountEndsAt] = $this->couponDiscount($cart, $this->withoutBadgeDiscount($badge, $items, $badgeDiscount), $precision);
        $freeShipping = $badges->freeShipping($badge, $subtotal - $badgeDiscount, $precision);

        foreach ($groups as &$group) {
            $group['items'] = array_values(array_filter($items, fn ($item) => $item['group_id'] === $group['id']));
            $group['total_pieces'] = array_sum(array_column($group['items'], 'quantity'));
            $group['total'] = OrderMoney::decimal(array_sum(array_column($group['items'], 'minor_total')), $precision);
            $group['price'] = $group['total'];
        }
        unset($group);

        return ['groups' => $groups, 'checkout_allowed' => count($items) > 0 && ! $warnings, 'id' => $cart->id, 'items' => $items, 'currency' => $settings->currency, 'precision' => $precision, 'coupon_code' => $couponCode, 'discount_ends_at' => $discountEndsAt, 'subtotal' => OrderMoney::decimal($subtotal, $precision), 'badge' => $badges->summary($badge), 'badge_discount' => OrderMoney::decimal($badgeDiscount, $precision), 'free_shipping' => $freeShipping, 'discount' => OrderMoney::decimal($discount, $precision), 'shipping_estimate' => null, 'shipping_required' => collect($items)->contains(fn (array $item): bool => $item['mode'] !== 'wholesale'), 'total' => OrderMoney::decimal($subtotal - $badgeDiscount - $discount, $precision), 'warnings' => $warnings];
    }

    /**
     * The summary a shopper sees: what the wholesale packs cost and what the Open Deals items cost with shipping to
     * the shopper's country. Checkout charges the same cheapest rate for a delivery address in that country.
     * `total` stays without shipping; `estimated_total` adds it, and is null while no rate is known.
     *
     * @return array<string, mixed>
     */
    public function shopperSummary(Request $r, Cart $cart): array
    {
        $summary = $this->summary($cart);
        $precision = $summary['precision'];
        $weighed = array_values(array_filter($summary['items'], fn (array $item): bool => $item['mode'] !== 'wholesale'));
        $shipping = $summary['free_shipping'] ? 0 : null;
        $rate = null;
        if ($weighed !== []) {
            $country = app(CountryPricingService::class)->country() ?? app(StorefrontRegionService::class)->detect($r);
            $calculator = app(ShippingCalculatorService::class);
            $rate = $country === null ? null : $calculator->getQuote($r->attributes->get('store_workspace'), $weighed, $country)['available_rates']
                ->filter(fn (ShippingRate $rate): bool => $rate->currency === $summary['currency'])
                ->sortBy(fn (ShippingRate $rate): int => $calculator->rateMinor($rate, $precision))->first();
            if ($rate) {
                $shipping ??= $calculator->rateMinor($rate, $precision);
                $summary['shipping_estimate'] = ['price' => OrderMoney::decimal($shipping, $precision), 'currency' => $summary['currency'], 'country' => $country, 'method' => $rate->method?->name, 'chargeable_kg' => round((float) $rate->chargeable_weight_kg, 3)];
            }
        }
        $lines = array_map(fn (array $item): array => ['mode' => $item['mode'], 'quantity' => (int) $item['quantity'], 'minor' => $item['minor_total']], $summary['items']);
        $summary['breakdown'] = OrderSectionTotals::build($lines, $precision, $shipping, $rate?->chargeable_weight_kg, $summary['free_shipping']);
        $summary['estimated_total'] = $weighed !== [] && $shipping === null ? null : OrderMoney::decimal(OrderMoney::minor($summary['total'], $precision) + (int) $shipping, $precision);

        return $summary;
    }

    /**
     * What each cart's items cost now, before discounts, priced exactly as summary() prices them but for
     * many carts at once. Reads only.
     *
     * @param  Collection<int, string|null>  $countries  the shopper's country, keyed by cart id
     * @return array<int, string>
     */
    public function subtotals(int $workspace, Collection $countries): array
    {
        if ($countries->isEmpty()) {
            return [];
        }
        $precision = StoreOrderSetting::forWorkspace($workspace)->precision();
        $lines = CartItem::query()->whereIn('cart_id', $countries->keys())->get()->groupBy('cart_id');
        $groups = CartGroup::query()->whereIn('cart_id', $countries->keys())->whereNull('removed_at')->get()->groupBy('cart_id');
        $variants = ProductVariant::query()->where('workspace_id', $workspace)->whereIn('id', $lines->flatten()->pluck('variant_id')->unique())->with('product.tierPrices')->get()->keyBy('id');
        $pricing = app(CountryPricingService::class);
        $packs = app(PackSelectionService::class);

        return $countries->map(fn (?string $country, int $cartId): string => $pricing->during($country, function () use ($workspace, $cartId, $lines, $groups, $variants, $pricing, $packs, $precision): string {
            $cartLines = $lines->get($cartId, collect());
            $cartGroups = $groups->get($cartId, collect());
            $pricing->preload($workspace, $variants->pluck('product_id'));
            $cartVariants = $variants->toBase()->only($cartLines->pluck('variant_id')->all())->map(fn (ProductVariant $variant): ProductVariant => $pricing->variant($variant));
            $modes = $cartGroups->mapWithKeys(function (CartGroup $group) use ($cartVariants, $packs): array {
                $lot = $group->selection['type'] === 'whole_lot' ? $cartVariants->firstWhere('product_id', (int) ($group->selection['product_id'] ?? 0))?->product : null;

                return [$group->id => match ($group->selection['type']) {
                    'retail', 'custom_pack' => 'retail',
                    'whole_lot' => ($lot ? $packs->lotMode($lot) : null) ?? 'retail',
                    default => 'wholesale',
                }];
            })->all();

            return OrderMoney::decimal(array_sum(array_column($this->linePrices($cartLines, $cartGroups, $cartVariants, $modes, $precision), 'total')), $precision);
        }))->all();
    }

    /**
     * The current price of every line, with quantity discounts and pack prices. A line that can no longer be bought costs 0.
     *
     * @param  Collection<int, CartItem>  $lines
     * @param  Collection<int, CartGroup>  $groups
     * @param  Collection<int, ProductVariant>  $variants  keyed by id, priced for the shopper's country
     * @param  array<int, string>  $modes  retail or wholesale, keyed by group id
     * @return array<int, array{available: bool, price: int, total: int}>
     */
    private function linePrices(Collection $lines, Collection $groups, Collection $variants, array $modes, int $precision): array
    {
        $standardPacks = [];
        $standardGroupIds = [];
        foreach ($groups as $group) {
            if (($group->selection['type'] ?? null) === 'standard_wholesale') {
                $productId = (int) ($group->selection['product_id'] ?? 0);
                $standardPacks[$productId] = ($standardPacks[$productId] ?? 0) + array_sum(array_column($group->selection['colors'] ?? [], 'box_count'));
                $standardGroupIds[$group->id] = true;
            }
        }
        $wholesaleQuantities = [];
        foreach ($lines as $line) {
            if (($modes[$line->group_id] ?? null) === 'wholesale') {
                $wholesaleQuantities[$line->product_id] = ($wholesaleQuantities[$line->product_id] ?? 0) + $line->quantity;
            }
        }
        // Pack-priced products: the price list total for all standard packs, split across those lines.
        $packLineTotals = [];
        foreach ($standardPacks as $productId => $packs) {
            $product = $variants->first(fn ($variant) => $variant->product_id === $productId)?->product;
            $total = $product?->usesPackPricing() ? $product->packTotalMinor($packs, $precision) : null;
            if ($total !== null) {
                $packLines = $lines->filter(fn ($line) => $line->product_id === $productId && isset($standardGroupIds[$line->group_id]));
                $packLineTotals += OrderMoney::allocate($total, $packLines->mapWithKeys(fn ($line) => [$line->id => $line->quantity])->all());
            }
        }

        $prices = [];
        foreach ($lines as $line) {
            $variant = $variants->get($line->variant_id);
            $p = $variant?->product;
            $ws = ($modes[$line->group_id] ?? null) === 'wholesale';
            $available = $variant && $p && $p->status === 'active' && $p->visibility === 'published'
                && ($ws ? $p->isWholesaleEnabled() : $p->isRetailEnabled())
                && $variant->status === 'active';
            $tier = $ws && $p ? $p->tierPrices->sortByDesc('min_quantity')->first(fn ($t) => ($wholesaleQuantities[$p->id] ?? 0) >= $t->min_quantity && ($t->max_quantity === null || ($wholesaleQuantities[$p->id] ?? 0) <= $t->max_quantity)) : null;
            $price = $available ? OrderMoney::minor($ws ? ($tier?->unit_price ?? $p->wholesale_price ?? 0) : ($p->single_piece_price ?? $variant->price), $precision) : 0;
            $total = $price * $line->quantity;
            if ($available && isset($packLineTotals[$line->id])) {
                $total = $packLineTotals[$line->id];
                $price = intdiv($total, max(1, $line->quantity));
            }
            $prices[$line->id] = ['available' => $available, 'price' => $price, 'total' => $total];
        }

        return $prices;
    }

    /**
     * The coupon discount, the code that gave it and, for a Live Chat discount, when its timer ends.
     * A Live Chat discount that has ended is left out, so its cart can still be opened and paid for.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{0: int, 1: string|null, 2: string|null}
     */
    private function couponDiscount(Cart $cart, array $items, int $precision): array
    {
        if (! $cart->coupon_code) {
            return [0, null, null];
        }
        $offer = Coupon::query()->where('workspace_id', $cart->workspace_id)->where('code', $cart->coupon_code)
            ->whereIn('id', LiveSalesProposal::query()->where('workspace_id', $cart->workspace_id)->whereNotNull('coupon_id')->select('coupon_id'))->first();
        try {
            $discount = app(CouponService::class)->discount($cart->workspace_id, $cart->coupon_code, $items, $precision, $cart->customer_id);
        } catch (HttpException $e) {
            if ($offer) {
                return [0, null, null];
            }
            throw $e;
        }

        return [$discount, $cart->coupon_code, $offer?->expires_at?->toIso8601String()];
    }

    /**
     * Adds a wholesale pack selection to the cart. Call inside a transaction with the cart row locked.
     *
     * @param  array{type: string, product_id: int, colors: list<array{color_id: int, box_count: int}>}  $selection
     */
    public function addPacks(Cart $cart, array $selection): CartGroup
    {
        $expanded = app(PackSelectionService::class)->validate($cart->workspace_id, $selection);
        abort_if(CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->count() >= 50, 422, 'Cart is full.');
        $group = CartGroup::query()->create(['workspace_id' => $cart->workspace_id, 'cart_id' => $cart->id, 'selection' => $expanded['selection']]);
        foreach ($expanded['rows'] as $row) {
            CartItem::query()->create(['workspace_id' => $cart->workspace_id, 'cart_id' => $cart->id, 'group_id' => $group->id, ...Arr::except($row, 'mode')]);
        }

        return $group;
    }

    /**
     * Cart lines with the badge discount taken off, so a coupon applies to what is left.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function withoutBadgeDiscount(?CustomerBadge $badge, array $items, int $badgeDiscount): array
    {
        if (! $badge || $badgeDiscount <= 0) {
            return $items;
        }
        $lines = array_filter(app(CustomerBadgeService::class)->eligibleLines($badge, $items), fn (int $total): bool => $total > 0);
        $shares = OrderMoney::allocate($badgeDiscount, $lines);

        return array_map(fn (array $item): array => [...$item, 'minor_total' => $item['minor_total'] - ($shares[$item['id']] ?? 0)], $items);
    }

    private function lotMode(int $workspace, int $productId): string
    {
        $product = Product::query()->where('workspace_id', $workspace)->find($productId);

        return ($product ? app(PackSelectionService::class)->lotMode($product) : null) ?? 'retail';
    }

    public function checkoutGroups(Cart $cart): array
    {
        $orders = [];
        foreach (CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->get() as $group) {
            $expanded = app(PackSelectionService::class)->validate($cart->workspace_id, $group->selection);
            foreach ($expanded['orders'] as $order) {
                if (isset($order['pack_snapshot'])) {
                    $order['pack_snapshot']['cart_group_id'] = $group->id;
                }
                $orders[] = $order;
            }
        }

        return $orders;
    }

    private function orderedColorRatio($product, int $colorId): array
    {
        if (! $product->isWholesaleEnabled()) {
            return [];
        }

        $effective = $product->getEffectiveSizeRatios();
        $raw = $effective[$colorId] ?? $effective[(string) $colorId] ?? [];
        $filtered = array_filter($raw, fn ($qty) => (int) $qty > 0);
        if ($filtered === []) {
            return [];
        }

        $multiplier = max(1, (int) $product->ws_ratio_multiplier);
        $sizeOption = $product->options?->first(fn ($o) => strtolower((string) $o->code) === 'size' || strtolower((string) $o->name) === 'size');
        $preferredOrder = $sizeOption && $sizeOption->relationLoaded('values') && $sizeOption->values->isNotEmpty()
            ? $sizeOption->values->pluck('value')->all()
            : ['XS', 'S', 'M', 'L', 'XL', 'XXL', '2XL', '3XL', '4XL', '5XL'];

        $ordered = [];
        foreach ($preferredOrder as $sz) {
            if (array_key_exists($sz, $filtered)) {
                $ordered[$sz] = (int) $filtered[$sz] * $multiplier;
            }
        }
        foreach ($filtered as $sz => $qty) {
            if (! array_key_exists($sz, $ordered)) {
                $ordered[$sz] = (int) $qty * $multiplier;
            }
        }

        return $ordered;
    }
}
