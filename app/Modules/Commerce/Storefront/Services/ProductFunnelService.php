<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\StoreDashboardService;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How far each product gets with customers: shown in a list, opened, put in a cart, taken to
 * checkout and ordered.
 */
class ProductFunnelService
{
    public const TABLE = 'commerce_storefront_product_events';

    public const SHOWN = 'shown';

    public const CART = 'cart';

    public const CHECKOUT = 'checkout';

    /** Viewers a product needs before "no orders" says something about it. */
    public const NOT_SELLING_VIEWERS = 10;

    /** Orders that did not come from someone browsing the store. */
    private const OFFLINE_SOURCES = ['pos', 'legacy_import'];

    /**
     * @param  iterable<int, int>  $productIds
     */
    public function record(StorefrontVisitor $visitor, string $event, iterable $productIds): void
    {
        if ($visitor->device === 'bot') {
            return;
        }
        $today = today()->toDateString();
        $rows = collect($productIds)->unique()->map(fn (int $id): array => [
            'workspace_id' => $visitor->workspace_id, 'visitor_id' => $visitor->id, 'product_id' => $id, 'event' => $event, 'happened_on' => $today,
        ])->values()->all();
        if ($rows !== []) {
            DB::table(self::TABLE)->insertOrIgnore($rows);
        }
    }

    /**
     * @return array{rows: Collection<int, array<string, mixed>>, totals: array<string, int|float>, colors: Collection<int, array{color: string, pieces: int}>, tracked_since: ?Carbon}
     */
    public function report(int $workspaceId, CarbonInterface $from, CarbonInterface $to): array
    {
        $products = Product::query()->with(['primaryMedia', 'variants' => fn ($q) => $q->where('status', 'active')->select(['id', 'product_id', 'stock_quantity'])])
            ->where('workspace_id', $workspaceId)->where('status', 'active')->where('visibility', 'published')->get();
        [$views, $viewers, $allViewers] = $this->views($workspaceId, $products->pluck('id', 'slug'), $from, $to);
        $events = DB::table(self::TABLE)->where('workspace_id', $workspaceId)
            ->whereBetween('happened_on', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('product_id, event, COUNT(*) as shown, COUNT(DISTINCT visitor_id) as visitors')
            ->groupBy('product_id', 'event')->get()->groupBy('product_id')->map->keyBy('event');
        $items = $this->orderedItems($workspaceId, $from, $to);
        $byProduct = $items->groupBy('product_id');
        $threshold = max(0, (int) StoreOrderSetting::forWorkspace($workspaceId)->low_stock_threshold);
        $newSince = now()->subDays(30);

        $rows = $products->map(function (Product $product) use ($views, $viewers, $events, $byProduct, $threshold, $newSince): array {
            $steps = $events->get($product->id);
            $sold = $byProduct->get($product->id, collect());
            $orders = $sold->pluck('order_id')->unique()->count();
            $seen = count($viewers[$product->id] ?? []);
            $stock = $product->variants->map(fn ($variant): int => max(0, (int) $variant->stock_quantity));

            return [
                'id' => $product->id,
                'name' => $product->name,
                'image' => $product->primaryMedia?->url,
                'new' => $product->created_at?->gte($newSince) ?? false,
                'shown' => (int) ($steps?->get(self::SHOWN)?->shown ?? 0),
                'views' => $views[$product->id] ?? 0,
                'viewers' => $seen,
                'carts' => (int) ($steps?->get(self::CART)?->visitors ?? 0),
                'checkouts' => (int) ($steps?->get(self::CHECKOUT)?->visitors ?? 0),
                'orders' => $orders,
                'pieces' => (int) $sold->sum('quantity'),
                'conversion' => self::rate($orders, $seen),
                'color' => $this->colors($sold)->first()['color'] ?? null,
                'not_selling' => $orders === 0 && $seen >= self::NOT_SELLING_VIEWERS,
                'stock' => (int) $stock->sum(),
                'low' => $stock->isNotEmpty() && $stock->contains(fn (int $left): bool => $left <= $threshold),
            ];
        })->sortBy([['viewers', 'desc'], ['orders', 'desc'], ['name', 'asc']])->values();

        $orders = $items->pluck('order_id')->unique()->count();
        $visitors = fn (string $event): int => DB::table(self::TABLE)->where('workspace_id', $workspaceId)->where('event', $event)
            ->whereBetween('happened_on', [$from->toDateString(), $to->toDateString()])->distinct()->count('visitor_id');
        $since = DB::table(self::TABLE)->where('workspace_id', $workspaceId)->min('happened_on');

        return [
            'rows' => $rows,
            'totals' => [
                'shown' => (int) $rows->sum('shown'),
                'viewers' => $allViewers,
                'carts' => $visitors(self::CART),
                'checkouts' => $visitors(self::CHECKOUT),
                'orders' => $orders,
                'conversion' => self::rate($orders, $allViewers),
            ],
            'colors' => $this->colors($items)->take(8),
            'tracked_since' => $since ? Carbon::parse($since) : null,
        ];
    }

    /**
     * Product page views and the visitors behind them, from the visit log.
     *
     * @param  Collection<string, int>  $idsBySlug
     * @return array{0: array<int, int>, 1: array<int, array<int, true>>, 2: int}
     */
    private function views(int $workspaceId, Collection $idsBySlug, CarbonInterface $from, CarbonInterface $to): array
    {
        $views = $viewers = $everyone = [];
        $rows = DB::table('commerce_storefront_page_views')->where('workspace_id', $workspaceId)->whereBetween('viewed_at', [$from, $to])
            ->where('path', 'like', '%/products/%')
            ->where(fn ($q) => $q->whereNull('device')->orWhere('device', '!=', 'bot'))
            ->selectRaw('path, visitor_id, COUNT(*) as views')->groupBy('path', 'visitor_id')->cursor();
        foreach ($rows as $row) {
            $id = preg_match('#/products/([^/?\#]+)#', $row->path, $m) ? $idsBySlug->get(rawurldecode($m[1])) : null;
            if ($id === null) {
                continue;
            }
            $views[$id] = ($views[$id] ?? 0) + (int) $row->views;
            $viewers[$id][$row->visitor_id] = true;
            $everyone[$row->visitor_id] = true;
        }

        return [$views, $viewers, count($everyone)];
    }

    /**
     * @return Collection<int, object>
     */
    private function orderedItems(int $workspaceId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return OrderItem::query()
            ->join('commerce_orders as o', 'o.id', '=', 'commerce_order_items.order_id')
            ->join('commerce_product_variants as v', 'v.id', '=', 'commerce_order_items.variant_id')
            ->where('o.workspace_id', $workspaceId)->whereNull('o.deleted_at')
            ->whereBetween('o.created_at', [$from, $to])
            ->whereNotIn('o.status', StoreDashboardService::NOT_PLACED)
            ->whereNotIn('o.source', self::OFFLINE_SOURCES)
            ->toBase()->get(['commerce_order_items.order_id', 'commerce_order_items.quantity', 'commerce_order_items.attributes', 'v.product_id']);
    }

    /**
     * Pieces ordered per color, most wanted first.
     *
     * @param  Collection<int, object>  $items
     * @return Collection<int, array{color: string, pieces: int}>
     */
    private function colors(Collection $items): Collection
    {
        return $items->map(fn (object $item): array => ['color' => trim((string) (json_decode((string) $item->attributes, true)['color'] ?? '')), 'pieces' => (int) $item->quantity])
            ->filter(fn (array $item): bool => $item['color'] !== '')->groupBy('color')
            ->map(fn (Collection $group, string $color): array => ['color' => $color, 'pieces' => (int) $group->sum('pieces')])
            ->sortByDesc('pieces')->values();
    }

    private static function rate(int $orders, int $viewers): float
    {
        return $viewers > 0 ? round($orders / $viewers * 100, 2) : 0.0;
    }
}
