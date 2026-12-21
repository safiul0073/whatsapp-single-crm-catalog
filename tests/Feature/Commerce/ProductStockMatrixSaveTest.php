<?php

use App\Models\User;
use App\Modules\Commerce\Models\Product;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Permission::findOrCreate('commerce.manage', 'web');
    Permission::findOrCreate('commerce.view', 'web');
    $this->merchant = User::factory()->create();
    app(WorkspaceResolver::class)->current($this->merchant);
    $this->merchant->givePermissionTo(['commerce.manage', 'commerce.view']);
    $this->actingAs($this->merchant);
});

/**
 * @param  list<string>  $colors
 * @param  list<string>  $sizes
 */
function stockMatrixProduct(array $colors, array $sizes): Product
{
    test()->post(route('user.commerce.products.store'), [
        'name' => 'Kids Set', 'status' => 'active', 'single_piece_price' => 20, 'wholesale_price' => 12,
        'selling_mode' => 'wholesale', 'country_of_origin' => 'BD', 'short_description' => 'Set',
    ])->assertSessionHasNoErrors();

    $product = Product::query()->sole();
    foreach (['color' => $colors, 'size' => $sizes] as $position => $values) {
        $option = $product->options()->create(['workspace_id' => $product->workspace_id, 'name' => ucfirst($position), 'code' => $position, 'position' => $position === 'color' ? 1 : 2]);
        foreach ($values as $valuePosition => $value) {
            $option->values()->create(['workspace_id' => $product->workspace_id, 'value' => $value, 'position' => $valuePosition]);
        }
    }

    return $product;
}

/**
 * @return array<string, int>
 */
function stockByColorAndSize(Product $product): array
{
    return $product->variants()->get()
        ->mapWithKeys(fn ($variant): array => [$variant->attributes['color'].'|'.$variant->attributes['size'] => $variant->stock_quantity])
        ->all();
}

it('saves matrix stock for a color with a slash and stray whitespace in its stored value', function (): void {
    $product = stockMatrixProduct(['Black', "KHAKI/ TOUPI \u{00A0}"], ['S', 'M']);

    $this->put(route('user.commerce.products.details.update', $product), [
        'name' => 'Kids Set', 'moq' => 1,
        'stock_matrix_colors' => ['Black', 'KHAKI/ TOUPI'],
        'stock_matrix_sizes' => ['S', 'M'],
        'stock_matrix' => [[3, 2], [5, 7]],
    ])->assertSessionHasNoErrors();

    expect(stockByColorAndSize($product))->toBe([
        'Black|S' => 3, 'Black|M' => 2,
        "KHAKI/ TOUPI \u{00A0}|S" => 5, "KHAKI/ TOUPI \u{00A0}|M" => 7,
    ]);

    $this->put(route('user.commerce.products.details.update', $product), [
        'name' => 'Kids Set', 'moq' => 1,
        'stock_matrix_colors' => ['Black', 'KHAKI/ TOUPI'],
        'stock_matrix_sizes' => ['S', 'M'],
        'stock_matrix' => [[3, 2], [9, 4]],
    ])->assertSessionHasNoErrors();

    expect(stockByColorAndSize($product))->toMatchArray([
        "KHAKI/ TOUPI \u{00A0}|S" => 9, "KHAKI/ TOUPI \u{00A0}|M" => 4,
    ]);
});

it('rejects negative matrix quantities', function (): void {
    $product = stockMatrixProduct(['Black'], ['S']);

    $this->put(route('user.commerce.products.details.update', $product), [
        'name' => 'Kids Set', 'moq' => 1,
        'stock_matrix_colors' => ['Black'],
        'stock_matrix_sizes' => ['S'],
        'stock_matrix' => [[-1]],
    ])->assertSessionHasErrors('stock_matrix.0.0');
});

it('updates and shows stock when the variant attribute differs from the option value by whitespace', function (): void {
    $product = stockMatrixProduct(['Black', 'KHAKI/ TOUPI'], ['S']);
    $product->variants()->create([
        'workspace_id' => $product->workspace_id, 'sku' => 'KIDS-KHAKI', 'meta_retailer_id' => 'KIDS-KHAKI', 'price' => 20, 'stock_quantity' => 1,
        'attributes' => ['color' => "KHAKI/  TOUPI\u{00A0}", 'size' => 'S'], 'size' => 'S', 'status' => 'active',
    ]);

    $this->put(route('user.commerce.products.details.update', $product), [
        'name' => 'Kids Set', 'moq' => 1,
        'stock_matrix_colors' => ['Black', 'KHAKI/ TOUPI'],
        'stock_matrix_sizes' => ['S'],
        'stock_matrix' => [[3], [8]],
    ])->assertSessionHasNoErrors();

    $khaki = $product->variants()->get()->first(fn ($variant): bool => str_starts_with($variant->attributes['color'], 'KHAKI'));
    expect($khaki->stock_quantity)->toBe(8)
        ->and($product->variants()->count())->toBe(2);

    $this->get(route('user.commerce.products.edit', ['product' => $product, 'step' => 5]))
        ->assertOk()
        ->assertSee('name="stock_matrix[1][0]"', false);
});

it('revives an archived variant when its color is added back to the product', function (): void {
    $product = stockMatrixProduct(['Gray'], ['S']);
    $oldColor = $product->colors()->create(['workspace_id' => $product->workspace_id, 'name' => 'Gray', 'hex_code' => '#bdbdbd']);
    $variant = $product->variants()->create([
        'workspace_id' => $product->workspace_id, 'color_id' => $oldColor->id, 'sku' => 'KIDS-GRAY-S', 'meta_retailer_id' => 'KIDS-GRAY-S', 'price' => 20,
        'stock_quantity' => 0, 'attributes' => ['color' => 'Gray', 'size' => 'S'], 'size' => 'S', 'status' => 'archived',
    ]);
    $oldColor->delete();
    $gray = $product->colors()->create(['workspace_id' => $product->workspace_id, 'name' => 'Gray', 'hex_code' => '#bdbdbd']);

    $this->put(route('user.commerce.products.details.update', $product), [
        'name' => 'Kids Set', 'moq' => 1,
        'stock_matrix_colors' => ['Gray'], 'stock_matrix_sizes' => ['S'], 'stock_matrix' => [[19]],
    ])->assertSessionHasNoErrors();

    $variant->refresh();
    expect($variant->status)->toBe('active')
        ->and($variant->stock_quantity)->toBe(19)
        ->and($variant->color_id)->toBe($gray->id)
        ->and($product->variants()->count())->toBe(1);
});

it('shows the live variant stock in the matrix when an archived duplicate exists', function (): void {
    $product = stockMatrixProduct(['KHAKI/ TOUPI'], ['S']);
    foreach ([['OLD-KHAKI-S', 'archived', 3], ['NEW-KHAKI-S', 'active', 9]] as [$sku, $status, $stock]) {
        $product->variants()->create([
            'workspace_id' => $product->workspace_id, 'sku' => $sku, 'meta_retailer_id' => $sku, 'price' => 20,
            'stock_quantity' => $stock, 'attributes' => ['color' => 'KHAKI/ TOUPI', 'size' => 'S'], 'size' => 'S', 'status' => $status,
        ]);
    }

    $this->get(route('user.commerce.products.edit', ['product' => $product, 'step' => 5]))
        ->assertOk()
        ->assertSee('[[9]]', false);

    $this->put(route('user.commerce.products.details.update', $product), [
        'name' => 'Kids Set', 'moq' => 1,
        'stock_matrix_colors' => ['KHAKI/ TOUPI'], 'stock_matrix_sizes' => ['S'], 'stock_matrix' => [[12]],
    ])->assertSessionHasNoErrors();

    expect($product->variants()->where('sku', 'NEW-KHAKI-S')->value('stock_quantity'))->toBe(12);
});

it('hides and shows a color through the matrix toggle', function (): void {
    $product = stockMatrixProduct(['Black', 'Beige'], ['S', 'M']);
    $payload = [
        'name' => 'Kids Set', 'moq' => 1,
        'stock_matrix_colors' => ['Black', 'Beige'],
        'stock_matrix_sizes' => ['S', 'M'],
        'stock_matrix' => [[3, 2], [5, 7]],
    ];
    $statuses = fn (): array => $product->variants()->get()
        ->mapWithKeys(fn ($variant): array => [$variant->attributes['color'].'|'.$variant->attributes['size'] => $variant->status])
        ->all();

    $this->put(route('user.commerce.products.details.update', $product), $payload + ['stock_matrix_disabled' => [0, 1]])->assertSessionHasNoErrors();

    expect($statuses())->toBe(['Black|S' => 'active', 'Black|M' => 'active', 'Beige|S' => 'inactive', 'Beige|M' => 'inactive'])
        ->and(stockByColorAndSize($product))->toMatchArray(['Beige|S' => 5, 'Beige|M' => 7]);

    $this->get(route('user.commerce.products.edit', ['product' => $product, 'step' => 5]))->assertOk()->assertSee('name="stock_matrix_disabled[1]" :value="isColorDisabled(1) ? 1 : 0" value="1"', false);

    $this->put(route('user.commerce.products.details.update', $product), $payload + ['stock_matrix_disabled' => [0, 0]])->assertSessionHasNoErrors();

    expect(array_unique(array_values($statuses())))->toBe(['active']);
});

it('saves stock for a new wholesale product that has no single piece price', function (): void {
    $product = stockMatrixProduct(['Black', 'Navy'], ['S', 'M']);
    $product->update(['single_piece_price' => null, 'wholesale_price' => 10]);

    $this->put(route('user.commerce.products.details.update', $product), [
        'name' => 'Kids Set', 'moq' => 1, 'next_step' => 6, 'tier_prices' => '',
        'stock_matrix_colors' => ['Black', 'Navy'],
        'stock_matrix_sizes' => ['S', 'M'],
        'stock_matrix' => [[0, 0], [4, 0]],
    ])->assertSessionHasNoErrors()->assertRedirect(route('user.commerce.products.edit', ['product' => $product, 'step' => 6]));

    expect($product->variants()->count())->toBe(4)
        ->and($product->variants()->pluck('price')->unique()->map(fn ($price): float => (float) $price)->all())->toBe([10.0])
        ->and(stockByColorAndSize($product)['Navy|S'])->toBe(4);
});

it('asks for a price instead of failing when a product has none', function (): void {
    $product = stockMatrixProduct(['Black'], ['S']);
    $product->update(['single_piece_price' => null, 'wholesale_price' => null]);

    $this->put(route('user.commerce.products.details.update', $product), [
        'name' => 'Kids Set', 'moq' => 1, 'next_step' => 6,
        'stock_matrix_colors' => ['Black'], 'stock_matrix_sizes' => ['S'], 'stock_matrix' => [[3]],
    ])->assertSessionHasErrors('price');

    expect($product->variants()->count())->toBe(0);
});
