<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PackSelectionService
{
    public function physicalBoxCount(array $groups): int
    {
        $count = 0;
        $seen = [];
        foreach ($groups as $group) {
            $snapshot = $group['pack_snapshot'] ?? null;
            if ($snapshot !== null) {
                $instanceKey = $snapshot['cart_group_id']
                    ?? $snapshot['pack_instance_id']
                    ?? (($snapshot['template_id'] ?? 'custom').':'.json_encode($snapshot['selection'] ?? []));
                if (isset($seen[$instanceKey])) {
                    continue;
                }
                $seen[$instanceKey] = true;
                $count += max(1, (int) ($snapshot['selection']['pack_count'] ?? $group['box_count'] ?? 1));
            } else {
                $count += (int) ($group['box_count'] ?? 0);
            }
        }

        return $count;
    }

    public function validate(int $workspace, array $selection): array
    {
        $selection = Validator::make($selection, [
            'type' => ['required', 'in:retail,standard_wholesale,custom_pack,whole_lot'],
            'variant_id' => ['required_if:type,retail', 'integer', 'min:1'],
            'quantity' => ['required_if:type,retail', 'integer', 'min:1', 'max:10000'],
            'product_id' => ['required_if:type,standard_wholesale,whole_lot', 'integer'],
            'colors' => ['required_if:type,standard_wholesale', 'array', 'min:1', 'max:50'],
            'colors.*' => ['array:color_id,box_count'],
            'colors.*.color_id' => ['required', 'integer', 'distinct'],
            'colors.*.box_count' => ['required', 'integer', 'min:1', 'max:500'],
            'template_id' => ['required_if:type,custom_pack', 'integer'],
            'pack_count' => ['required_if:type,custom_pack', 'integer', 'min:1', 'max:500'],
            'items' => ['required_if:type,custom_pack,whole_lot', 'array', 'min:1', 'max:500'],
            'items.*' => ['array:variant_id,quantity'],
            'items.*.variant_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'price' => ['prohibited'], 'unit_price' => ['prohibited'], 'total' => ['prohibited'],
        ])->validate();
        $rows = [];
        $orders = [];
        $requirements = [];
        $title = '';
        if ($selection['type'] === 'retail') {
            $v = $this->variant($workspace, $selection['variant_id']);
            $this->check($v->product->isRetailEnabled(), 'This product is wholesale only.');
            $title = $v->product->name;
            $rows[] = ['variant_id' => $v->id, 'product_id' => $v->product_id, 'quantity' => $selection['quantity'], 'mode' => 'retail'];
            $orders[] = ['product_id' => $v->product_id, 'variant_id' => $v->id, 'quantity' => $selection['quantity'], 'mode' => 'retail'];
        } elseif ($selection['type'] === 'standard_wholesale') {
            $p = Product::query()->where('workspace_id', $workspace)->with('variants')->find($selection['product_id']);
            $this->check($p && $p->status === 'active' && $p->visibility === 'published' && $p->isWholesaleEnabled(), 'Wholesale product unavailable.');
            $title = $p->name;
            foreach ($selection['colors'] as $color) {
                $ratio = array_filter($p->getEffectiveSizeRatios()[$color['color_id']] ?? [], fn ($q) => (int) $q > 0);
                $this->check(count($ratio) > 0, 'This color has no configured pack.');
                $multiplier = max(1, (int) $p->ws_ratio_multiplier);
                $this->check(array_sum($ratio) * $multiplier * $color['box_count'] >= max(1, (int) $p->ws_color_moq), 'The selected color does not meet its minimum quantity.');
                foreach ($ratio as $size => $qty) {
                    $v = $p->variants->first(fn ($v) => $v->color_id === (int) $color['color_id'] && $v->size === (string) $size && $v->status === 'active');
                    $this->check((bool) $v, "The configured {$size} variant is unavailable.");
                    $rows[] = ['variant_id' => $v->id, 'product_id' => $p->id, 'quantity' => (int) $qty * $multiplier * $color['box_count'], 'mode' => 'wholesale'];
                }
                $orders[] = ['product_id' => $p->id, 'mode' => 'wholesale', ...$color];
            }
            if ($p->usesPackPricing()) {
                $minPacks = $p->minimumPacks();
                $this->check(array_sum(array_column($selection['colors'], 'box_count')) >= $minPacks, "{$p->name} requires at least {$minPacks} packs.");
            } else {
                $this->check(array_sum(array_column($rows, 'quantity')) >= max(1, (int) $p->ws_main_moq), "{$p->name} requires at least {$p->ws_main_moq} pieces.");
            }
        } elseif ($selection['type'] === 'whole_lot') {
            $p = Product::query()->where('workspace_id', $workspace)->with('variants')->find($selection['product_id']);
            $this->check($p && $p->status === 'active' && $p->visibility === 'published', 'This product is unavailable.');
            $mode = $this->lotMode($p);
            $this->check($mode !== null, 'This product is unavailable.');
            $title = $p->name.' — whole lot';
            $reserved = ProductVariant::reservedQuantities(array_column($selection['items'], 'variant_id'));
            $bySize = [];
            $retail = [];
            foreach ($selection['items'] as $item) {
                $v = $p->variants->firstWhere('id', (int) $item['variant_id']);
                $this->check((bool) $v && $v->status === 'active', 'A selected variant is unavailable.');
                $this->check($item['quantity'] <= $v->availableQuantity((int) ($reserved[$v->id] ?? 0)), 'Stock changed. Reload to see the current lot.');
                $this->check($mode === 'retail' || $v->color_id !== null, 'This lot has sizes without a color.');
                $rows[] = ['variant_id' => $v->id, 'product_id' => $p->id, 'quantity' => (int) $item['quantity'], 'mode' => $mode];
                $bySize[(int) $v->color_id][(string) $v->size] = (int) $item['quantity'];
                $retail[(int) $v->color_id][$v->id] = (int) $item['quantity'];
            }
            // One order group per color; they share a single lot instance so the order keeps them together.
            $snapshot = ['type' => 'whole_lot', 'name' => $title, 'requirements' => [], 'selection' => $selection];
            foreach ($mode === 'wholesale' ? $bySize : $retail as $colorId => $quantities) {
                $orders[] = $mode === 'wholesale'
                    ? ['product_id' => $p->id, 'mode' => 'wholesale', 'color_id' => $colorId, 'box_count' => 1, 'size_quantities' => $quantities, 'pack_snapshot' => $snapshot]
                    : ['product_id' => $p->id, 'mode' => 'retail', 'color_id' => $colorId ?: null, 'box_count' => 1, 'variant_quantities' => $quantities, 'pack_snapshot' => $snapshot];
            }
        } else {
            $this->check(count($selection['items']) <= 200, 'A custom order box may contain at most 200 items.');
            $template = PackTemplate::query()->where('workspace_id', $workspace)->where('published', true)->find($selection['template_id']);
            $this->check($template && $template->max_weight_kg !== null, 'This custom order box is unavailable.');
            $max = (float) $template->max_weight_kg;
            $min = $template->min_weight_kg !== null ? (float) $template->min_weight_kg : null;
            $requirements = ['max_weight_kg' => $max, 'min_weight_kg' => $min];
            $title = $template->name;
            $groups = [];
            $weight = 0.0;
            foreach ($selection['items'] as $item) {
                $v = $this->variant($workspace, $item['variant_id']);
                $this->check($v->product->isRetailEnabled(), "{$v->product->name} is not sold at retail.");
                $groups[$v->product_id.':'.($v->color_id ?? 0)][$v->id] = $item['quantity'];
                $weight += $this->unitWeight($v) * $item['quantity'];
                $rows[] = ['variant_id' => $v->id, 'product_id' => $v->product_id, 'quantity' => $item['quantity'] * $selection['pack_count'], 'mode' => 'retail'];
            }
            $weight = round($weight, 3);
            $this->check($weight <= $max + 0.0005, 'This box holds up to '.number_format($max, 2).' kg; your items weigh '.number_format($weight, 2).' kg. Remove items or choose a bigger box.');
            $this->check($min === null || $weight + 0.0005 >= $min, 'Fill this box to at least '.number_format((float) $min, 2).' kg; your items weigh '.number_format($weight, 2).' kg.');
            $requirements['pack_weight_kg'] = $weight;
            $packInstanceId = (string) Str::uuid();
            foreach ($groups as $key => $variantQuantities) {
                [$productId, $colorId] = array_map('intval', explode(':', $key));
                $orders[] = ['product_id' => $productId, 'mode' => 'retail', 'color_id' => $colorId ?: null, 'box_count' => $selection['pack_count'], 'variant_quantities' => $variantQuantities,
                    'pack_snapshot' => ['pack_instance_id' => $packInstanceId, 'template_id' => $template->id, 'name' => $template->name, 'requirements' => $requirements, 'weight_kg' => $weight, 'selection' => $selection]];
            }
        }
        $this->check(array_sum(array_column($rows, 'quantity')) <= 100000, 'A selection may contain at most 100000 pieces.');

        return ['selection' => $selection, 'rows' => $rows, 'orders' => $orders, 'requirements' => $requirements, 'name' => $title];
    }

    /**
     * Variant ids that can no longer go in a custom order box: missing, inactive, unpublished or not sold at retail.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function unavailableCustomVariantIds(int $workspace, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $available = ProductVariant::query()->where('workspace_id', $workspace)->whereIn('id', $ids)->with('product')->get()
            ->filter(fn (ProductVariant $v): bool => $v->status === 'active' && $v->product && $v->product->workspace_id === $workspace
                && $v->product->status === 'active' && $v->product->visibility === 'published' && $v->product->isRetailEnabled())
            ->pluck('id')->all();

        return array_values(array_diff($ids, $available));
    }

    /** How a whole lot of this product is sold: wholesale when the product sells wholesale, else retail. */
    public function lotMode(Product $product): ?string
    {
        return $product->isWholesaleEnabled() ? 'wholesale' : ($product->isRetailEnabled() ? 'retail' : null);
    }

    /**
     * The product's whole available stock as a color × size table, priced the way the cart prices it.
     *
     * @return array<string, mixed>
     */
    public function wholeLot(Product $product): array
    {
        $product = app(CountryPricingService::class)->product($product);
        $precision = StoreOrderSetting::forWorkspace($product->workspace_id)->precision();
        $mode = $this->lotMode($product);
        $variants = $product->variants->where('status', 'active')->values();
        $reserved = ProductVariant::reservedQuantities($variants->pluck('id'));
        $cells = $variants->map(fn (ProductVariant $v): array => [
            'variant_id' => $v->id,
            'color_id' => $v->color_id,
            'size' => (string) $v->size,
            'sku' => $v->sku,
            'available' => $mode ? $v->availableQuantity((int) ($reserved[$v->id] ?? 0)) : 0,
            'stock' => $v->status === 'active' ? max(0, (int) $v->stock_quantity) : 0,
            'on_hold' => $v->status === 'active' ? min(max(0, (int) $v->stock_quantity), (int) ($reserved[$v->id] ?? 0)) : 0,
        ])->all();
        $pieces = array_sum(array_column($cells, 'available'));
        $total = 0;
        $unit = null;
        if ($mode === 'wholesale') {
            $tier = $product->tierPrices->sortByDesc('min_quantity')->first(fn ($t) => $pieces >= $t->min_quantity && ($t->max_quantity === null || $pieces <= $t->max_quantity));
            $unit = OrderMoney::minor($tier?->unit_price ?? $product->wholesale_price ?? 0, $precision);
            $total = $unit * $pieces;
        } elseif ($mode === 'retail') {
            foreach ($variants as $v) {
                $available = collect($cells)->firstWhere('variant_id', $v->id)['available'];
                $total += OrderMoney::minor($product->single_piece_price ?? $v->price, $precision) * $available;
            }
            $unit = $product->single_piece_price !== null ? OrderMoney::minor($product->single_piece_price, $precision) : null;
        }
        $ratios = $mode === 'wholesale' ? $product->getEffectiveSizeRatios() : [];
        $packs = [];
        foreach ($product->colors as $color) {
            $ratio = array_filter($ratios[$color->id] ?? [], fn ($q) => (int) $q > 0);
            if ($ratio === []) {
                continue;
            }
            $multiplier = max(1, (int) $product->ws_ratio_multiplier);
            $fits = PHP_INT_MAX;
            foreach ($ratio as $size => $qty) {
                $cell = collect($cells)->first(fn ($c) => $c['color_id'] === $color->id && $c['size'] === (string) $size);
                $fits = min($fits, intdiv($cell['available'] ?? 0, (int) $qty * $multiplier));
            }
            $packs[$color->id] = $fits === PHP_INT_MAX ? 0 : $fits;
        }

        return [
            'mode' => $mode,
            'cells' => $cells,
            'packs' => (object) $packs,
            'total_pieces' => $pieces,
            'unit_price' => $unit !== null ? OrderMoney::decimal($unit, $precision) : null,
            'total' => OrderMoney::decimal($total, $precision),
            'currency' => StoreOrderSetting::catalogCurrency($product->workspace_id),
            'available' => $mode !== null && $pieces > 0 && $total > 0,
        ];
    }

    public function unitWeight(ProductVariant $variant): float
    {
        return (float) ($variant->weight_kg ?? $variant->product?->default_unit_weight_kg ?? 0);
    }

    private function variant(int $workspace, int $id): ProductVariant
    {
        $v = ProductVariant::query()->where('workspace_id', $workspace)->with('product')->find($id);
        $this->check($v && $v->status === 'active' && $v->product && $v->product->workspace_id === $workspace && $v->product->status === 'active' && $v->product->visibility === 'published', 'A selected variant is unavailable.');

        return $v;
    }

    private function check(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['selection' => $message]);
        }
    }
}
