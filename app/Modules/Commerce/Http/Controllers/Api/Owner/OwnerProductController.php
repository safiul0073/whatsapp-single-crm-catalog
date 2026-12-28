<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\Api\Owner\OwnerProductGalleryRequest;
use App\Modules\Commerce\Http\Requests\Api\Owner\OwnerProductStockRequest;
use App\Modules\Commerce\Http\Requests\BulkDeleteCommerceRequest;
use App\Modules\Commerce\Http\Requests\BulkProductKindRequest;
use App\Modules\Commerce\Http\Requests\ProductDetailsRequest;
use App\Modules\Commerce\Http\Requests\ProductOptionsRequest;
use App\Modules\Commerce\Http\Requests\PublishProductRequest;
use App\Modules\Commerce\Http\Requests\SyncProductCatalogRequest;
use App\Modules\Commerce\Http\Requests\TranslateProductRequest;
use App\Modules\Commerce\Models\Audience;
use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Models\Catalog;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\VariantPreset;
use App\Modules\Commerce\Services\CatalogSetupService;
use App\Modules\Commerce\Services\CatalogSyncService;
use App\Modules\Commerce\Services\InventoryService;
use App\Modules\Commerce\Services\OwnerProductPresenter;
use App\Modules\Commerce\Services\ProductFormService;
use App\Modules\Commerce\Services\ProductListService;
use App\Modules\Commerce\Services\ProductService;
use App\Modules\Commerce\Services\ProductTranslationService;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Services\FeatureIconCatalog;
use App\Modules\Commerce\Storefront\Services\SmartFitService;
use App\Modules\Contacts\Services\ContactService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Products of the owner web app: the list, the form and its parts. */
class OwnerProductController extends Controller
{
    public function __construct(
        protected ProductService $products,
        protected ProductListService $lists,
        protected ProductFormService $forms,
        protected CatalogSetupService $catalog,
        protected OwnerProductPresenter $presenter,
    ) {}

    public function index(Request $request, InventoryService $inventory): JsonResponse
    {
        $storeId = $this->storeId($request);
        $tabs = $this->lists->kindTabs($storeId, $request->query('mode'));
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 150);
        $like = '%'.addcslashes($search, '\\%_').'%';
        $status = in_array($request->query('status'), ['active', 'draft', 'archived'], true) ? $request->query('status') : null;
        $stock = in_array($request->query('stock'), ['low', 'out', 'in'], true) ? $request->query('stock') : null;

        $products = $this->lists->query($storeId, $tabs['mode'])
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', $like)->orWhere('sku', 'like', $like)
                ->orWhereHas('variants', fn ($variants) => $variants->where('sku', 'like', $like))))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($request->integer('category_id'), fn ($query, int $id) => $query->where('category_id', $id))
            ->when($stock, fn ($query) => $query->whereHas('variants', fn ($variants) => $inventory->whereStatus($variants->where('status', '!=', 'archived'), $stock, $inventory->threshold($storeId))))
            ->paginate(20);

        return response()->json([
            'data' => $products->getCollection()->map($this->presenter->row(...))->values(),
            'meta' => [
                'mode' => $tabs['mode'],
                'tabs' => $tabs['tabs'],
                'counts' => (object) $tabs['counts'],
                'kinds' => $this->lists->kinds($storeId),
                'catalogs' => $request->user()->can('commerce.catalog.manage') ? $this->metaCatalogs($storeId) : [],
                'page' => $products->currentPage(),
                'pages' => $products->lastPage(),
                'from' => $products->firstItem(),
                'to' => $products->lastItem(),
                'total' => $products->total(),
            ],
        ]);
    }

    /** The choices of the product form. */
    public function create(Request $request, FeatureIconCatalog $icons, ContactService $contacts): JsonResponse
    {
        $storeId = $this->storeId($request);
        $categories = $this->catalog->categories($storeId);
        $types = $this->forms->typeMap($storeId, $categories);

        return response()->json(['data' => [
            'kinds' => $this->lists->kinds($storeId),
            'referral_commission' => StoreFeatures::typeHas($storeId, 'referral'),
            'categories' => $categories->sortBy('path')->map(fn ($category): array => ['id' => $category->id, 'path' => $category->path, 'type' => $types[$category->id]])->values(),
            'brands' => Brand::query()->where('workspace_id', $storeId)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'audiences' => Audience::query()->where('workspace_id', $storeId)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'presets' => VariantPreset::query()->where('workspace_id', $storeId)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'values', 'weight', 'weight_unit']),
            'icons' => $icons->presets($storeId),
            'smart_fit' => array_intersect_key(SmartFitService::labels(), array_flip(['measured', 'group', 'fit', 'stretch'])),
            'countries' => array_map(fn (array $option): string => $option['name'], $contacts->countryOptions()),
        ]]);
    }

    public function edit(string $workspace, Product $product): JsonResponse
    {
        return response()->json(['data' => $this->presenter->detail($product)]);
    }

    public function store(ProductDetailsRequest $request): JsonResponse
    {
        $product = $this->products->createDraft($this->storeId($request), $request->validated());

        return $this->answer(__('Draft created.'), $product, 201);
    }

    public function update(ProductDetailsRequest $request, string $workspace, Product $product): JsonResponse
    {
        return $this->answer(__('Product saved.'), $this->products->updateDetails($product, $request->validated()));
    }

    public function gallery(OwnerProductGalleryRequest $request, string $workspace, Product $product): JsonResponse
    {
        return $this->answer(__('Photos and colors saved.'), $this->products->updateGallery($product, $request->validated('media'), $request->validated('colors')));
    }

    public function options(ProductOptionsRequest $request, string $workspace, Product $product): JsonResponse
    {
        $product->getConnection()->transaction(function () use ($product, $request): void {
            $this->products->updateOptions($product, $request->validated('options'), $request->validated('colors'));
            if ($request->has('size_chart')) {
                $this->products->updateSizeChart($product, $request->validated('size_chart'));
            }
            if ($request->filled('smart_fit')) {
                $this->products->updateSmartFit($product, $request->validated('smart_fit'));
            }
        });

        return $this->answer(__('Sizes saved.'), $product);
    }

    public function stock(OwnerProductStockRequest $request, string $workspace, Product $product): JsonResponse
    {
        return $this->answer(__('Stock saved.'), $this->forms->saveStock($product, $request->validated('cells'), $request->validated('hidden_colors')));
    }

    public function publish(PublishProductRequest $request, string $workspace, Product $product): JsonResponse
    {
        $status = $request->string('status')->toString();
        $this->products->publish($product, $status);

        return $this->answer(match ($status) {
            'active' => __('Product published.'),
            'archived' => __('Product archived.'),
            default => __('Product moved to drafts.'),
        }, $product);
    }

    public function duplicate(Request $request, string $workspace, Product $product): JsonResponse
    {
        $asNewColor = $request->boolean('as_new_color');
        $copy = $this->products->duplicate($product, $asNewColor);

        return response()->json([
            'message' => $asNewColor
                ? __('Copied as a draft for a new color. Add its photos, color, sizes and stock, then publish it.')
                : __('Copied as a draft. Change what is different, set its stock, then publish it.'),
            'data' => ['id' => $copy->id],
        ], 201);
    }

    public function translate(TranslateProductRequest $request, string $workspace, Product $product, ProductTranslationService $translations): JsonResponse
    {
        return response()->json(['data' => $translations->draft($product, $request->validated('locale'), $request->safe()->except('locale'))]);
    }

    public function syncCatalog(SyncProductCatalogRequest $request, string $workspace, Product $product, CatalogSyncService $sync): JsonResponse
    {
        $catalog = Catalog::query()->where('workspace_id', $product->workspace_id)->where('is_active', true)->findOrFail($request->integer('catalog_id'));
        $sync->queue($catalog, $product);

        return response()->json(['message' => __('Sending to the Meta catalog. Check the catalog page for the result.')]);
    }

    public function destroy(string $workspace, Product $product): JsonResponse
    {
        $product->delete();

        return response()->json(['message' => __('Product deleted.')]);
    }

    public function bulkDestroy(BulkDeleteCommerceRequest $request): JsonResponse
    {
        $products = $this->catalog->records(Product::class, $this->storeId($request), $request->validated('ids'));
        $products->each(fn (Product $product) => $product->delete());

        return response()->json(['message' => trans_choice(':count product deleted.|:count products deleted.', $products->count(), ['count' => $products->count()])]);
    }

    public function bulkKind(BulkProductKindRequest $request): JsonResponse
    {
        $storeId = $this->storeId($request);
        $kind = $request->validated('selling_mode');
        if (! in_array($kind, $this->lists->kinds($storeId), true)) {
            throw ValidationException::withMessages(['selling_mode' => __('This product kind is turned off for your store.')]);
        }
        $products = $this->catalog->records(Product::class, $storeId, $request->validated('ids'));
        $products->each(fn (Product $product) => $product->update(['selling_mode' => $kind]));
        RevalidateStorefront::dispatch($storeId, ['all']);

        return response()->json(['message' => trans_choice(':count product moved to :kind.|:count products moved to :kind.', $products->count(), ['count' => $products->count(), 'kind' => $kind === 'retail' ? __('Retail') : __('Wholesale')])]);
    }

    private function answer(string $message, Product $product, int $status = 200): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => $this->presenter->detail($product->refresh())], $status);
    }

    /** @return list<array{id: int, name: string}> */
    private function metaCatalogs(int $storeId): array
    {
        return Catalog::query()->with('channelAccount:id,name')->where('workspace_id', $storeId)->where('is_active', true)->where('sync_mode', 'api')->get()
            ->map(fn (Catalog $catalog): array => ['id' => $catalog->id, 'name' => $catalog->channelAccount?->name ?? __('Meta catalog')])->values()->all();
    }

    private function storeId(Request $request): int
    {
        return (int) $request->attributes->get('mobile_workspace_id');
    }
}
