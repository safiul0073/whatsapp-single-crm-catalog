<?php

use App\Models\User;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Services\ProductService;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Permission::findOrCreate('commerce.manage', 'web');
    Permission::findOrCreate('commerce.view', 'web');
    $this->merchant = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->merchant);
    $this->merchant->givePermissionTo(['commerce.manage', 'commerce.view']);
    $this->actingAs($this->merchant);
});

function kindProduct(int $workspaceId, string $name, string $mode): Product
{
    return Product::query()->create([
        'workspace_id' => $workspaceId, 'name' => $name, 'slug' => str($name)->slug()->toString(), 'sku' => strtoupper(str($name)->slug()->toString()),
        'status' => 'active', 'visibility' => 'published', 'selling_mode' => $mode,
    ]);
}

it('lists retail and wholesale products on separate tabs', function (): void {
    kindProduct($this->workspace->id, 'Bulk Tee', 'wholesale');
    kindProduct($this->workspace->id, 'Single Polo', 'retail');

    $this->get(route('user.commerce.products.index', ['mode' => 'retail']))
        ->assertOk()
        ->assertSee('Single Polo')
        ->assertDontSee('Bulk Tee')
        ->assertSee('Add retail product');

    $this->get(route('user.commerce.products.index', ['mode' => 'wholesale']))
        ->assertOk()
        ->assertSee('Bulk Tee')
        ->assertDontSee('Single Polo')
        ->assertDontSee('data-kind-tab="both"', false);
});

it('shows products that still sell as both on a not sorted tab', function (): void {
    kindProduct($this->workspace->id, 'Legacy Hoodie', 'both');

    $this->get(route('user.commerce.products.index'))
        ->assertOk()
        ->assertSee('data-kind-tab="both"', false)
        ->assertSee('Legacy Hoodie')
        ->assertSee('data-unsorted-notice', false);
});

it('moves selected products to one kind', function (): void {
    $legacy = kindProduct($this->workspace->id, 'Legacy Hoodie', 'both');
    $other = kindProduct($this->workspace->id, 'Legacy Jeans', 'both');

    $this->put(route('user.commerce.products.bulk-kind'), ['ids' => [$legacy->id, $other->id], 'selling_mode' => 'retail'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('user.commerce.products.index', ['mode' => 'retail']));

    expect($legacy->fresh()->selling_mode)->toBe('retail')
        ->and($other->fresh()->selling_mode)->toBe('retail');
});

it('does not move products from another workspace', function (): void {
    $foreign = kindProduct(app(WorkspaceResolver::class)->current(User::factory()->create())->id, 'Foreign Tee', 'both');

    $this->put(route('user.commerce.products.bulk-kind'), ['ids' => [$foreign->id], 'selling_mode' => 'retail']);

    expect($foreign->fresh()->selling_mode)->toBe('both');
});

it('rejects both as a product kind when saving', function (): void {
    $this->post(route('user.commerce.products.store'), [
        'name' => 'Two Way Tee', 'single_piece_price' => 20, 'wholesale_price' => 12, 'selling_mode' => 'both', 'short_description' => 'Tee',
    ])->assertSessionHasErrors('selling_mode');

    $this->put(route('user.commerce.products.bulk-kind'), ['ids' => [1], 'selling_mode' => 'both'])
        ->assertSessionHasErrors('selling_mode');

    expect(Product::query()->count())->toBe(0);
});

it('saves the kind picked in the form and hides the wholesale step for retail products', function (): void {
    $this->post(route('user.commerce.products.store'), [
        'name' => 'Box Polo', 'single_piece_price' => 14.5, 'selling_mode' => 'retail', 'short_description' => 'Polo',
    ])->assertSessionHasNoErrors();
    $product = Product::query()->sole();

    expect($product->selling_mode)->toBe('retail');
    $this->get(route('user.commerce.products.edit', ['product' => $product, 'step' => 5]))
        ->assertOk()
        ->assertSee('Save &amp; Next: Features', false)
        ->assertDontSee('Save &amp; Next: Wholesale Settings', false);
});

it('requires a kind when adding a product from the admin form', function (): void {
    $this->post(route('user.commerce.products.store'), ['name' => 'Plain Tee', 'wholesale_price' => 9, 'short_description' => 'Tee'])
        ->assertSessionHasErrors('selling_mode');

    expect(Product::query()->count())->toBe(0);
});

it('preselects the kind from the add product button', function (): void {
    $this->get(route('user.commerce.products.create', ['mode' => 'retail']))
        ->assertOk()
        ->assertSee('data-product-kind', false)
        ->assertSee('kind: \'retail\'', false);
});

it('stores products created without a kind as wholesale', function (): void {
    $product = app(ProductService::class)->create($this->workspace->id, ['name' => 'Catalog Tee', 'status' => 'active']);

    expect($product->fresh()->selling_mode)->toBe('wholesale');
});

it('moves products that sell as both to wholesale', function (): void {
    Queue::fake();
    $legacy = kindProduct($this->workspace->id, 'Legacy Hoodie', 'both');
    $retail = kindProduct($this->workspace->id, 'Single Polo', 'retail');

    (require database_path('migrations/2026_12_08_000000_move_both_selling_mode_products_to_wholesale.php'))->up();

    expect($legacy->fresh()->selling_mode)->toBe('wholesale')
        ->and($retail->fresh()->selling_mode)->toBe('retail');
    Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->workspace === $this->workspace->id);
    $this->get(route('user.commerce.products.index'))->assertSee('Legacy Hoodie')->assertDontSee('data-kind-tab="both"', false);
});
