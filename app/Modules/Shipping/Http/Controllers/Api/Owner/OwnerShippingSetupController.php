<?php

namespace App\Modules\Shipping\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use App\Modules\Shipping\Http\Controllers\User\RateSheetController;
use App\Modules\Shipping\Http\Controllers\User\ShippingController;
use App\Modules\Shipping\Http\Controllers\User\ShippingMethodController;
use App\Modules\Shipping\Http\Requests\OwnerZoneRateRequest;
use App\Modules\Shipping\Http\Requests\OwnerZoneRequest;
use App\Modules\Shipping\Models\CarrierAccount;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Shipping\Services\OwnerShippingPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** What shoppers pay for delivery: zones, methods, rates and the settings around them. */
class OwnerShippingSetupController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(private OwnerShippingPresenter $present) {}

    public function zones(Request $request): JsonResponse
    {
        $page = $this->panelData([ShippingController::class, 'index']);
        $currency = $this->currency($request);

        return response()->json([
            'data' => $page['zones']->map(fn (ShippingZone $zone): array => $this->present->zone($zone, $currency))->values(),
            'meta' => ['live_methods' => $page['liveMethods']->map($this->present->method(...))->values(), 'currency' => $currency],
        ]);
    }

    public function zone(Request $request, ShippingZone $zone): JsonResponse
    {
        $page = $this->panelData([ShippingController::class, 'editZone'], ['zone' => $zone]);
        $currency = $this->currency($request);

        return response()->json(['data' => [
            ...$this->present->zone($zone, $currency),
            'methods' => $page['methods']->map(fn (ShippingMethod $method): array => ['id' => $method->id, 'name' => $method->name, 'is_live' => $method->isLive()])->values(),
            'currency' => $currency,
        ]]);
    }

    public function storeZone(OwnerZoneRequest $request, ShippingController $zones): RedirectResponse
    {
        return $zones->storeZone($request);
    }

    public function updateZone(OwnerZoneRequest $request, ShippingZone $zone, ShippingController $zones): RedirectResponse
    {
        return $zones->updateZone($request, $zone);
    }

    /** The checkout only uses rates in the store's own currency, so a rate typed here is saved in it. */
    public function storeRate(OwnerZoneRateRequest $request, ShippingZone $zone, ShippingController $zones): RedirectResponse
    {
        return DB::transaction(function () use ($request, $zone, $zones): RedirectResponse {
            $answer = $zones->storeRate($request, $zone);
            $zone->rates()->latest('id')->first()?->update(['currency' => $this->currency($request)]);

            return $answer;
        });
    }

    public function updateRate(OwnerZoneRateRequest $request, ShippingRate $rate, ShippingController $zones): RedirectResponse
    {
        return DB::transaction(function () use ($request, $rate, $zones): RedirectResponse {
            $answer = $zones->updateRate($request, $rate);
            $rate->update(['currency' => $this->currency($request)]);

            return $answer;
        });
    }

    public function methods(): JsonResponse
    {
        $page = $this->panelData([ShippingMethodController::class, 'index']);
        $options = $this->panelData([ShippingMethodController::class, 'create']);

        return response()->json([
            'data' => $page['methods']->map(fn (ShippingMethod $method): array => [...$this->present->method($method), 'rates_count' => (int) $method->rates_count])->values(),
            'meta' => [
                'ups_accounts' => $options['upsAccounts']->map(fn (CarrierAccount $account): array => $account->only(['id', 'name', 'environment']))->values(),
                'ups_services' => $options['upsServices'],
            ],
        ]);
    }

    public function settings(): JsonResponse
    {
        $page = $this->panelData([ShippingController::class, 'settings']);

        return response()->json(['data' => [
            'default_packaging_weight_kg' => $this->present->number($page['settings']->default_packaging_weight_kg),
            'is_packaging_weight_enabled' => (bool) $page['settings']->is_packaging_weight_enabled,
            'usa_fallback' => (bool) $page['usaFallback'],
        ]]);
    }

    public function rateSheets(): JsonResponse
    {
        $page = $this->panelData([RateSheetController::class, 'create']);

        return response()->json(['data' => [
            'methods' => $page['methods']->map(fn (ShippingMethod $method): array => $method->only(['id', 'name']))->values(),
            'currency' => $page['currency'],
            'sample_rates' => $page['sampleRates'],
            'real_rates' => $page['realRates'],
        ]]);
    }

    private function currency(Request $request): string
    {
        return strtoupper((string) StoreOrderSetting::forWorkspace($this->storeId($request))->currency) ?: 'USD';
    }
}
