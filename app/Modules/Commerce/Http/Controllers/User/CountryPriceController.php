<?php

namespace App\Modules\Commerce\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\PriceCountryRequest;
use App\Modules\Commerce\Http\Requests\ProductCountryPricesRequest;
use App\Modules\Commerce\Models\PriceCountry;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\CountryPriceService;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CountryPriceController extends Controller
{
    public function __construct(private WorkspaceResolver $workspaces, private CountryPriceService $prices) {}

    public function index(Request $request): View
    {
        $workspace = $this->workspaceId($request);

        return view('commerce::user.country-prices.index', [
            'countries' => $this->prices->countries($workspace),
            'names' => $this->prices->countryNames(),
            'shippable' => $this->prices->shippable($workspace),
        ]);
    }

    public function store(PriceCountryRequest $request): RedirectResponse
    {
        $country = $this->prices->add($this->workspaceId($request), $request->validated());

        return redirect()->route('user.commerce.country-prices.show', $country->id)->with('success', __('Country added. Set exact prices below, or leave them empty to use the percentages.'));
    }

    public function show(Request $request, int $id, CountryPricingService $pricing): View
    {
        $country = $this->find($request, $id);
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 150);
        $products = $this->prices->products($country->workspace_id, $search);

        return view('commerce::user.country-prices.show', [
            'country' => $country,
            'countryName' => $this->prices->countryNames()[$country->country_code] ?? $country->country_code,
            'noShippingRates' => ! ($this->prices->shippable($country->workspace_id)?->contains($country->country_code) ?? true),
            'products' => $products,
            'saved' => $country->productPrices()->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id'),
            'search' => $search,
            'currency' => StoreOrderSetting::forWorkspace($country->workspace_id)->currency,
            'pricing' => $pricing,
        ]);
    }

    public function update(PriceCountryRequest $request, int $id): RedirectResponse
    {
        $this->prices->update($this->find($request, $id), $request->validated());

        return back()->with('success', __('Percentages saved.'));
    }

    public function updateProducts(ProductCountryPricesRequest $request, int $id): RedirectResponse
    {
        $this->prices->saveProducts($this->find($request, $id), $request->validated('products'));

        return back()->with('success', __('Prices saved.'));
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        $this->prices->remove($this->find($request, $id));

        return redirect()->route('user.commerce.country-prices.index')->with('success', __('Country removed. Its customers now pay your normal prices.'));
    }

    private function find(Request $request, int $id): PriceCountry
    {
        return PriceCountry::query()->where('workspace_id', $this->workspaceId($request))->findOrFail($id);
    }

    private function workspaceId(Request $request): int
    {
        return $this->workspaces->current($request->user())->id;
    }
}
