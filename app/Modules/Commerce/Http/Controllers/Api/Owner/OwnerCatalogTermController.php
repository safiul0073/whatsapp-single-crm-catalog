<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\AudienceRequest;
use App\Modules\Commerce\Http\Requests\BrandRequest;
use App\Modules\Commerce\Http\Requests\BulkDeleteCommerceRequest;
use App\Modules\Commerce\Models\Audience;
use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Services\CatalogSetupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Brands and audiences of the owner web app: two lists that work the same way. */
class OwnerCatalogTermController extends Controller
{
    public function __construct(protected CatalogSetupService $catalog) {}

    public function brands(Request $request): JsonResponse
    {
        return $this->list(Brand::class, $request);
    }

    public function audiences(Request $request): JsonResponse
    {
        return $this->list(Audience::class, $request);
    }

    public function storeBrand(BrandRequest $request): JsonResponse
    {
        $brand = $this->catalog->createTerm(Brand::class, $this->storeId($request), $request->validated('name'), $request->boolean('is_active', true));

        return response()->json(['message' => __('Brand created.'), 'data' => $brand->only(['id', 'name'])], 201);
    }

    public function storeAudience(AudienceRequest $request): JsonResponse
    {
        $audience = $this->catalog->createTerm(Audience::class, $this->storeId($request), $request->validated('name'), $request->boolean('is_active', true));

        return response()->json(['message' => __('Audience created.'), 'data' => $audience->only(['id', 'name'])], 201);
    }

    public function updateBrand(BrandRequest $request, string $workspace, Brand $brand): JsonResponse
    {
        $this->catalog->updateTerm($brand, $request->validated('name'), $request->boolean('is_active'));

        return response()->json(['message' => __('Brand updated.')]);
    }

    public function updateAudience(AudienceRequest $request, string $workspace, Audience $audience): JsonResponse
    {
        $this->catalog->updateTerm($audience, $request->validated('name'), $request->boolean('is_active'));

        return response()->json(['message' => __('Audience updated.')]);
    }

    public function destroyBrand(string $workspace, Brand $brand): JsonResponse
    {
        $this->catalog->delete($brand);

        return response()->json(['message' => __('Brand deleted.')]);
    }

    public function destroyAudience(string $workspace, Audience $audience): JsonResponse
    {
        $this->catalog->delete($audience);

        return response()->json(['message' => __('Audience deleted.')]);
    }

    public function bulkDestroyBrands(BulkDeleteCommerceRequest $request): JsonResponse
    {
        $count = $this->catalog->deleteMany(Brand::class, $this->storeId($request), $request->validated('ids'));

        return response()->json(['message' => trans_choice(':count brand deleted.|:count brands deleted.', $count, ['count' => $count])]);
    }

    public function bulkDestroyAudiences(BulkDeleteCommerceRequest $request): JsonResponse
    {
        $count = $this->catalog->deleteMany(Audience::class, $this->storeId($request), $request->validated('ids'));

        return response()->json(['message' => trans_choice(':count audience deleted.|:count audiences deleted.', $count, ['count' => $count])]);
    }

    /** @param  class-string<Brand|Audience>  $model */
    private function list(string $model, Request $request): JsonResponse
    {
        return response()->json(['data' => $model::query()->withCount('products')->where('workspace_id', $this->storeId($request))->orderBy('name')->get()
            ->map(fn (Brand|Audience $term): array => [...$term->only(['id', 'name', 'is_active']), 'products' => (int) $term->products_count])]);
    }

    private function storeId(Request $request): int
    {
        return (int) $request->attributes->get('mobile_workspace_id');
    }
}
