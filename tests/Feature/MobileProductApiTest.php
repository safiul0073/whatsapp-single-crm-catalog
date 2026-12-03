<?php

use App\Models\User;
use App\Modules\Commerce\Models\InventoryMovement;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function mobileProduct(int $workspaceId, string $name, array $stock = ['M' => 10]): Product
{
    $product = Product::query()->create([
        'workspace_id' => $workspaceId, 'name' => $name, 'slug' => Str::slug($name).'-'.$workspaceId, 'sku' => Str::slug($name),
        'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'retail', 'single_piece_price' => 20,
    ]);
    foreach ($stock as $size => $quantity) {
        $sku = Str::slug($name).'-'.$workspaceId.'-'.$size;
        $product->variants()->create([
            'workspace_id' => $workspaceId, 'sku' => $sku, 'meta_retailer_id' => $sku, 'size' => $size,
            'attributes' => ['size' => $size], 'price' => 20, 'stock_quantity' => $quantity, 'status' => 'active',
        ]);
    }

    return $product;
}

function mobileStaff(Workspace $workspace, array $permissions): User
{
    $role = WorkspaceRole::query()->create(['workspace_id' => $workspace->id, 'name' => 'Role '.Str::random(6), 'is_system' => false]);
    foreach (['workspace.view', ...$permissions] as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $workspace->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);

    return $member;
}

beforeEach(function (): void {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    StoreOrderSetting::forWorkspace($this->workspace->id)->update(['low_stock_threshold' => 3]);
    $this->base = "/api/v1/mobile/workspaces/{$this->workspace->id}";
    Sanctum::actingAs($this->owner);
});

it('lists, searches and filters the store products by status and stock', function (): void {
    mobileProduct($this->workspace->id, 'Out Hoodie', ['M' => 0]);
    mobileProduct($this->workspace->id, 'Low Jacket', ['M' => 2]);
    mobileProduct($this->workspace->id, 'In Tee', ['S' => 5, 'M' => 10]);
    mobileProduct(app(WorkspaceResolver::class)->current(User::factory()->create())->id, 'Foreign Coat');

    $this->getJson("{$this->base}/products")
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('summary.out', 1)
        ->assertJsonPath('summary.low', 1)
        ->assertJsonPath('currency', 'USD')
        ->assertJsonMissing(['name' => 'Foreign Coat']);

    $this->getJson("{$this->base}/products?stock=low")->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Low Jacket');
    $this->getJson("{$this->base}/products?stock=out")->assertJsonCount(1, 'data')->assertJsonPath('data.0.out_of_stock_count', 1);
    $this->getJson("{$this->base}/products?q=in-tee")
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.stock_total', 15)
        ->assertJsonPath('data.0.variants_count', 2);
    $this->getJson("{$this->base}/products?status=draft")->assertJsonCount(0, 'data');
});

it('hides products of other stores', function (): void {
    $foreign = mobileProduct(app(WorkspaceResolver::class)->current(User::factory()->create())->id, 'Foreign Coat');

    $this->getJson("{$this->base}/products/{$foreign->id}")->assertNotFound();
    $this->putJson("{$this->base}/products/{$foreign->id}", ['name' => 'Taken'])->assertNotFound();
    $this->postJson("{$this->base}/inventory/variants/{$foreign->variants()->first()->id}/adjust", [
        'mode' => 'set', 'quantity' => 1, 'reason' => 'correction', 'idempotency_key' => (string) Str::uuid(),
    ])->assertNotFound();
    expect($foreign->fresh()->name)->toBe('Foreign Coat');
});

it('creates a product with photos, colours, sizes and stock, then publishes it', function (): void {
    Storage::fake('public', ['url' => 'https://cdn.example.test']);

    $created = $this->postJson("{$this->base}/products", [
        'name' => 'Linen Shirt', 'single_piece_price' => 25, 'short_description' => 'Breathable', 'selling_mode' => 'retail',
    ])->assertCreated()->assertJsonPath('data.status', 'draft');
    $productId = $created->json('data.id');

    $upload = $this->postJson("{$this->base}/media", ['file' => UploadedFile::fake()->image('shirt.jpg')])
        ->assertCreated()
        ->assertJsonPath('data.type', 'image');
    $mediaId = $upload->json('data.id');

    $this->putJson("{$this->base}/products/{$productId}/options", [
        'options' => [['name' => 'Size', 'code' => 'size', 'values' => ['S', 'M']]],
        'colors' => [['name' => 'Navy', 'hex_code' => '#000080']],
    ])->assertOk()->assertJsonPath('data.colors.0.name', 'Navy');

    $this->putJson("{$this->base}/products/{$productId}/gallery", [
        'media' => [['id' => $mediaId, 'is_primary' => true]],
    ])->assertOk()->assertJsonPath('data.gallery.0.media_id', $mediaId);

    $preview = $this->getJson("{$this->base}/products/{$productId}/variants/preview")->assertOk()->json('data');
    expect($preview)->toHaveCount(2);
    $variants = array_map(fn (array $variant): array => ['stock_quantity' => $variant['attributes']['size'] === 'S' ? 4 : 9, 'price' => 25] + $variant, $preview);

    $saved = $this->putJson("{$this->base}/products/{$productId}/variants", ['variants' => $variants])->assertOk();
    expect($saved->json('data.inventory.total'))->toBe(13)
        ->and($saved->json('data.inventory.cells.0.0'))->not->toHaveKey('adjust_url');

    $this->postJson("{$this->base}/products/{$productId}/publish", ['status' => 'active'])->assertOk()->assertJsonPath('data.status', 'active');
    $this->postJson("{$this->base}/products/{$productId}/publish", ['status' => 'archived'])->assertOk()->assertJsonPath('data.status', 'archived');
});

it('updates product details and validates them like the web editor', function (): void {
    $product = mobileProduct($this->workspace->id, 'Denim Jacket');

    $this->putJson("{$this->base}/products/{$product->id}", ['name' => 'Washed Denim Jacket', 'single_piece_price' => 55])
        ->assertOk()
        ->assertJsonPath('data.name', 'Washed Denim Jacket')
        ->assertJsonPath('data.single_piece_price', 55);
    $this->putJson("{$this->base}/products/{$product->id}", ['name' => ''])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson("{$this->base}/products/{$product->id}/publish", ['status' => 'active'])->assertUnprocessable()->assertJsonValidationErrors('status');

    $this->deleteJson("{$this->base}/products/{$product->id}")->assertOk();
    expect(Product::query()->find($product->id))->toBeNull();
});

it('adjusts stock once per idempotency key and returns the history', function (): void {
    $variant = mobileProduct($this->workspace->id, 'Cargo Pants', ['M' => 5])->variants()->sole();
    $key = (string) Str::uuid();

    $this->postJson("{$this->base}/inventory/variants/{$variant->id}/adjust", ['mode' => 'add', 'quantity' => 3, 'reason' => 'restock', 'note' => 'Supplier drop', 'idempotency_key' => $key])
        ->assertOk()
        ->assertJsonPath('data.stock_quantity', 8)
        ->assertJsonPath('data.status', 'in');
    $this->postJson("{$this->base}/inventory/variants/{$variant->id}/adjust", ['mode' => 'add', 'quantity' => 3, 'reason' => 'restock', 'idempotency_key' => $key])
        ->assertOk()
        ->assertJsonPath('data.stock_quantity', 8);
    $this->postJson("{$this->base}/inventory/variants/{$variant->id}/adjust", ['mode' => 'set', 'quantity' => 2, 'reason' => 'correction', 'idempotency_key' => (string) Str::uuid()])
        ->assertOk()
        ->assertJsonPath('data.status', 'low');
    $this->postJson("{$this->base}/inventory/variants/{$variant->id}/adjust", ['mode' => 'add', 'quantity' => -9, 'reason' => 'damaged', 'idempotency_key' => (string) Str::uuid()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('quantity');

    expect(InventoryMovement::query()->where('variant_id', $variant->id)->count())->toBe(2);
    $this->getJson("{$this->base}/inventory/variants/{$variant->id}/history")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.reason', 'Stock count correction')
        ->assertJsonPath('data.1.note', 'Supplier drop')
        ->assertJsonPath('data.1.by', $this->owner->name);
    $this->getJson("{$this->base}/inventory/summary")->assertOk()->assertJsonPath('data.low', 1);
});

it('lets view-only staff read products but not change them', function (): void {
    $product = mobileProduct($this->workspace->id, 'Wool Scarf');
    Sanctum::actingAs(mobileStaff($this->workspace, ['commerce.products.view']));

    $this->getJson("{$this->base}/products")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("{$this->base}/products/meta")->assertOk()->assertJsonPath('data.can_manage', false)->assertJsonPath('data.currency', 'USD');
    $this->putJson("{$this->base}/products/{$product->id}", ['name' => 'Changed'])->assertForbidden();
    $this->postJson("{$this->base}/inventory/variants/{$product->variants()->first()->id}/adjust", [
        'mode' => 'set', 'quantity' => 1, 'reason' => 'correction', 'idempotency_key' => (string) Str::uuid(),
    ])->assertForbidden();
    $this->deleteJson("{$this->base}/products/{$product->id}")->assertForbidden();

    Sanctum::actingAs(mobileStaff($this->workspace, ['commerce.orders.view']));
    $this->getJson("{$this->base}/products")->assertForbidden();
});

it('flags which stores the signed in user owns', function (): void {
    $staff = mobileStaff($this->workspace, ['commerce.orders.view']);
    $ownStore = Workspace::query()->create(['name' => 'Staff shop', 'slug' => 'staff-shop-'.$staff->id, 'status' => 'active', 'owner_id' => $staff->id]);

    Sanctum::actingAs($staff);
    $stores = collect($this->getJson('/api/v1/mobile/workspaces')->assertOk()->json('data'))->keyBy('id');

    expect($stores[$this->workspace->id]['is_owner'])->toBeFalse()
        ->and($stores[$ownStore->id]['is_owner'])->toBeTrue();
});

it('only lets the store owner go live from the app', function (): void {
    $staff = mobileStaff($this->workspace, ['commerce.storefront.marketing']);
    Sanctum::actingAs($staff);

    $this->getJson("{$this->base}/lives")->assertOk();
    $this->postJson("{$this->base}/lives", ['title' => 'Staff live'])
        ->assertForbidden()
        ->assertJsonPath('message', 'Only the store owner can go live.');

    Sanctum::actingAs($this->owner);
    $live = $this->postJson("{$this->base}/lives", ['title' => 'Owner live'])->assertCreated()->json('data.id');

    Sanctum::actingAs($staff);
    $this->postJson("{$this->base}/lives/{$live}/start")->assertForbidden();
    $this->postJson("{$this->base}/lives/{$live}/signal", ['type' => 'broadcaster-ready', 'sender_peer_id' => 'staff-phone'])->assertForbidden();
    $this->postJson("{$this->base}/lives/{$live}/stop")->assertForbidden();

    expect(Route::has('user.commerce.storefront.lives.stop'))->toBeFalse();
});
