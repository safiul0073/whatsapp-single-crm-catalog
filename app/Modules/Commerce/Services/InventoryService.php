<?php

namespace App\Modules\Commerce\Services;

use App\Models\User;
use App\Modules\Commerce\Models\InventoryMovement;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    /** Why an owner changed stock by hand. */
    public const ADJUSTMENT_TYPES = ['restock', 'correction', 'damaged', 'returned', 'other'];

    /**
     * Sets a variant's stock to an exact level ("set") or moves it by a signed amount ("add"), and records the
     * change in the inventory ledger. A repeated idempotency key returns the variant without changing it again.
     */
    public function adjust(ProductVariant $variant, string $mode, int $quantity, string $type, ?string $note, ?int $userId, string $idempotencyKey): ProductVariant
    {
        return DB::transaction(function () use ($variant, $mode, $quantity, $type, $note, $userId, $idempotencyKey): ProductVariant {
            $locked = ProductVariant::query()->whereKey($variant->id)->lockForUpdate()->firstOrFail();
            $key = 'manual:'.$locked->workspace_id.':'.$idempotencyKey;
            if (InventoryMovement::query()->where('idempotency_key', $key)->exists()) {
                return $locked;
            }

            $before = (int) $locked->stock_quantity;
            $after = $mode === 'set' ? $quantity : $before + $quantity;
            if ($after < 0) {
                throw ValidationException::withMessages(['quantity' => __('Stock cannot go below zero. :sku has :count on hand.', ['sku' => $locked->sku, 'count' => $before])]);
            }
            if ($after === $before) {
                return $locked;
            }

            InventoryMovement::query()->create([
                'workspace_id' => $locked->workspace_id, 'variant_id' => $locked->id, 'quantity_delta' => $after - $before,
                'reason' => 'manual_adjustment', 'idempotency_key' => $key,
                'metadata' => ['type' => $type, 'before' => $before, 'after' => $after, 'note' => $note, 'user_id' => $userId],
            ]);
            $locked->update(['stock_quantity' => $after]);

            return $locked;
        });
    }

    /**
     * Records stock levels an owner changed from the product editor, so the variant history stays complete.
     *
     * @param  array<int, int>  $before  variant id => stock before the edit
     */
    public function recordProductEdits(int $workspaceId, array $before, ?int $userId): void
    {
        if ($before === []) {
            return;
        }
        $current = ProductVariant::query()->whereIn('id', array_keys($before))->pluck('stock_quantity', 'id');
        foreach ($before as $variantId => $previous) {
            $after = (int) ($current[$variantId] ?? $previous);
            if ($after === (int) $previous) {
                continue;
            }
            InventoryMovement::query()->create([
                'workspace_id' => $workspaceId, 'variant_id' => $variantId, 'quantity_delta' => $after - (int) $previous,
                'reason' => 'product_edit', 'idempotency_key' => 'edit:'.Str::uuid(),
                'metadata' => ['before' => (int) $previous, 'after' => $after, 'user_id' => $userId],
            ]);
        }
    }

    /**
     * Stock changes for one variant, newest first. Reservation bookkeeping rows (no stock change) are left out.
     *
     * @return Collection<int, InventoryMovement>
     */
    public function movements(ProductVariant $variant, int $limit = 50): Collection
    {
        return InventoryMovement::query()
            ->where('workspace_id', $variant->workspace_id)
            ->where('variant_id', $variant->id)
            ->where('quantity_delta', '!=', 0)
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * One product's live variants laid out as a color x size grid, like the product editor's inventory step.
     * A product without colors gets a single unnamed row; without sizes a single unnamed column.
     *
     * @return array{colors: list<array{name: string, hex: ?string, color_id: ?int, pack: ?array<int|string, int>, pack_fulfillable: ?bool}>, sizes: list<string>, cells: array<int, array<int, array<string, mixed>|null>>, total: int}
     */
    public function matrix(Product $product): array
    {
        $threshold = $this->threshold($product->workspace_id);
        $variants = $product->variants()->where('status', '!=', 'archived')->with('color:id,name,hex_code')->orderBy('id')->get();
        $packSizes = $this->packSizes($product);
        $reserved = ProductVariant::reservedQuantities($variants->pluck('id'));
        $colors = [];
        $sizes = [];
        $cells = [];
        foreach ($variants as $variant) {
            $color = $this->colorLabel($variant);
            $size = (string) ($variant->size ?? ($variant->attributes['size'] ?? ''));
            $ci = array_search($color, array_column($colors, 'name'), true);
            if ($ci === false) {
                $colors[] = ['name' => $color, 'hex' => $variant->color?->hex_code, 'color_id' => $variant->color_id, 'pack' => $packSizes[$variant->color_id] ?? null, 'pack_fulfillable' => null];
                $ci = count($colors) - 1;
            }
            $si = array_search($size, $sizes, true);
            if ($si === false) {
                $sizes[] = $size;
                $si = count($sizes) - 1;
            }
            $stock = (int) $variant->stock_quantity;
            $held = $reserved[$variant->id] ?? 0;
            $cells[$ci][$si] = [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'stock' => $stock,
                'reserved' => $held,
                'available' => $variant->availableQuantity($held),
                'active' => $variant->status === 'active',
                'status' => $this->status($stock, $threshold),
                'adjust_url' => route('user.commerce.inventory.adjust', $variant),
                'history_url' => route('user.commerce.inventory.history', $variant),
                'retail_price' => (string) ($product->single_piece_price ?? $variant->price),
                'weight_kg' => (string) ($variant->weight_kg ?? $product->default_unit_weight_kg),
            ];
        }
        foreach ($colors as $ci => $color) {
            if ($color['pack'] === null) {
                continue;
            }
            $available = [];
            foreach ($cells[$ci] as $si => $cell) {
                $available[$sizes[$si]] = $cell['available'];
            }
            $colors[$ci]['pack_fulfillable'] = $this->packsFrom($color['pack'], $available) > 0;
        }
        foreach (array_keys($colors) as $ci) {
            foreach (array_keys($sizes) as $si) {
                $cells[$ci][$si] ??= null;
            }
            ksort($cells[$ci]);
        }

        return ['colors' => $colors, 'sizes' => $sizes, 'cells' => $cells, 'total' => (int) $variants->sum('stock_quantity')];
    }

    /**
     * Pieces of each size in one wholesale pack, per color id. Empty when the product is not sold wholesale.
     *
     * @return array<int, array<int|string, int>>
     */
    public function packSizes(Product $product): array
    {
        if (! $product->isWholesaleEnabled()) {
            return [];
        }
        $multiplier = max(1, (int) $product->ws_ratio_multiplier);

        return collect($product->getEffectiveSizeRatios())
            ->map(fn (array $ratio): array => array_map(
                fn ($quantity): int => (int) $quantity * $multiplier,
                array_filter($ratio, fn ($quantity): bool => (int) $quantity > 0),
            ))
            ->filter()
            ->all();
    }

    /**
     * Full packs the product's loaded variants can still fill, and how many colors cannot fill even one.
     * Null when the product is not sold in packs.
     *
     * @param  array<int, int>  $reserved  units held per variant id
     * @return array{packs: int, broken: int}|null
     */
    public function packStock(Product $product, array $reserved): ?array
    {
        $packSizes = $this->packSizes($product);
        $packs = [];
        foreach ($product->variants->groupBy('color_id') as $colorId => $variants) {
            if (! isset($packSizes[$colorId])) {
                continue;
            }
            $available = $variants->mapWithKeys(fn (ProductVariant $variant): array => [
                (string) ($variant->size ?? ($variant->attributes['size'] ?? '')) => $variant->availableQuantity($reserved[$variant->id] ?? 0),
            ])->all();
            $packs[] = $this->packsFrom($packSizes[$colorId], $available);
        }

        return $packs === [] ? null : ['packs' => array_sum($packs), 'broken' => count(array_keys($packs, 0, true))];
    }

    /**
     * @param  array<int|string, int>  $pack  pieces per size in one pack
     * @param  array<int|string, int>  $available  sellable pieces per size
     */
    protected function packsFrom(array $pack, array $available): int
    {
        return (int) collect($pack)->map(fn (int $quantity, int|string $size): int => intdiv($available[$size] ?? 0, $quantity))->min();
    }

    /**
     * The color a variant is grouped under in the stock matrix.
     */
    public function colorLabel(ProductVariant $variant): string
    {
        return (string) ($variant->attributes['color'] ?? $variant->color?->name ?? '');
    }

    public function threshold(int $workspaceId): int
    {
        return max(0, (int) StoreOrderSetting::forWorkspace($workspaceId)->low_stock_threshold);
    }

    /**
     * Narrows a variant query to one stock state: "out" (none left), "low" (at or under the threshold) or "in".
     *
     * @param  Builder<ProductVariant>  $query
     * @return Builder<ProductVariant>
     */
    public function whereStatus(Builder $query, string $status, int $threshold): Builder
    {
        return match ($status) {
            'out' => $query->where('stock_quantity', '<=', 0),
            'low' => $query->where('stock_quantity', '>', 0)->where('stock_quantity', '<=', $threshold),
            'in' => $query->where('stock_quantity', '>', $threshold),
            default => $query,
        };
    }

    public function status(int $stock, int $threshold): string
    {
        return $stock <= 0 ? 'out' : ($stock <= $threshold ? 'low' : 'in');
    }

    /**
     * @return Builder<ProductVariant>
     */
    public function variants(int $workspaceId, ?string $sellingMode = null): Builder
    {
        return ProductVariant::query()->where('workspace_id', $workspaceId)->where('status', '!=', 'archived')
            ->whereHas('product', fn ($query) => $query->when($sellingMode, fn ($query) => $query->where('selling_mode', $sellingMode)));
    }

    /**
     * Counts for the inventory page cards, for the whole store or only its wholesale or retail products.
     *
     * @return array{total: int, out: int, low: int, in: int, units: int, threshold: int}
     */
    public function summary(int $workspaceId, ?string $sellingMode = null): array
    {
        $threshold = $this->threshold($workspaceId);
        $row = $this->variants($workspaceId, $sellingMode)->toBase()->selectRaw(
            'COUNT(*) as total, SUM(CASE WHEN stock_quantity <= 0 THEN 1 ELSE 0 END) as out_count, '
            .'SUM(CASE WHEN stock_quantity > 0 AND stock_quantity <= ? THEN 1 ELSE 0 END) as low_count, SUM(stock_quantity) as units',
            [$threshold],
        )->first();
        $total = (int) ($row->total ?? 0);
        $out = (int) ($row->out_count ?? 0);
        $low = (int) ($row->low_count ?? 0);

        return ['total' => $total, 'out' => $out, 'low' => $low, 'in' => $total - $out - $low, 'units' => (int) ($row->units ?? 0), 'threshold' => $threshold];
    }

    /**
     * A variant's stock after an adjustment, plus the refreshed page counts.
     *
     * @return array{stock_quantity: int, reserved: int, available: int, status: string, summary: array<string, int>}
     */
    public function variantState(ProductVariant $variant, ?string $sellingMode = null): array
    {
        $stock = (int) $variant->stock_quantity;
        $reserved = ProductVariant::reservedQuantities([$variant->id])[$variant->id] ?? 0;
        $summary = $this->summary($variant->workspace_id, $sellingMode);

        return [
            'stock_quantity' => $stock,
            'reserved' => $reserved,
            'available' => $variant->availableQuantity($reserved),
            'status' => $this->status($stock, $summary['threshold']),
            'summary' => $summary,
        ];
    }

    /**
     * A variant's recent stock changes with readable reasons and who made them.
     *
     * @return list<array{id: int, at: ?string, reason: string, note: ?string, delta: int, after: mixed, by: ?string, order_id: ?int}>
     */
    public function history(ProductVariant $variant): array
    {
        $movements = $this->movements($variant);
        $users = User::query()->whereIn('id', $movements->pluck('metadata.user_id')->filter()->unique())->get()->mapWithKeys(fn (User $user): array => [$user->id => $user->name]);

        return $movements->map(fn (InventoryMovement $movement): array => [
            'id' => $movement->id,
            'at' => $movement->created_at?->toDayDateTimeString(),
            'reason' => $this->label($movement),
            'note' => $movement->metadata['note'] ?? null,
            'delta' => (int) $movement->quantity_delta,
            'after' => $movement->metadata['after'] ?? null,
            'by' => $users[$movement->metadata['user_id'] ?? 0] ?? null,
            'order_id' => $movement->order_id ? (int) $movement->order_id : null,
        ])->values()->all();
    }

    public function label(InventoryMovement $movement): string
    {
        return match ($movement->reason) {
            'manual_adjustment' => match ($movement->metadata['type'] ?? null) {
                'restock' => __('Restocked'),
                'correction' => __('Stock count correction'),
                'damaged' => __('Damaged or lost'),
                'returned' => __('Customer return'),
                'retail_transfer' => __('Moved to retail'),
                default => __('Manual change'),
            },
            'product_edit' => __('Changed in product editor'),
            'order_paid' => __('Order paid'),
            'order_cancelled' => __('Order cancelled'),
            'order_edited' => __('Order edited'),
            default => str($movement->reason)->replace('_', ' ')->ucfirst()->toString(),
        };
    }
}
