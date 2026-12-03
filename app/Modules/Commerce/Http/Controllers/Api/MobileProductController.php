<?php

namespace App\Modules\Commerce\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\InventoryAdjustmentRequest;
use App\Modules\Commerce\Http\Requests\ProductDetailsRequest;
use App\Modules\Commerce\Http\Requests\ProductGalleryRequest;
use App\Modules\Commerce\Http\Requests\ProductOptionsRequest;
use App\Modules\Commerce\Http\Requests\ProductVariantsRequest;
use App\Modules\Commerce\Http\Requests\PublishProductRequest;
use App\Modules\Commerce\Http\Requests\UploadCommerceMediaRequest;
use App\Modules\Commerce\Models\Audience;
use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductMedia;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Models\VariantPreset;
use App\Modules\Commerce\Services\InventoryService;
use App\Modules\Commerce\Services\ProductReadinessService;
use App\Modules\Commerce\Services\ProductService;
use App\Modules\Media\Services\MediaService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Product and stock management for the FashionFiest Seller app. Writes reuse the web product wizard's
 * FormRequests and ProductService steps, so both panels follow the same rules.
 */
class MobileProductController extends Controller
{
    public function __construct(
        protected ProductService $products,
        protected InventoryService $inventory,
        protected ProductReadinessService $readiness,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeView($request);
        $workspaceId = $this->workspaceId($request);
        $threshold = $this->inventory->threshold($workspaceId);
        $search = trim((string) $request->query('q', ''));
        $status = in_array($request->query('status'), ['active', 'draft', 'archived'], true) ? (string) $request->query('status') : 'all';
        $stock = in_array($request->query('stock'), ['low', 'out', 'in'], true) ? (string) $request->query('stock') : 'all';
        $liveVariants = fn (Builder $query): Builder => $query->where('status', '!=', 'archived');

        $products = Product::query()
            ->where('workspace_id', $workspaceId)
            ->with(['category:id,name', 'primaryMedia'])
            ->withCount(['variants' => $liveVariants])
            ->withMin(['variants as starting_price' => $liveVariants], 'price')
            ->withSum(['variants as stock_total' => $liveVariants], 'stock_quantity')
            ->withCount([
                'variants as out_of_stock_count' => fn (Builder $query): Builder => $liveVariants($query)->where('stock_quantity', '<=', 0),
                'variants as low_stock_count' => fn (Builder $query): Builder => $liveVariants($query)->where('stock_quantity', '>', 0)->where('stock_quantity', '<=', $threshold),
            ])
            ->when($status !== 'all', fn (Builder $query): Builder => $query->where('status', $status))
            ->when($stock !== 'all', fn (Builder $query): Builder => $query->whereHas('variants', fn (Builder $variants): Builder => $this->inventory->whereStatus($liveVariants($variants), $stock, $threshold)))
            ->when($search !== '', fn (Builder $query): Builder => $query->where(fn (Builder $nested): Builder => $nested
                ->where('name', 'like', "%{$search}%")
                ->orWhere('sku', 'like', "%{$search}%")
                ->orWhereHas('variants', fn (Builder $variants): Builder => $variants->where('sku', 'like', "%{$search}%"))))
            ->latest()
            ->paginate(25);

        $payload = $products->toArray();
        $payload['data'] = $products->getCollection()->map(fn (Product $product): array => $this->summary($product, $threshold))->values()->all();
        $payload['summary'] = $this->inventory->summary($workspaceId);
        $payload['currency'] = StoreOrderSetting::catalogCurrency($workspaceId);

        return response()->json($payload);
    }

    public function meta(Request $request): JsonResponse
    {
        $this->authorizeView($request);
        $workspaceId = $this->workspaceId($request);

        return response()->json(['data' => [
            'categories' => Category::query()->where('workspace_id', $workspaceId)->orderBy('name')->get(['id', 'name']),
            'brands' => Brand::query()->where('workspace_id', $workspaceId)->orderBy('name')->get(['id', 'name']),
            'audiences' => Audience::query()->where('workspace_id', $workspaceId)->orderBy('name')->get(['id', 'name']),
            'presets' => VariantPreset::query()->where('workspace_id', $workspaceId)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'type', 'values']),
            'adjustment_reasons' => InventoryService::ADJUSTMENT_TYPES,
            'currency' => StoreOrderSetting::catalogCurrency($workspaceId),
            'can_manage' => $request->user()->can('commerce.products.manage'),
        ]]);
    }

    public function show(Request $request, string $workspace, Product $product): JsonResponse
    {
        $this->authorizeView($request);
        $this->assertWorkspace($request, $product->workspace_id);

        return response()->json(['data' => $this->detail($product)]);
    }

    public function store(ProductDetailsRequest $request): JsonResponse
    {
        $product = $this->products->createDraft($this->workspaceId($request), $request->validated());

        return response()->json(['data' => $this->detail($product)], 201);
    }

    public function update(ProductDetailsRequest $request, string $workspace, Product $product): JsonResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $product = $this->products->updateDetails($product, $request->validated());

        return response()->json(['data' => $this->detail($product)]);
    }

    public function options(ProductOptionsRequest $request, string $workspace, Product $product): JsonResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $product = $this->products->updateOptions($product, $request->validated('options'), $request->validated('colors'));

        return response()->json(['data' => $this->detail($product)]);
    }

    public function gallery(ProductGalleryRequest $request, string $workspace, Product $product): JsonResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $product = $this->products->updateGallery($product, $request->validated('media'), $request->validated('colors'));

        return response()->json(['data' => $this->detail($product)]);
    }

    public function previewVariants(Request $request, string $workspace, Product $product): JsonResponse
    {
        abort_unless($request->user()->can('commerce.products.manage'), 403);
        $this->assertWorkspace($request, $product->workspace_id);

        return response()->json(['data' => $this->products->variantPreview($product)]);
    }

    public function variants(ProductVariantsRequest $request, string $workspace, Product $product): JsonResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $product = $this->products->updateVariants($product, $request->validated('variants'), $request->validated('tier_prices'));

        return response()->json(['data' => $this->detail($product)]);
    }

    public function publish(PublishProductRequest $request, string $workspace, Product $product): JsonResponse
    {
        $this->assertWorkspace($request, $product->workspace_id);
        $product = $this->products->publish($product, $request->string('status')->toString());

        return response()->json(['data' => $this->detail($product)]);
    }

    public function destroy(Request $request, string $workspace, Product $product): JsonResponse
    {
        abort_unless($request->user()->can('commerce.products.manage'), 403);
        $this->assertWorkspace($request, $product->workspace_id);
        $product->delete();

        return response()->json(['message' => __('Product deleted.')]);
    }

    public function uploadMedia(UploadCommerceMediaRequest $request, MediaService $media): JsonResponse
    {
        $record = $media->upload($request->file('file'));

        return response()->json(['data' => ['id' => $record->id, 'name' => $record->name, 'url' => $record->url, 'thumbnail_url' => $record->thumbnail_url, 'type' => $record->type, 'mime_type' => $record->mime_type]], 201);
    }

    public function inventorySummary(Request $request): JsonResponse
    {
        $this->authorizeView($request);

        return response()->json(['data' => $this->inventory->summary($this->workspaceId($request))]);
    }

    public function adjust(InventoryAdjustmentRequest $request, string $workspace, ProductVariant $variant): JsonResponse
    {
        $this->assertWorkspace($request, $variant->workspace_id);
        $data = $request->validated();
        $variant = $this->inventory->adjust($variant, $data['mode'], (int) $data['quantity'], $data['reason'], $data['note'] ?? null, $request->user()->id, $data['idempotency_key']);

        return response()->json([
            'message' => __(':sku now has :count in stock.', ['sku' => $variant->sku, 'count' => number_format((int) $variant->stock_quantity)]),
            'data' => $this->inventory->variantState($variant),
        ]);
    }

    public function history(Request $request, string $workspace, ProductVariant $variant): JsonResponse
    {
        $this->authorizeView($request);
        $this->assertWorkspace($request, $variant->workspace_id);

        return response()->json(['data' => $this->inventory->history($variant)]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function summary(Product $product, int $threshold): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'sku' => $product->sku,
            'status' => $product->status,
            'visibility' => $product->visibility,
            'category' => $product->category ? ['id' => $product->category->id, 'name' => $product->category->name] : null,
            'image_url' => $product->primaryMedia?->url,
            'thumbnail_url' => $product->primaryMedia?->thumbnail_url,
            'single_piece_price' => $product->single_piece_price !== null ? (float) $product->single_piece_price : null,
            'starting_price' => $product->starting_price !== null ? (float) $product->starting_price : null,
            'variants_count' => (int) $product->variants_count,
            'stock_total' => (int) $product->stock_total,
            'low_stock_count' => (int) $product->low_stock_count,
            'out_of_stock_count' => (int) $product->out_of_stock_count,
            'threshold' => $threshold,
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function detail(Product $product): array
    {
        $product->loadMissing(['category:id,name', 'primaryMedia', 'gallery', 'options.values', 'colors', 'variants']);
        $matrix = $this->inventory->matrix($product);
        $matrix['cells'] = array_map(fn (array $row): array => array_map(
            fn (?array $cell): ?array => $cell === null ? null : array_diff_key($cell, ['adjust_url' => true, 'history_url' => true]),
            $row,
        ), $matrix['cells']);

        return [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'sku' => $product->sku,
            'status' => $product->status,
            'visibility' => $product->visibility,
            'category_id' => $product->category_id,
            'brand_id' => $product->brand_id,
            'audience_id' => $product->audience_id,
            'category' => $product->category ? ['id' => $product->category->id, 'name' => $product->category->name] : null,
            'short_description' => $product->short_description,
            'description' => $product->description,
            'single_piece_price' => $product->single_piece_price !== null ? (float) $product->single_piece_price : null,
            'wholesale_price' => $product->wholesale_price !== null ? (float) $product->wholesale_price : null,
            'moq' => (int) ($product->moq ?? 1),
            'image_url' => $product->primaryMedia?->url,
            'gallery' => $product->gallery->filter(fn (ProductMedia $item): bool => $item->media !== null)->map(fn (ProductMedia $item): array => [
                'media_id' => $item->media_id,
                'color_id' => $item->color_id,
                'type' => $item->media_type,
                'url' => $item->media->url,
                'thumbnail_url' => $item->media->thumbnail_url,
                'is_primary' => (bool) $item->is_primary,
            ])->values()->all(),
            'colors' => $product->colors->map(fn ($color): array => ['id' => $color->id, 'name' => $color->name, 'hex_code' => $color->hex_code])->values()->all(),
            'options' => $product->options->map(fn ($option): array => [
                'name' => $option->name,
                'code' => $option->code,
                'values' => $option->values->pluck('value')->values()->all(),
            ])->values()->all(),
            'variants' => $product->variants->where('status', '!=', 'archived')->map(fn (ProductVariant $variant): array => [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'color_id' => $variant->color_id,
                'size' => $variant->size,
                'attributes' => $variant->getAttribute('attributes') ?? [],
                'price' => (float) $variant->price,
                'compare_at_price' => $variant->compare_at_price !== null ? (float) $variant->compare_at_price : null,
                'stock_quantity' => (int) $variant->stock_quantity,
                'status' => $variant->status,
            ])->values()->all(),
            'inventory' => $matrix,
            'publish_issues' => $this->readiness->issues($product),
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];
    }

    protected function authorizeView(Request $request): void
    {
        abort_unless($request->user()->canAny(['commerce.products.view', 'commerce.products.manage']), 403);
    }

    protected function workspaceId(Request $request): int
    {
        return (int) $request->attributes->get('mobile_workspace_id');
    }

    protected function assertWorkspace(Request $request, int $workspaceId): void
    {
        abort_unless($this->workspaceId($request) === $workspaceId, 404);
    }
}
