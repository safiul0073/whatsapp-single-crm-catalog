<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Storefront\Http\Requests\SmartFitRequest;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerBodyProfile;
use App\Modules\Commerce\Storefront\Services\CatalogService;
use App\Modules\Commerce\Storefront\Services\SmartFitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Find My Size". A suggestion keeps nothing; only a signed-in customer who agrees has a saved profile.
 */
class SmartFitController extends Controller
{
    public function recommend(SmartFitRequest $r, string $slug, CatalogService $catalog, SmartFitService $smartFit): JsonResponse
    {
        $product = $catalog->query($r->attributes->get('store_workspace')->id, ['selling_mode' => 'all'])->where('slug', $slug)->firstOrFail();
        abort_unless($smartFit->ready($product), 404, 'Find My Size is not available for this product.');

        return response()->json(['data' => $smartFit->recommend($product, $r->body())])->header('Cache-Control', 'no-store');
    }

    public function show(Request $r): JsonResponse
    {
        return $this->profile($this->customer($r)->bodyProfile()->first());
    }

    public function update(SmartFitRequest $r): JsonResponse
    {
        $customer = $this->customer($r);

        return $this->profile($customer->bodyProfile()->updateOrCreate([], [
            'workspace_id' => $customer->workspace_id,
            'measurements' => $r->body(),
            'consented_at' => now(),
        ]));
    }

    public function destroy(Request $r): JsonResponse
    {
        $this->customer($r)->bodyProfile()->delete();

        return $this->profile(null);
    }

    private function profile(?CustomerBodyProfile $profile): JsonResponse
    {
        return response()->json(['data' => $profile ? [...$profile->measurements, 'updated_at' => $profile->updated_at?->toIso8601String()] : null])->header('Cache-Control', 'no-store');
    }

    private function customer(Request $r): Customer
    {
        return $r->attributes->get('store_customer');
    }
}
