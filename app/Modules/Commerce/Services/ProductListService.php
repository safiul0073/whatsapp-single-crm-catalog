<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/** Product and inventory lists, shared by the classic panel and the owner web app. */
class ProductListService
{
    public function __construct(protected InventoryService $inventory) {}

    /**
     * Product kinds this store sells. Each product is exactly one of them.
     *
     * @return list<string>
     */
    public function kinds(int $workspaceId): array
    {
        return array_values(array_filter([
            StoreFeatures::wholesaleEnabled($workspaceId) ? 'wholesale' : null,
            StoreFeatures::retailEnabled($workspaceId) ? 'retail' : null,
        ])) ?: ['retail'];
    }

    /**
     * The kinds to show as tabs, how many products each has, and the tab to open when none was asked for.
     *
     * @return array{tabs: list<string>, counts: array<string, int>, mode: string}
     */
    public function kindTabs(int $workspaceId, mixed $wanted): array
    {
        $counts = $this->kindCounts(Product::query()->where('workspace_id', $workspaceId));
        $tabs = array_merge($this->kinds($workspaceId), ($counts['both'] ?? 0) > 0 ? ['both'] : []);

        return [
            'tabs' => $tabs,
            'counts' => $counts,
            'mode' => in_array($wanted, $tabs, true)
                ? $wanted
                : (collect($tabs)->first(fn (string $tab): bool => ($counts[$tab] ?? 0) > 0) ?? $tabs[0]),
        ];
    }

    /** Products of one kind with their stock totals, newest first. */
    public function query(int $workspaceId, string $mode): Builder
    {
        $threshold = $this->inventory->threshold($workspaceId);

        return Product::query()
            ->with(['category', 'primaryMedia', 'workspace', 'brandRecord', 'audienceRecord', 'retailSource:id,name'])
            ->withCount('variants')
            ->withMin('variants as starting_price', 'price')
            ->withSum('variants as stock_total', 'stock_quantity')
            ->withSum(['variants as live_stock_total' => fn ($query) => $query->where('status', '!=', 'archived')], 'stock_quantity')
            ->withCount([
                'variants as live_variants_count' => fn ($query) => $query->where('status', '!=', 'archived'),
                'variants as out_of_stock_count' => fn ($query) => $query->where('status', '!=', 'archived')->where('stock_quantity', '<=', 0),
                'variants as low_stock_count' => fn ($query) => $query->where('status', '!=', 'archived')->where('stock_quantity', '>', 0)->where('stock_quantity', '<=', $threshold),
            ])
            ->where('workspace_id', $workspaceId)
            ->where('selling_mode', $mode)
            ->latest();
    }

    /**
     * Kinds that have stock to manage or are switched on.
     *
     * @return array{tabs: list<string>, counts: array<string, int>}
     */
    public function inventoryTabs(int $workspaceId): array
    {
        $counts = $this->kindCounts(Product::query()->where('workspace_id', $workspaceId)->whereHas('variants', fn ($query) => $query->where('status', '!=', 'archived')));

        return [
            'tabs' => array_values(array_filter([
                StoreFeatures::wholesaleEnabled($workspaceId) || ($counts['wholesale'] ?? 0) > 0 ? 'wholesale' : null,
                StoreFeatures::retailEnabled($workspaceId) || ($counts['retail'] ?? 0) > 0 ? 'retail' : null,
                ($counts['both'] ?? 0) > 0 ? 'both' : null,
            ])),
            'counts' => $counts,
        ];
    }

    /**
     * Products whose variants match a stock status, with the full packs their stock can fill.
     *
     * @param  array{mode: ?string, status: string, q: string, category_id: ?int}  $filters
     * @return array{products: LengthAwarePaginator<int, Product>, packs: array<int, array{packs: int, broken: int}|null>}
     */
    public function inventory(int $workspaceId, array $filters): array
    {
        $threshold = $this->inventory->threshold($workspaceId);
        $variants = function ($query) use ($workspaceId, $filters, $threshold): void {
            $query->where('workspace_id', $workspaceId)->where('status', '!=', 'archived');
            $this->inventory->whereStatus($query, $filters['status'], $threshold);
        };
        $products = Product::query()
            ->where('workspace_id', $workspaceId)
            ->when($filters['mode'], fn ($query, string $mode) => $query->where('selling_mode', $mode))
            ->whereHas('variants', $variants)
            ->when($filters['q'] !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', "%{$filters['q']}%")
                ->orWhereHas('variants', fn ($variant) => $variant->where('status', '!=', 'archived')->where('sku', 'like', "%{$filters['q']}%"))))
            ->when($filters['category_id'], fn ($query, int $id) => $query->where('category_id', $id))
            ->with(['primaryMedia', 'colors', 'options.values', 'variants' => fn ($query) => $query->where('status', '!=', 'archived')->select(['id', 'product_id', 'color_id', 'size', 'attributes', 'status', 'stock_quantity'])->orderBy('id')])
            ->orderBy('name')->orderBy('id')
            ->paginate(24)->withQueryString();
        $reserved = ProductVariant::reservedQuantities($products->getCollection()->flatMap(fn (Product $product) => $product->variants->modelKeys()));

        return [
            'products' => $products,
            'packs' => $products->getCollection()->mapWithKeys(fn (Product $product): array => [$product->id => $this->inventory->packStock($product, $reserved)])->all(),
        ];
    }

    /** @return array<string, int> */
    private function kindCounts(Builder $products): array
    {
        return $products->toBase()->selectRaw('selling_mode, COUNT(*) as aggregate')->groupBy('selling_mode')
            ->pluck('aggregate', 'selling_mode')->map(fn ($count): int => (int) $count)->all();
    }
}
