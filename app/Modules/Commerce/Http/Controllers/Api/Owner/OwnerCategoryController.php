<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\BulkDeleteCommerceRequest;
use App\Modules\Commerce\Http\Requests\CategoryHierarchyRequest;
use App\Modules\Commerce\Http\Requests\CategoryRequest;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Services\CatalogSetupService;
use App\Modules\Commerce\Services\ProductTypeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Product categories of the owner web app. */
class OwnerCategoryController extends Controller
{
    public function __construct(protected CatalogSetupService $catalog) {}

    public function index(Request $request, ProductTypeService $types): JsonResponse
    {
        $storeId = $this->storeId($request);

        return response()->json([
            'data' => $this->catalog->categories($storeId)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->map(fn (Category $category): array => [
                ...$category->only(['id', 'parent_id', 'product_type_id', 'name', 'path', 'image', 'image_url', 'is_active']),
                'products' => (int) $category->products_count,
            ])->values(),
            'meta' => ['product_types' => $types->ensureDefaults($storeId)->map->only(['id', 'name'])->values()],
        ]);
    }

    public function store(CategoryRequest $request): JsonResponse
    {
        $category = $this->catalog->createCategory($this->storeId($request), $this->values($request, true));

        return response()->json(['message' => __('Category created.'), 'data' => $category->only(['id', 'name'])], 201);
    }

    public function update(CategoryRequest $request, string $workspace, Category $category): JsonResponse
    {
        $this->catalog->updateCategory($category, $this->values($request, false));

        return response()->json(['message' => __('Category updated.')]);
    }

    public function hierarchy(CategoryHierarchyRequest $request): JsonResponse
    {
        $this->catalog->moveCategories($this->storeId($request), $request->validated('moves'));

        return response()->json(['message' => __('Category moved.')]);
    }

    public function destroy(string $workspace, Category $category): JsonResponse
    {
        $this->catalog->delete($category);

        return response()->json(['message' => __('Category deleted.')]);
    }

    public function bulkDestroy(BulkDeleteCommerceRequest $request): JsonResponse
    {
        $count = $this->catalog->deleteMany(Category::class, $this->storeId($request), $request->validated('ids'));

        return response()->json(['message' => trans_choice(':count category deleted.|:count categories deleted.', $count, ['count' => $count])]);
    }

    /** @return array<string, mixed> */
    private function values(CategoryRequest $request, bool $activeByDefault): array
    {
        return [
            'parent_id' => $request->integer('parent_id') ?: null,
            'product_type_id' => $request->integer('product_type_id') ?: null,
            'name' => $request->string('name')->toString(),
            'is_active' => $request->boolean('is_active', $activeByDefault),
            ...($request->has('image') ? ['image' => $request->validated('image')] : []),
        ];
    }

    private function storeId(Request $request): int
    {
        return (int) $request->attributes->get('mobile_workspace_id');
    }
}
