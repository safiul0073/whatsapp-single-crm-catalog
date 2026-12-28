<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Commerce\Storefront\Services\PackSelectionService;
use App\Modules\Workspaces\Models\Workspace;
use Closure;
use Illuminate\Support\Collection;

/**
 * What staff need to build or edit an order: the products they can sell, and an order's saved lines
 * turned back into editable ones. Shared by the panel and the owner app.
 */
class OrderFormService
{
    public function __construct(protected PackSelectionService $packs) {}

    /**
     * Products staff can add to an order, with their colors, sizes and box contents.
     *
     * @param  Closure|null  $filter  narrows the product query
     * @return Collection<int, array<string, mixed>>
     */
    public function products(Workspace $workspace, ?Closure $filter = null): Collection
    {
        $wholesaleEnabled = StoreFeatures::wholesaleEnabled($workspace->id);
        $retailEnabled = StoreFeatures::retailEnabled($workspace->id);

        return Product::query()->where('workspace_id', $workspace->id)->where('status', 'active')->where('visibility', 'published')->with(['variants.color', 'colors.swatchMedia', 'primaryMedia'])->when($filter, $filter)->get()
            ->when(! $retailEnabled, fn ($items) => $items->filter(fn (Product $product): bool => $product->isWholesaleEnabled())->values())
            ->map(fn ($product) => [
                'id' => $product->id, 'name' => $product->name, 'mode' => match (true) {
                    ! $wholesaleEnabled => 'retail',
                    ! $retailEnabled => 'wholesale',
                    default => $product->selling_mode,
                },
                'price' => $product->variants->where('status', 'active')->min('price'),
                'variants' => $product->variants->where('status', 'active')->map(fn ($variant) => [
                    'id' => $variant->id,
                    'name' => collect([$variant->color?->name, $variant->size])->filter()->implode(' / ') ?: $variant->sku,
                    'color_id' => $variant->color_id,
                    'size' => $variant->size ?: $variant->sku,
                    'sku' => $variant->sku,
                    'price' => $variant->price,
                    'stock' => (int) $variant->stock_quantity,
                    'weight' => $this->packs->unitWeight($variant),
                ])->values(),
                'colors' => $product->colors->map(fn ($color) => [
                    'id' => $color->id,
                    'name' => $color->name,
                    'hex_code' => $color->hex_code,
                    'swatch_image_url' => $color->swatchMedia?->isImage() ? $color->swatchMedia->url : null,
                    'stock' => (int) $product->variants->where('status', 'active')->where('color_id', $color->id)->sum('stock_quantity'),
                ]),
                'ratios' => $product->getEffectiveSizeRatios(), 'multiplier' => $product->ws_ratio_multiplier ?? 1, 'minimum' => $product->ws_main_moq ?? 1,
                'minimum_packs' => $product->usesPackPricing() ? $product->minimumPacks() : null,
                'retail' => $product->isRetailEnabled(), 'image_url' => $product->primaryMedia?->isImage() ? $product->primaryMedia->url : null,
            ]);
    }

    /**
     * The order's lines as the edit form needs them. Lines whose product can no longer be sold are listed by name instead.
     *
     * @param  list<int>  $availableProductIds
     * @return array{groups: list<array<string, mixed>>, boxes: list<array<string, mixed>>, templates: list<array<string, mixed>>, unavailable: list<string>}
     */
    public function editLines(Workspace $workspace, Order $order, array $availableProductIds): array
    {
        $order->load(['groups', 'items', 'contact']);
        $orderGroups = [];
        $orderBoxes = [];
        $unavailableLines = [];
        $isBox = fn ($group): bool => $group->mode === 'retail' && ! empty($group->pack_snapshot);
        $boxGroupIds = $order->groups->filter($isBox)->pluck('id')->all();
        $unavailableBoxVariants = $this->packs->unavailableCustomVariantIds($workspace->id, $order->items->whereIn('group_id', $boxGroupIds)->pluck('variant_id')->all());
        foreach ($order->groups as $group) {
            $label = trim($group->product_name.' · '.($group->color_name ?? ''), ' ·');
            if ($isBox($group)) {
                // A custom order box: its product-colour lines share one box, so they are edited together.
                $snapshot = $group->pack_snapshot;
                $key = (string) ($snapshot['cart_group_id'] ?? $snapshot['pack_instance_id'] ?? (($snapshot['template_id'] ?? 'custom').':'.json_encode($snapshot['selection'] ?? [])));
                $boxes = max(1, (int) $group->box_count);
                $orderBoxes[$key] ??= ['key' => $key, 'template_id' => $snapshot['template_id'] ?? null, 'name' => $snapshot['name'] ?? __('Custom box'), 'pack_count' => $boxes, 'items' => []];
                foreach ($order->items->where('group_id', $group->id) as $item) {
                    if (in_array($item->variant_id, $unavailableBoxVariants, true)) {
                        $unavailableLines[] = trim($label.' · '.($item->attributes['size'] ?? ''), ' ·');

                        continue;
                    }
                    $orderBoxes[$key]['items'][] = ['product_id' => $group->product_id, 'color_id' => $group->color_id, 'variant_id' => $item->variant_id, 'quantity' => intdiv((int) $item->quantity, $boxes)];
                }

                continue;
            }
            if (! in_array($group->product_id, $availableProductIds, true)) {
                $unavailableLines[] = $label;

                continue;
            }
            $orderGroups[] = match (true) {
                ! empty($group->pack_snapshot) => ['product_id' => $group->product_id, 'mode' => $group->mode, 'color_id' => $group->color_id, 'box_count' => $group->box_count, 'keep_group_id' => $group->id, 'locked' => true, 'label' => $label.' · '.($group->pack_snapshot['name'] ?? __('Pack')).' × '.$group->box_count,
                    'contents' => collect($group->ratio ?? [])->map(fn ($quantity, $size): string => $size.$quantity)->implode(' ').' · '.$group->pieces_per_box.' '.__('pcs/box')],
                $group->mode === 'retail' => ['product_id' => $group->product_id, 'mode' => 'retail', 'variant_id' => $order->items->firstWhere('group_id', $group->id)?->variant_id, 'quantity' => (int) $group->quantity],
                default => ['product_id' => $group->product_id, 'mode' => 'wholesale', 'color_id' => $group->color_id, 'box_count' => $group->box_count],
            };
        }
        $orderBoxes = array_values(array_filter($orderBoxes, fn (array $box): bool => $box['items'] !== []));
        $boxTemplates = PackTemplate::query()->where('workspace_id', $workspace->id)->where('published', true)->whereNotNull('max_weight_kg')->orderBy('max_weight_kg')->orderBy('position')
            ->get()->map(fn (PackTemplate $template): array => ['id' => $template->id, 'name' => $template->name, 'max_weight_kg' => (float) $template->max_weight_kg, 'min_weight_kg' => $template->min_weight_kg !== null ? (float) $template->min_weight_kg : null])->values()->all();

        return ['groups' => $orderGroups, 'boxes' => $orderBoxes, 'templates' => $boxTemplates, 'unavailable' => array_values(array_unique($unavailableLines))];
    }
}
