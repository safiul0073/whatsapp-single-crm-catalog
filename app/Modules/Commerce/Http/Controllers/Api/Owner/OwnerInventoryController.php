<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\InventoryColorRemovalRequest;
use App\Modules\Commerce\Http\Requests\InventoryMoveToRetailRequest;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Services\InventoryService;
use App\Modules\Commerce\Services\OwnerProductPresenter;
use App\Modules\Commerce\Services\ProductListService;
use App\Modules\Commerce\Services\ProductService;
use App\Modules\Commerce\Services\RetailTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Stock of the owner web app. One size is adjusted, and its history read, by MobileProductController. */
class OwnerInventoryController extends Controller
{
    public function __construct(protected InventoryService $inventory, protected OwnerProductPresenter $presenter) {}

    public function index(Request $request, ProductListService $lists): JsonResponse
    {
        $storeId = (int) $request->attributes->get('mobile_workspace_id');
        $mode = in_array($request->query('mode'), ['wholesale', 'retail', 'both'], true) ? $request->query('mode') : null;
        $tabs = $lists->inventoryTabs($storeId);
        $summary = $this->inventory->summary($storeId, $mode);
        ['products' => $products, 'packs' => $packs] = $lists->inventory($storeId, [
            'mode' => $mode,
            'status' => in_array($request->query('status'), ['low', 'out', 'in'], true) ? $request->query('status') : 'all',
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 150),
            'category_id' => $request->integer('category_id') ?: null,
        ]);

        return response()->json([
            'data' => $products->getCollection()->map(fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'image_url' => $product->primaryMedia?->thumbnail_url,
                'selling_mode' => $product->selling_mode,
                'variants' => $product->variants->count(),
                'units' => (int) $product->variants->sum('stock_quantity'),
                'out' => $product->variants->where('stock_quantity', '<=', 0)->count(),
                'low' => $product->variants->filter(fn ($variant): bool => $variant->stock_quantity > 0 && $variant->stock_quantity <= $summary['threshold'])->count(),
                'packs' => $packs[$product->id],
                'from_wholesale' => $product->retail_source_product_id !== null,
            ])->values(),
            'meta' => [
                'summary' => $summary,
                'tabs' => $tabs['tabs'],
                'counts' => (object) $tabs['counts'],
                'page' => $products->currentPage(),
                'pages' => $products->lastPage(),
                'from' => $products->firstItem(),
                'to' => $products->lastItem(),
                'total' => $products->total(),
            ],
        ]);
    }

    public function product(string $workspace, Product $product): JsonResponse
    {
        return response()->json(['data' => $this->presenter->matrix($product)]);
    }

    public function destroyColor(InventoryColorRemovalRequest $request, string $workspace, Product $product, ProductService $products): JsonResponse
    {
        $color = $request->validated('color');
        $removed = $products->removeColor($product, $color);

        return response()->json([
            'message' => trans_choice(':color removed (:count variant).|:color removed (:count variants).', $removed, ['color' => $color, 'count' => $removed]),
            'data' => $this->presenter->matrix($product->refresh()),
        ]);
    }

    public function moveToRetail(InventoryMoveToRetailRequest $request, string $workspace, Product $product, RetailTransferService $retail): JsonResponse
    {
        $data = $request->validated();
        $copy = $retail->move($product, (string) ($data['color'] ?? ''), $data['sizes'], $request->user()->id, $data['idempotency_key']);
        $pieces = array_sum(array_column($data['sizes'], 'quantity'));

        return response()->json([
            'message' => trans_choice(':count piece moved to retail.|:count pieces moved to retail.', $pieces, ['count' => $pieces]),
            'data' => [...$this->presenter->matrix($product->refresh()), 'retail_copy_id' => $copy->id],
        ]);
    }
}
