<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\PriceCountry;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Storefront\Services\SmartFitService;
use App\Modules\Contacts\Services\ContactService;
use Illuminate\Support\Str;

/** What the product form needs besides the product itself, shared by the classic panel and the owner web app. */
class ProductFormService
{
    public function __construct(
        protected CatalogSetupService $catalog,
        protected ProductTypeService $productTypes,
        protected ProductService $products,
        protected SmartFitService $smartFit,
        protected ContactService $contacts,
    ) {}

    /**
     * The product type of every category: its layout and its extra fields.
     *
     * @param  iterable<Category>  $categories
     * @return array<int, array{name: string, layout: string, attributes: array<int, array<string, mixed>>}>
     */
    public function typeMap(int $workspaceId, iterable $categories): array
    {
        $map = [];
        foreach ($categories as $category) {
            $type = $this->productTypes->forCategory($category, $workspaceId);
            $map[$category->id] = ['name' => $type->name, 'layout' => $type->layout, 'attributes' => $type->attributes ?? []];
        }

        return $map;
    }

    /**
     * The Smart Fit answers for the form's size step.
     *
     * @return array<string, mixed>
     */
    public function smartFit(Product $product): array
    {
        $answers = $this->smartFit->productSettings($product);

        return [
            ...$answers,
            'guessed' => $answers['group'] === null,
            'group' => $answers['group'] ?? $this->smartFit->guessGroup($product),
            'has_chart' => $product->size_chart !== null,
            'issues' => $product->size_chart !== null ? array_map($this->smartFit->issueText(...), $this->smartFit->issues($product)) : [],
            'store_enabled' => StoreFeatures::smartFitEnabled($product->workspace_id),
        ];
    }

    /**
     * Pack price rows with their exact country prices, plus how each country changes a normal pack price.
     *
     * @return array{rows: list<array<string, mixed>>, countries: list<array{code: string, factor: float}>, names: array<string, string>}
     */
    public function packCountries(Product $product): array
    {
        $setups = PriceCountry::query()->where('workspace_id', $product->workspace_id)
            ->with(['productPrices' => fn ($query) => $query->where('product_id', $product->id)])->orderBy('country_code')->get();

        return [
            'rows' => array_map(fn (array $row): array => [...$row, 'countries' => $setups
                ->mapWithKeys(fn (PriceCountry $setup): array => [$setup->country_code => (string) ($setup->productPrices->first()?->pack_prices[$row['packs']] ?? '')])->all()], $product->packPrices()),
            'countries' => $setups->map(function (PriceCountry $setup) use ($product): array {
                $wholesale = $setup->productPrices->first()?->wholesale_price;

                return ['code' => $setup->country_code, 'factor' => $wholesale !== null && (float) $product->wholesale_price > 0
                    ? (float) $wholesale / (float) $product->wholesale_price
                    : 1 + (float) $setup->wholesale_percent / 100];
            })->all(),
            'names' => array_map(fn (array $option): string => $option['name'], $this->contacts->countryOptions()),
        ];
    }

    /**
     * Creates the variants the product's colors and sizes ask for, and saves the stock counts that were changed.
     * Variants not listed keep their stock.
     *
     * @param  list<array{color?: ?string, size?: ?string, stock: int|string}>  $cells
     * @param  list<string>  $hiddenColors  Colors shoppers cannot buy
     */
    public function saveStock(Product $product, array $cells, array $hiddenColors): Product
    {
        $clean = fn (mixed $value): string => Str::lower(Str::squish((string) $value));
        $stock = collect($cells)->mapWithKeys(fn (array $cell): array => [$clean($cell['color'] ?? '').'|'.$clean($cell['size'] ?? '') => (int) $cell['stock']]);
        $hidden = array_map($clean, $hiddenColors);

        $variants = array_map(function (array $variant) use ($clean, $stock, $hidden): array {
            $color = $clean($variant['attributes']['color'] ?? '');
            $variant['stock_quantity'] = $stock[$color.'|'.$clean($variant['attributes']['size'] ?? '')] ?? $variant['stock_quantity'];
            if ($color !== '') {
                $variant['status'] = in_array($color, $hidden, true) ? 'inactive' : 'active';
            }

            return $variant;
        }, $this->products->variantPreview($product));

        return $this->products->updateVariants($product, $variants);
    }
}
