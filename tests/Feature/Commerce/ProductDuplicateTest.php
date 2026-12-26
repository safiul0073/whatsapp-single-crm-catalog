<?php

use App\Models\User;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductMedia;
use App\Modules\Commerce\Models\ProductOption;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Media\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function productToDuplicate(int $workspaceId): Product
{
    $media = Media::query()->create(['name' => 'polo.jpg', 'file_name' => 'polo.jpg', 'original_name' => 'polo.jpg', 'extension' => 'jpg', 'disk' => 'public', 'path' => 'https://example.test/polo.jpg', 'mime_type' => 'image/jpeg', 'type' => 'image', 'size' => 10]);
    $product = Product::query()->create([
        'workspace_id' => $workspaceId, 'name' => 'Polo', 'slug' => 'polo', 'sku' => 'POLO', 'status' => 'active', 'visibility' => 'published', 'published_at' => now(),
        'primary_media_id' => $media->id, 'selling_mode' => 'wholesale', 'ws_enabled' => true, 'single_piece_price' => 12, 'wholesale_price' => 8,
    ]);
    $color = ProductColor::query()->create(['workspace_id' => $workspaceId, 'product_id' => $product->id, 'name' => 'Red', 'position' => 0]);
    $product->update(['ws_size_ratios' => [$color->id => ['S' => 1]]]);
    ProductMedia::query()->create(['workspace_id' => $workspaceId, 'product_id' => $product->id, 'media_id' => $media->id, 'color_id' => $color->id, 'media_type' => 'image', 'is_primary' => true]);
    $product->tierPrices()->create(['workspace_id' => $workspaceId, 'min_quantity' => 50, 'unit_price' => 7]);
    $option = ProductOption::query()->create(['workspace_id' => $workspaceId, 'product_id' => $product->id, 'code' => 'size', 'name' => 'Size', 'position' => 0]);
    $option->values()->create(['workspace_id' => $workspaceId, 'value' => 'S', 'position' => 0]);
    foreach (['S' => 'active', 'M' => 'archived'] as $size => $status) {
        ProductVariant::query()->create(['workspace_id' => $workspaceId, 'product_id' => $product->id, 'color_id' => $color->id, 'sku' => 'POLO-'.$size, 'meta_retailer_id' => 'POLO-'.$size, 'size' => $size, 'price' => 12, 'stock_quantity' => 9, 'status' => $status]);
    }

    return $product;
}

beforeEach(function (): void {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    $this->actingAs($this->owner);
});

it('duplicates a product into independent drafts that keep its settings as many times as needed', function (): void {
    $product = productToDuplicate($this->workspace->id);
    $url = route('user.commerce.products.duplicate', $product);

    $this->post($url)->assertRedirect()->assertSessionHasNoErrors();
    $this->post($url)->assertRedirect()->assertSessionHasNoErrors();

    $copies = Product::query()->whereKeyNot($product->id)->orderBy('id')->get();
    expect($copies->pluck('slug')->all())->toBe(['polo-copy', 'polo-copy-2']);

    foreach ($copies as $index => $copy) {
        $color = $copy->colors()->sole();
        $variant = $copy->variants()->sole();
        expect($copy->name)->toBe('Polo')
            ->and($copy->status)->toBe('draft')
            ->and($copy->published_at)->toBeNull()
            ->and($copy->selling_mode)->toBe('wholesale')
            ->and($copy->ws_enabled)->toBeTrue()
            ->and($copy->ws_size_ratios)->toBe([$color->id => ['S' => 1]])
            ->and((float) $copy->wholesale_price)->toBe(8.0)
            ->and((float) $copy->tierPrices()->sole()->unit_price)->toBe(7.0)
            ->and((float) $copy->single_piece_price)->toBe(12.0)
            ->and($copy->retail_source_product_id)->toBeNull()
            ->and($variant->sku)->toBe(['POLO-S-COPY', 'POLO-S-COPY-2'][$index])
            ->and($variant->color_id)->toBe($color->id)
            ->and($variant->stock_quantity)->toBe(0)
            ->and($copy->gallery()->sole()->color_id)->toBe($color->id)
            ->and($copy->options()->sole()->values()->pluck('value')->all())->toBe(['S']);
    }

    expect($product->fresh()->selling_mode)->toBe('wholesale')
        ->and($product->fresh()->status)->toBe('active')
        ->and($product->variants()->pluck('stock_quantity')->all())->toBe([9, 9]);
});

it('shows the duplicate action on the product list and edit page', function (): void {
    $product = productToDuplicate($this->workspace->id);
    $url = route('user.commerce.products.duplicate', $product);

    $this->get(route('user.commerce.products.index'))->assertOk()->assertSee($url, false);
    $this->get(route('user.commerce.products.edit', $product))->assertOk()->assertSee($url, false);
});

it('keeps a copy as a draft while it is edited and names the button that makes it live', function (): void {
    $product = productToDuplicate($this->workspace->id);
    $this->post(route('user.commerce.products.duplicate', $product))->assertRedirect();
    $copy = Product::query()->whereKeyNot($product->id)->sole();

    $this->put(route('user.commerce.products.details.update', $copy), ['name' => 'Polo Blue', 'next_step' => 2])->assertRedirect()->assertSessionHasNoErrors();
    $this->put(route('user.commerce.products.details.update', $copy), ['name' => 'Polo Blue', 'status' => 'draft', 'next_step' => 9])->assertRedirect()->assertSessionHasNoErrors();

    expect($copy->fresh()->name)->toBe('Polo Blue')
        ->and($copy->fresh()->status)->toBe('draft')
        ->and($copy->fresh()->published_at)->toBeNull();
    $this->get(route('user.commerce.products.edit', ['product' => $copy, 'step' => 9]))->assertOk()->assertSee('Publish Product')->assertDontSee('Save Product');
    $this->get(route('user.commerce.products.edit', ['product' => $product, 'step' => 9]))->assertOk()->assertSee('Save Product')->assertDontSee('Publish Product');
});

it('links to creating another product of the same kind from the edit page', function (): void {
    $product = productToDuplicate($this->workspace->id);

    $this->get(route('user.commerce.products.edit', $product))->assertOk()
        ->assertSee('data-create-another-product', false)
        ->assertSee(route('user.commerce.products.create', ['mode' => 'wholesale']), false);
    $this->get(route('user.commerce.products.create'))->assertOk()->assertDontSee('data-create-another-product', false);
});

it('does not duplicate another store product', function (): void {
    $foreign = productToDuplicate(app(WorkspaceResolver::class)->current(User::factory()->create())->id);

    $this->post(route('user.commerce.products.duplicate', $foreign))->assertNotFound();

    expect(Product::query()->count())->toBe(1);
});

it('duplicates a product as a new color, keeping details and prices but no colors, photos or sizes', function (): void {
    $product = productToDuplicate($this->workspace->id);

    $this->get(route('user.commerce.products.edit', $product))->assertOk()->assertSee('data-duplicate-new-color', false);
    $this->post(route('user.commerce.products.duplicate', $product), ['as_new_color' => 1])->assertRedirect()->assertSessionHasNoErrors();

    $copy = Product::query()->whereKeyNot($product->id)->sole();
    expect($copy->name)->toBe('Polo')
        ->and($copy->status)->toBe('draft')
        ->and((float) $copy->wholesale_price)->toBe(8.0)
        ->and((float) $copy->tierPrices()->sole()->unit_price)->toBe(7.0)
        ->and($copy->primary_media_id)->toBeNull()
        ->and($copy->colors()->count())->toBe(0)
        ->and($copy->variants()->count())->toBe(0)
        ->and($copy->gallery()->count())->toBe(0)
        ->and($product->colors()->count())->toBe(1);
});

it('warns on the edit page when an in-stock retail size has no weight for SmartBox', function (): void {
    $product = productToDuplicate($this->workspace->id);
    $product->update(['selling_mode' => 'both']);

    $this->get(route('user.commerce.products.edit', $product))->assertOk()->assertSee('data-readiness-warning="missing_weight"', false)->assertSee('POLO-S');

    $product->variants()->update(['weight_kg' => 0.4]);
    $this->get(route('user.commerce.products.edit', $product))->assertOk()->assertDontSee('data-readiness-warning', false);
});
