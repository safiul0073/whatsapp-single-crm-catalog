<?php

namespace App\Modules\Commerce\Models;

use App\Modules\Commerce\Services\LowStockAlertService;
use App\Modules\Media\Models\Media;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class ProductVariant extends Model
{
    /** Meta rejects catalog items whose ID is longer than this. */
    public const META_RETAILER_ID_LIMIT = 100;

    protected $table = 'commerce_product_variants';

    protected $fillable = [
        'workspace_id',
        'product_id',
        'color_id',
        'media_id',
        'sku',
        'meta_retailer_id',
        'size',
        'attributes',
        'price',
        'compare_at_price',
        'cost_price',
        'stock_quantity',
        'weight_kg',
        'package_dimensions',
        'status',
    ];

    /** The cost price is internal: it must never appear in customer-facing responses. */
    protected $hidden = ['cost_price'];

    protected static function booted(): void
    {
        static::updated(function (ProductVariant $variant): void {
            if ($variant->wasChanged('stock_quantity')) {
                app(LowStockAlertService::class)->check($variant, (int) $variant->stock_quantity < (int) $variant->getOriginal('stock_quantity'));
            }
        });
    }

    protected function casts(): array
    {
        return ['attributes' => 'array', 'package_dimensions' => 'array', 'price' => 'decimal:4', 'compare_at_price' => 'decimal:4', 'cost_price' => 'decimal:4', 'stock_quantity' => 'integer', 'low_stock_notified_at' => 'datetime', 'weight_kg' => 'decimal:3'];
    }

    /**
     * Shortens long IDs with a hash so sizes and colors sharing a long prefix keep different Meta IDs.
     */
    public static function metaRetailerId(string $value): string
    {
        if (mb_strlen($value) <= self::META_RETAILER_ID_LIMIT) {
            return $value;
        }

        return Str::substr($value, 0, self::META_RETAILER_ID_LIMIT - 9).'-'.Str::upper(substr(md5($value), 0, 8));
    }

    /**
     * Units a shopper can still buy: stock minus units held by open reservations.
     */
    public function availableQuantity(int $reserved = 0): int
    {
        if ($this->status !== 'active') {
            return 0;
        }

        return max(0, (int) $this->stock_quantity - $reserved);
    }

    /**
     * Units currently held by unexpired order reservations, keyed by variant id.
     *
     * @param  iterable<int, int>  $variantIds
     * @return array<int, int>
     */
    public static function reservedQuantities(iterable $variantIds): array
    {
        $ids = collect($variantIds)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return OrderReservation::query()
            ->whereIn('variant_id', $ids)
            ->where('state', 'reserved')
            ->where('expires_at', '>', now())
            ->groupBy('variant_id')
            ->selectRaw('variant_id, SUM(quantity) as reserved_quantity')
            ->pluck('reserved_quantity', 'variant_id')
            ->map(fn ($quantity): int => (int) $quantity)
            ->all();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function color(): BelongsTo
    {
        return $this->belongsTo(ProductColor::class, 'color_id');
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'variant_id');
    }
}
