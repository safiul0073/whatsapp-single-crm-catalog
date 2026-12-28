<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\PriceCountryRequest;
use App\Modules\Commerce\Http\Requests\ProductCountryPricesRequest;
use App\Modules\Commerce\Models\PriceCountry;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductCountryPrice;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\CountryPriceService;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Services\OwnerProductPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Prices by delivery country in the owner web app. */
class OwnerCountryPriceController extends Controller
{
    public function __construct(protected CountryPriceService $prices, protected CountryPricingService $pricing, protected OwnerProductPresenter $presenter) {}

    public function index(Request $request): JsonResponse
    {
        $storeId = $this->storeId($request);
        $shippable = $this->prices->shippable($storeId);

        return response()->json([
            'data' => $this->prices->countries($storeId)->map(fn (PriceCountry $country): array => [
                ...$this->country($country),
                'exact_products' => (int) $country->product_prices_count,
                'can_ship' => $shippable?->contains($country->country_code) ?? true,
            ]),
            'meta' => ['countries' => $this->prices->countryNames()],
        ]);
    }

    public function show(Request $request, string $workspace, int $id): JsonResponse
    {
        $country = $this->find($request, $id);
        $products = $this->prices->products($country->workspace_id, mb_substr(trim((string) $request->query('search', '')), 0, 150));
        $saved = $country->productPrices()->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id');

        return response()->json([
            'data' => $products->getCollection()->map(fn (Product $product): array => $this->product($country, $product, $saved->get($product->id)))->values(),
            'meta' => [
                'country' => [...$this->country($country), 'can_ship' => $this->prices->shippable($country->workspace_id)?->contains($country->country_code) ?? true],
                'currency' => StoreOrderSetting::forWorkspace($country->workspace_id)->currency,
                'shipping_url' => $request->user()->can('shipping.manage') ? route('user.shipping.index') : null,
                'page' => $products->currentPage(),
                'pages' => $products->lastPage(),
                'from' => $products->firstItem(),
                'to' => $products->lastItem(),
                'total' => $products->total(),
            ],
        ]);
    }

    public function store(PriceCountryRequest $request): JsonResponse
    {
        $country = $this->prices->add($this->storeId($request), $request->validated());

        return response()->json(['message' => __('Country added.'), 'data' => ['id' => $country->id]], 201);
    }

    public function update(PriceCountryRequest $request, string $workspace, int $id): JsonResponse
    {
        $this->prices->update($this->find($request, $id), $request->validated());

        return response()->json(['message' => __('Percentages saved.')]);
    }

    public function updateProducts(ProductCountryPricesRequest $request, string $workspace, int $id): JsonResponse
    {
        $this->prices->saveProducts($this->find($request, $id), $request->validated('products'));

        return response()->json(['message' => __('Prices saved.')]);
    }

    public function destroy(Request $request, string $workspace, int $id): JsonResponse
    {
        $this->prices->remove($this->find($request, $id));

        return response()->json(['message' => __('Country removed. Its customers now pay your normal prices.')]);
    }

    /** @return array<string, mixed> */
    private function country(PriceCountry $country): array
    {
        return [
            'id' => $country->id,
            'code' => $country->country_code,
            'name' => $this->prices->countryNames()[$country->country_code] ?? $country->country_code,
            'retail_percent' => (float) $country->retail_percent,
            'wholesale_percent' => (float) $country->wholesale_percent,
        ];
    }

    /**
     * What a product costs normally and in this country. "automatic" is the price from the percentages, "exact" the one typed by the owner.
     *
     * @return array<string, mixed>
     */
    private function product(PriceCountry $country, Product $product, ?ProductCountryPrice $saved): array
    {
        $retail = in_array($product->selling_mode, ['retail', 'both'], true) ? $product->single_piece_price ?? $product->variants_min_price : null;
        $sellsWholesale = in_array($product->selling_mode, ['wholesale', 'both'], true);
        $wholesale = $sellsWholesale ? $product->wholesale_price : null;
        $moved = $saved?->wholesale_price && (float) $product->wholesale_price > 0 ? (float) $saved->wholesale_price / (float) $product->wholesale_price : null;

        return [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'image_url' => $product->primaryMedia?->isImage() ? $product->primaryMedia->thumbnail_url : null,
            'retail' => $retail === null ? null : ['normal' => $this->presenter->amount($retail), 'automatic' => $this->pricing->retailPercentPrice($country, $retail)],
            'wholesale' => $wholesale === null ? null : ['normal' => $this->presenter->amount($wholesale), 'automatic' => $this->pricing->wholesalePercentPrice($country, $wholesale)],
            'packs' => array_map(fn (array $pack): array => [
                'packs' => $pack['packs'],
                'normal' => $this->presenter->amount($pack['price']),
                'automatic' => $moved ? number_format((float) $pack['price'] * $moved, 2, '.', '') : $this->pricing->wholesalePercentPrice($country, $pack['price']),
            ], $sellsWholesale && $product->usesPackPricing() ? $product->packPrices() : []),
            'exact' => [
                'single_piece_price' => $this->presenter->amount($saved?->single_piece_price),
                'wholesale_price' => $this->presenter->amount($saved?->wholesale_price),
                'pack_prices' => (object) array_map($this->presenter->amount(...), $saved?->pack_prices ?? []),
            ],
        ];
    }

    private function find(Request $request, int $id): PriceCountry
    {
        return PriceCountry::query()->where('workspace_id', $this->storeId($request))->findOrFail($id);
    }

    private function storeId(Request $request): int
    {
        return (int) $request->attributes->get('mobile_workspace_id');
    }
}
