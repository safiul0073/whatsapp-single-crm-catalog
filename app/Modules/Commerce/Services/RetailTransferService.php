<?php

namespace App\Modules\Commerce\Services;

use App\Modules\AuditLog\Services\AuditLogService;
use App\Modules\Commerce\Models\InventoryMovement;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductMedia;
use App\Modules\Commerce\Models\ProductOption;
use App\Modules\Commerce\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Moves leftover wholesale sizes that no longer fill a size-ratio pack into a retail-only copy of the product,
 * so they can be sold per piece (and in custom order boxes) at their own price and weight.
 */
class RetailTransferService
{
    public function __construct(protected InventoryService $inventory, protected AuditLogService $audit) {}

    /**
     * @param  list<array{variant_id: int, quantity: int, price: string|float|int, weight_kg: string|float|int}>  $sizes
     */
    public function move(Product $source, string $color, array $sizes, ?int $userId, string $idempotencyKey): Product
    {
        return DB::transaction(function () use ($source, $color, $sizes, $userId, $idempotencyKey): Product {
            $source = Product::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();
            if ($source->retail_source_product_id !== null) {
                throw ValidationException::withMessages(['color' => __('This product is already a retail copy.')]);
            }
            $firstKey = 'manual:'.$source->workspace_id.':'.$idempotencyKey.':out:'.$sizes[0]['variant_id'];
            if (InventoryMovement::query()->where('idempotency_key', $firstKey)->exists() && $source->retailCopy) {
                return $source->retailCopy;
            }

            $variants = $source->variants()->where('status', '!=', 'archived')->with('color')->lockForUpdate()->get()
                ->filter(fn (ProductVariant $variant): bool => $this->inventory->colorLabel($variant) === $color)
                ->keyBy('id');
            if ($variants->isEmpty()) {
                throw ValidationException::withMessages(['color' => __('This color is no longer on the product.')]);
            }
            $reserved = ProductVariant::reservedQuantities($variants->keys());
            foreach ($sizes as $index => $size) {
                $variant = $variants->get((int) $size['variant_id']);
                if (! $variant) {
                    throw ValidationException::withMessages(["sizes.{$index}.variant_id" => __('This size does not belong to :color.', ['color' => $color])]);
                }
                $available = $variant->availableQuantity((int) ($reserved[$variant->id] ?? 0));
                if ((int) $size['quantity'] > $available) {
                    throw ValidationException::withMessages(["sizes.{$index}.quantity" => __(':sku has only :count available to move.', ['sku' => $variant->sku, 'count' => $available])]);
                }
            }

            $copy = $source->retailCopy()->lockForUpdate()->first() ?? $this->createCopy($source);
            $sourceColor = $variants->first()->color;
            $copyColor = $this->copyColor($source, $copy, $sourceColor, $color);
            $moved = [];
            foreach ($sizes as $size) {
                $from = $variants->get((int) $size['variant_id']);
                $to = $this->copyVariant($copy, $copyColor, $from, $size);
                $note = __('Moved to retail: :from → :to', ['from' => $from->sku, 'to' => $to->sku]);
                $this->inventory->adjust($from, 'add', -1 * (int) $size['quantity'], 'retail_transfer', $note, $userId, $idempotencyKey.':out:'.$from->id);
                $this->inventory->adjust($to, 'add', (int) $size['quantity'], 'retail_transfer', $note, $userId, $idempotencyKey.':in:'.$to->id);
                $moved[] = ['from' => $from->id, 'to' => $to->id, 'quantity' => (int) $size['quantity']];
            }
            $this->syncOptions($copy);

            $this->audit->logCustom('commerce.product.moved_to_retail', ['product_id' => $source->id, 'retail_product_id' => $copy->id, 'color' => $color, 'moved' => $moved]);

            return $copy->fresh();
        });
    }

    protected function createCopy(Product $source): Product
    {
        $copy = $source->replicate(['slug', 'sku', 'published_at', 'rating', 'reviews_count']);
        $copy->fill([
            'retail_source_product_id' => $source->id,
            'slug' => $this->uniqueSlug($source->workspace_id, $source->slug.'-retail'),
            'sku' => $source->sku ? $source->sku.'-R' : null,
            'selling_mode' => 'retail',
            'ws_enabled' => false,
            'ws_size_ratios' => null,
            'ws_pack_prices' => null,
            'single_piece_price' => null,
            'wholesale_price' => null,
            'status' => 'active',
            'visibility' => 'published',
        ]);
        $copy->published_at = now();
        $copy->save();

        return $copy;
    }

    protected function copyColor(Product $source, Product $copy, ?ProductColor $sourceColor, string $label): ?ProductColor
    {
        if (! $sourceColor) {
            return null;
        }
        $existing = $copy->colors()->where('name', $sourceColor->name)->first();
        if ($existing) {
            return $existing;
        }
        $color = $sourceColor->replicate();
        $color->fill(['product_id' => $copy->id, 'position' => (int) $copy->colors()->max('position') + 1])->save();

        ProductMedia::query()->where('product_id', $source->id)->where('color_id', $sourceColor->id)->get()
            ->each(function (ProductMedia $media) use ($copy, $color): void {
                ProductMedia::query()->firstOrCreate(['product_id' => $copy->id, 'media_id' => $media->media_id], [
                    ...$media->only(['workspace_id', 'media_type', 'role', 'alt_text', 'position', 'is_primary']),
                    'color_id' => $color->id,
                ]);
            });
        if ($copy->primary_media_id && ! ProductMedia::query()->where('product_id', $copy->id)->where('media_id', $copy->primary_media_id)->exists()) {
            $primary = ProductMedia::query()->where('product_id', $source->id)->where('media_id', $copy->primary_media_id)->first();
            if ($primary) {
                ProductMedia::query()->create([...$primary->only(['workspace_id', 'media_id', 'media_type', 'role', 'alt_text', 'position', 'is_primary']), 'product_id' => $copy->id, 'color_id' => null]);
            }
        }

        return $color;
    }

    /**
     * @param  array{price: string|float|int, weight_kg: string|float|int}  $size
     */
    protected function copyVariant(Product $copy, ?ProductColor $color, ProductVariant $from, array $size): ProductVariant
    {
        $variant = $copy->variants()->where('color_id', $color?->id)->where('size', $from->size)->first();
        if (! $variant) {
            $variant = $from->replicate(['stock_quantity', 'low_stock_notified_at']);
            $variant->fill([
                'product_id' => $copy->id,
                'color_id' => $color?->id,
                'sku' => $this->uniqueSku($copy->workspace_id, $from->sku.'-R'),
                'stock_quantity' => 0,
            ]);
            $variant->meta_retailer_id = ProductVariant::metaRetailerId($variant->sku);
        }
        $variant->fill(['price' => $size['price'], 'weight_kg' => $size['weight_kg'], 'status' => 'active'])->save();

        return $variant;
    }

    /**
     * Keeps the copy's Color and Size options in step with its variants, so the storefront can build its pickers.
     */
    protected function syncOptions(Product $copy): void
    {
        $variants = $copy->variants()->where('status', '!=', 'archived')->get();
        $values = [
            'color' => ['Color', $copy->colors()->orderBy('position')->pluck('name')->filter()->values()->all()],
            'size' => ['Size', $variants->pluck('size')->filter()->unique()->values()->all()],
        ];
        foreach ($values as $code => [$name, $list]) {
            if ($list === []) {
                continue;
            }
            $option = ProductOption::query()->firstOrCreate(['product_id' => $copy->id, 'code' => $code], ['workspace_id' => $copy->workspace_id, 'name' => $name, 'position' => $code === 'color' ? 0 : 1]);
            foreach ($list as $position => $value) {
                $option->values()->firstOrCreate(['value' => $value], ['workspace_id' => $copy->workspace_id, 'position' => $position]);
            }
        }
    }

    protected function uniqueSlug(int $workspaceId, string $value): string
    {
        $base = Str::slug($value) ?: 'product-retail';
        $slug = $base;
        $suffix = 2;
        while (Product::query()->where('workspace_id', $workspaceId)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    public function uniqueSku(int $workspaceId, string $value): string
    {
        $sku = Str::limit($value, 120, '');
        $suffix = 2;
        while (ProductVariant::query()->where('workspace_id', $workspaceId)->where(fn ($query) => $query->where('sku', $sku)->orWhere('meta_retailer_id', $sku))->exists()) {
            $sku = Str::limit($value, 115, '').'-'.$suffix++;
        }

        return $sku;
    }
}
