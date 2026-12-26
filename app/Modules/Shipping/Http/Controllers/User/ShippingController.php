<?php

namespace App\Modules\Shipping\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingSetting;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Shipping\Services\ShippingCalculatorService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ShippingController extends Controller
{
    public function index(Request $request): View
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;

        $zones = ShippingZone::query()
            ->with(['countries', 'rates.method'])
            ->where('workspace_id', $workspaceId)
            ->get();

        return view('shipping::user.shipping.index', [
            'zones' => $zones,
            'liveMethods' => ShippingMethod::query()->with('liveCarrierAccount:id,name')->where('workspace_id', $workspaceId)->whereNotNull('live_carrier_account_id')->get(),
        ]);
    }

    public function settings(Request $request): View
    {
        $workspace = app(WorkspaceResolver::class)->current($request->user());
        $workspaceId = $workspace->id;

        $settings = ShippingSetting::query()->firstOrCreate(
            ['workspace_id' => $workspaceId],
            [
                'default_packaging_weight_kg' => 0,
                'is_packaging_weight_enabled' => false,
            ]
        );

        return view('shipping::user.shipping.settings', [
            'settings' => $settings,
            'usaFallback' => ShippingCalculatorService::usesUsaFallback($workspace),
        ]);
    }

    public function updateSettings(Request $request)
    {
        $workspace = app(WorkspaceResolver::class)->current($request->user());
        $workspaceId = $workspace->id;

        $request->validate([
            'default_packaging_weight_kg' => ['required', 'numeric', 'min:0'],
            'is_packaging_weight_enabled' => ['boolean'],
            'usa_fallback' => ['boolean'],
        ]);

        ShippingSetting::query()->updateOrCreate(
            ['workspace_id' => $workspaceId],
            [
                'default_packaging_weight_kg' => $request->default_packaging_weight_kg,
                'is_packaging_weight_enabled' => $request->boolean('is_packaging_weight_enabled'),
            ]
        );

        $saved = $workspace->settings ?? [];
        data_set($saved, 'shipping.usa_fallback', $request->boolean('usa_fallback'));
        $workspace->forceFill(['settings' => $saved])->save();

        return back()->with('success', __('Shipping settings updated successfully.'));
    }

    public function createZone(): View
    {
        return view('shipping::user.shipping.create_zone');
    }

    public function storeZone(Request $request)
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;

        $request->validate([
            'name' => [
                'required',
                'string',
                'max:80',
                Rule::unique('shipping_zones')->where(function ($query) use ($workspaceId) {
                    return $query->where('workspace_id', $workspaceId);
                }),
            ],
            'countries' => ['required', 'array'],
        ]);

        DB::transaction(function () use ($request, $workspaceId) {
            $zone = ShippingZone::create([
                'workspace_id' => $workspaceId,
                'name' => $request->name,
                'is_active' => true,
            ]);

            foreach ($request->countries as $country) {
                $zone->countries()->create([
                    'workspace_id' => $workspaceId,
                    'country_code' => $country,
                ]);
            }
        });

        return redirect()->route('user.shipping.index')->with('success', __('Shipping zone created successfully.'));
    }

    public function editZone(Request $request, ShippingZone $zone): View
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;
        abort_if($zone->workspace_id !== $workspaceId, 403);

        $zone->load('countries', 'rates.method');
        $methods = ShippingMethod::where('workspace_id', $workspaceId)->where('is_active', true)->get();

        if ($methods->isEmpty()) {
            $defaultMethod = ShippingMethod::create([
                'workspace_id' => $workspaceId,
                'name' => 'Standard Shipping',
                'code' => 'standard',
                'type' => 'manual',
                'is_active' => true,
            ]);
            $methods->push($defaultMethod);
        }

        return view('shipping::user.shipping.edit_zone', compact('zone', 'methods'));
    }

    public function updateZone(Request $request, ShippingZone $zone)
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;
        abort_if($zone->workspace_id !== $workspaceId, 403);

        $request->validate([
            'name' => [
                'required',
                'string',
                'max:80',
                Rule::unique('shipping_zones')->where(function ($query) use ($workspaceId) {
                    return $query->where('workspace_id', $workspaceId);
                })->ignore($zone->id),
            ],
            'countries' => ['required', 'array'],
            'fuel_surcharge_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'extra_charge' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ]);

        DB::transaction(function () use ($request, $zone) {
            $zone->update([
                'name' => $request->name,
                'is_active' => $request->boolean('is_active', true),
                'fuel_surcharge_percent' => $request->input('fuel_surcharge_percent'),
                'extra_charge' => $request->input('extra_charge'),
            ]);

            $zone->countries()->delete();
            foreach ($request->countries as $country) {
                $zone->countries()->create([
                    'workspace_id' => $zone->workspace_id,
                    'country_code' => $country,
                ]);
            }
        });

        return redirect()->route('user.shipping.index')->with('success', __('Shipping zone updated successfully.'));
    }

    public function destroyZone(Request $request, ShippingZone $zone)
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;
        abort_if($zone->workspace_id !== $workspaceId, 403);

        $zone->delete();

        return redirect()->route('user.shipping.index')->with('success', __('Shipping zone deleted successfully.'));
    }

    public function storeRate(Request $request, ShippingZone $zone)
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;
        abort_if($zone->workspace_id !== $workspaceId, 403);

        $request->validate([
            'shipping_method_id' => ['required', 'exists:shipping_methods,id'],
            'min_weight_kg' => ['required', 'numeric', 'min:0'],
            'max_weight_kg' => ['nullable', 'numeric', 'min:0'],
            'price' => ['required', 'numeric', 'min:0'],
            'price_per_kg' => ['nullable', 'numeric', 'min:0'],
            'is_sample' => ['nullable', 'boolean'],
        ]);

        $zone->rates()->create([
            'workspace_id' => $workspaceId,
            'shipping_method_id' => $request->shipping_method_id,
            'min_weight_kg' => $request->min_weight_kg,
            'max_weight_kg' => $request->max_weight_kg,
            'price' => $request->price,
            'price_per_kg' => $request->input('price_per_kg') ?? 0,
            'is_sample' => $request->boolean('is_sample'),
        ]);

        return back()->with('success', __('Shipping rate added successfully.'));
    }

    /**
     * Turns a zone's sample rates into real ones, so checkout charges them.
     */
    public function activateSampleRates(Request $request, ShippingZone $zone): RedirectResponse
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;
        abort_if($zone->workspace_id !== $workspaceId, 403);

        $count = $zone->rates()->where('is_sample', true)->update(['is_sample' => false]);

        return redirect()->route('user.shipping.zones.edit', $zone)->with('success', __(':count rate(s) are now used at checkout.', ['count' => $count]));
    }

    public function destroyRate(Request $request, ShippingRate $rate)
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;
        abort_if($rate->workspace_id !== $workspaceId, 403);

        $rate->delete();

        return back()->with('success', __('Shipping rate removed successfully.'));
    }

    public function updateRate(Request $request, ShippingRate $rate)
    {
        $workspaceId = app(WorkspaceResolver::class)->current($request->user())->id;
        abort_if($rate->workspace_id !== $workspaceId, 403);

        $request->validate([
            'shipping_method_id' => ['required', 'exists:shipping_methods,id'],
            'min_weight_kg' => ['required', 'numeric', 'min:0'],
            'max_weight_kg' => ['nullable', 'numeric', 'min:0'],
            'price' => ['required', 'numeric', 'min:0'],
            'price_per_kg' => ['nullable', 'numeric', 'min:0'],
            'is_sample' => ['nullable', 'boolean'],
        ]);

        $rate->update([
            'shipping_method_id' => $request->shipping_method_id,
            'min_weight_kg' => $request->min_weight_kg,
            'max_weight_kg' => $request->max_weight_kg,
            'price' => $request->price,
            'price_per_kg' => $request->input('price_per_kg') ?? 0,
            'is_sample' => $request->boolean('is_sample'),
        ]);

        return redirect()->route('user.shipping.zones.edit', $rate->shipping_zone_id)->with('success', __('Shipping rate updated successfully.'));
    }
}
