<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Http\Requests\PackTemplateRequest;
use App\Modules\Commerce\Storefront\Http\Requests\SmartBoxSettingsRequest;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Commerce\Storefront\Services\SmartBoxJourneyService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Custom order boxes of the owner web app: boxes customers fill with retail products. */
class OwnerPackTemplateController extends Controller
{
    public function __construct(protected WorkspaceResolver $workspaces, protected SmartBoxJourneyService $smartBox) {}

    public function index(Request $request): JsonResponse
    {
        $store = $this->currentStore($request);
        $products = Product::query()->where('workspace_id', $store->id);
        $boxes = PackTemplate::query()->where('workspace_id', $store->id)->orderByRaw('max_weight_kg IS NULL')->orderBy('max_weight_kg')->orderBy('position')->get();
        $sells = $boxes->contains(fn (PackTemplate $box): bool => $box->published && $box->max_weight_kg > 0);

        return response()->json([
            'data' => $boxes->map->only(['id', 'name', 'description', 'published', 'position', 'max_weight_kg', 'min_weight_kg', 'packaging_weight_kg']),
            'meta' => [
                'retail_products' => (clone $products)->where('status', 'active')->whereIn('selling_mode', ['retail', 'both'])->count(),
                'moved_from_wholesale' => (clone $products)->whereNotNull('retail_source_product_id')->count(),
                'smartbox' => SmartBoxJourneyService::settings($store),
                'shipping' => [
                    'has_zones' => ! $sells || ShippingZone::query()->where('workspace_id', $store->id)->where('is_active', true)->whereHas('countries')->exists(),
                    'gaps' => $sells ? $this->smartBox->shippingGaps($store) : [],
                    'url' => $request->user()->can('shipping.manage') ? route('user.shipping.index') : null,
                ],
            ],
        ]);
    }

    public function create(PackTemplateRequest $request): JsonResponse
    {
        $box = PackTemplate::query()->create(['workspace_id' => $this->currentStore($request)->id, ...$request->validated()]);

        return response()->json(['message' => __('Box created.'), 'data' => ['id' => $box->id]], 201);
    }

    public function update(PackTemplateRequest $request, string $workspace, int $id): JsonResponse
    {
        $this->find($request, $id)->update($request->validated());

        return response()->json(['message' => __('Box updated.')]);
    }

    public function destroy(Request $request, string $workspace, int $id): JsonResponse
    {
        $this->find($request, $id)->delete();

        return response()->json(['message' => __('Box deleted.')]);
    }

    /** The bar on the Open Deals page that helps customers fill a box. */
    public function saveSmartBox(SmartBoxSettingsRequest $request): JsonResponse
    {
        $this->smartBox->saveSettings($this->currentStore($request), $request->validated());

        return response()->json(['message' => __('SmartBox settings saved.')]);
    }

    private function find(Request $request, int $id): PackTemplate
    {
        return PackTemplate::query()->where('workspace_id', $this->currentStore($request)->id)->findOrFail($id);
    }

    private function currentStore(Request $request): Workspace
    {
        $store = $this->workspaces->current($request->user());
        abort_unless(StoreFeatures::retailEnabled($store->id), 404);

        return $store;
    }
}
