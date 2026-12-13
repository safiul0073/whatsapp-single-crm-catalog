<?php

use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontContent;
use App\Modules\Commerce\Storefront\Models\StorefrontPage;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Queue::fake();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active']);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    foreach ([$this->store, $this->other] as $w) {
        StoreDomain::query()->create(['workspace_id' => $w->id, 'host' => $w->slug.'.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    }
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];

    $category = Category::query()->create(['workspace_id' => $this->store->id, 'name' => 'Denim Jackets', 'slug' => 'denim-jackets', 'is_active' => true]);
    Category::query()->create(['workspace_id' => $this->store->id, 'name' => 'Denim Hidden', 'slug' => 'denim-hidden', 'is_active' => false]);
    $otherCategory = Category::query()->create(['workspace_id' => $this->other->id, 'name' => 'Denim Other', 'slug' => 'denim-other', 'is_active' => true]);
    Product::query()->create(['workspace_id' => $this->other->id, 'category_id' => $otherCategory->id, 'name' => 'Other tee', 'slug' => 'other-tee', 'sku' => 'ot', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 5]);
    Brand::query()->create(['workspace_id' => $this->store->id, 'name' => 'Denimco', 'slug' => 'denimco', 'is_active' => true]);
    $product = Product::query()->create(['workspace_id' => $this->store->id, 'category_id' => $category->id, 'name' => 'Blue Denim Shirt', 'slug' => 'blue-denim-shirt', 'sku' => 'bds', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20]);
    ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $product->id, 'sku' => 'bds-m', 'meta_retailer_id' => 'bds-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 5, 'status' => 'active']);
    StorefrontContent::query()->create(['workspace_id' => $this->store->id, 'type' => 'blog', 'slug' => 'care-guide', 'data' => ['title' => 'How to wash denim', 'excerpt' => 'Keep it blue'], 'published_at' => now()->subDay()]);
    StorefrontContent::query()->create(['workspace_id' => $this->store->id, 'type' => 'blog', 'slug' => 'draft', 'data' => ['title' => 'Denim draft'], 'published_at' => null]);
    StorefrontContent::query()->create(['workspace_id' => $this->store->id, 'type' => 'faq', 'slug' => 'faq-1', 'data' => ['question' => 'Does denim shrink?', 'answer' => 'A little.'], 'published_at' => now()->subDay()]);
    StorefrontPage::query()->create(['workspace_id' => $this->store->id, 'slug' => 'denim-story', 'title' => 'Our Denim Story', 'status' => 'published', 'published_at' => now()->subDay()]);
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

it('searches every kind of storefront content scoped to the store', function (): void {
    $this->getJson('/api/storefront/v1/search?q=denim', $this->headers)->assertOk()
        ->assertJsonCount(1, 'data.groups.products')
        ->assertJsonPath('data.groups.products.0.slug', 'blue-denim-shirt')
        ->assertJsonCount(1, 'data.groups.categories')
        ->assertJsonPath('data.groups.categories.0.slug', 'denim-jackets')
        ->assertJsonPath('data.groups.categories.0.count', 1)
        ->assertJsonPath('data.groups.brands.0.slug', 'denimco')
        ->assertJsonCount(1, 'data.groups.blogs')
        ->assertJsonPath('data.groups.blogs.0.slug', 'care-guide')
        ->assertJsonPath('data.groups.faqs.0.question', 'Does denim shrink?')
        ->assertJsonPath('data.groups.pages.0.slug', 'denim-story')
        ->assertJsonPath('data.total', 6);
});

it('returns nothing from other stores and validates the query', function (): void {
    $this->getJson('/api/storefront/v1/search?q=denim', [...$this->headers, 'X-Store-Host' => 'two.localhost'])->assertOk()
        ->assertJsonPath('data.groups.categories.0.slug', 'denim-other')
        ->assertJsonCount(0, 'data.groups.products')
        ->assertJsonCount(0, 'data.groups.blogs');
    $this->getJson('/api/storefront/v1/search?q=d', $this->headers)->assertUnprocessable();
    $this->getJson('/api/storefront/v1/search?q=%25', $this->headers)->assertUnprocessable();
});

it('lists popular categories with products', function (): void {
    $this->getJson('/api/storefront/v1/search/popular', $this->headers)->assertOk()
        ->assertJsonCount(1, 'data.categories')
        ->assertJsonPath('data.categories.0.slug', 'denim-jackets');
});
