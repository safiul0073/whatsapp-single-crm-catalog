<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Storefront\Http\Requests\SearchRequest;
use App\Modules\Commerce\Storefront\Http\Resources\ProductResource;
use App\Modules\Commerce\Storefront\Models\LiveStream;
use App\Modules\Commerce\Storefront\Models\StorefrontContent;
use App\Modules\Commerce\Storefront\Models\StorefrontPage;
use App\Modules\Commerce\Storefront\Services\CatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SearchController extends Controller
{
    public function __construct(private CatalogService $catalog) {}

    public function index(SearchRequest $r): JsonResponse
    {
        $workspace = (int) $r->attributes->get('store_workspace')->id;
        $term = trim((string) $r->validated('q'));
        $like = '%'.addcslashes($term, '%_\\').'%';

        $products = ProductResource::collection(
            $this->catalog->query($workspace, ['q' => $term])->limit(6)->get()
        )->resolve($r);

        $categories = Category::query()->where('workspace_id', $workspace)->where('is_active', true)
            ->where('name', 'like', $like)->withCount('products')->orderByDesc('products_count')->limit(12)
            ->get(['id', 'name', 'slug'])
            ->filter(fn (Category $c): bool => $c->products_count > 0)->take(4)->values()
            ->map(fn (Category $c): array => ['name' => $c->name, 'slug' => $c->slug, 'count' => (int) $c->products_count])->all();

        $brands = Brand::query()->where('workspace_id', $workspace)->where('is_active', true)
            ->where('name', 'like', $like)->withCount('products')->orderByDesc('products_count')->limit(4)
            ->get(['id', 'name', 'slug'])
            ->map(fn (Brand $b): array => ['name' => $b->name, 'slug' => $b->slug, 'count' => (int) $b->products_count])->all();

        $content = fn (string $type) => StorefrontContent::query()->where('workspace_id', $workspace)->where('type', $type)
            ->whereNotNull('published_at')->where('published_at', '<=', now())
            ->where(fn ($q) => $q->where('slug', 'like', $like)->orWhere('data', 'like', $like))
            ->latest('published_at')->limit(20)->get()
            ->filter(fn (StorefrontContent $c): bool => $this->matches($term, [$c->slug, ...$this->texts($c->data ?? [])]));

        $collections = $content('collection')->take(4)->map(fn (StorefrontContent $c): array => [
            'name' => (string) ($c->data['title'] ?? $c->data['name'] ?? Str::headline($c->slug)),
            'slug' => $c->slug,
        ])->values()->all();

        $blogs = $content('blog')->take(4)->map(fn (StorefrontContent $c): array => [
            'title' => (string) ($c->data['title'] ?? Str::headline($c->slug)),
            'slug' => $c->slug,
            'excerpt' => Str::limit(strip_tags((string) ($c->data['excerpt'] ?? $c->data['body'] ?? '')), 120),
        ])->values()->all();

        $faqs = $content('faq')->take(4)->map(fn (StorefrontContent $c): array => [
            'id' => $c->id,
            'question' => (string) ($c->data['question'] ?? ''),
            'answer' => Str::limit(strip_tags((string) ($c->data['answer'] ?? '')), 140),
        ])->filter(fn (array $f): bool => $f['question'] !== '')->values()->all();

        $pages = StorefrontPage::query()->where('workspace_id', $workspace)->where('status', 'published')
            ->where('published_at', '<=', now())->where('slug', '!=', 'home')
            ->where(fn ($q) => $q->where('title', 'like', $like)->orWhere('slug', 'like', $like))
            ->limit(4)->get(['title', 'slug'])
            ->map(fn (StorefrontPage $p): array => ['title' => $p->title, 'slug' => $p->slug])->all();

        $lives = LiveStream::query()->where('workspace_id', $workspace)->whereIn('status', ['live', 'scheduled', 'ended'])
            ->where(fn ($q) => $q->where('title', 'like', $like)->orWhere('description', 'like', $like))
            ->orderByRaw("CASE WHEN status = 'live' THEN 0 WHEN status = 'scheduled' THEN 1 ELSE 2 END")
            ->latest('id')->limit(4)->get(['title', 'slug', 'status'])
            ->map(fn (LiveStream $l): array => ['title' => $l->title, 'slug' => $l->slug, 'status' => $l->status])->all();

        $groups = compact('products', 'categories', 'brands', 'collections', 'pages', 'blogs', 'faqs', 'lives');

        return response()->json(['data' => [
            'query' => $term,
            'groups' => $groups,
            'total' => array_sum(array_map('count', $groups)),
        ]]);
    }

    public function popular(Request $r): JsonResponse
    {
        $workspace = (int) $r->attributes->get('store_workspace')->id;

        $categories = Category::query()->where('workspace_id', $workspace)->where('is_active', true)
            ->withCount('products')->orderByDesc('products_count')->limit(8)->get(['id', 'name', 'slug'])
            ->filter(fn (Category $c): bool => $c->products_count > 0)
            ->map(fn (Category $c): array => ['name' => $c->name, 'slug' => $c->slug, 'count' => (int) $c->products_count])->values()->all();

        $collections = StorefrontContent::query()->where('workspace_id', $workspace)->where('type', 'collection')
            ->whereNotNull('published_at')->where('published_at', '<=', now())->latest('published_at')->limit(4)->get()
            ->map(fn (StorefrontContent $c): array => [
                'name' => (string) ($c->data['title'] ?? $c->data['name'] ?? Str::headline($c->slug)),
                'slug' => $c->slug,
            ])->values()->all();

        return response()->json(['data' => compact('categories', 'collections')]);
    }

    /** @return list<string> */
    private function texts(array $data): array
    {
        return array_values(array_filter(
            array_map(fn ($v): string => is_scalar($v) ? strip_tags((string) $v) : '', array_intersect_key($data, array_flip(['title', 'name', 'excerpt', 'body', 'question', 'answer', 'category'])))
        ));
    }

    /** @param list<string> $haystacks */
    private function matches(string $term, array $haystacks): bool
    {
        foreach ($haystacks as $text) {
            if (Str::contains($text, $term, ignoreCase: true)) {
                return true;
            }
        }

        return false;
    }
}
