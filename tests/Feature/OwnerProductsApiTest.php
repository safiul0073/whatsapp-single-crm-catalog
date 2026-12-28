<?php

use App\Models\User;
use App\Modules\Commerce\Models\Audience;
use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\PriceCountry;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductCountryPrice;
use App\Modules\Commerce\Models\ProductType;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Models\VariantPreset;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Media\Models\Media;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    config(['sanctum.stateful' => ['owner.test'], 'owner.url' => 'https://owner.test']);
    $this->withHeader('Origin', 'https://owner.test');
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn(true);
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);

    $this->owner = User::factory()->create();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id]);
    StoreOrderSetting::forWorkspace($this->store->id)->update(['currency' => 'USD', 'low_stock_threshold' => 5]);
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}";
    $this->actingAs($this->owner->fresh(), 'web');
});

function ownerProduct(Workspace $store, array $values = []): Product
{
    $name = $values['name'] ?? 'Classic Polo';

    return Product::query()->create([
        'workspace_id' => $store->id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(5), 'sku' => strtoupper(Str::random(8)), 'status' => 'draft', 'visibility' => 'hidden',
        'selling_mode' => 'wholesale', 'single_piece_price' => 25, 'wholesale_price' => 15, 'ws_enabled' => true, ...$values,
    ]);
}

function ownerVariant(Product $product, string $color, string $size, int $stock): ProductVariant
{
    $row = $product->colors()->firstOrCreate(['name' => $color], ['workspace_id' => $product->workspace_id]);

    return $product->variants()->create([
        'workspace_id' => $product->workspace_id, 'color_id' => $row->id, 'sku' => strtoupper(Str::random(10)), 'meta_retailer_id' => Str::random(12), 'size' => $size,
        'attributes' => ['color' => $color, 'size' => $size], 'price' => 25, 'stock_quantity' => $stock, 'status' => 'active',
    ]);
}

function ownerPhoto(User $user): Media
{
    return Media::query()->create([
        'name' => 'photo', 'original_name' => 'photo.jpg', 'file_name' => Str::random(8).'.jpg', 'disk' => 'public', 'path' => 'media/'.Str::random(8).'.jpg',
        'mime_type' => 'image/jpeg', 'extension' => 'jpg', 'type' => 'image', 'size' => 1000, 'uploaded_by' => $user->id,
    ]);
}

function ownerProductStaff(Workspace $store, array $permissions): User
{
    $role = WorkspaceRole::query()->create(['workspace_id' => $store->id, 'name' => 'Role '.Str::random(6), 'is_system' => false]);
    foreach ($permissions as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $store->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    $store->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);

    return $member->fresh();
}

it('lists products by kind with filters and stock numbers', function (): void {
    $polo = ownerProduct($this->store, ['status' => 'active']);
    ownerVariant($polo, 'Navy', 'M', 0);
    ownerVariant($polo, 'Navy', 'L', 3);
    ownerVariant($polo, 'Navy', 'XL', 40);
    ownerVariant($polo, 'Old Red', 'M', 90)->update(['status' => 'archived']);
    $shirt = ownerProduct($this->store, ['name' => 'Oxford Shirt', 'selling_mode' => 'retail', 'ws_enabled' => false]);

    $this->getJson($this->url.'/products')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.mode', 'wholesale')->assertJsonPath('meta.counts.retail', 1)->assertJsonPath('meta.counts.wholesale', 1)
        ->assertJsonPath('data.0.id', $polo->id)->assertJsonPath('data.0.price', '15')->assertJsonPath('data.0.stock', 43)
        ->assertJsonPath('data.0.out', 1)->assertJsonPath('data.0.low', 1)->assertJsonPath('data.0.variants', 3)
        ->assertJsonMissingPath('data.0.workspace');
    $this->getJson($this->url.'/products?mode=retail')->assertJsonPath('data.0.id', $shirt->id)->assertJsonPath('data.0.price', '25');
    $this->getJson($this->url.'/products?mode=wholesale&q=oxford')->assertJsonCount(0, 'data');
    $this->getJson($this->url.'/products?mode=wholesale&status=draft')->assertJsonCount(0, 'data');
    $this->getJson($this->url.'/products?mode=wholesale&stock=low')->assertJsonCount(1, 'data');
    $this->getJson($this->url.'/products?mode=retail&stock=low')->assertJsonCount(0, 'data');
});

it('creates a product and saves each part of the form', function (): void {
    $category = Category::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirts', 'slug' => 'shirts', 'is_active' => true]);
    $photo = ownerPhoto($this->owner);

    $this->getJson($this->url.'/products/create')->assertOk()->assertJsonPath('data.categories.0.path', 'Shirts')->assertJsonPath('data.categories.0.type.layout', 'apparel');
    $this->postJson($this->url.'/products', ['name' => 'Linen Shirt'])->assertJsonValidationErrors('selling_mode');
    $id = $this->postJson($this->url.'/products', ['name' => 'Linen Shirt', 'selling_mode' => 'wholesale', 'category_id' => $category->id, 'attribute_values' => [], 'wholesale_price' => '12.50'])
        ->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.wholesale_price', '12.50')->json('data.id');

    $gallery = $this->putJson($this->url."/products/{$id}/gallery", [
        'colors' => [['name' => 'Navy', 'hex_code' => '#112244']],
        'media' => [['id' => $photo->id, 'color_id' => 'idx_0', 'is_primary' => true, 'position' => 0]],
    ])->assertOk()->assertJsonPath('data.colors.0.name', 'Navy')->assertJsonPath('data.gallery.0.media_id', $photo->id);
    $colorId = $gallery->json('data.colors.0.id');

    $this->putJson($this->url."/products/{$id}/options", ['options' => [['name' => 'Size', 'code' => 'size', 'values' => [
        ['value' => 'M', 'weight' => '0.25', 'weight_unit' => 'kg'], ['value' => 'L', 'weight' => '0.3', 'weight_unit' => 'kg'],
    ]]]])->assertOk()->assertJsonPath('data.sizes.0', ['value' => 'M', 'weight' => '0.25', 'weight_unit' => 'kg']);

    $stock = collect($this->putJson($this->url."/products/{$id}/stock", ['cells' => [['color' => 'navy', 'size' => 'M', 'stock' => 12]], 'hidden_colors' => []])->assertOk()->json('data.stock'));
    expect($stock->pluck('stock', 'size')->all())->toBe(['M' => 12, 'L' => 0]);

    $stock = collect($this->putJson($this->url."/products/{$id}/stock", ['cells' => [['color' => 'Navy', 'size' => 'L', 'stock' => 4]], 'hidden_colors' => ['Navy']])->assertOk()->json('data.stock'));
    expect($stock->pluck('stock', 'size')->all())->toBe(['M' => 12, 'L' => 4])->and($stock->pluck('hidden')->unique()->all())->toBe([true]);
    $this->putJson($this->url."/products/{$id}/stock", ['cells' => [], 'hidden_colors' => []])->assertOk()->assertJsonPath('data.stock.0.hidden', false);
    $this->putJson($this->url."/products/{$id}/stock", ['cells' => [['color' => 'Navy', 'size' => 'L', 'stock' => -1]], 'hidden_colors' => []])->assertUnprocessable();

    $this->getJson($this->url."/products/{$id}/edit")->assertOk()->assertJsonPath('data.colors.0.id', $colorId)->assertJsonPath('data.category_id', $category->id)
        ->assertJsonStructure(['data' => ['issues', 'warnings', 'wholesale' => ['pack_prices', 'countries'], 'smart_fit' => ['group', 'store_enabled']]]);
});

it('stops a product that is not ready from being published and copies one as a draft', function (): void {
    $product = ownerProduct($this->store);

    $this->putJson($this->url."/products/{$product->id}/publish", ['status' => 'active'])->assertUnprocessable();
    expect($product->fresh()->status)->toBe('draft');
    $this->putJson($this->url."/products/{$product->id}/publish", ['status' => 'archived'])->assertOk()->assertJsonPath('data.status', 'archived');

    $copy = $this->postJson($this->url."/products/{$product->id}/duplicate")->assertCreated()->json('data.id');
    expect(Product::query()->findOrFail($copy)->status)->toBe('draft');
});

it('lets staff keep photos the owner uploaded but not take photos of others', function (): void {
    $product = ownerProduct($this->store);
    $kept = ownerPhoto($this->owner);
    $foreign = ownerPhoto(User::factory()->create());
    $gallery = fn (Media ...$photos): array => ['colors' => [], 'media' => array_map(fn (Media $photo, int $i): array => ['id' => $photo->id, 'is_primary' => $i === 0, 'position' => $i], $photos, array_keys($photos))];
    $this->putJson($this->url."/products/{$product->id}/gallery", $gallery($kept))->assertOk();

    $staff = ownerProductStaff($this->store, ['commerce.products.view', 'commerce.products.manage']);
    $own = ownerPhoto($staff);
    $this->actingAs($staff, 'web')->putJson($this->url."/products/{$product->id}/gallery", $gallery($own, $kept))->assertOk()->assertJsonCount(2, 'data.gallery');
    $this->putJson($this->url."/products/{$product->id}/gallery", $gallery($kept, $foreign))->assertJsonValidationErrors('media.1.id');
});

it('moves and deletes several products at once', function (): void {
    $first = ownerProduct($this->store);
    $second = ownerProduct($this->store, ['name' => 'Second']);

    $this->putJson($this->url.'/products/bulk/kind', ['ids' => [$first->id, $second->id], 'selling_mode' => 'retail'])->assertOk();
    expect($first->fresh()->selling_mode)->toBe('retail');
    $this->deleteJson($this->url.'/products/bulk', ['ids' => [$first->id, $second->id]])->assertOk();
    $this->deleteJson($this->url.'/products/bulk', ['ids' => [$first->id]])->assertNotFound();
    expect(Product::query()->count())->toBe(0);
});

it('shows and changes stock', function (): void {
    $product = ownerProduct($this->store, ['status' => 'active']);
    $variant = ownerVariant($product, 'Navy', 'M', 3);
    ownerVariant($product, 'Red', 'M', 30);

    $this->getJson($this->url.'/inventory')->assertOk()->assertJsonPath('data.0.units', 33)->assertJsonPath('data.0.low', 1)->assertJsonPath('meta.tabs.0', 'wholesale');
    $this->getJson($this->url.'/inventory?status=out')->assertJsonCount(0, 'data');
    $matrix = $this->getJson($this->url."/inventory/products/{$product->id}")->assertOk()->assertJsonPath('data.total', 33);
    expect($matrix->getContent())->not->toContain('adjust_url')->not->toContain('history_url');

    $change = ['mode' => 'set', 'quantity' => 9, 'reason' => 'correction', 'idempotency_key' => (string) Str::uuid()];
    $this->patchJson($this->url."/inventory/variants/{$variant->id}", $change)->assertOk();
    $this->patchJson($this->url."/inventory/variants/{$variant->id}", $change)->assertOk();
    expect($variant->fresh()->stock_quantity)->toBe(9);
    $this->getJson($this->url."/inventory/variants/{$variant->id}/history")->assertOk()->assertJsonCount(1, 'data');

    $this->deleteJson($this->url."/inventory/products/{$product->id}/colors", ['color' => 'Red'])->assertOk()->assertJsonCount(1, 'data.colors');
});

it('manages categories without loops or losing products', function (): void {
    $men = $this->postJson($this->url.'/categories', ['name' => 'Men', 'is_active' => true])->assertCreated()->json('data.id');
    $shirts = $this->postJson($this->url.'/categories', ['name' => 'Shirts', 'parent_id' => $men, 'is_active' => true])->assertCreated()->json('data.id');
    $product = ownerProduct($this->store, ['category_id' => $shirts]);

    $rows = collect($this->getJson($this->url.'/categories')->assertOk()->json('data'))->keyBy('id');
    expect($rows[$shirts]['path'])->toBe('Men > Shirts')->and($rows[$shirts]['products'])->toBe(1);

    $this->putJson($this->url."/categories/{$men}", ['name' => 'Men', 'parent_id' => $shirts, 'is_active' => true])->assertJsonValidationErrors('parent_id');
    $this->putJson($this->url.'/categories/hierarchy', ['moves' => [['id' => $men, 'parent_id' => $shirts]]])->assertUnprocessable();
    $this->putJson($this->url.'/categories/hierarchy', ['moves' => [['id' => $shirts, 'parent_id' => null]]])->assertOk();
    expect(Category::query()->find($shirts)->parent_id)->toBeNull();

    $this->deleteJson($this->url."/categories/{$shirts}")->assertUnprocessable();
    $product->delete();
    $this->deleteJson($this->url.'/categories/bulk', ['ids' => [$men]])->assertOk();
    expect(Category::query()->find($men))->toBeNull();
});

it('manages brands and audiences and renames them on products', function (string $path, string $model, string $column): void {
    $id = $this->postJson($this->url."/{$path}", ['name' => 'First'])->assertCreated()->json('data.id');
    $this->postJson($this->url."/{$path}", ['name' => 'First'])->assertJsonValidationErrors('name');
    $product = ownerProduct($this->store, [$column.'_id' => $id, $column => 'First']);

    $this->putJson($this->url."/{$path}/{$id}", ['name' => 'Renamed', 'is_active' => true])->assertOk();
    expect($product->fresh()->{$column})->toBe('Renamed');
    $this->getJson($this->url."/{$path}")->assertOk()->assertJsonPath('data.0.products', 1);
    $this->deleteJson($this->url."/{$path}/{$id}")->assertUnprocessable();
    $this->deleteJson($this->url."/{$path}/bulk", ['ids' => [$id]])->assertUnprocessable();
    $product->update([$column.'_id' => null]);
    $this->deleteJson($this->url."/{$path}/bulk", ['ids' => [$id]])->assertOk();
    expect($model::query()->count())->toBe(0);
})->with([
    'brands' => ['brands', Brand::class, 'brand'],
    'audiences' => ['audiences', Audience::class, 'audience'],
]);

it('manages product types', function (): void {
    $data = ['name' => 'Shoes', 'layout' => 'apparel', 'variant_axes' => ['size'], 'attributes' => [['label' => 'Sole', 'type' => 'select', 'options' => 'Rubber, Leather', 'required' => true]]];
    $id = $this->postJson($this->url.'/product-types', $data)->assertCreated()->json('data.id');
    $row = collect($this->getJson($this->url.'/product-types')->assertOk()->json('data'))->firstWhere('id', $id);
    expect($row['attributes'][0]['label'])->toBe('Sole')->and($row['attributes'][0]['options'])->toBe(['Rubber', 'Leather']);

    $this->putJson($this->url."/product-types/{$id}", [...$data, 'name' => 'Footwear'])->assertOk();
    $category = Category::query()->create(['workspace_id' => $this->store->id, 'product_type_id' => $id, 'name' => 'Boots', 'slug' => 'boots', 'is_active' => true]);
    $this->deleteJson($this->url."/product-types/{$id}")->assertUnprocessable();
    $category->update(['product_type_id' => null]);
    $this->deleteJson($this->url."/product-types/{$id}")->assertOk();
    expect(ProductType::query()->find($id))->toBeNull();
});

it('manages variant options and keeps values that the form does not show', function (): void {
    $preset = VariantPreset::query()->create(['workspace_id' => $this->store->id, 'name' => 'Kids', 'type' => 'size', 'values' => ['2Y', '4Y'], 'weight_unit' => 'kg', 'is_active' => true]);

    $this->putJson($this->url."/variants/{$preset->id}", ['name' => 'Kids sizes', 'weight' => '0.2', 'weight_unit' => 'kg', 'price_delta' => '1.5', 'is_active' => true])
        ->assertOk()->assertJsonPath('data.values', ['2Y', '4Y'])->assertJsonPath('data.price_delta', '1.50');
    $id = $this->postJson($this->url.'/variants', ['name' => 'XXL', 'is_active' => true])->assertCreated()->json('data.id');
    $this->getJson($this->url.'/variants')->assertOk()->assertJsonCount(2, 'data');
    $this->deleteJson($this->url.'/variants/bulk', ['ids' => [$preset->id, $id]])->assertOk();
    expect(VariantPreset::query()->count())->toBe(0);
});

it('sets country percentages and exact product prices', function (): void {
    $product = ownerProduct($this->store, ['selling_mode' => 'retail', 'ws_enabled' => false, 'single_piece_price' => 100, 'wholesale_price' => null]);
    $id = $this->postJson($this->url.'/country-prices', ['country_code' => 'AE', 'retail_percent' => '10', 'wholesale_percent' => '0'])->assertCreated()->json('data.id');
    $this->postJson($this->url.'/country-prices', ['country_code' => 'AE', 'retail_percent' => '10', 'wholesale_percent' => '0'])->assertJsonValidationErrors('country_code');

    $this->getJson($this->url."/country-prices/{$id}")->assertOk()->assertJsonPath('data.0.retail', ['normal' => '100', 'automatic' => '110.00'])
        ->assertJsonPath('data.0.wholesale', null)->assertJsonPath('data.0.exact.single_piece_price', null)->assertJsonPath('meta.currency', 'USD');
    $this->putJson($this->url."/country-prices/{$id}/products", ['products' => [$product->id => ['single_piece_price' => '99.5']]])->assertOk();
    $this->getJson($this->url."/country-prices/{$id}")->assertJsonPath('data.0.exact.single_piece_price', '99.50');
    $this->putJson($this->url."/country-prices/{$id}", ['retail_percent' => '20', 'wholesale_percent' => '5'])->assertOk();
    $this->getJson($this->url.'/country-prices')->assertOk()->assertJsonPath('data.0.retail_percent', 20)->assertJsonPath('data.0.exact_products', 1);

    $this->deleteJson($this->url."/country-prices/{$id}")->assertOk();
    expect(PriceCountry::query()->count() + ProductCountryPrice::query()->count())->toBe(0);
});

it('manages custom order boxes and the SmartBox bar', function (): void {
    $box = ['name' => 'Small box', 'published' => true, 'position' => 0, 'max_weight_kg' => 5];
    $id = $this->postJson($this->url.'/order-boxes', $box)->assertCreated()->json('data.id');
    $this->putJson($this->url."/order-boxes/{$id}", [...$box, 'min_weight_kg' => 6])->assertJsonValidationErrors('min_weight_kg');
    $this->putJson($this->url."/order-boxes/{$id}", [...$box, 'name' => 'Starter box'])->assertOk();
    $this->putJson($this->url.'/order-boxes/smartbox', ['enabled' => false, 'headline' => 'Fill a box', 'messages' => "One\nTwo"])->assertOk();
    $this->getJson($this->url.'/order-boxes')->assertOk()->assertJsonPath('data.0.name', 'Starter box')
        ->assertJsonPath('meta.smartbox.enabled', false)->assertJsonPath('meta.smartbox.messages', ['One', 'Two'])->assertJsonPath('meta.shipping.has_zones', false);
    Queue::assertPushed(RevalidateStorefront::class);
    $this->deleteJson($this->url."/order-boxes/{$id}")->assertOk();
    expect(PackTemplate::query()->count())->toBe(0);
});

it('hides records of another store', function (): void {
    $other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => User::factory()->create()->id]);
    $product = ownerProduct($other);
    $variant = ownerVariant($product, 'Navy', 'M', 3);
    $records = ['workspace_id' => $other->id, 'name' => 'Theirs', 'is_active' => true];
    $category = Category::query()->create([...$records, 'slug' => 'c']);
    $brand = Brand::query()->create([...$records, 'slug' => 'b']);
    $audience = Audience::query()->create([...$records, 'slug' => 'a']);
    $preset = VariantPreset::query()->create([...$records, 'type' => 'size', 'values' => []]);
    $country = PriceCountry::query()->create(['workspace_id' => $other->id, 'country_code' => 'AE', 'retail_percent' => 0, 'wholesale_percent' => 0]);
    $box = PackTemplate::query()->create(['workspace_id' => $other->id, 'name' => 'Box', 'published' => true, 'position' => 0, 'max_weight_kg' => 5]);

    foreach (["products/{$product->id}/edit", "inventory/products/{$product->id}", "inventory/variants/{$variant->id}/history", "country-prices/{$country->id}"] as $path) {
        $this->getJson("{$this->url}/{$path}")->assertNotFound();
    }
    $this->putJson("{$this->url}/products/{$product->id}/details", [])->assertNotFound();
    $this->putJson("{$this->url}/products/{$product->id}/gallery", [])->assertNotFound();
    foreach (["products/{$product->id}", "categories/{$category->id}", "brands/{$brand->id}", "audiences/{$audience->id}", "variants/{$preset->id}", "country-prices/{$country->id}", "order-boxes/{$box->id}"] as $path) {
        $this->deleteJson("{$this->url}/{$path}")->assertNotFound();
    }
    foreach (['products' => $product, 'categories' => $category, 'brands' => $brand, 'audiences' => $audience, 'variants' => $preset] as $path => $record) {
        $this->deleteJson("{$this->url}/{$path}/bulk", ['ids' => [$record->id]])->assertNotFound();
    }
    expect($product->fresh())->not->toBeNull()->and($category->fresh())->not->toBeNull()->and($box->fresh())->not->toBeNull();
});

it('lets staff who may only look see products but change nothing', function (): void {
    $product = ownerProduct($this->store);
    $this->actingAs(ownerProductStaff($this->store, ['commerce.products.view']), 'web');

    foreach (['products', 'inventory', 'categories', 'brands', 'audiences', 'product-types', 'variants', 'country-prices'] as $path) {
        $this->getJson("{$this->url}/{$path}")->assertOk();
    }
    $this->getJson("{$this->url}/products/{$product->id}/edit")->assertForbidden();
    $this->getJson("{$this->url}/order-boxes")->assertForbidden();
    $this->getJson("{$this->url}/media")->assertForbidden();
    $this->postJson("{$this->url}/products", ['name' => 'X'])->assertForbidden();
    $this->deleteJson("{$this->url}/products/{$product->id}")->assertForbidden();
    $this->postJson("{$this->url}/categories", ['name' => 'X'])->assertForbidden();
    $this->postJson("{$this->url}/products/{$product->id}/catalog", ['catalog_id' => 1])->assertForbidden();
});
