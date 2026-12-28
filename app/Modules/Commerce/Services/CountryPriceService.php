<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\PriceCountry;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\Shipping\Services\ShippingCalculatorService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Managing prices by delivery country, shared by the classic panel and the owner web app. */
class CountryPriceService
{
    public function __construct(private ContactService $contacts, private ShippingCalculatorService $shipping, private CountryPricingService $pricing) {}

    /** @return Collection<int, PriceCountry> Sorted by country name */
    public function countries(int $workspace): Collection
    {
        $names = $this->countryNames();

        return PriceCountry::query()->where('workspace_id', $workspace)->withCount('productPrices')->get()
            ->sortBy(fn (PriceCountry $country): string => $names[$country->country_code] ?? $country->country_code)->values();
    }

    /** @param  array{country_code: string, retail_percent: mixed, wholesale_percent: mixed}  $data */
    public function add(int $workspace, array $data): PriceCountry
    {
        $country = PriceCountry::query()->create(['workspace_id' => $workspace, ...$data]);
        RevalidateStorefront::dispatch($workspace, ['all']);

        return $country;
    }

    /** @param  array{retail_percent: mixed, wholesale_percent: mixed}  $data */
    public function update(PriceCountry $country, array $data): void
    {
        $country->update($data);
        RevalidateStorefront::dispatch($country->workspace_id, ['all']);
    }

    public function remove(PriceCountry $country): void
    {
        $country->productPrices()->delete();
        $country->delete();
        RevalidateStorefront::dispatch($country->workspace_id, ['all']);
    }

    /** @return LengthAwarePaginator<int, Product> */
    public function products(int $workspace, string $search): LengthAwarePaginator
    {
        $like = '%'.addcslashes($search, '\\%_').'%';

        return Product::query()->where('workspace_id', $workspace)->where('status', '!=', 'archived')
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('sku', 'like', $like)))
            ->with('primaryMedia')->withMin('variants', 'price')
            ->orderBy('name')->orderBy('id')->paginate(25)->withQueryString();
    }

    /** @param  array<int|string, array{single_piece_price?: mixed, wholesale_price?: mixed, pack_prices?: ?array<int|string, mixed>}>  $rows  By product id */
    public function saveProducts(PriceCountry $country, array $rows): void
    {
        $allowed = Product::query()->where('workspace_id', $country->workspace_id)->whereIn('id', array_keys($rows))->pluck('id');
        DB::transaction(function () use ($country, $rows, $allowed): void {
            foreach ($allowed as $productId) {
                $packs = array_filter($rows[$productId]['pack_prices'] ?? [], fn (mixed $price): bool => filled($price));
                $this->pricing->saveExactPrices($country, $productId, [
                    'single_piece_price' => $rows[$productId]['single_piece_price'] ?? null,
                    'wholesale_price' => $rows[$productId]['wholesale_price'] ?? null,
                    'pack_prices' => $packs !== [] ? $packs : null,
                ]);
            }
        });
        RevalidateStorefront::dispatch($country->workspace_id, ['all']);
    }

    /**
     * Countries checkout can price shipping to, at their own or the USA rate, or null when the store has no
     * retail orders: wholesale prices include shipping.
     *
     * @return Collection<int, string>|null
     */
    public function shippable(int $workspace): ?Collection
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

    /** @return array<string, string> */
    public function countryNames(): array
    {
        return array_map(fn (array $option): string => $option['name'], $this->contacts->countryOptions());
    }
}
