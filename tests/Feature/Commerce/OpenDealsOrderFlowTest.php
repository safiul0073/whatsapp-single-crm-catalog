<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\PriceCountry;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Services\OrderWorkflowService;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array']);
    Queue::fake();
    Http::fake();
    $this->owner = User::factory()->create();
    $this->store = app(WorkspaceResolver::class)->current($this->owner);
    $this->store->update(['settings' => ['commerce' => ['currency' => 'USD', 'payment_methods' => [['id' => 'bank', 'name' => 'Bank transfer', 'active' => '1', 'recipient_details' => 'Test bank', 'instructions' => 'Transfer', 'sort_order' => 0, 'fields' => []]]]]]);
    StorefrontSetting::query()->updateOrCreate(['workspace_id' => $this->store->id], ['config' => ['guest_checkout' => true]]);
    StoreDomain::query()->create(['workspace_id' => $this->store->id, 'host' => 'flow.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);

    $product = function (string $name, array $values): Product {
        $product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => $name, 'slug' => Str::slug($name), 'sku' => Str::slug($name), 'status' => 'active', 'visibility' => 'published', 'default_unit_weight_kg' => 0.5, ...$values]);
        $color = $product->colors()->create(['workspace_id' => $this->store->id, 'name' => 'Black']);
        foreach (['S', 'M'] as $size) {
            $product->variants()->create(['workspace_id' => $this->store->id, 'color_id' => $color->id, 'sku' => $product->sku.$size, 'meta_retailer_id' => $product->sku.$size, 'size' => $size, 'price' => $values['single_piece_price'] ?? $values['wholesale_price'], 'stock_quantity' => 50, 'status' => 'active']);
        }

        return $product;
    };
    $this->hoodie = $product('Deal hoodie', ['selling_mode' => 'retail', 'single_piece_price' => 20]);
    $this->shirt = $product('Retail shirt', ['selling_mode' => 'retail', 'single_piece_price' => 12]);
    $this->jacket = $product('Wholesale jacket', ['selling_mode' => 'wholesale', 'wholesale_price' => 8, 'ws_enabled' => true, 'ws_main_moq' => 3, 'ws_color_moq' => 1, 'ws_min_sizes' => 1, 'ws_ratio_multiplier' => 1]);
    $this->jacket->update(['ws_size_ratios' => [$this->jacket->colors()->value('id') => ['S' => 2, 'M' => 1]]]);
    $this->box = PackTemplate::query()->create(['workspace_id' => $this->store->id, 'name' => 'Growth box', 'published' => true, 'max_weight_kg' => 2]);

    PriceCountry::query()->create(['workspace_id' => $this->store->id, 'country_code' => 'US', 'retail_percent' => 25, 'wholesale_percent' => 50]);
    $this->method = ShippingMethod::query()->create(['workspace_id' => $this->store->id, 'name' => 'Air', 'code' => 'air', 'type' => 'air', 'is_active' => true]);
    foreach (['US' => [10, false], 'GB' => [8, false], 'CA' => [6, true]] as $country => [$price, $sample]) {
        $zone = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => $country, 'code' => $country, 'is_active' => true]);
        $zone->countries()->create(['workspace_id' => $this->store->id, 'country_code' => $country]);
        ShippingRate::query()->create(['workspace_id' => $this->store->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $this->method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 100, 'price' => $price, 'price_per_kg' => 1, 'currency' => 'USD', 'is_active' => true, 'is_sample' => $sample]);
    }

    $this->stock = fn (): array => collect([$this->hoodie, $this->shirt, $this->jacket])->flatMap(fn (Product $p) => $p->variants()->orderBy('id')->pluck('stock_quantity'))->map(fn ($n): int => (int) $n)->all();
    $this->headersFor = fn (string $country): array => ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'flow.localhost', 'X-Store-Country' => $country];
    $this->address = fn (string $country): array => ['shipping_address' => ['name' => 'Guest', 'phone' => '+12025550123', 'line1' => '9 Lane', 'city' => 'City', 'country' => $country], 'payment_method_id' => 'bank'];
});

/**
 * A guest cart with a full Open Deals box (4 hoodies), 2 retail shirts and one wholesale pack of 3 jackets.
 *
 * @return array<string, string>
 */
function openDealsMixedCart($test, string $country): array
{
    $headers = ($test->headersFor)($country);
    $headers['X-Cart-Token'] = $test->postJson('/api/storefront/v1/cart', [], $headers)->assertCreated()->json('data.cart_token');
    $items = $test->hoodie->variants()->orderBy('id')->pluck('id')->map(fn (int $id): array => ['variant_id' => $id, 'quantity' => 2])->all();
    $add = fn (string $path, array $body) => $test->postJson("/api/storefront/v1/cart/{$path}", $body, [...$headers, 'Idempotency-Key' => (string) Str::uuid()])->assertOk();
    $add('groups', ['selection' => ['type' => 'custom_pack', 'template_id' => $test->box->id, 'pack_count' => 1, 'items' => $items]]);
    $add('items', ['variant_id' => $test->shirt->variants()->value('id'), 'quantity' => 2]);
    $add('groups', ['selection' => ['type' => 'standard_wholesale', 'product_id' => $test->jacket->id, 'colors' => [['color_id' => $test->jacket->colors()->value('id'), 'box_count' => 1]]]]);

    return $headers;
}

it('takes an Open Deals, retail and wholesale order from the cart to a cancelled order', function (string $country, array $prices, string $subtotal, string $shipping, string $total): void {
    $headers = openDealsMixedCart($this, $country);
    $cart = $this->getJson('/api/storefront/v1/cart', $headers)->assertOk()->assertJsonPath('data.subtotal', $subtotal)->assertJsonPath('data.checkout_allowed', true);
    expect(collect($cart->json('data.items'))->mapWithKeys(fn (array $item): array => [$item['name'] => $item['price']])->all())->toEqual($prices);

    // Only the box and the retail pieces are weighed: 2 kg + 1 kg.
    $checkout = [...($this->address)($country), 'shipping_method_id' => $this->method->id];
    $this->postJson('/api/storefront/v1/checkout/guest/preview', $checkout, $headers)->assertOk()
        ->assertJsonPath('data.subtotal', $subtotal)->assertJsonPath('data.shipping_amount', $shipping)->assertJsonPath('data.total', $total);
    $id = $this->postJson('/api/storefront/v1/checkout/guest/orders', $checkout, [...$headers, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

    $order = Order::query()->findOrFail($id);
    expect(number_format((float) $order->total, 2, '.', ''))->toBe($total)
        ->and($order->groups()->where('mode', 'retail')->whereNotNull('pack_snapshot')->first()->pack_snapshot['name'])->toBe('Growth box')
        ->and($order->groups()->where('mode', 'wholesale')->exists())->toBeTrue()
        ->and($order->items()->sum('quantity'))->toEqual(9);

    $this->actingAs($this->owner);
    $this->get(route('user.commerce.orders.show', $order))->assertOk()->assertSee('Growth box')->assertSee('Retail shirt')->assertSee('Wholesale jacket');
    $this->get(route('user.commerce.orders.packing-slip', $order))->assertOk()->assertSee('Deal hoodie')->assertSee('Wholesale jacket');
    $this->get(route('user.commerce.orders.invoice.print', $order))->assertOk()->assertSee('Deal hoodie');
    expect($this->get(route('user.commerce.orders.invoice', $order))->assertOk()->getContent())->toStartWith('%PDF');

    app(OrderWorkflowService::class)->transition($order->fresh(), 'paid');
    expect(($this->stock)())->toBe([48, 48, 48, 50, 48, 49]);
    app(OrderWorkflowService::class)->transition($order->fresh(), 'cancelled');
    expect(($this->stock)())->toBe([50, 50, 50, 50, 50, 50]);
})->with([
    'United States, with its own prices' => ['US', ['Deal hoodie' => '25.00', 'Retail shirt' => '15.00', 'Wholesale jacket' => '12.00'], '166.00', '13.00', '179.00'],
    'United Kingdom, at base prices' => ['GB', ['Deal hoodie' => '20.00', 'Retail shirt' => '12.00', 'Wholesale jacket' => '8.00'], '128.00', '11.00', '139.00'],
]);

it('never charges a sample rate and asks for a shipping quote instead', function (): void {
    $headers = openDealsMixedCart($this, 'CA');

    $this->postJson('/api/storefront/v1/checkout/guest/preview', ($this->address)('CA'), $headers)->assertOk()
        ->assertJsonPath('data.shipping_quote_required', true)->assertJsonPath('data.shipping_amount', null)
        ->assertJsonPath('data.total', null)->assertJsonPath('data.shipping_options', []);
});

it('charges the USA rate where a country has no real rate, once the store turns that on', function (string $country): void {
    $this->store->forceFill(['settings' => [...$this->store->settings ?? [], 'shipping' => ['usa_fallback' => true]]])->save();
    $headers = openDealsMixedCart($this, $country);

    // Base prices, and the USA zone's 10 + 1 per kg for 3 kg.
    $this->postJson('/api/storefront/v1/checkout/guest/preview', ($this->address)($country), $headers)->assertOk()
        ->assertJsonPath('data.shipping_quote_required', false)->assertJsonPath('data.subtotal', '128.00')
        ->assertJsonPath('data.shipping_amount', '13.00')->assertJsonPath('data.total', '141.00');
    $id = $this->postJson('/api/storefront/v1/checkout/guest/orders', [...($this->address)($country), 'shipping_method_id' => $this->method->id], [...$headers, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    expect((float) Order::query()->findOrFail($id)->total)->toBe(141.0);

    // The box on its own weighs 2 kg, and its estimate is what checkout would charge.
    $items = $this->hoodie->variants()->orderBy('id')->pluck('id')->map(fn (int $id): array => ['variant_id' => $id, 'quantity' => 2])->all();
    $this->postJson('/api/storefront/v1/pack-boxes/estimate', ['country' => $country, 'boxes' => [['template_id' => $this->box->id, 'pack_count' => 1, 'items' => $items]]], $headers)->assertOk()
        ->assertJsonPath('data.shipping_estimate.price', '12.00')->assertJsonPath('data.shipping_estimate.country', $country)
        ->assertJsonPath('data.rates_are_sample', false)->assertJsonPath('data.boxes.0.journey.current.shipping', '12.00');
})->with(['no zone' => 'DE', 'only a sample rate' => 'CA']);
