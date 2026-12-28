<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\ProductTypeRequest;
use App\Modules\Commerce\Models\ProductType;
use App\Modules\Commerce\Services\CatalogSetupService;
use App\Modules\Commerce\Services\ProductTypeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Product types of the owner web app: the extra details a kind of product needs. */
class OwnerProductTypeController extends Controller
{
    public function __construct(protected CatalogSetupService $catalog) {}

    public function index(Request $request, ProductTypeService $types): JsonResponse
    {
        return response()->json([
            'data' => $types->ensureDefaults((int) $request->attributes->get('mobile_workspace_id'))->loadCount('categories')
                ->map(fn (ProductType $type): array => [
                    ...$type->only(['id', 'name', 'layout', 'is_system']),
                    'variant_axes' => $type->variant_axes ?? [],
                    'attributes' => $type->getAttribute('attributes') ?? [],
                    'categories' => (int) $type->categories_count,
                ]),
            'meta' => ['layouts' => ProductType::LAYOUTS, 'axes' => ProductType::VARIANT_AXES],
        ]);
    }

    public function store(ProductTypeRequest $request): JsonResponse
    {
        $type = $this->catalog->createProductType((int) $request->attributes->get('mobile_workspace_id'), $request->typeData());

        return response()->json(['message' => __('Product type created.'), 'data' => $type->only(['id', 'name'])], 201);
    }

    public function update(ProductTypeRequest $request, string $workspace, ProductType $productType): JsonResponse
    {
        $productType->update($request->typeData());

        return response()->json(['message' => __('Product type updated.')]);
    }

    public function destroy(string $workspace, ProductType $productType): JsonResponse
    {
        $this->catalog->deleteProductType($productType);

        return response()->json(['message' => __('Product type deleted.')]);
    }
}
