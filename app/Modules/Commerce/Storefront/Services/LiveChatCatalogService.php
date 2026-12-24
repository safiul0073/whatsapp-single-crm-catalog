<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The products an agent can pick in Live Chat: to show in the chat or an email, or to put in an offer.
 */
class LiveChatCatalogService
{
    public function __construct(
        protected PackSelectionService $packs,
        protected CountryPricingService $pricing,
        protected StorefrontUrl $urls,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function search(int $workspaceId, string $search): array
    {
        $like = '%'.addcslashes($search, '\\%_').'%';
        $products = $this->visible($workspaceId)
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhereHas('variants', fn (Builder $v) => $v->where('sku', 'like', $like))))
            ->with(['variants' => fn ($q) => $q->where('status', 'active'), 'variants.color', 'variants.media', 'colors.swatchMedia', 'options.values'])
            ->orderBy('name')->limit(20)->get()
            ->filter(fn (Product $product): bool => $product->variants->isNotEmpty() && ($product->isRetailEnabled() || $product->isWholesaleEnabled()));
        $reserved = ProductVariant::reservedQuantities($products->flatMap->variants->pluck('id'));

        return $products->map(fn (Product $product): array => [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'image_url' => $this->image($product),
            'price' => $product->single_piece_price,
            'price_label' => $this->priceLabel($product),
            'variants' => $product->isRetailEnabled() ? $product->variants->map(fn (ProductVariant $variant): array => $this->variant($product, $variant, (int) ($reserved[$variant->id] ?? 0)))->values()->all() : [],
            'wholesale' => $this->wholesale($product),
        ])->values()->all();
    }

    /**
     * What a product card shows, priced for the visitor's country, in the order the agent picked.
     *
     * @param  list<int>  $ids
     * @return Collection<int, array{product_id: int, title: string, image: string|null, price: string, url: string}>
     */
    public function cards(StorefrontVisitor $visitor, array $ids): Collection
    {
        return $this->present($visitor->workspace_id, $visitor->country_code, $ids);
    }

    /**
     * The store's newest products as cards, priced for the customer's country.
     *
     * @return Collection<int, array{product_id: int, title: string, image: string|null, price: string, url: string}>
     */
    public function newest(int $workspaceId, ?string $country, int $limit): Collection
    {
        return $this->present($workspaceId, $country, $this->visible($workspaceId)->latest('id')->limit($limit)->pluck('id')->all());
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, array{product_id: int, title: string, image: string|null, price: string, url: string}>
     */
    private function present(int $workspaceId, ?string $country, array $ids): Collection
    {
        $products = $this->visible($workspaceId)->with(['variants' => fn ($q) => $q->where('status', 'active')])->whereIn('id', $ids)->get()->keyBy('id');

        return $this->pricing->during($country, fn (): Collection => collect($ids)
            ->map(fn (int $id): ?Product => $products->get($id))->filter()
            ->map(fn (Product $product): array => [
                'product_id' => $product->id,
                'title' => $product->name,
                'image' => $this->image($product),
                'price' => $this->priceLabel($this->pricing->product($product)),
                'url' => $this->urls->product($product->workspace_id, $product->slug),
            ])->values());
    }

    /**
     * @return Builder<Product>
     */
    private function visible(int $workspaceId): Builder
    {
        return Product::query()->with('primaryMedia', 'tierPrices')->where('workspace_id', $workspaceId)->where('status', 'active')->where('visibility', 'published');
    }

    private function image(Product $product): ?string
    {
        return $product->primaryMedia?->isImage() ? $product->primaryMedia->url : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function variant(Product $product, ProductVariant $variant, int $reserved): array
    {
        $color = $variant->color?->display_name ?? $variant->color?->name;
        $size = $variant->size ?: ($variant->attributes['size'] ?? null);

        return [
            'id' => $variant->id,
            'label' => collect([$color, $size, $variant->sku])->filter()->implode(' · '),
            'color' => $color,
            'size' => $size,
            'image_url' => $variant->media?->isImage() ? $variant->media->url : null,
            'price' => $product->single_piece_price ?? $variant->price,
            'available' => $variant->availableQuantity($reserved),
        ];
    }

    /**
     * The packs a wholesale buyer can order: one row per color, with its sizes and packs in stock.
     *
     * @return array{minimum: string, colors: list<array<string, mixed>>}|null
     */
    private function wholesale(Product $product): ?array
    {
        if (! $product->isWholesaleEnabled()) {
            return null;
        }
        $ratios = $product->getEffectiveSizeRatios();
        $multiplier = max(1, (int) $product->ws_ratio_multiplier);
        $available = (array) $this->packs->wholeLot($product)['packs'];
        $colors = $product->colors->map(function (ProductColor $color) use ($ratios, $multiplier, $available): ?array {
            $sizes = array_filter($ratios[$color->id] ?? [], fn ($quantity): bool => (int) $quantity > 0);

            return $sizes === [] ? null : [
                'id' => $color->id,
                'name' => $color->display_name ?? $color->name,
                'image_url' => $color->swatchMedia?->isImage() ? $color->swatchMedia->url : null,
                'pieces' => array_sum($sizes) * $multiplier,
                'sizes' => collect($sizes)->map(fn ($quantity, $size): string => $size.' × '.((int) $quantity * $multiplier))->implode(', '),
                'available' => (int) ($available[$color->id] ?? 0),
            ];
        })->filter()->values()->all();

        return $colors === [] ? null : [
            'minimum' => $product->usesPackPricing()
                ? trans_choice('Minimum :count pack|Minimum :count packs', $product->minimumPacks())
                : trans_choice('Minimum :count piece|Minimum :count pieces', max(1, (int) $product->ws_main_moq)),
            'colors' => $colors,
        ];
    }

    private function priceLabel(Product $product): string
    {
        $settings = StoreOrderSetting::forWorkspace($product->workspace_id);
        $workspaceId = $product->workspace_id;
        $currency = once(fn (): string => StoreOrderSetting::catalogCurrency($workspaceId));
        $money = fn ($amount): string => $currency.' '.OrderMoney::decimal(OrderMoney::minor($amount, $settings->precision()), $settings->precision());
        if ($product->isRetailEnabled()) {
            $price = $product->single_piece_price ?? $product->variants->min('price');

            return $price > 0 ? $money($price) : '';
        }
        if ($product->usesPackPricing()) {
            $row = $product->packPrices()[0];

            return trans_choice(':price for :count pack|:price for :count packs', $row['packs'], ['price' => $money($row['price'])]);
        }
        $price = $product->tierPrices->sortBy('min_quantity')->first()?->unit_price ?? $product->wholesale_price;

        return $price > 0 ? __(':price per piece', ['price' => $money($price)]) : '';
    }
}
