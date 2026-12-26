<?php

namespace App\Modules\Commerce\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\PriceCountryRequest;
use App\Modules\Commerce\Http\Requests\ProductCountryPricesRequest;
use App\Modules\Commerce\Models\PriceCountry;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Services\ShippingCalculatorService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CountryPriceController extends Controller
{
    public function __construct(private WorkspaceResolver $workspaces, private ContactService $contacts, private ShippingCalculatorService $shipping) {}

    public function index(Request $request): View
    {
        $workspace = $this->workspaceId($request);
        $names = $this->countryNames();

        return view('commerce::user.country-prices.index', [
            'countries' => PriceCountry::query()->where('workspace_id', $workspace)->withCount('productPrices')->get()
                ->sortBy(fn (PriceCountry $country): string => $names[$country->country_code] ?? $country->country_code)->values(),
            'names' => $names,
            'shippable' => $this->shippableCountries($workspace),
        ]);
    }

    public function store(PriceCountryRequest $request): RedirectResponse
    {
        $workspace = $this->workspaceId($request);
        $country = PriceCountry::query()->create(['workspace_id' => $workspace, ...$request->validated()]);
        RevalidateStorefront::dispatch($workspace, ['all']);

        return redirect()->route('user.commerce.country-prices.show', $country->id)->with('success', __('Country added. Set exact prices below, or leave them empty to use the percentages.'));
    }

    public function show(Request $request, int $id, CountryPricingService $pricing): View
    {
        $country = $this->find($request, $id);
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 150);
        $like = '%'.addcslashes($search, '\\%_').'%';
        $products = Product::query()->where('workspace_id', $country->workspace_id)->where('status', '!=', 'archived')
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('sku', 'like', $like)))
            ->with('primaryMedia')->withMin('variants', 'price')
            ->orderBy('name')->orderBy('id')->paginate(25)->withQueryString();

        return view('commerce::user.country-prices.show', [
            'country' => $country,
            'countryName' => $this->countryNames()[$country->country_code] ?? $country->country_code,
            'noShippingRates' => ! ($this->shippableCountries($country->workspace_id)?->contains($country->country_code) ?? true),
            'products' => $products,
            'saved' => $country->productPrices()->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id'),
            'search' => $search,
            'currency' => StoreOrderSetting::forWorkspace($country->workspace_id)->currency,
            'pricing' => $pricing,
        ]);
    }

    public function update(PriceCountryRequest $request, int $id): RedirectResponse
    {
        $country = $this->find($request, $id);
        $country->update($request->validated());
        RevalidateStorefront::dispatch($country->workspace_id, ['all']);

        return back()->with('success', __('Percentages saved.'));
    }

    public function updateProducts(ProductCountryPricesRequest $request, int $id, CountryPricingService $pricing): RedirectResponse
    {
        $country = $this->find($request, $id);
        $rows = $request->validated('products');
        $allowed = Product::query()->where('workspace_id', $country->workspace_id)->whereIn('id', array_keys($rows))->pluck('id');
        DB::transaction(function () use ($country, $rows, $allowed, $pricing): void {
            foreach ($allowed as $productId) {
                $packs = array_filter($rows[$productId]['pack_prices'] ?? [], fn (mixed $price): bool => filled($price));
                $pricing->saveExactPrices($country, $productId, [
                    'single_piece_price' => $rows[$productId]['single_piece_price'] ?? null,
                    'wholesale_price' => $rows[$productId]['wholesale_price'] ?? null,
                    'pack_prices' => $packs !== [] ? $packs : null,
                ]);
            }
        });
        RevalidateStorefront::dispatch($country->workspace_id, ['all']);

        return back()->with('success', __('Prices saved.'));
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        $country = $this->find($request, $id);
        $country->productPrices()->delete();
        $country->delete();
        RevalidateStorefront::dispatch($country->workspace_id, ['all']);

        return redirect()->route('user.commerce.country-prices.index')->with('success', __('Country removed. Its customers now pay your normal prices.'));
    }

    private function find(Request $request, int $id): PriceCountry
    {
        return PriceCountry::query()->where('workspace_id', $this->workspaceId($request))->findOrFail($id);
    }

    /**
     * Countries checkout can price shipping to, at their own or the USA rate, or null when the store has no
     * retail orders: wholesale prices include shipping.
     *
     * @return Collection<int, string>|null
     */
    private function shippableCountries(int $workspace): ?Collection
    {
        if (! StoreFeatures::retailEnabled($workspace)) {
            return null;
        }
        $countries = $this->shipping->countriesWithRates($workspace, StoreOrderSetting::forWorkspace($workspace)->currency);
        if (! $countries->contains(ShippingCalculatorService::FALLBACK_COUNTRY) || ! ShippingCalculatorService::usesUsaFallback(Workspace::query()->findOrFail($workspace))) {
            return $countries;
        }

        return collect(array_keys($this->countryNames()))->diff($this->shipping->switchedOffCountries($workspace))->values();
    }

    private function workspaceId(Request $request): int
    {
        return $this->workspaces->current($request->user())->id;
    }

    /**
     * @return array<string, string>
     */
    private function countryNames(): array
    {
        return array_map(fn (array $option): string => $option['name'], $this->contacts->countryOptions());
    }
}
