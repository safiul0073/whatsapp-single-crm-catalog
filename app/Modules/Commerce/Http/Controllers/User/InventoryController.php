<?php

namespace App\Modules\Commerce\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\InventoryAdjustmentRequest;
use App\Modules\Commerce\Http\Requests\InventoryColorRemovalRequest;
use App\Modules\Commerce\Http\Requests\InventoryMoveToRetailRequest;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Services\InventoryService;
use App\Modules\Commerce\Services\ProductService;
use App\Modules\Commerce\Services\RetailTransferService;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class InventoryController extends Controller
{
    public function __construct(protected WorkspaceResolver $workspaces, protected InventoryService $inventory, protected ProductService $products, protected RetailTransferService $retail) {}

    public function index(Request $request): View
    {
        $workspaceId = $this->workspaces->current($request->user())->id;
        $threshold = $this->inventory->threshold($workspaceId);
        $status = in_array($request->query('status'), ['low', 'out', 'in'], true) ? $request->query('status') : 'all';
        $search = trim((string) $request->query('q', ''));
        $categoryId = $request->integer('category_id') ?: null;

        $kindCounts = Product::query()->where('workspace_id', $workspaceId)
            ->whereHas('variants', fn ($query) => $query->where('status', '!=', 'archived'))
            ->toBase()->selectRaw('selling_mode, COUNT(*) as aggregate')->groupBy('selling_mode')
            ->pluck('aggregate', 'selling_mode')->map(fn ($count): int => (int) $count)->all();
        $kindTabs = array_values(array_filter([
            StoreFeatures::wholesaleEnabled($workspaceId) || ($kindCounts['wholesale'] ?? 0) > 0 ? 'wholesale' : null,
            StoreFeatures::retailEnabled($workspaceId) || ($kindCounts['retail'] ?? 0) > 0 ? 'retail' : null,
            ($kindCounts['both'] ?? 0) > 0 ? 'both' : null,
        ]));
        $mode = $this->sellingMode($request);

        $variantFilter = function ($query) use ($workspaceId, $status, $threshold) {
            $query->where('workspace_id', $workspaceId)->where('status', '!=', 'archived');
            $this->inventory->whereStatus($query, $status, $threshold);
        };
        $products = Product::query()
            ->where('workspace_id', $workspaceId)
            ->when($mode, fn ($query) => $query->where('selling_mode', $mode))
            ->whereHas('variants', $variantFilter)
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', "%{$search}%")
                ->orWhereHas('variants', fn ($variant) => $variant->where('status', '!=', 'archived')->where('sku', 'like', "%{$search}%"))))
            ->when($categoryId, fn ($query) => $query->where('category_id', $categoryId))
            ->with(['primaryMedia', 'colors', 'options.values', 'variants' => fn ($query) => $query->where('status', '!=', 'archived')->select(['id', 'product_id', 'color_id', 'size', 'attributes', 'status', 'stock_quantity'])->orderBy('id')])
            ->orderBy('name')->orderBy('id')
            ->paginate(24)->withQueryString();

        $reserved = ProductVariant::reservedQuantities($products->getCollection()->flatMap(fn (Product $product) => $product->variants->modelKeys()));

        return view('commerce::user.inventory.index', [
            'packStock' => $products->getCollection()->mapWithKeys(fn (Product $product): array => [$product->id => $this->inventory->packStock($product, $reserved)])->all(),
            'kindTabs' => $kindTabs,
            'kindCounts' => $kindCounts,
            'products' => $products,
            'summary' => $this->inventory->summary($workspaceId, $mode),
            'categories' => Category::query()->where('workspace_id', $workspaceId)->orderBy('name')->get(['id', 'name', 'image']),
            'filters' => ['mode' => $mode, 'status' => $status, 'q' => $search, 'category_id' => $categoryId],
            'threshold' => $threshold,
        ]);
    }

    public function product(Request $request, Product $product): JsonResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);

        return response()->json($this->productPayload($request, $product));
    }

    public function destroyColor(InventoryColorRemovalRequest $request, Product $product): JsonResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $color = $request->validated('color');
        $removed = $this->products->removeColor($product, $color);

        return response()->json([
            'message' => trans_choice(':color removed (:count variant).|:color removed (:count variants).', $removed, ['color' => $color, 'count' => $removed]),
            'summary' => $this->inventory->summary($product->workspace_id, $this->sellingMode($request)),
        ] + $this->productPayload($request, $product));
    }

    public function moveToRetail(InventoryMoveToRetailRequest $request, Product $product): JsonResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $data = $request->validated();
        $sizes = $data['sizes'];
        $copy = $this->retail->move($product, (string) ($data['color'] ?? ''), $sizes, $request->user()->id, $data['idempotency_key']);

        return response()->json([
            'message' => trans_choice(':count piece moved to :product.|:count pieces moved to :product.', array_sum(array_column($sizes, 'quantity')), ['count' => array_sum(array_column($sizes, 'quantity')), 'product' => $copy->name]),
            'retail_edit_url' => route('user.commerce.products.edit', ['product' => $copy, 'step' => 5]),
            'summary' => $this->inventory->summary($product->workspace_id, $this->sellingMode($request)),
        ] + $this->productPayload($request, $product));
    }

    /**
     * @return array<string, mixed>
     */
    protected function productPayload(Request $request, Product $product): array
    {
        $canManage = $request->user()->can('commerce.products.manage');

        return [
            'name' => $product->name,
            'selling_mode' => $product->selling_mode,
            'edit_url' => $canManage ? route('user.commerce.products.edit', ['product' => $product, 'step' => 5]) : null,
            'remove_color_url' => $canManage ? route('user.commerce.inventory.colors.destroy', $product) : null,
            'move_to_retail_url' => $canManage && $product->isWholesaleEnabled() ? route('user.commerce.inventory.colors.retail', $product) : null,
        ] + $this->inventory->matrix($product);
    }

    public function adjust(InventoryAdjustmentRequest $request, ProductVariant $variant): JsonResponse
    {
        $this->assertWorkspace($request, $variant->workspace_id);
        $data = $request->validated();
        $variant = $this->inventory->adjust($variant, $data['mode'], (int) $data['quantity'], $data['reason'], $data['note'] ?? null, $request->user()->id, $data['idempotency_key']);

        return response()->json([
            'message' => __(':sku now has :count in stock.', ['sku' => $variant->sku, 'count' => number_format((int) $variant->stock_quantity)]),
        ] + $this->inventory->variantState($variant, $this->sellingMode($request)));
    }

    public function history(Request $request, ProductVariant $variant): JsonResponse
    {
        $this->assertWorkspace($request, $variant->workspace_id);
        $canViewOrders = $request->user()->can('commerce.orders.view');

        return response()->json(['data' => array_map(fn (array $row): array => array_diff_key($row, ['order_id' => true]) + [
            'order_url' => $row['order_id'] && $canViewOrders ? route('user.commerce.orders.show', $row['order_id']) : null,
        ], $this->inventory->history($variant))]);
    }

    /**
     * The product kind the page is narrowed to, or null for all products.
     */
    protected function sellingMode(Request $request): ?string
    {
        $mode = $request->query('mode');

        return in_array($mode, ['wholesale', 'retail', 'both'], true) ? $mode : null;
    }

    protected function assertWorkspace(Request $request, int $workspaceId): void
    {
        abort_unless($this->workspaces->current($request->user())?->id === $workspaceId, 404);
    }
}
