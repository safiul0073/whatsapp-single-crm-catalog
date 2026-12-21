<?php

use App\Models\User;
use App\Modules\AuditLog\Models\AuditLog;
use App\Modules\Commerce\Models\InventoryMovement;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductOption;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Services\InventoryService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * @param  array<string, int>  $redStock
 * @return array{0: Product, 1: array<string, ProductVariant>}
 */
function wholesaleWithBrokenRed(int $workspaceId, array $redStock = ['S' => 5, 'M' => 0, 'L' => 0, 'XL' => 0, '2XL' => 8, '3XL' => 11]): array
{
    $product = Product::query()->create([
        'workspace_id' => $workspaceId, 'name' => 'Polo', 'slug' => 'polo', 'sku' => 'POLO', 'status' => 'active', 'visibility' => 'published',
        'selling_mode' => 'wholesale', 'ws_enabled' => true, 'wholesale_price' => 8, 'ws_main_moq' => 1, 'ws_color_moq' => 1,
    ]);
    $ratios = [];
    $variants = [];
    foreach (['Red' => $redStock, 'Blue' => array_fill_keys(array_keys($redStock), 20)] as $name => $stock) {
        $color = ProductColor::query()->create(['workspace_id' => $workspaceId, 'product_id' => $product->id, 'name' => $name, 'position' => count($ratios)]);
        $ratios[$color->id] = array_fill_keys(array_keys($stock), 1);
        foreach ($stock as $size => $quantity) {
            $sku = 'POLO-'.strtoupper($name).'-'.$size;
            $variants[$name.'-'.$size] = ProductVariant::query()->create([
                'workspace_id' => $workspaceId, 'product_id' => $product->id, 'color_id' => $color->id, 'sku' => $sku, 'meta_retailer_id' => $sku,
                'size' => (string) $size, 'price' => 8, 'stock_quantity' => $quantity, 'status' => 'active',
            ]);
        }
    }
    $product->update(['ws_size_ratios' => $ratios]);

    return [$product, $variants];
}

/**
 * @param  array<string, ProductVariant>  $variants
 * @return array{color: string, idempotency_key: string, sizes: list<array<string, mixed>>}
 */
function moveRedPayload(array $variants, array $quantities = ['S' => 5, '2XL' => 8, '3XL' => 11]): array
{
    return [
        'color' => 'Red',
        'idempotency_key' => (string) Str::uuid(),
        'sizes' => collect($quantities)->map(fn (int $quantity, string $size): array => [
            'variant_id' => $variants['Red-'.$size]->id, 'quantity' => $quantity, 'price' => '12.50', 'weight_kg' => '0.25',
        ])->values()->all(),
    ];
}

beforeEach(function (): void {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    $this->actingAs($this->owner);
});

it('flags a color whose stock can no longer fill its size ratio and offers to move it to retail', function (): void {
    [$product] = wholesaleWithBrokenRed($this->workspace->id);

    $this->getJson(route('user.commerce.inventory.product', $product))
        ->assertOk()
        ->assertJsonPath('colors.*.name', ['Red', 'Blue'])
        ->assertJsonPath('colors.0.pack_fulfillable', false)
        ->assertJsonPath('colors.1.pack_fulfillable', true)
        ->assertJsonPath('move_to_retail_url', route('user.commerce.inventory.colors.retail', $product));
});

it('moves leftover sizes into one retail-only copy with their own price and weight', function (): void {
    [$product, $variants] = wholesaleWithBrokenRed($this->workspace->id);

    $this->postJson(route('user.commerce.inventory.colors.retail', $product), moveRedPayload($variants))
        ->assertOk()
        ->assertJsonPath('colors.0.name', 'Red')
        ->assertJsonPath('cells.0.0.stock', 0)
        ->assertJsonPath('cells.1.0.stock', 20);

    $copy = Product::query()->where('retail_source_product_id', $product->id)->sole();
    expect($copy->selling_mode)->toBe('retail')
        ->and($copy->ws_enabled)->toBeFalse()
        ->and($copy->isRetailEnabled())->toBeTrue()
        ->and($copy->isWholesaleEnabled())->toBeFalse()
        ->and($copy->slug)->toBe('polo-retail')
        ->and($copy->visibility)->toBe('published')
        ->and($copy->colors()->pluck('name')->all())->toBe(['Red']);

    $retailVariants = $copy->variants()->orderBy('id')->get();
    expect($retailVariants->pluck('size')->all())->toBe(['S', '2XL', '3XL'])
        ->and($retailVariants->pluck('stock_quantity')->all())->toBe([5, 8, 11])
        ->and($retailVariants->pluck('sku')->all())->toBe(['POLO-RED-S-R', 'POLO-RED-2XL-R', 'POLO-RED-3XL-R'])
        ->and((float) $retailVariants->first()->price)->toBe(12.5)
        ->and((float) $retailVariants->first()->weight_kg)->toBe(0.25);

    foreach (['S', '2XL', '3XL'] as $size) {
        expect($variants['Red-'.$size]->fresh()->stock_quantity)->toBe(0);
    }
    expect($variants['Blue-S']->fresh()->stock_quantity)->toBe(20)
        ->and(InventoryMovement::query()->where('metadata->type', 'retail_transfer')->count())->toBe(6)
        ->and(AuditLog::query()->where('action', 'commerce.product.moved_to_retail')->count())->toBe(1);
});

it('reuses the same retail copy for later moves and replays a repeated request once', function (): void {
    [$product, $variants] = wholesaleWithBrokenRed($this->workspace->id);
    $url = route('user.commerce.inventory.colors.retail', $product);

    $first = moveRedPayload($variants, ['S' => 2]);
    $this->postJson($url, $first)->assertOk();
    $this->postJson($url, $first)->assertOk();
    $this->postJson($url, moveRedPayload($variants, ['S' => 3, '2XL' => 8]))->assertOk();

    $blue = $first;
    $blue['color'] = 'Blue';
    $blue['idempotency_key'] = (string) Str::uuid();
    $blue['sizes'] = [['variant_id' => $variants['Blue-M']->id, 'quantity' => 4, 'price' => '15', 'weight_kg' => '0.3']];
    $this->postJson($url, $blue)->assertOk();

    $copy = Product::query()->where('retail_source_product_id', $product->id)->sole();
    expect($copy->colors()->orderBy('position')->pluck('name')->all())->toBe(['Red', 'Blue'])
        ->and($copy->variants()->where('sku', 'POLO-RED-S-R')->value('stock_quantity'))->toBe(5)
        ->and($copy->variants()->where('sku', 'POLO-BLUE-M-R')->value('stock_quantity'))->toBe(4)
        ->and($variants['Red-S']->fresh()->stock_quantity)->toBe(0)
        ->and($variants['Blue-M']->fresh()->stock_quantity)->toBe(16);
});

it('refuses to move more than is available, sizes of another color, or another store product', function (): void {
    [$product, $variants] = wholesaleWithBrokenRed($this->workspace->id);
    $url = route('user.commerce.inventory.colors.retail', $product);

    $this->postJson($url, moveRedPayload($variants, ['S' => 6]))->assertUnprocessable()->assertJsonValidationErrors('sizes.0.quantity');

    $wrongColor = moveRedPayload($variants, ['S' => 1]);
    $wrongColor['sizes'][0]['variant_id'] = $variants['Blue-S']->id;
    $this->postJson($url, $wrongColor)->assertUnprocessable()->assertJsonValidationErrors('sizes.0.variant_id');

    $noPrice = moveRedPayload($variants, ['S' => 1]);
    $noPrice['sizes'][0]['price'] = '0';
    $noPrice['sizes'][0]['weight_kg'] = '';
    $this->postJson($url, $noPrice)->assertUnprocessable()->assertJsonValidationErrors(['sizes.0.price', 'sizes.0.weight_kg']);

    expect(Product::query()->where('retail_source_product_id', $product->id)->exists())->toBeFalse()
        ->and($variants['Red-S']->fresh()->stock_quantity)->toBe(5);

    $other = app(WorkspaceResolver::class)->current(User::factory()->create());
    [$foreign, $foreignVariants] = wholesaleWithBrokenRed($other->id);
    $this->postJson(route('user.commerce.inventory.colors.retail', $foreign), moveRedPayload($foreignVariants, ['S' => 1]))->assertNotFound();
});

it('does not move stock out of a retail copy again', function (): void {
    [$product, $variants] = wholesaleWithBrokenRed($this->workspace->id);
    $this->postJson(route('user.commerce.inventory.colors.retail', $product), moveRedPayload($variants, ['S' => 5]))->assertOk();
    $copy = Product::query()->where('retail_source_product_id', $product->id)->sole();
    $copyVariant = $copy->variants()->sole();

    $this->postJson(route('user.commerce.inventory.colors.retail', $copy), [
        'color' => 'Red', 'idempotency_key' => (string) Str::uuid(),
        'sizes' => [['variant_id' => $copyVariant->id, 'quantity' => 1, 'price' => '10', 'weight_kg' => '0.2']],
    ])->assertUnprocessable();

    expect($copyVariant->fresh()->stock_quantity)->toBe(5);
});

function addColorSizeOptions(Product $product): void
{
    foreach (['color' => ['Color', ['Red', 'Blue']], 'size' => ['Size', ['S', 'M', 'L', 'XL', '2XL', '3XL']]] as $code => [$name, $values]) {
        $option = ProductOption::query()->create(['workspace_id' => $product->workspace_id, 'product_id' => $product->id, 'code' => $code, 'name' => $name, 'position' => $code === 'color' ? 0 : 1]);
        foreach ($values as $position => $value) {
            $option->values()->create(['workspace_id' => $product->workspace_id, 'value' => $value, 'position' => $position]);
        }
    }
}

it('offers a hover move button on stock cells instead of the color column', function (): void {
    [$product] = wholesaleWithBrokenRed($this->workspace->id);
    addColorSizeOptions($product);

    $this->get(route('user.commerce.products.edit', ['product' => $product, 'step' => 5]))
        ->assertOk()
        ->assertSee('data-level-cell="Red|M"', false)
        ->assertDontSee('data-move-color=', false)
        ->assertSee('move-to-retail-modal', false)
        ->assertViewHas('retailMove', fn (array $move): bool => $move['move_to_retail_url'] === route('user.commerce.inventory.colors.retail', $product) && $move['colors'][0]['name'] === 'Red');
});

it('links a retail copy back to its wholesale product instead of offering another move', function (): void {
    [$product, $variants] = wholesaleWithBrokenRed($this->workspace->id);
    $this->postJson(route('user.commerce.inventory.colors.retail', $product), moveRedPayload($variants))->assertOk();
    $copy = $product->fresh()->retailCopy;

    $this->get(route('user.commerce.products.edit', ['product' => $copy, 'step' => 5]))
        ->assertOk()
        ->assertSee('data-retail-copy-notice', false)
        ->assertDontSee('data-level-cell=', false);

    $this->get(route('user.commerce.products.index', ['mode' => 'retail']))
        ->assertOk()
        ->assertSee('Moved from wholesale');
    expect($product->fresh()->selling_mode)->toBe('wholesale')
        ->and($copy->selling_mode)->toBe('retail')
        ->and($variants['Blue-S']->fresh()->stock_quantity)->toBe(20);
});

it('levels a color to its lowest size and moves the extra pieces to retail', function (): void {
    [$product, $variants] = wholesaleWithBrokenRed($this->workspace->id, ['S' => 11, 'M' => 13, 'L' => 7, 'XL' => 11]);

    $this->postJson(route('user.commerce.inventory.colors.retail', $product), moveRedPayload($variants, ['S' => 4, 'M' => 6, 'XL' => 4]))->assertOk();

    $copy = $product->fresh()->retailCopy;
    expect(collect(['S', 'M', 'L', 'XL'])->map(fn (string $size): int => $variants['Red-'.$size]->fresh()->stock_quantity)->all())->toBe([7, 7, 7, 7])
        ->and($copy->variants()->orderBy('id')->pluck('stock_quantity', 'size')->all())->toBe(['S' => 4, 'M' => 6, 'XL' => 4]);
});

it('splits inventory into wholesale and retail with pack counts for wholesale products', function (): void {
    [$product, $variants] = wholesaleWithBrokenRed($this->workspace->id);
    $this->postJson(route('user.commerce.inventory.colors.retail', $product), moveRedPayload($variants, ['S' => 5]))->assertOk();
    $copy = $product->fresh()->retailCopy;

    $this->get(route('user.commerce.inventory.index', ['mode' => 'wholesale']))
        ->assertOk()
        ->assertSee(['20 full packs', '1 color short'])
        ->assertViewHas('products', fn ($products): bool => $products->modelKeys() === [$product->id])
        ->assertViewHas('packStock', fn (array $packs): bool => $packs === [$product->id => ['packs' => 20, 'broken' => 1]])
        ->assertViewHas('summary', fn (array $summary): bool => $summary['total'] === 12 && $summary['units'] === 139);

    $this->get(route('user.commerce.inventory.index', ['mode' => 'retail']))
        ->assertOk()
        ->assertSee('Moved from wholesale')
        ->assertDontSee('data-pack-stock', false)
        ->assertViewHas('products', fn ($products): bool => $products->modelKeys() === [$copy->id])
        ->assertViewHas('summary', fn (array $summary): bool => $summary['total'] === 1 && $summary['units'] === 5);

    $this->get(route('user.commerce.inventory.index'))
        ->assertSee(['data-kind-badge="wholesale"', 'data-kind-badge="retail"'], false)
        ->assertViewHas('summary', fn (array $summary): bool => $summary['units'] === 144);
});

it('counts packs from the size ratio, multiplier and unreserved stock', function (): void {
    [$product, $variants] = wholesaleWithBrokenRed($this->workspace->id);
    $ratios = $product->ws_size_ratios;
    $ratios[$variants['Blue-S']->color_id]['S'] = 3;
    $product->update(['ws_size_ratios' => $ratios, 'ws_ratio_multiplier' => 2]);

    $packs = app(InventoryService::class)->packStock($product->fresh(), [$variants['Blue-S']->id => 3]);

    expect($packs)->toBe(['packs' => 2, 'broken' => 1]);
    $this->getJson(route('user.commerce.inventory.product', $product))
        ->assertJsonPath('colors.1.pack.S', 6)
        ->assertJsonPath('colors.1.pack.M', 2);
});

it('returns counts for the chosen product kind after a stock change', function (): void {
    [, $variants] = wholesaleWithBrokenRed($this->workspace->id);
    Product::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Tee', 'slug' => 'tee', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'retail'])
        ->variants()->create(['workspace_id' => $this->workspace->id, 'sku' => 'TEE-M', 'meta_retailer_id' => 'TEE-M', 'size' => 'M', 'price' => 10, 'stock_quantity' => 50, 'status' => 'active']);
    $payload = ['mode' => 'set', 'quantity' => 6, 'reason' => 'restock'];

    $this->patchJson(route('user.commerce.inventory.adjust', ['variant' => $variants['Red-S'], 'mode' => 'wholesale']), $payload + ['idempotency_key' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('stock_quantity', 6)->assertJsonPath('summary.units', 145);
});
