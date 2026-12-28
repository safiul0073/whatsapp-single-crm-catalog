<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductOption;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Services\ProductTypeService;
use App\Modules\Commerce\Storefront\Http\Requests\CatalogRequest;
use App\Modules\Commerce\Storefront\Http\Resources\ProductResource;
use App\Modules\Commerce\Storefront\Models\StorefrontContent;
use App\Modules\Commerce\Storefront\Services\CatalogService;
use App\Modules\Commerce\Storefront\Services\PackSelectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class CatalogController extends Controller
{
    public function __construct(private CatalogService $catalog, private ProductTypeService $productTypes, private PackSelectionService $packs) {}

    public function index(CatalogRequest $r): AnonymousResourceCollection
    {
        $q = $this->catalog->query($r->attributes->get('store_workspace')->id, $r->validated());
        $sort = $r->input('sort');
        if (in_array($sort, ['price_asc', 'price_desc'])) {
            [$price, $bindings] = app(CountryPricingService::class)->retailPriceSql($r->attributes->get('store_workspace')->id);
            $q->orderByRaw($price.' '.($sort === 'price_asc' ? 'ASC' : 'DESC'), $bindings);
        } elseif ($sort === 'name_asc') {
            $q->orderBy('name');
        }

        return ProductResource::collection($q->orderByDesc('id')->paginate($r->integer('per_page', 16)));
    }

    public function show(Request $r, string $slug): ProductResource
    {
        return (new ProductResource($this->catalog->query($r->attributes->get('store_workspace')->id, ['selling_mode' => 'all'])->with('gallery.media')->where('slug', $slug)->firstOrFail()))->withBuyersSay();
    }

    /** The product's whole available stock as one lot, for bulk-sale share links. */
    public function lot(Request $r, string $slug): JsonResponse
    {
        $product = $this->catalog->query($r->attributes->get('store_workspace')->id, ['selling_mode' => 'all'])
            ->with(['variants', 'colors', 'tierPrices'])->where('slug', $slug)->firstOrFail();

        return response()->json(['data' => ['product_id' => $product->id, ...$this->packs->wholeLot($product)]]);
    }

    /** Recent orders for the storefront "social proof" popup and ticker; the popup uses the masked name, the ticker the first name and total items. */
    public function recentOrders(Request $r): JsonResponse
    {
        $workspace = $r->attributes->get('store_workspace')->id;
        $data = Cache::remember('storefront_recent_orders_'.$workspace, 60, fn (): array => Order::query()
            ->where('workspace_id', $workspace)
            ->whereNotIn('status', CatalogService::NON_SALE_STATUSES)
            ->where('created_at', '>=', now()->subDays(30))
            ->with(['contact:id,name,country', 'items.variant.product.primaryMedia'])
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(function (Order $order): ?array {
                $item = $order->items->first(fn ($i) => $i->variant?->product?->status === 'active' && $i->variant->product->visibility === 'published');
                if (! $item) {
                    return null;
                }
                $product = $item->variant->product;
                $customerName = $order->contact?->name ?: ($order->customer_snapshot['name'] ?? $order->shipping_address['name'] ?? null);

                return [
                    'name' => self::maskName($customerName),
                    'first_name' => self::firstName($customerName),
                    'country' => self::countryCode($order->shipping_address['country'] ?? $order->contact?->country),
                    'total_items' => (int) $order->items->sum('quantity'),
                    'product_name' => $product->translated('name'),
                    'product_slug' => $product->slug,
                    'image_thumb' => $product->primaryMedia?->variantUrl('thumb') ?? $product->primaryMedia?->url,
                    'quantity' => (int) $order->items->where('variant.product_id', $product->id)->sum('quantity'),
                    'created_at' => $order->created_at?->toIso8601String(),
                ];
            })
            ->filter()
            ->values()
            ->all());

        return response()->json(['data' => $data]);
    }

    private static function countryCode(mixed $country): ?string
    {
        $code = strtoupper(trim((string) $country));

        return preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
    }

    private static function firstName(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);

        return $parts ? mb_convert_case(mb_substr($parts[0], 0, 20), MB_CASE_TITLE) : 'Someone';
    }

    private static function maskName(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
        if (! $parts) {
            return 'Someone';
        }
        $first = mb_convert_case(mb_substr($parts[0], 0, 20), MB_CASE_TITLE);

        return isset($parts[1]) ? $first.' '.mb_strtoupper(mb_substr($parts[1], 0, 1)).'.' : $first;
    }

    public function categories(Request $r): JsonResponse
    {
        $workspace = $r->attributes->get('store_workspace')->id;
        $all = Category::query()->where('workspace_id', $workspace)->where('is_active', true)->orderBy('name')->get();
        $brandIds = $this->categoryBrandIds($workspace, $all);
        $data = $all->map(function (Category $category) use ($workspace, $brandIds): array {
            $type = $this->productTypes->forCategory($category, $workspace);

            return $category->only(['id', 'name', 'slug', 'parent_id', 'image']) + [
                'product_type' => ['slug' => $type->slug, 'layout' => $type->layout],
                'brand_ids' => $brandIds[$category->id] ?? [],
            ];
        });

        return response()->json(['data' => $data]);
    }

    /**
     * Active brands sold in each category, rolled up so a parent lists its descendants' brands too.
     *
     * @param  Collection<int, Category>  $categories
     * @return array<int, list<int>>
     */
    private function categoryBrandIds(int $workspace, Collection $categories): array
    {
        $pairs = Product::query()
            ->where('workspace_id', $workspace)
            ->where('status', 'active')
            ->where('visibility', 'published')
            ->whereNotNull('category_id')
            ->whereNotNull('brand_id')
            ->whereHas('brandRecord', fn ($b) => $b->where('is_active', true))
            ->distinct()
            ->get(['category_id', 'brand_id']);

        $parents = $categories->pluck('parent_id', 'id')->all();
        $result = [];
        foreach ($pairs as $pair) {
            $id = (int) $pair->category_id;
            $seen = [];
            while ($id && array_key_exists($id, $parents) && ! isset($seen[$id])) {
                $seen[$id] = true;
                $result[$id][(int) $pair->brand_id] = true;
                $id = (int) $parents[$id];
            }
        }

        return array_map(fn (array $ids): array => array_keys($ids), $result);
    }

    public function category(Request $r, string $slug): JsonResponse
    {
        return response()->json(['data' => Category::query()->where('workspace_id', $r->attributes->get('store_workspace')->id)->where('is_active', true)->where('slug', $slug)->firstOrFail()]);
    }

    public function brands(Request $r): JsonResponse
    {
        return response()->json(['data' => Brand::query()->where('workspace_id', $r->attributes->get('store_workspace')->id)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'slug'])]);
    }

    public function menu(Request $r): JsonResponse
    {
        return response()->json(['data' => ['categories' => $this->categories($r)->getData(true)['data'], 'brands' => $this->brands($r)->getData(true)['data']]]);
    }

    public function suggest(CatalogRequest $r): AnonymousResourceCollection
    {
        return ProductResource::collection($this->catalog->query($r->attributes->get('store_workspace')->id, $r->validated())->limit(8)->get());
    }

    public function collection(CatalogRequest $r, string $key): AnonymousResourceCollection
    {
        $workspace = $r->attributes->get('store_workspace')->id;
        $q = $this->catalog->query($workspace, $r->validated());
        if ($key === 'deals') {
            $q->whereHas('variants', fn ($variants) => $variants->where('status', 'active')->whereColumn('compare_at_price', '>', 'price'));
        } elseif ($key !== 'new-arrivals') {
            $collection = StorefrontContent::query()->where('workspace_id', $workspace)->where('type', 'collection')->where('slug', $key)->where('published_at', '<=', now())->first();
            abort_unless($collection, 404);
            $q->whereIn('id', $collection->data['product_ids'] ?? []);
        }

        return ProductResource::collection($q->orderByDesc('id')->paginate($r->integer('per_page', 16)));
    }

    public function filters(CatalogRequest $r): JsonResponse
    {
        $id = $r->attributes->get('store_workspace')->id;
        $q = $this->catalog->query($id, $r->validated());
        $ids = (clone $q)->select('commerce_products.id')->setEagerLoads([]);
        $categories = Category::query()->where('workspace_id', $id)->where('is_active', true)->withCount(['products' => fn ($p) => $p->whereIn('id', $ids)])->get(['id', 'name', 'slug']);
        $sizes = ProductVariant::query()->where('workspace_id', $id)->whereIn('product_id', $ids)->where('status', 'active')->whereNotNull('size')->selectRaw('size, COUNT(DISTINCT product_id) as count')->groupBy('size')->get();

        $category = $r->filled('category') ? Category::query()->where('workspace_id', $id)->where('slug', $r->input('category'))->first() : null;
        $type = $category ? $this->productTypes->forCategory($category, $id) : null;
        $attributes = [];
        foreach (collect($type?->attributes ?? [])->where('filterable', true) as $definition) {
            $counts = (clone $q)->setEagerLoads([])->pluck('attribute_values')
                ->map(fn ($values) => $values[$definition['key']] ?? null)
                ->filter(fn ($value) => filled($value) || $value === 0)
                ->countBy()
                ->map(fn (int $count, $value) => ['value' => (string) $value, 'count' => $count])
                ->values();
            if ($counts->isNotEmpty()) {
                $attributes[] = ['key' => $definition['key'], 'label' => $definition['label'], 'values' => $counts];
            }
        }
        $options = ProductOption::query()->whereIn('product_id', $ids)->with('values')->get()
            ->groupBy('code')
            ->map(fn ($group, $code) => [
                'code' => $code,
                'name' => $group->first()->name,
                'values' => $group->flatMap(fn ($option) => $option->values->pluck('value'))->countBy()->map(fn (int $count, $value) => ['value' => (string) $value, 'count' => $count])->values(),
            ])
            ->values();

        return response()->json(['data' => [
            'categories' => $categories,
            'sizes' => $sizes,
            'brands' => $this->brands($r)->getData(true)['data'],
            'product_type' => $type ? ['slug' => $type->slug, 'layout' => $type->layout] : null,
            'attributes' => $attributes,
            'options' => $options,
        ]]);
    }

    public function sitemap(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->catalog->query($r->attributes->get('store_workspace')->id, ['selling_mode' => 'all'])->select('id', 'slug', 'updated_at')->setEagerLoads([])->orderBy('id')->paginate(1000)]);
    }
}
