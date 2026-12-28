<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\BulkDeleteCommerceRequest;
use App\Modules\Commerce\Http\Requests\VariantPresetRequest;
use App\Modules\Commerce\Models\VariantPreset;
use App\Modules\Commerce\Services\CatalogSetupService;
use App\Modules\Commerce\Services\OwnerProductPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Reusable sizes and other variant options of the owner web app. */
class OwnerVariantPresetController extends Controller
{
    public function __construct(protected CatalogSetupService $catalog, protected OwnerProductPresenter $presenter) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => VariantPreset::query()->where('workspace_id', $this->storeId($request))->orderBy('name')->get()->map($this->row(...))]);
    }

    public function store(VariantPresetRequest $request): JsonResponse
    {
        $preset = $this->catalog->savePreset($this->storeId($request), $request->validated());

        return response()->json(['message' => __('Variant option created.'), 'data' => $this->row($preset)], 201);
    }

    /** The form has no field for the type or for a list of several values, so both stay as they are. */
    public function update(VariantPresetRequest $request, string $workspace, VariantPreset $preset): JsonResponse
    {
        $kept = count($preset->values ?? []) > 1 ? ['values' => $preset->values] : [];
        $this->catalog->savePreset($preset->workspace_id, [...$request->validated(), 'type' => $request->validated('type') ?? $preset->type, ...$kept], $preset);

        return response()->json(['message' => __('Variant option updated.'), 'data' => $this->row($preset)]);
    }

    public function destroy(string $workspace, VariantPreset $preset): JsonResponse
    {
        $preset->delete();

        return response()->json(['message' => __('Variant option deleted.')]);
    }

    public function bulkDestroy(BulkDeleteCommerceRequest $request): JsonResponse
    {
        $presets = $this->catalog->records(VariantPreset::class, $this->storeId($request), $request->validated('ids'));
        VariantPreset::query()->whereKey($presets->modelKeys())->delete();

        return response()->json(['message' => trans_choice(':count variant option deleted.|:count variant options deleted.', $presets->count(), ['count' => $presets->count()])]);
    }

    /** @return array<string, mixed> */
    private function row(VariantPreset $preset): array
    {
        return [
            ...$preset->only(['id', 'name', 'sku_suffix', 'type', 'is_active']),
            'values' => $preset->values ?? [],
            'price_delta' => $this->presenter->amount($preset->price_delta) ?? '0',
            'weight' => $this->presenter->amount($preset->weight),
            'weight_unit' => $preset->weight_unit ?? 'kg',
            'products' => $preset->used_by_products_count,
        ];
    }

    private function storeId(Request $request): int
    {
        return (int) $request->attributes->get('mobile_workspace_id');
    }
}
