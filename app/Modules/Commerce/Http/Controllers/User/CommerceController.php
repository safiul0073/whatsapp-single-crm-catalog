<?php

namespace App\Modules\Commerce\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\AudienceRequest;
use App\Modules\Commerce\Http\Requests\BrandRequest;
use App\Modules\Commerce\Http\Requests\BulkDeleteCommerceRequest;
use App\Modules\Commerce\Http\Requests\BulkProductKindRequest;
use App\Modules\Commerce\Http\Requests\BulkTransitionOrdersRequest;
use App\Modules\Commerce\Http\Requests\CatalogRequest;
use App\Modules\Commerce\Http\Requests\CategoryHierarchyRequest;
use App\Modules\Commerce\Http\Requests\CategoryRequest;
use App\Modules\Commerce\Http\Requests\CommerceSettingsRequest;
use App\Modules\Commerce\Http\Requests\CustomerAccountRequest;
use App\Modules\Commerce\Http\Requests\DeleteOrdersRequest;
use App\Modules\Commerce\Http\Requests\ExtendOrderHoldRequest;
use App\Modules\Commerce\Http\Requests\OrderEditDecisionRequest;
use App\Modules\Commerce\Http\Requests\ProductDetailsRequest;
use App\Modules\Commerce\Http\Requests\ProductGalleryRequest;
use App\Modules\Commerce\Http\Requests\ProductOptionsRequest;
use App\Modules\Commerce\Http\Requests\ProductRequest;
use App\Modules\Commerce\Http\Requests\ProductTypeRequest;
use App\Modules\Commerce\Http\Requests\ProductVariantsRequest;
use App\Modules\Commerce\Http\Requests\PublishProductRequest;
use App\Modules\Commerce\Http\Requests\QuoteOrderRequest;
use App\Modules\Commerce\Http\Requests\SendOrderMessageRequest;
use App\Modules\Commerce\Http\Requests\SendProductListRequest;
use App\Modules\Commerce\Http\Requests\SendProductMessageRequest;
use App\Modules\Commerce\Http\Requests\SendProductVideoRequest;
use App\Modules\Commerce\Http\Requests\SyncProductCatalogRequest;
use App\Modules\Commerce\Http\Requests\TransitionOrderRequest;
use App\Modules\Commerce\Http\Requests\TranslateProductRequest;
use App\Modules\Commerce\Http\Requests\UpdateShipmentRequest;
use App\Modules\Commerce\Http\Requests\UploadCommerceMediaRequest;
use App\Modules\Commerce\Http\Requests\VariantPresetRequest;
use App\Modules\Commerce\Models\Audience;
use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Models\Catalog;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\PaymentReceiver;
use App\Modules\Commerce\Models\PriceCountry;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductType;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\ReceiverEntry;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Models\VariantPreset;
use App\Modules\Commerce\Services\CatalogDiagnosticsService;
use App\Modules\Commerce\Services\CatalogMessageService;
use App\Modules\Commerce\Services\CatalogSyncService;
use App\Modules\Commerce\Services\InventoryService;
use App\Modules\Commerce\Services\MetaCatalogClient;
use App\Modules\Commerce\Services\OrderInventoryService;
use App\Modules\Commerce\Services\OrderMessageService;
use App\Modules\Commerce\Services\OrderWorkflowService;
use App\Modules\Commerce\Services\PosService;
use App\Modules\Commerce\Services\ProductReadinessService;
use App\Modules\Commerce\Services\ProductService;
use App\Modules\Commerce\Services\ProductTranslationService;
use App\Modules\Commerce\Services\ProductTypeService;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerAddress;
use App\Modules\Commerce\Storefront\Models\CustomerBadge;
use App\Modules\Commerce\Storefront\Models\OrderEditRequest;
use App\Modules\Commerce\Storefront\Services\CustomerBadgeService;
use App\Modules\Commerce\Storefront\Services\FeatureIconCatalog;
use App\Modules\Commerce\Storefront\Services\OpenCartService;
use App\Modules\Commerce\Storefront\Services\OrderEditRequestService;
use App\Modules\Commerce\Storefront\Services\StaffCustomerLoginService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Media\Services\MediaService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CommerceController extends Controller
{
    public function __construct(protected WorkspaceResolver $workspaces, protected ProductService $products, protected OrderWorkflowService $orders, protected CatalogDiagnosticsService $catalogDiagnostics, protected ProductTypeService $productTypes) {}

    public function index(Request $request): View
    {
        $workspace = $this->workspaces->current($request->user());
        $threshold = max(0, (int) StoreOrderSetting::forWorkspace($workspace->id)->low_stock_threshold);
        $kinds = $this->productKinds($workspace->id);
        $kindCounts = Product::query()->where('workspace_id', $workspace->id)->toBase()->selectRaw('selling_mode, COUNT(*) as aggregate')->groupBy('selling_mode')->pluck('aggregate', 'selling_mode')->map(fn ($count): int => (int) $count)->all();
        $tabs = array_merge($kinds, ($kindCounts['both'] ?? 0) > 0 ? ['both'] : []);
        $mode = in_array($request->query('mode'), $tabs, true)
            ? $request->query('mode')
            : (collect($tabs)->first(fn (string $tab): bool => ($kindCounts[$tab] ?? 0) > 0) ?? $tabs[0]);

        return view('commerce::user.index', [
            'mode' => $mode,
            'kinds' => $kinds,
            'kindTabs' => $tabs,
            'kindCounts' => $kindCounts,
            'metaCatalogs' => Catalog::query()->with('channelAccount')->where('workspace_id', $workspace->id)->where('is_active', true)->where('sync_mode', 'api')->get(),
            'products' => Product::query()
                ->with(['category', 'primaryMedia', 'workspace', 'brandRecord', 'audienceRecord', 'retailSource:id,name'])
                ->withCount('variants')
                ->withMin('variants as starting_price', 'price')
                ->withSum('variants as stock_total', 'stock_quantity')
                ->withCount([
                    'variants as out_of_stock_count' => fn ($query) => $query->where('status', '!=', 'archived')->where('stock_quantity', '<=', 0),
                    'variants as low_stock_count' => fn ($query) => $query->where('status', '!=', 'archived')->where('stock_quantity', '>', 0)->where('stock_quantity', '<=', $threshold),
                ])
                ->where('workspace_id', $workspace->id)
                ->where('selling_mode', $mode)
                ->latest()
                ->paginate(20)
                ->withQueryString(),
        ]);
    }

    public function bulkKindProducts(BulkProductKindRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $kind = $request->validated('selling_mode');
        if (! in_array($kind, $this->productKinds($workspace->id), true)) {
            throw ValidationException::withMessages(['selling_mode' => __('This product kind is turned off for your store.')]);
        }
        $products = $this->bulkRecords(Product::class, $workspace->id, $request->validated('ids'));

        foreach ($products as $product) {
            $product->update(['selling_mode' => $kind]);
        }
        RevalidateStorefront::dispatch($workspace->id, ['all']);

        return redirect()->route('user.commerce.products.index', ['mode' => $kind])->with('success', trans_choice(':count product moved to :kind.|:count products moved to :kind.', $products->count(), ['count' => $products->count(), 'kind' => $kind === 'retail' ? __('Retail') : __('Wholesale')]));
    }

    /**
     * Product kinds this store sells. Each product is exactly one of them.
     *
     * @return list<string>
     */
    protected function productKinds(int $workspaceId): array
    {
        return array_values(array_filter([
            StoreFeatures::wholesaleEnabled($workspaceId) ? 'wholesale' : null,
            StoreFeatures::retailEnabled($workspaceId) ? 'retail' : null,
        ])) ?: ['retail'];
    }

    public function create(Request $request): View
    {
        return $this->form($request);
    }

    public function store(ProductDetailsRequest $request): RedirectResponse
    {
        $product = $this->products->createDraft($this->workspaces->current($request->user())->id, $request->validated());

        return redirect()->route('user.commerce.products.edit', ['product' => $product, 'step' => 2])->with('success', __('Draft created. Configure colors and sizes next.'));
    }

    public function edit(Request $request, Product $product): View
    {
        $this->assertWorkspace($request, $product->workspace_id);

        return $this->form($request, $product);
    }

    public function syncProductCatalog(SyncProductCatalogRequest $request, Product $product, CatalogSyncService $sync): RedirectResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $catalog = Catalog::query()->where('workspace_id', $product->workspace_id)->where('is_active', true)->findOrFail($request->integer('catalog_id'));
        $sync->queue($catalog, $product);

        return back()->with('success', __('Product upload queued. Check Meta catalog sync status for confirmation.'));
    }

    public function update(ProductRequest $request, Product $product): RedirectResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $this->products->update($product, $request->validated());

        return back()->with('success', __('Product updated.'));
    }

    public function updateDetails(ProductDetailsRequest $request, Product $product): RedirectResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $nextStep = $request->integer('next_step', 2);
        $product->getConnection()->transaction(function () use ($product, $request, $nextStep): void {
            $this->products->updateDetails($product, $request->validated());
            $product->update(['wizard_step' => max($nextStep, $product->wizard_step)]);
        });

        return redirect()->route('user.commerce.products.edit', ['product' => $product, 'step' => $nextStep])->with('success', __('Changes saved.'));
    }

    public function translate(TranslateProductRequest $request, Product $product, ProductTranslationService $translations): JsonResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);

        return response()->json(['fields' => $translations->draft($product, $request->validated('locale'), $request->safe()->except('locale'))]);
    }

    public function updateOptions(ProductOptionsRequest $request, Product $product): RedirectResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $nextStep = $request->integer('next_step', 4);
        $product->getConnection()->transaction(function () use ($product, $request, $nextStep): void {
            $this->products->updateOptions($product, $request->validated('options'), $request->validated('colors'));
            if ($request->has('size_chart')) {
                $this->products->updateSizeChart($product, $request->validated('size_chart'));
            }
            $product->update(['wizard_step' => max($nextStep, $product->wizard_step)]);
        });

        return redirect()->route('user.commerce.products.edit', ['product' => $product, 'step' => $nextStep])->with('success', __('Sizes and options saved.'));
    }

    public function updateGallery(ProductGalleryRequest $request, Product $product): RedirectResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $nextStep = $request->integer('next_step', 3);
        $product->getConnection()->transaction(function () use ($product, $request, $nextStep): void {
            $this->products->updateGallery($product, $request->validated('media'), $request->validated('colors'));
            $product->update(['wizard_step' => max($nextStep, $product->wizard_step)]);
        });

        return redirect()->route('user.commerce.products.edit', ['product' => $product, 'step' => $nextStep])->with('success', __('Gallery saved.'));
    }

    public function previewVariants(Request $request, Product $product): JsonResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);

        return response()->json(['variants' => $this->products->variantPreview($product)]);
    }

    public function updateVariants(ProductVariantsRequest $request, Product $product): RedirectResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $nextStep = $request->integer('next_step', 6);
        $product->getConnection()->transaction(function () use ($product, $request, $nextStep): void {
            $this->products->updateVariants($product, $request->validated('variants'), $request->validated('tier_prices'));
            $product->update(['wizard_step' => max($nextStep, $product->wizard_step)]);
        });

        return redirect()->route('user.commerce.products.edit', ['product' => $product, 'step' => $nextStep])->with('success', __('Pricing, MOQ and inventory saved.'));
    }

    public function publish(PublishProductRequest $request, Product $product): RedirectResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $this->products->publish($product, $request->string('status')->toString());

        return redirect()->route('user.commerce.products.index')->with('success', __('Product published successfully.'));
    }

    public function uploadMedia(UploadCommerceMediaRequest $request, MediaService $media): JsonResponse
    {
        $record = $media->upload($request->file('file'));

        return response()->json(['success' => true, 'data' => ['id' => $record->id, 'name' => $record->name, 'url' => $record->url, 'thumbnail_url' => $record->thumbnail_url, 'type' => $record->type, 'mime_type' => $record->mime_type, 'human_size' => $record->human_size]], 201);
    }

    public function show(Product $product): RedirectResponse
    {
        return redirect()->route('user.commerce.products.edit', $product);
    }

    public function duplicate(Request $request, Product $product): RedirectResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $asNewColor = $request->boolean('as_new_color');
        $copy = $this->products->duplicate($product, $asNewColor);

        return redirect()->route('user.commerce.products.edit', ['product' => $copy, 'step' => 1])->with('success', $asNewColor
            ? __('Copied as a draft for a new color. Add its photos, color, sizes, stock, weight and SKU, then publish it.')
            : __('Product duplicated as a draft. Update what is different, set its stock, then publish it.'));
    }

    public function destroy(Request $request, Product $product): RedirectResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $product->delete();

        return back()->with('success', __('Product deleted.'));
    }

    public function bulkDestroyProducts(BulkDeleteCommerceRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $products = $this->bulkRecords(Product::class, $workspace->id, $request->validated('ids'));

        foreach ($products as $product) {
            $product->delete();
        }

        return back()->with('success', trans_choice(':count product deleted.|:count products deleted.', $products->count(), ['count' => $products->count()]));
    }

    public function storeCategory(CategoryRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        Category::query()->create([
            'workspace_id' => $workspace->id,
            'parent_id' => $request->integer('parent_id') ?: null,
            'product_type_id' => $request->integer('product_type_id') ?: null,
            'name' => $request->string('name'),
            'slug' => Str::slug($request->string('name')),
            'image' => $request->input('image'),
            'is_active' => $request->boolean('is_active', true),
        ]);

        return back()->with('success', __('Category created.'));
    }

    public function categories(Request $request): View
    {
        $workspace = $this->workspaces->current($request->user());

        $categories = Category::query()
            ->withCount(['products', 'children'])
            ->where('workspace_id', $workspace->id)
            ->get();

        foreach ($categories as $category) {
            $path = [$category->name];
            $parent = $categories->firstWhere('id', $category->parent_id);
            while ($parent) {
                array_unshift($path, $parent->name);
                $parent = $categories->firstWhere('id', $parent->parent_id);
            }
            $category->path = implode(' > ', $path);
        }

        return view('commerce::user.categories', [
            'productTypes' => $this->productTypes->ensureDefaults($workspace->id),
            'categories' => $categories->sortBy('name'),
        ]);
    }

    public function updateCategory(CategoryRequest $request, Category $category): RedirectResponse
    {
        $this->assertWorkspace($request, $category->workspace_id);
        $parentId = $request->integer('parent_id') ?: null;
        $parents = Category::query()->where('workspace_id', $category->workspace_id)->pluck('parent_id', 'id')->map(fn ($parentId): ?int => $parentId === null ? null : (int) $parentId)->all();
        $parents[$category->id] = $parentId;
        if ($this->categoryHasCycle($parents, $category->id)) {
            throw ValidationException::withMessages(['parent_id' => __('A category cannot be placed inside its own sub-category.')]);
        }
        $data = [
            'parent_id' => $parentId,
            'product_type_id' => $request->integer('product_type_id') ?: null,
            'name' => $request->string('name')->toString(),
            'slug' => Str::slug($request->string('name')->toString()),
            'is_active' => $request->boolean('is_active'),
        ];
        if ($request->has('image')) {
            $data['image'] = $request->input('image');
        }
        $category->update($data);

        return back()->with('success', __('Category updated.'));
    }

    public function updateCategoryHierarchy(CategoryHierarchyRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $parents = Category::query()->where('workspace_id', $workspace->id)->pluck('parent_id', 'id')->map(fn ($parentId): ?int => $parentId === null ? null : (int) $parentId)->all();

        $changes = [];
        foreach ($request->validated('moves') as $move) {
            $id = (int) $move['id'];
            $parentId = isset($move['parent_id']) ? (int) $move['parent_id'] : null;
            $parents[$id] = $parentId;
            $changes[$id] = $parentId;
        }

        foreach (array_keys($changes) as $id) {
            if ($this->categoryHasCycle($parents, $id)) {
                throw ValidationException::withMessages(['moves' => __('A category cannot be placed inside its own sub-category.')]);
            }
        }

        DB::transaction(function () use ($changes, $workspace): void {
            foreach ($changes as $id => $parentId) {
                Category::query()->where('workspace_id', $workspace->id)->whereKey($id)->update(['parent_id' => $parentId]);
            }
        });
        RevalidateStorefront::dispatch($workspace->id, ['all'])->afterCommit();

        return back()->with('success', __('Category structure updated.'));
    }

    /**
     * @param  array<int, int|null>  $parents
     */
    private function categoryHasCycle(array $parents, int $id): bool
    {
        $seen = [];
        $current = $parents[$id] ?? null;
        while ($current !== null) {
            if ($current === $id || isset($seen[$current])) {
                return true;
            }
            $seen[$current] = true;
            $current = $parents[$current] ?? null;
        }

        return false;
    }

    public function destroyCategory(Request $request, Category $category): RedirectResponse
    {
        $this->assertWorkspace($request, $category->workspace_id);
        if ($category->products()->exists()) {
            throw ValidationException::withMessages(['category' => __('Move its products before deleting this category.')]);
        }
        $category->delete();

        return back()->with('success', __('Category deleted.'));
    }

    public function bulkDestroyCategories(BulkDeleteCommerceRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $categories = $this->bulkRecords(Category::class, $workspace->id, $request->validated('ids'))->loadCount('products');

        if ($categories->contains(fn (Category $category): bool => $category->products_count > 0)) {
            throw ValidationException::withMessages(['ids' => __('Move products before deleting the selected categories.')]);
        }

        Category::query()->whereKey($categories->modelKeys())->delete();
        RevalidateStorefront::dispatch($workspace->id, ['all']);

        return back()->with('success', trans_choice(':count category deleted.|:count categories deleted.', $categories->count(), ['count' => $categories->count()]));
    }

    public function productTypes(Request $request): View
    {
        $workspace = $this->workspaces->current($request->user());

        return view('commerce::user.product-types', [
            'types' => $this->productTypes->ensureDefaults($workspace->id)->loadCount('categories'),
            'layouts' => ProductType::LAYOUTS,
            'axes' => ProductType::VARIANT_AXES,
        ]);
    }

    public function storeProductType(ProductTypeRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        ProductType::query()->create([
            ...$request->typeData(),
            'workspace_id' => $workspace->id,
            'slug' => $this->taxonomySlug(ProductType::class, $workspace->id, $request->string('name')->toString()),
        ]);

        return back()->with('success', __('Product type created.'));
    }

    public function updateProductType(ProductTypeRequest $request, ProductType $productType): RedirectResponse
    {
        $this->assertWorkspace($request, $productType->workspace_id);
        $productType->update($request->typeData());

        return back()->with('success', __('Product type updated.'));
    }

    public function destroyProductType(Request $request, ProductType $productType): RedirectResponse
    {
        $this->assertWorkspace($request, $productType->workspace_id);
        if ($productType->categories()->exists()) {
            throw ValidationException::withMessages(['product_type' => __('Move its categories to another type before deleting this one.')]);
        }
        $productType->delete();

        return back()->with('success', __('Product type deleted.'));
    }

    public function brands(Request $request): View
    {
        $workspace = $this->workspaces->current($request->user());

        return view('commerce::user.taxonomies', [
            'records' => Brand::query()->withCount('products')->where('workspace_id', $workspace->id)->orderBy('name')->get(),
            'title' => __('Brands'),
            'singular' => __('brand'),
            'description' => __('Create the apparel brands buyers can select on products.'),
            'icon' => 'ph-seal-check',
            'storeRoute' => route('user.commerce.brands.store'),
            'updateRouteName' => 'user.commerce.brands.update',
            'destroyRouteName' => 'user.commerce.brands.destroy',
            'bulkDestroyRoute' => route('user.commerce.brands.bulk-destroy'),
            'routeParameter' => 'brand',
            'maxLength' => 120,
        ]);
    }

    public function storeBrand(BrandRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $name = $request->string('name')->toString();
        Brand::query()->create(['workspace_id' => $workspace->id, 'name' => $name, 'slug' => $this->taxonomySlug(Brand::class, $workspace->id, $name), 'is_active' => $request->boolean('is_active', true)]);

        return back()->with('success', __('Brand created.'));
    }

    public function updateBrand(BrandRequest $request, Brand $brand): RedirectResponse
    {
        $this->assertWorkspace($request, $brand->workspace_id);
        $name = $request->string('name')->toString();
        $brand->update(['name' => $name, 'slug' => $this->taxonomySlug(Brand::class, $brand->workspace_id, $name, $brand->id), 'is_active' => $request->boolean('is_active')]);
        Product::query()->where('workspace_id', $brand->workspace_id)->where('brand_id', $brand->id)->update(['brand' => $name]);

        return back()->with('success', __('Brand updated.'));
    }

    public function destroyBrand(Request $request, Brand $brand): RedirectResponse
    {
        $this->assertWorkspace($request, $brand->workspace_id);
        if ($brand->products()->exists()) {
            throw ValidationException::withMessages(['brand' => __('Move its products before deleting this brand.')]);
        }
        $brand->delete();

        return back()->with('success', __('Brand deleted.'));
    }

    public function bulkDestroyBrands(BulkDeleteCommerceRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $brands = $this->bulkRecords(Brand::class, $workspace->id, $request->validated('ids'))->loadCount('products');

        if ($brands->contains(fn (Brand $brand): bool => $brand->products_count > 0)) {
            throw ValidationException::withMessages(['ids' => __('Move products before deleting the selected brands.')]);
        }

        Brand::query()->whereKey($brands->modelKeys())->delete();

        return back()->with('success', trans_choice(':count brand deleted.|:count brands deleted.', $brands->count(), ['count' => $brands->count()]));
    }

    public function audiences(Request $request): View
    {
        $workspace = $this->workspaces->current($request->user());

        return view('commerce::user.taxonomies', [
            'records' => Audience::query()->withCount('products')->where('workspace_id', $workspace->id)->orderBy('name')->get(),
            'title' => __('Audiences'),
            'singular' => __('audience'),
            'description' => __('Create buyer groups such as Women, Men, Kids, Baby, or Unisex.'),
            'icon' => 'ph-users-three',
            'storeRoute' => route('user.commerce.audiences.store'),
            'updateRouteName' => 'user.commerce.audiences.update',
            'destroyRouteName' => 'user.commerce.audiences.destroy',
            'bulkDestroyRoute' => route('user.commerce.audiences.bulk-destroy'),
            'routeParameter' => 'audience',
            'maxLength' => 80,
        ]);
    }

    public function storeAudience(AudienceRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $name = $request->string('name')->toString();
        Audience::query()->create(['workspace_id' => $workspace->id, 'name' => $name, 'slug' => $this->taxonomySlug(Audience::class, $workspace->id, $name), 'is_active' => $request->boolean('is_active', true)]);

        return back()->with('success', __('Audience created.'));
    }

    public function updateAudience(AudienceRequest $request, Audience $audience): RedirectResponse
    {
        $this->assertWorkspace($request, $audience->workspace_id);
        $name = $request->string('name')->toString();
        $audience->update(['name' => $name, 'slug' => $this->taxonomySlug(Audience::class, $audience->workspace_id, $name, $audience->id), 'is_active' => $request->boolean('is_active')]);
        Product::query()->where('workspace_id', $audience->workspace_id)->where('audience_id', $audience->id)->update(['audience' => $name]);

        return back()->with('success', __('Audience updated.'));
    }

    public function destroyAudience(Request $request, Audience $audience): RedirectResponse
    {
        $this->assertWorkspace($request, $audience->workspace_id);
        if ($audience->products()->exists()) {
            throw ValidationException::withMessages(['audience' => __('Move its products before deleting this audience.')]);
        }
        $audience->delete();

        return back()->with('success', __('Audience deleted.'));
    }

    public function bulkDestroyAudiences(BulkDeleteCommerceRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $audiences = $this->bulkRecords(Audience::class, $workspace->id, $request->validated('ids'))->loadCount('products');

        if ($audiences->contains(fn (Audience $audience): bool => $audience->products_count > 0)) {
            throw ValidationException::withMessages(['ids' => __('Move products before deleting the selected audiences.')]);
        }

        Audience::query()->whereKey($audiences->modelKeys())->delete();

        return back()->with('success', trans_choice(':count audience deleted.|:count audiences deleted.', $audiences->count(), ['count' => $audiences->count()]));
    }

    public function variants(Request $request): View
    {
        $workspace = $this->workspaces->current($request->user());

        return view('commerce::user.variants', [
            'presets' => VariantPreset::query()
                ->where('workspace_id', $workspace->id)
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function storeVariantPreset(VariantPresetRequest $request): RedirectResponse|JsonResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $preset = VariantPreset::query()->create([
            'workspace_id' => $workspace->id,
            'name' => $request->string('name')->toString(),
            'sku_suffix' => $request->string('sku_suffix')->toString() ?: null,
            'price_delta' => (float) $request->input('price_delta', 0.00),
            'weight' => $request->filled('weight') ? (float) $request->input('weight') : null,
            'weight_unit' => $request->string('weight_unit', 'kg')->toString(),
            'type' => $request->string('type', 'size')->toString(),
            'values' => $request->input('values', []),
            'is_active' => $request->boolean('is_active', true),
        ]);

        if ($request->wantsJson()) {
            return response()->json(['ok' => true, 'preset' => $preset, 'message' => __('Variant option created.')]);
        }

        return back()->with('success', __('Variant option created.'));
    }

    public function updateVariantPreset(VariantPresetRequest $request, VariantPreset $preset): RedirectResponse|JsonResponse
    {
        $this->assertWorkspace($request, $preset->workspace_id);
        $preset->update([
            'name' => $request->string('name')->toString(),
            'sku_suffix' => $request->string('sku_suffix')->toString() ?: null,
            'price_delta' => (float) $request->input('price_delta', 0.00),
            'weight' => $request->filled('weight') ? (float) $request->input('weight') : null,
            'weight_unit' => $request->string('weight_unit', 'kg')->toString(),
            'type' => $request->string('type', 'size')->toString(),
            'values' => $request->input('values', []),
            'is_active' => $request->boolean('is_active'),
        ]);

        if ($request->wantsJson()) {
            return response()->json(['ok' => true, 'preset' => $preset, 'message' => __('Variant option updated.')]);
        }

        return back()->with('success', __('Variant option updated.'));
    }

    public function destroyVariantPreset(Request $request, VariantPreset $preset): RedirectResponse|JsonResponse
    {
        $this->assertWorkspace($request, $preset->workspace_id);
        $preset->delete();

        if ($request->wantsJson()) {
            return response()->json(['ok' => true, 'message' => __('Variant option deleted.')]);
        }

        return back()->with('success', __('Variant option deleted.'));
    }

    public function bulkDestroyVariantPresets(BulkDeleteCommerceRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $presets = $this->bulkRecords(VariantPreset::class, $workspace->id, $request->validated('ids'));
        VariantPreset::query()->whereKey($presets->modelKeys())->delete();

        return back()->with('success', trans_choice(':count variant option deleted.|:count variant options deleted.', $presets->count(), ['count' => $presets->count()]));
    }

    public function catalog(Request $request): View
    {
        $workspace = $this->workspaces->current($request->user());
        $catalogs = Catalog::query()->with(['channelAccount', 'itemSyncs', 'syncRuns' => fn ($query) => $query->latest()->limit(5)])->where('workspace_id', $workspace->id)->get();
        $diagnostics = $catalogs->mapWithKeys(fn (Catalog $catalog): array => [$catalog->id => $this->catalogDiagnostics->diagnose($catalog, true)])->all();

        return view('commerce::user.catalog', ['currency' => StoreOrderSetting::catalogCurrency($workspace->id), 'catalogs' => $catalogs, 'diagnostics' => $diagnostics, 'salesChannels' => $catalogs->mapWithKeys(fn (Catalog $catalog): array => [$catalog->id => $this->catalogDiagnostics->salesChannelStatus($catalog)])->all(), 'channels' => ChannelAccount::query()->where('workspace_id', $workspace->id)->where('provider', 'whatsapp')->get()]);
    }

    public function storeCatalog(CatalogRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $channel = ChannelAccount::query()->where('workspace_id', $workspace->id)->where('provider', 'whatsapp')->findOrFail($request->integer('channel_account_id'));
        $currency = StoreOrderSetting::forWorkspace($workspace->id)->currency;
        Catalog::query()->updateOrCreate(['workspace_id' => $workspace->id, 'channel_account_id' => $channel->id], ['meta_catalog_id' => $request->string('meta_catalog_id')->toString(), 'sync_mode' => $request->string('sync_mode')->toString(), 'currency' => $currency, 'readiness_state' => 'checking', 'feed_token' => Catalog::query()->where('channel_account_id', $channel->id)->value('feed_token') ?: Str::random(64), 'is_active' => $request->boolean('is_active', true)]);
        $workspace->update(['settings' => array_replace_recursive($workspace->settings ?? [], ['commerce' => ['shop_enabled' => $request->boolean('shop_enabled', true), 'currency' => $currency, 'storefront_title' => $request->string('storefront_title', $workspace->name)->toString(), 'storefront_description' => $request->string('storefront_description', 'Browse products and order directly on WhatsApp.')->toString(), 'default_channel_account_id' => $channel->id]])]);

        return back()->with('success', __('Catalog connection saved.'));
    }

    public function rotateFeedToken(Request $request, Catalog $catalog): RedirectResponse
    {
        $this->assertWorkspace($request, $catalog->workspace_id);
        $catalog->update(['feed_token' => Str::random(64)]);

        return back()->with('success', __('Feed token rotated. Update the scheduled source in Meta Commerce Manager.'));
    }

    public function syncCatalog(Request $request, Catalog $catalog, CatalogSyncService $sync): RedirectResponse
    {
        $this->assertWorkspace($request, $catalog->workspace_id);
        $sync->queue($catalog);

        return back()->with('success', __('Catalog synchronization queued.'));
    }

    public function verifyCatalogAccess(Request $request, Catalog $catalog): RedirectResponse
    {
        $this->assertWorkspace($request, $catalog->workspace_id);
        $access = $this->catalogDiagnostics->probeCatalogAccess($catalog, true);

        if ($access === null) {
            return back()->with('warning', __('Configure the Meta catalog ID and connect the channel before verifying access.'));
        }

        return back()->with($access['passed'] ? 'success' : 'error', $access['message']);
    }

    public function verifySalesChannels(Request $request, Catalog $catalog): RedirectResponse
    {
        $this->assertWorkspace($request, $catalog->workspace_id);
        $results = $this->catalogDiagnostics->probeSalesChannels($catalog);

        if ($results === []) {
            return back()->with('warning', __('Connect a Messenger or Instagram channel before checking Facebook and Instagram Shop.'));
        }

        $failed = collect($results)->where('passed', false)->count();

        return back()->with($failed === 0 ? 'success' : 'warning', $failed === 0
            ? __('Facebook and Instagram Shop use this catalog.')
            : trans_choice(':count channel is not connected to this catalog.|:count channels are not connected to this catalog.', $failed, ['count' => $failed]));
    }

    public function updateCommerceSettings(CommerceSettingsRequest $request, Catalog $catalog, MetaCatalogClient $meta): RedirectResponse
    {
        $this->assertWorkspace($request, $catalog->workspace_id);
        $validated = $request->validated();
        $catalog->loadMissing('channelAccount');
        $response = $meta->updateCommerceSettings((string) $catalog->channelAccount->provider_phone_id, (string) $catalog->channelAccount->credential('access_token'), (bool) $validated['cart_enabled'], (bool) $validated['catalog_visible']);
        if (! $response->successful()) {
            throw ValidationException::withMessages(['catalog' => $response->json('error.message') ?: 'Meta rejected the WhatsApp commerce settings.']);
        }
        $catalog->update(['cart_enabled' => $validated['cart_enabled'], 'catalog_visible' => $validated['catalog_visible'], 'readiness_state' => 'ready']);

        return back()->with('success', __('WhatsApp catalog and cart settings updated.'));
    }

    public function orders(Request $request, OrderMessageService $orderMessages): View
    {
        $workspace = $this->workspaces->current($request->user());

        $query = Order::query()->with(['contact.identities', 'payments', 'receiverEntry.receiver:id,name', 'events:id,order_id,key,note'])->withExists(['editRequests as has_pending_edit_request' => fn ($q) => $q->where('status', 'pending')])->where('workspace_id', $workspace->id);

        if ($request->filled('search')) {
            $search = trim($request->string('search')->toString());
            $query->where(function ($q) use ($search) {
                $q->where('number', 'like', "%{$search}%")
                    ->orWhere('tracking_code', 'like', "%{$search}%")
                    ->orWhere('tracking_number', 'like', "%{$search}%")
                    ->orWhere('customer_snapshot->name', 'like', "%{$search}%")
                    ->orWhere('customer_snapshot->phone', 'like', "%{$search}%")
                    ->orWhere('customer_snapshot->email', 'like', "%{$search}%")
                    ->orWhereHas('contact', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status')) {
            $status = $request->string('status')->toString();
            if ($status === 'awaiting_payment') {
                $query->whereIn('status', ['awaiting_payment', 'quoted', 'needs_details']);
            } elseif ($status === 'processing') {
                $query->whereIn('status', ['processing', 'packed']);
            } elseif ($status === 'completed') {
                $query->whereIn('status', ['completed', 'delivered']);
            } else {
                $query->where('status', $status);
            }
        }

        if ($request->filled('source')) {
            $query->where('source', $request->string('source')->toString());
        }

        if ($request->filled('payment_state')) {
            $query->where('payment_state', $request->string('payment_state')->toString());
        }

        if ($request->filled('contact_id')) {
            $query->where('contact_id', $request->integer('contact_id'));
        }

        if ($request->filled('from')) {
            $query->where('created_at', '>=', $request->date('from', null, display_timezone())->startOfDay()->utc());
        }

        if ($request->filled('to')) {
            $query->where('created_at', '<=', $request->date('to', null, display_timezone())->endOfDay()->utc());
        }

        $statusCounts = Order::query()
            ->where('workspace_id', $workspace->id)
            ->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        $totalCount = Order::query()->where('workspace_id', $workspace->id)->count();

        $orders = $query->latest()->paginate(25)->withQueryString();
        $canMessageCustomers = $request->user()?->can('commerce.orders.update') ?? false;
        $activeChannels = $canMessageCustomers ? $orderMessages->activeChannelAccounts($workspace->id) : collect();
        $orderMessagePayloads = $canMessageCustomers
            ? $orders->getCollection()
                ->mapWithKeys(fn (Order $order): array => [
                    (string) $order->id => $orderMessages->orderModalPayload($order, $activeChannels),
                ])
                ->all()
            : [];

        return view('commerce::user.orders', [
            'orders' => $orders,
            'sources' => Order::query()->where('workspace_id', $workspace->id)->whereNotNull('source')->distinct()->pluck('source'),
            'statusCounts' => $statusCounts,
            'totalCount' => $totalCount,
            'canDeleteOrders' => $workspace->isOwner($request->user()),
            'canMessageCustomers' => $canMessageCustomers,
            'orderMessagePayloads' => $orderMessagePayloads,
            'packingSlipRecipients' => StoreOrderSetting::forWorkspace($workspace->id)->packing_slip_recipients ?? [],
        ]);
    }

    public function destroyOrder(Request $request, Order $order): RedirectResponse
    {
        abort_unless($this->workspaces->current($request->user())?->isOwner($request->user()), 403);
        $this->assertWorkspace($request, $order->workspace_id);

        $this->orders->delete($order);

        return redirect()->route('user.commerce.orders.index')->with('success', __('Order :number deleted.', ['number' => $order->number]));
    }

    public function bulkDestroyOrders(DeleteOrdersRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $orders = $this->bulkRecords(Order::class, $workspace->id, $request->validated('ids'));

        foreach ($orders as $order) {
            $this->orders->delete($order);
        }

        return back()->with('success', trans_choice(':count order deleted.|:count orders deleted.', $orders->count(), ['count' => $orders->count()]));
    }

    public function bulkTransitionOrders(BulkTransitionOrdersRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $orders = $this->bulkRecords(Order::class, $workspace->id, $request->validated('ids'));
        $status = $request->validated('status');
        $skipped = [];

        foreach ($orders as $order) {
            try {
                $this->orders->transition($order, $status);
            } catch (ValidationException) {
                $skipped[] = $order->number;
            }
        }

        $updated = $orders->count() - count($skipped);
        $response = back()->with('success', trans_choice(':count order updated.|:count orders updated.', $updated, ['count' => $updated]));

        if ($skipped !== []) {
            $response->with('warning', __(':count orders could not move to this status and were skipped: :numbers', ['count' => count($skipped), 'numbers' => implode(', ', $skipped)]));
        }

        return $response;
    }

    public function order(Request $request, Order $order, OrderMessageService $orderMessages): View
    {
        $this->assertWorkspace($request, $order->workspace_id);

        $order->load(['items.variant.color.swatchMedia', 'items.variant.product.primaryMedia', 'items.variant.product.gallery', 'groups', 'boxes.contents.item.variant.color.swatchMedia', 'boxes.contents.item.variant.product.primaryMedia', 'boxes.contents.item.variant.product.gallery', 'contact.identities', 'conversation', 'events', 'shipment', 'payments.staff']);
        $pos = app(PosService::class);

        $storeCustomer = $order->contact_id
            ? Customer::query()->where('workspace_id', $order->workspace_id)->where('contact_id', $order->contact_id)->first()
            : null;
        $customerAddresses = $storeCustomer
            ? CustomerAddress::query()->where('customer_id', $storeCustomer->id)->orderByDesc('is_default')->get()
            : collect();
        $canMessageCustomers = $request->user()?->can('commerce.orders.update') ?? false;
        $canManageReceivers = $request->user()?->can('commerce.orders.payments.manage') ?? false;
        $receiverEntries = ReceiverEntry::query()->where('order_id', $order->id)->with('receiver')->latest()->get();

        return view('commerce::user.order', [
            'order' => $order,
            'paymentMethods' => $order->source === 'pos' ? $pos->paymentMethods($order->workspace_id) : [],
            'customerBalances' => $order->source === 'pos' && $order->contact ? $pos->customerBalances($order->contact) : [],
            'storeCustomer' => $storeCustomer,
            'customerAddresses' => $customerAddresses,
            'canDeleteOrders' => $this->workspaces->current($request->user())?->isOwner($request->user()) ?? false,
            'canMessageCustomers' => $canMessageCustomers,
            'orderMessagePayload' => $canMessageCustomers ? $orderMessages->orderModalPayload($order) : null,
            'packingSlipRecipients' => StoreOrderSetting::forWorkspace($order->workspace_id)->packing_slip_recipients ?? [],
            'editRequest' => app(OrderEditRequestService::class)->latest($order),
            'receiverEntries' => $receiverEntries,
            'canManageReceivers' => $canManageReceivers,
            'paymentReceivers' => $canManageReceivers && $receiverEntries->isNotEmpty()
                ? PaymentReceiver::query()->where('workspace_id', $order->workspace_id)->orderBy('name')->get(['id', 'name'])
                : collect(),
        ]);
    }

    public function customers(Request $request): View|JsonResponse
    {
        $workspace = $this->workspaces->current($request->user());

        $query = Customer::query()
            ->with(['contact', 'addresses', 'currentBadgeAward.badge'])
            ->withCount('orders')
            ->where('workspace_id', $workspace->id);

        if ($request->filled('badge')) {
            $query->whereHas('currentBadgeAward', fn ($q) => $q->where('badge_id', $request->integer('badge')));
        }

        if ($request->filled('search')) {
            $search = addcslashes(trim($request->string('search')->toString()), '\\%_');
            $query->where(function ($q) use ($search) {
                $q->where('verified_phone', 'like', "%{$search}%")
                    ->orWhereHas('contact', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('city', 'like', "%{$search}%")
                            ->orWhere('country', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('from')) {
            $query->where('registered_at', '>=', $request->date('from', null, display_timezone())->startOfDay()->utc());
        }

        if ($request->filled('to')) {
            $query->where('registered_at', '<=', $request->date('to', null, display_timezone())->endOfDay()->utc());
        }

        $soldStatuses = ['paid', 'processing', 'packed', 'shipped', 'completed'];
        $soldOrders = fn ($q) => $q->whereIn('status', $soldStatuses);

        match ($request->string('sales')->toString()) {
            'sold' => $query->whereHas('orders', $soldOrders),
            'unsold' => $query->whereDoesntHave('orders', $soldOrders),
            default => null,
        };

        $customers = $query->latest('registered_at')->latest('id')->paginate(25)->withQueryString();

        $contactIds = $customers->pluck('contact_id')->filter()->unique()->values();
        $spending = Order::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('contact_id', $contactIds)
            ->whereIn('status', $soldStatuses)
            ->selectRaw('contact_id, currency, sum(total) as total_spent')
            ->groupBy('contact_id', 'currency')
            ->get()
            ->groupBy('contact_id');
        $cartPieces = app(OpenCartService::class)->pieces($workspace->id, $customers->pluck('id'));

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'html' => view('commerce::user.partials.customers.rows', ['customers' => $customers, 'spending' => $spending, 'cartPieces' => $cartPieces])->render(),
                'pagination' => $customers->hasPages() ? $customers->links()->toHtml() : '',
                'total' => $customers->total(),
                'first' => $customers->firstItem(),
                'last' => $customers->lastItem(),
            ]);
        }

        return view('commerce::user.customers', [
            'customers' => $customers,
            'spending' => $spending,
            'cartPieces' => $cartPieces,
            'badges' => CustomerBadge::query()->where('workspace_id', $workspace->id)->orderBy('rank')->get(['id', 'name']),
        ]);
    }

    public function storeCustomerAccount(CustomerAccountRequest $request): RedirectResponse
    {
        $workspace = $this->workspaces->current($request->user());
        $data = $request->validated();

        $customer = DB::transaction(function () use ($workspace, $data): Customer {
            $contact = Contact::query()->where('workspace_id', $workspace->id)->where('phone', $data['phone'])->first();
            if ($contact) {
                $contact->update(array_filter([
                    'name' => $data['name'],
                    'email' => $data['email'] ?? null,
                ]));
            } else {
                $contact = Contact::query()->create([
                    'workspace_id' => $workspace->id,
                    'phone' => $data['phone'],
                    'name' => $data['name'],
                    'email' => $data['email'] ?? null,
                    'country' => $data['address']['country'] ?? null,
                    'city' => $data['address']['city'] ?? null,
                ]);
            }

            $customer = Customer::query()->create(array_filter([
                'workspace_id' => $workspace->id,
                'contact_id' => $contact->id,
                'source' => 'admin',
                'registered_at' => now(),
                'password' => $data['password'] ?? null,
            ], fn ($value): bool => $value !== null));

            $this->saveDefaultCustomerAddress($customer, $data);

            return $customer;
        });

        return redirect()->route('user.commerce.customers.index')->with('success', __('Customer :name added.', ['name' => $customer->contact?->name]));
    }

    public function updateCustomerAccount(CustomerAccountRequest $request, Customer $customer): RedirectResponse
    {
        $this->assertWorkspace($request, $customer->workspace_id);
        $data = $request->validated();

        DB::transaction(function () use ($customer, $data): void {
            $contact = $customer->contact;
            $phoneChanged = $contact?->phone !== $data['phone'];

            $contact?->update([
                'name' => $data['name'],
                'phone' => $data['phone'],
                'email' => $data['email'] ?? null,
            ]);

            if ($phoneChanged && $customer->verified_phone !== $data['phone']) {
                $customer->verified_phone = null;
                $customer->verified_at = null;
            }
            if (filled($data['password'] ?? null)) {
                $customer->password = $data['password'];
            }
            $customer->save();

            $this->saveDefaultCustomerAddress($customer, $data);
        });

        return back()->with('success', __('Customer :name updated.', ['name' => $data['name']]));
    }

    public function loginAsCustomer(Request $request, Customer $customer, StaffCustomerLoginService $login): RedirectResponse
    {
        $this->assertWorkspace($request, $customer->workspace_id);
        abort_if(! $customer->contact || $customer->contact->blocked_at, 422, __('This customer account is not available.'));

        return redirect()->away($login->link($customer, $request->user()));
    }

    public function destroyCustomerAccount(Request $request, Customer $customer): RedirectResponse
    {
        $this->assertWorkspace($request, $customer->workspace_id);
        $name = $customer->contact?->name;

        DB::transaction(function () use ($customer): void {
            $customer->tokens()->delete();
            $customer->addresses()->delete();
            $customer->delete();
        });

        return redirect()->route('user.commerce.customers.index')->with('success', __('Customer :name deleted. Their contact and orders were kept.', ['name' => $name]));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveDefaultCustomerAddress(Customer $customer, array $data): void
    {
        $address = collect($data['address'] ?? [])->only(['line1', 'line2', 'city', 'state', 'postal_code', 'country'])->filter(fn ($value): bool => filled($value));
        if (blank($address->get('line1'))) {
            return;
        }

        $record = $customer->addresses()->where('is_default', true)->first() ?? $customer->addresses()->oldest('id')->first();
        $payload = ['name' => $data['name'], 'phone' => $data['phone'], ...$address->all()];

        if ($record) {
            $record->update(['address' => [...($record->address ?? []), ...$payload], 'is_default' => true]);

            return;
        }

        $customer->addresses()->create([
            'workspace_id' => $customer->workspace_id,
            'label' => 'Home',
            'address' => $payload,
            'is_default' => true,
        ]);
    }

    public function customer(Request $request, Customer $customer): View|JsonResponse
    {
        $this->assertWorkspace($request, $customer->workspace_id);

        $customer->load(['contact', 'addresses', 'currentBadgeAward.badge']);
        $orders = Order::query()
            ->where('workspace_id', $customer->workspace_id)
            ->where('contact_id', $customer->contact_id)
            ->latest()
            ->limit(20)
            ->get();

        if ($request->wantsJson()) {
            return response()->json([
                'customer' => $customer,
                'orders' => $orders,
            ]);
        }

        return view('commerce::user.customer-detail', [
            'customer' => $customer,
            'orders' => $orders,
            'badgeProgress' => app(CustomerBadgeService::class)->progress($customer),
            'openCarts' => app(OpenCartService::class)->forCustomer($customer),
        ]);
    }

    public function updateCustomer(Request $request, Order $order): RedirectResponse
    {
        $this->assertWorkspace($request, $order->workspace_id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:255'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:30'],
            'country' => ['nullable', 'string', 'max:100'],
        ]);

        $addressData = array_filter([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'line1' => $data['address_line1'] ?? null,
            'line2' => $data['address_line2'] ?? null,
            'city' => $data['city'] ?? null,
            'state' => $data['state'] ?? null,
            'postal_code' => $data['postal_code'] ?? null,
            'country' => $data['country'] ?? null,
        ]);

        $contact = $order->contact;
        if ($contact) {
            $customFields = $contact->custom_fields ?? [];
            if (! empty($addressData)) {
                $customFields['address'] = $addressData;
            }
            $contactUpdate = [
                'name' => $data['name'],
                'custom_fields' => $customFields,
            ];
            if (! empty($data['phone'])) {
                $contactUpdate['phone'] = $data['phone'];
            }
            if (! empty($data['email'])) {
                $contactUpdate['email'] = $data['email'];
            }
            if (! empty($addressData['city'])) {
                $contactUpdate['city'] = $addressData['city'];
            }
            if (! empty($addressData['country'])) {
                $contactUpdate['country'] = $addressData['country'];
            }
            $contact->update($contactUpdate);

            $customer = Customer::query()->where('workspace_id', $order->workspace_id)->where('contact_id', $contact->id)->first();
            if ($customer && ! empty($addressData)) {
                $defaultAddress = CustomerAddress::query()->where('customer_id', $customer->id)->orderByDesc('is_default')->first();
                if ($defaultAddress) {
                    $defaultAddress->update(['address' => array_merge($defaultAddress->address ?? [], $addressData)]);
                } else {
                    CustomerAddress::query()->create([
                        'workspace_id' => $order->workspace_id,
                        'customer_id' => $customer->id,
                        'label' => 'Primary Contact',
                        'is_default' => true,
                        'address' => $addressData,
                    ]);
                }
            }
        }

        $snapshot = $order->customer_snapshot ?? [];
        $snapshot['name'] = $data['name'];
        if (! empty($data['phone'])) {
            $snapshot['phone'] = $data['phone'];
        }
        if (! empty($data['email'])) {
            $snapshot['email'] = $data['email'];
        }
        if (! empty($addressData)) {
            $snapshot['address'] = $addressData;
        }
        $order->update(['customer_snapshot' => $snapshot]);

        return back()->with('success', __('Customer contact details updated.'));
    }

    public function quote(QuoteOrderRequest $request, Order $order): RedirectResponse
    {
        $this->assertWorkspace($request, $order->workspace_id);
        $this->orders->quote($order, $request->validated());

        return back()->with('success', __('Quote saved.'));
    }

    public function transition(TransitionOrderRequest $request, Order $order): RedirectResponse
    {
        $this->assertWorkspace($request, $order->workspace_id);
        $this->orders->transition($order, $request->string('status')->toString(), $request->validated());

        return back()->with('success', __('Order status updated.'));
    }

    public function decideEditRequest(OrderEditDecisionRequest $request, Order $order, OrderEditRequest $editRequest, OrderEditRequestService $edits): RedirectResponse
    {
        $this->assertWorkspace($request, $order->workspace_id);
        abort_unless($editRequest->order_id === $order->id, 404);
        $decision = $request->string('decision')->toString();
        $edits->decide($order, $editRequest, $decision, $request->validated('owner_note'), $request->user());

        return back()->with('success', match ($decision) {
            'approve' => __('Edit approved. The customer can now change this order once.'),
            'reject' => __('Edit request declined.'),
            default => __('Edit permission withdrawn.'),
        });
    }

    public function extendHold(ExtendOrderHoldRequest $request, Order $order): RedirectResponse
    {
        $this->assertWorkspace($request, $order->workspace_id);
        $expiresAt = app(OrderInventoryService::class)->holdUntil($order, $request->filled('until') ? $request->date('until') : null, $request->integer('hours'));

        return back()->with('success', __('Stock is now held until :time.', ['time' => $expiresAt->local()->format('M j, Y · g:i A')]));
    }

    public function updateShipment(UpdateShipmentRequest $request, Order $order): RedirectResponse
    {
        $this->assertWorkspace($request, $order->workspace_id);
        $this->orders->updateShipment($order, $request->validated());

        return back()->with('success', __('Shipment details updated.'));
    }

    public function sendMessage(SendOrderMessageRequest $request, Order $order, OrderMessageService $orderMessages): RedirectResponse|JsonResponse
    {
        $this->assertWorkspace($request, $order->workspace_id);
        $result = $orderMessages->send($request->user(), $order, $request->validated());

        if ($request->expectsJson()) {
            return response()->json($result, ($result['ok'] ?? false) ? 200 : 422);
        }

        if ($result['ok'] ?? false) {
            return back()->with('success', $result['message'] ?? __('Message sent.'));
        }

        return back()->with('error', $result['error'] ?? __('Message could not be sent.'));
    }

    public function sendCatalog(Request $request, Conversation $conversation, CatalogMessageService $messages): JsonResponse
    {
        $this->assertWorkspace($request, $conversation->workspace_id);
        $message = $messages->send($conversation->load(['channelAccount', 'contact']));

        return response()->json(['ok' => true, 'message' => ['id' => $message->id, 'body' => $message->body, 'direction' => 'outbound', 'type' => 'interactive', 'status' => $message->status]], 201);
    }

    public function conversationProducts(Request $request, Conversation $conversation): JsonResponse
    {
        $this->assertWorkspace($request, $conversation->workspace_id);
        $catalog = Catalog::query()
            ->where('workspace_id', $conversation->workspace_id)
            ->where('channel_account_id', $conversation->channel_account_id)
            ->where('is_active', true)
            ->first();
        $products = Product::query()->with(['primaryMedia', 'gallery.media', 'variants' => fn ($query) => $query->whereIn('status', ['active', 'out_of_stock'])])->where('workspace_id', $conversation->workspace_id)->where('status', 'active')->when($request->filled('q'), fn ($query) => $query->where('name', 'like', '%'.$request->string('q')->toString().'%'))->orderBy('name')->limit(50)->get();

        return response()->json([
            'session_active' => $conversation->session_expires_at?->isFuture() ?? false,
            'session_expires_at' => $conversation->session_expires_at?->toIso8601String(),
            'catalog' => [
                'connected' => $catalog !== null && filled($catalog->meta_catalog_id),
                'ready' => $catalog !== null && filled($catalog->meta_catalog_id) && $catalog->last_successful_at !== null,
                'mode' => $catalog?->sync_mode,
                'status' => $catalog?->last_sync_status,
                'item_count' => $catalog?->last_item_count ?? 0,
                'last_successful_at' => $catalog?->last_successful_at?->toIso8601String(),
            ],
            'products' => $products->map(fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'image' => $product->primaryMedia?->url,
                'videos' => $product->gallery->where('media_type', 'video')->map(fn ($item): array => ['id' => $item->id, 'url' => $item->media?->url])->values()->all(),
                'variants' => $product->variants->map(fn (ProductVariant $variant): array => ['id' => $variant->id, 'label' => collect($variant->attributes)->implode(' / '), 'price' => (float) $variant->price, 'stock' => $variant->stock_quantity, 'status' => $variant->status, 'retailer_id' => $variant->meta_retailer_id])->values()->all(),
            ])->values(),
        ]);
    }

    public function sendProduct(SendProductMessageRequest $request, Conversation $conversation, CatalogMessageService $messages): JsonResponse
    {
        $this->assertWorkspace($request, $conversation->workspace_id);
        $message = $messages->sendProduct($conversation->load(['channelAccount', 'contact']), $request->integer('variant_id'), $request->string('body')->toString() ?: null);

        return response()->json(['ok' => true, 'message' => $this->messagePayload($message)], 201);
    }

    public function sendProductList(SendProductListRequest $request, Conversation $conversation, CatalogMessageService $messages): JsonResponse
    {
        $this->assertWorkspace($request, $conversation->workspace_id);
        $message = $messages->sendProductList($conversation->load(['channelAccount', 'contact']), $request->validated('variant_ids'), $request->string('header')->toString() ?: null, $request->string('body')->toString() ?: null);

        return response()->json(['ok' => true, 'message' => $this->messagePayload($message)], 201);
    }

    public function sendProductVideo(SendProductVideoRequest $request, Conversation $conversation, CatalogMessageService $messages): JsonResponse
    {
        $this->assertWorkspace($request, $conversation->workspace_id);
        $message = $messages->sendVideo($conversation->load(['channelAccount', 'contact']), $request->integer('product_media_id'), $request->string('caption')->toString() ?: null);

        return response()->json(['ok' => true, 'message' => $this->messagePayload($message)], 201);
    }

    protected function form(Request $request, ?Product $product = null): View
    {
        $workspace = $this->workspaces->current($request->user());

        $product?->load(['gallery.media', 'options.values', 'variants.media', 'retailSource:id,name']);

        $categories = Category::query()->where('workspace_id', $workspace->id)->get();
        foreach ($categories as $category) {
            $path = [$category->name];
            $parent = $categories->firstWhere('id', $category->parent_id);
            while ($parent) {
                array_unshift($path, $parent->name);
                $parent = $categories->firstWhere('id', $parent->parent_id);
            }
            $category->path = implode(' > ', $path);
        }

        $typeMap = [];
        foreach ($categories as $category) {
            $type = $this->productTypes->forCategory($category, $workspace->id);
            $typeMap[$category->id] = ['name' => $type->name, 'layout' => $type->layout, 'attributes' => $type->attributes ?? []];
        }

        $kinds = $this->productKinds($workspace->id);
        $wholesaleEnabled = StoreFeatures::wholesaleEnabled($workspace->id) && $product?->selling_mode !== 'retail';
        $step = $product ? max(1, min(9, $request->integer('step', $product->wizard_step))) : 1;
        if ($step === 6 && ! $wholesaleEnabled) {
            $step = 7;
        }

        return view('commerce::user.form', [
            'typeMap' => $typeMap,
            'product' => $product,
            'metaCatalogs' => Catalog::query()->with('channelAccount')->where('workspace_id', $workspace->id)->where('is_active', true)->where('sync_mode', 'api')->get(),
            'step' => $step,
            'packCountries' => $step === 6 ? $this->packCountries($product) : null,
            'wholesaleEnabled' => $wholesaleEnabled,
            'kinds' => $kinds,
            'productKind' => $product ? $product->selling_mode : (in_array($request->query('mode'), $kinds, true) ? $request->query('mode') : $kinds[0]),
            'retailMove' => $product && $step === 5 && $product->retail_source_product_id === null && $product->isWholesaleEnabled() && $request->user()->can('commerce.products.manage')
                ? ['name' => $product->name, 'move_to_retail_url' => route('user.commerce.inventory.colors.retail', $product)] + app(InventoryService::class)->matrix($product)
                : null,
            'referralCommissionEnabled' => StoreFeatures::typeHas($workspace->id, 'referral'),
            'categories' => $categories->sortBy('path'),
            'brands' => Brand::query()->where('workspace_id', $workspace->id)->where('is_active', true)->orderBy('name')->get(),
            'audiences' => Audience::query()->where('workspace_id', $workspace->id)->where('is_active', true)->orderBy('name')->get(),
            'variantPresets' => VariantPreset::query()->where('workspace_id', $workspace->id)->where('is_active', true)->orderBy('name')->get(),
            'variantPreview' => $product ? $this->products->variantPreview($product) : [],
            'readinessIssues' => $product ? app(ProductReadinessService::class)->issues($product) : [],
            'readinessWarnings' => $product ? app(ProductReadinessService::class)->warnings($product) : [],
            'featureIcons' => app(FeatureIconCatalog::class)->presets($workspace->id),
        ]);
    }

    /**
     * The pack price list with its country prices. `factor` turns a normal pack price into the price a country
     * pays while its own box is empty.
     *
     * @return array{rows: list<array{packs: int, price: string, countries: array<string, string>}>, countries: list<array{code: string, factor: float}>, names: array<string, string>}
     */
    protected function packCountries(Product $product): array
    {
        $setups = PriceCountry::query()->where('workspace_id', $product->workspace_id)
            ->with(['productPrices' => fn ($query) => $query->where('product_id', $product->id)])->orderBy('country_code')->get();

        return [
            'rows' => array_map(fn (array $row): array => [...$row, 'countries' => $setups
                ->mapWithKeys(fn (PriceCountry $setup): array => [$setup->country_code => (string) ($setup->productPrices->first()?->pack_prices[$row['packs']] ?? '')])->all()], $product->packPrices()),
            'countries' => $setups->map(function (PriceCountry $setup) use ($product): array {
                $wholesale = $setup->productPrices->first()?->wholesale_price;

                return ['code' => $setup->country_code, 'factor' => $wholesale !== null && (float) $product->wholesale_price > 0
                    ? (float) $wholesale / (float) $product->wholesale_price
                    : 1 + (float) $setup->wholesale_percent / 100];
            })->all(),
            'names' => array_map(fn (array $option): string => $option['name'], app(ContactService::class)->countryOptions()),
        ];
    }

    protected function assertWorkspace(Request $request, int $workspaceId): void
    {
        abort_unless($this->workspaces->current($request->user())?->id === $workspaceId, 404);
    }

    /**
     * @param  class-string<Model>  $model
     * @param  array<int, int|string>  $ids
     * @return EloquentCollection<int, Model>
     */
    protected function bulkRecords(string $model, int $workspaceId, array $ids): EloquentCollection
    {
        $uniqueIds = collect($ids)->map(fn (int|string $id): int => (int) $id)->unique()->values();
        $records = $model::query()
            ->where('workspace_id', $workspaceId)
            ->whereIn('id', $uniqueIds)
            ->get();

        abort_unless($records->count() === $uniqueIds->count(), 404);

        return $records;
    }

    /**
     * @param  class-string<Brand|Audience>  $model
     */
    protected function taxonomySlug(string $model, int $workspaceId, string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'item';
        $slug = $base;
        $suffix = 2;
        while ($model::query()->where('workspace_id', $workspaceId)->where('slug', $slug)->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    protected function messagePayload(Message $message): array
    {
        return ['id' => $message->id, 'body' => $message->body, 'direction' => 'outbound', 'type' => $message->type, 'status' => $message->status];
    }
}
