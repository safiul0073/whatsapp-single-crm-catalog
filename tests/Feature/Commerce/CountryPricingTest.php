<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\PriceCountry;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductTierPrice;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Currencies\Models\Currency;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array', 'commerce.geoip.url' => 'https://geo.test/{ip}']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Schema::dropIfExists('users');
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_02_09_055051_create_permission_tables.php'))->up();
    (require app_path('Modules/SystemNotifications/Database/Migrations/2026_03_29_000001_create_system_notifications_table.php'))->up();
    (require app_path('Modules/Currencies/Database/Migrations/2026_04_01_000001_create_currencies_table.php'))->up();
    Queue::fake();
    Gate::before(fn () => true);

    $this->owner = User::query()->create(['id' => 1, 'name' => 'Store Owner', 'email' => 'owner@example.com', 'password' => bcrypt('secret123'), 'email_verified_at' => now()]);
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'owner_id' => $this->owner->id, 'status' => 'active', 'settings' => ['commerce' => ['currency' => 'USD', 'payment_methods' => [['id' => 'bank', 'name' => 'Bank transfer', 'active' => '1', 'recipient_details' => 'Test bank', 'instructions' => 'Transfer', 'sort_order' => 0, 'fields' => []]]]]]);
    WorkspaceMember::query()->create(['workspace_id' => $this->store->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'is_active' => true]);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    foreach ([$this->store, $this->other] as $w) {
        StoreDomain::query()->create(['workspace_id' => $w->id, 'host' => $w->slug.'.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    }
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];
    $this->product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirt', 'slug' => 'shirt', 'sku' => 'shirt', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20, 'wholesale_price' => 10]);
    $this->variant = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $this->product->id, 'sku' => 'shirt-m', 'meta_retailer_id' => 'shirt-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 50, 'status' => 'active']);
    $this->usa = PriceCountry::query()->create(['workspace_id' => $this->store->id, 'country_code' => 'US', 'retail_percent' => 25, 'wholesale_percent' => 25]);
});
afterEach(function (): void {
    DB::disconnect('sqlite');
});

/**
 * A guest cart with two shirts, deliverable to Bangladesh and the USA for 5.00.
 *
 * @return array{0: array<string, string>, 1: array<string, mixed>}
 */
function countryCheckout($test, string $browsing, string $delivery): array
{
    StorefrontSetting::query()->updateOrCreate(['workspace_id' => $test->store->id], ['config' => ['guest_checkout' => true]]);
    $zone = ShippingZone::query()->create(['workspace_id' => $test->store->id, 'name' => 'World', 'code' => 'WORLD', 'is_active' => true]);
    foreach (['BD', 'US'] as $code) {
        $zone->countries()->create(['workspace_id' => $test->store->id, 'country_code' => $code]);
    }
    $method = ShippingMethod::query()->create(['workspace_id' => $test->store->id, 'name' => 'Delivery', 'code' => 'standard', 'type' => 'standard', 'is_active' => true]);
    ShippingRate::query()->create(['workspace_id' => $test->store->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 100, 'price' => 5, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);
    $headers = [...$test->headers, 'X-Store-Country' => $browsing, 'Idempotency-Key' => (string) Str::uuid()];
    $headers['X-Cart-Token'] = $test->postJson('/api/storefront/v1/cart', [], $headers)->assertCreated()->json('data.cart_token');
    $test->postJson('/api/storefront/v1/cart/items', ['variant_id' => $test->variant->id, 'quantity' => 2], $headers)->assertOk();

    return [$headers, ['shipping_address' => ['name' => 'Guest', 'phone' => $delivery === 'US' ? '+12025550123' : '+8801711000111', 'line1' => '9 Lane', 'city' => 'City', 'country' => $delivery], 'shipping_method_id' => $method->id, 'payment_method_id' => 'bank']];
}

it('shows base prices without a set-up country and the percentage where one is set', function (): void {
    foreach ([[], ['X-Store-Country' => 'FR'], ['X-Store-Country' => 'nonsense']] as $extra) {
        $this->getJson('/api/storefront/v1/catalog/products/shirt', [...$this->headers, ...$extra])->assertOk()->assertJsonPath('data.price', '20.0000')->assertJsonPath('data.wholesale_price', '10.0000');
    }

    $this->getJson('/api/storefront/v1/catalog/products/shirt', [...$this->headers, 'X-Store-Country' => 'us'])->assertOk()
        ->assertJsonPath('data.price', '25.0000')->assertJsonPath('data.wholesale_price', '12.5000')->assertJsonPath('data.variants.0.price', '25.0000');
    expect($this->product->fresh()->single_piece_price)->toBe('20.0000');
});

it('keeps country prices inside their own store', function (): void {
    Product::query()->create(['workspace_id' => $this->other->id, 'name' => 'Cap', 'slug' => 'cap', 'sku' => 'cap', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20, 'wholesale_price' => 10]);

    $this->getJson('/api/storefront/v1/catalog/products/cap', [...$this->headers, 'X-Store-Host' => 'two.localhost', 'X-Store-Country' => 'US'])->assertOk()->assertJsonPath('data.price', '20.0000');
});

it('prefers exact prices and moves quantity discounts and packs with the wholesale price', function (): void {
    ProductTierPrice::query()->create(['workspace_id' => $this->store->id, 'product_id' => $this->product->id, 'min_quantity' => 100, 'unit_price' => 8]);
    $this->product->update(['ws_pack_prices' => [['packs' => 1, 'price' => '50'], ['packs' => 5, 'price' => '200']]]);
    $this->usa->productPrices()->create(['product_id' => $this->product->id, 'single_piece_price' => 33, 'wholesale_price' => 15, 'pack_prices' => ['5' => '280']]);

    $priced = app(CountryPricingService::class)->productFor($this->product->fresh(), 'US');

    expect($priced->single_piece_price)->toBe('33.0000')
        ->and($priced->wholesale_price)->toBe('15.0000')
        ->and($priced->tierPrices->first()->unit_price)->toBe('12.0000')
        ->and($priced->packPrices())->toBe([['packs' => 1, 'price' => '75.00'], ['packs' => 5, 'price' => '280']])
        ->and($priced->isDirty())->toBeFalse();
});

it('sorts and filters products by the country price', function (): void {
    $cap = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Cap', 'slug' => 'cap', 'sku' => 'cap', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'ws_enabled' => true, 'single_piece_price' => 22]);
    $this->usa->productPrices()->create(['product_id' => $cap->id, 'single_piece_price' => 5]);
    $usa = [...$this->headers, 'X-Store-Country' => 'US'];

    expect($this->getJson('/api/storefront/v1/catalog/products?sort=price_asc', $this->headers)->assertOk()->json('data.*.slug'))->toBe(['shirt', 'cap'])
        ->and($this->getJson('/api/storefront/v1/catalog/products?sort=price_asc', $usa)->assertOk()->json('data.*.slug'))->toBe(['cap', 'shirt'])
        ->and($this->getJson('/api/storefront/v1/catalog/products?price_min=24', $usa)->assertOk()->json('data.*.slug'))->toBe(['shirt'])
        ->and($this->getJson('/api/storefront/v1/catalog/products?price_min=24', $this->headers)->assertOk()->json('data'))->toBe([]);
});

it('charges the delivery country price even when the customer browsed from another country', function (string $browsing, string $delivery, string $cartTotal, string $charged): void {
    [$headers, $data] = countryCheckout($this, $browsing, $delivery);

    $this->getJson('/api/storefront/v1/cart', $headers)->assertOk()->assertJsonPath('data.total', $cartTotal);
    $this->postJson('/api/storefront/v1/checkout/guest/preview', $data, $headers)->assertOk()->assertJsonPath('data.total', $charged);
    $this->postJson('/api/storefront/v1/checkout/guest/orders', $data, $headers)->assertCreated()->assertJsonPath('data.total', $charged);
    expect((float) Order::query()->sole()->total)->toBe((float) $charged);
})->with([
    'USA to USA' => ['US', 'US', '50.00', '55.00'],
    'Bangladesh browsing, USA delivery' => ['BD', 'US', '40.00', '55.00'],
    'USA browsing, Bangladesh delivery' => ['US', 'BD', '50.00', '45.00'],
]);

it('detects the visitor country from the edge header or IP and returns its language and currency', function (): void {
    Currency::query()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'exchange_rate' => 1, 'is_active' => true]);
    Currency::query()->create(['code' => 'BDT', 'name' => 'Taka', 'symbol' => 'Tk', 'exchange_rate' => 120, 'is_active' => true]);
    Currency::query()->create(['code' => 'BRL', 'name' => 'Real', 'symbol' => 'R$', 'exchange_rate' => 0, 'is_active' => true]);
    Http::fake(['geo.test/103.4.145.1' => Http::response(['countryCode' => 'BD']), 'geo.test/*' => Http::response([], 500)]);
    $url = '/api/storefront/v1/geo/region';

    $this->getJson($url, [...$this->headers, 'X-Storefront-Client-IP' => '103.4.145.1'])->assertOk()
        ->assertExactJson(['data' => ['country' => 'BD', 'locale' => 'bn', 'currency' => 'BDT', 'rate' => 120, 'store_currency' => 'USD']]);
    // A currency without an exchange rate falls back to the store currency.
    $this->getJson($url, [...$this->headers, 'X-Client-Country' => 'BR', 'X-Storefront-Client-IP' => '103.4.145.1'])->assertOk()
        ->assertExactJson(['data' => ['country' => 'BR', 'locale' => 'pt', 'currency' => 'USD', 'rate' => 1, 'store_currency' => 'USD']]);
    $this->getJson($url.'?country=SA', $this->headers)->assertOk()->assertJsonPath('data.locale', 'ar');
    $this->getJson($url, [...$this->headers, 'X-Storefront-Client-IP' => '8.8.8.8'])->assertOk()->assertJsonPath('data.country', null)->assertJsonPath('data.locale', 'en');
    // The browser's time zone is used only when the IP gives no country.
    foreach (['Asia/Dhaka' => 'BD', 'America/New_York' => 'US', 'UTC' => null, 'Etc/GMT+3' => null, 'No/Where' => null, '../x' => null] as $timezone => $country) {
        $this->getJson($url.'?'.http_build_query(['timezone' => $timezone]), [...$this->headers, 'X-Storefront-Client-IP' => '127.0.0.1'])->assertOk()->assertJsonPath('data.country', $country);
    }
    $this->getJson($url.'?timezone=America/New_York', [...$this->headers, 'X-Storefront-Client-IP' => '103.4.145.1'])->assertOk()->assertJsonPath('data.country', 'BD');
    $this->getJson($url, [...$this->headers, 'X-Storefront-Client-IP' => '127.0.0.1'])->assertOk()->assertJsonPath('data.country', null);
});

it('lets the owner add a country, set exact prices and remove it', function (): void {
    $this->actingAs($this->owner)->withoutMiddleware();

    $this->post(route('user.commerce.country-prices.store'), ['country_code' => 'gb', 'retail_percent' => '-10', 'wholesale_percent' => '-10'])->assertSessionHasNoErrors()->assertRedirect();
    $britain = PriceCountry::query()->where('country_code', 'GB')->sole();
    Queue::assertPushed(RevalidateStorefront::class);

    $foreign = Product::query()->create(['workspace_id' => $this->other->id, 'name' => 'Cap', 'slug' => 'cap', 'sku' => 'cap', 'status' => 'active']);
    $this->put(route('user.commerce.country-prices.products', $britain->id), ['products' => [$this->product->id => ['single_piece_price' => '17.50', 'wholesale_price' => null], $foreign->id => ['single_piece_price' => '1']]])->assertSessionHasNoErrors();
    expect($britain->productPrices()->pluck('single_piece_price', 'product_id')->all())->toBe([$this->product->id => '17.5000']);

    $this->put(route('user.commerce.country-prices.products', $britain->id), ['products' => [$this->product->id => ['single_piece_price' => null, 'wholesale_price' => null]]])->assertSessionHasNoErrors();
    expect($britain->productPrices()->count())->toBe(0);

    $this->delete(route('user.commerce.country-prices.destroy', $britain->id))->assertRedirect();
    expect(PriceCountry::query()->pluck('country_code')->all())->toBe(['US']);

    $foreignCountry = PriceCountry::query()->create(['workspace_id' => $this->other->id, 'country_code' => 'US', 'retail_percent' => 1, 'wholesale_percent' => 1]);
    $this->put(route('user.commerce.country-prices.update', $foreignCountry->id), ['retail_percent' => 50, 'wholesale_percent' => 50])->assertNotFound();
    $this->post(route('user.commerce.country-prices.store'), ['country_code' => 'US', 'retail_percent' => 5, 'wholesale_percent' => 5])->assertSessionHasErrors('country_code');
    $this->post(route('user.commerce.country-prices.store'), ['country_code' => 'DE', 'retail_percent' => -100, 'wholesale_percent' => -100])->assertSessionHasErrors(['retail_percent', 'wholesale_percent']);
});

it('shows the owner each product with its normal and calculated country price', function (): void {
    $this->product->update(['ws_pack_prices' => [['packs' => 5, 'price' => '40']], 'ws_enabled' => true]);
    $this->usa->productPrices()->create(['product_id' => $this->product->id, 'single_piece_price' => 33]);
    Product::query()->create(['workspace_id' => $this->other->id, 'name' => 'Foreign Cap', 'slug' => 'cap', 'sku' => 'cap', 'status' => 'active']);

    $this->actingAs($this->owner)->get(route('user.commerce.country-prices.index'))->assertOk()->assertSee('United States')->assertSee('Retail +25% · Wholesale +25%')->assertSee('1 product with exact prices');
    $this->actingAs($this->owner)->get(route('user.commerce.country-prices.show', $this->usa->id))->assertOk()
        ->assertSee('Prices for United States')->assertSee('value="33"', false)->assertSee('placeholder="12.50"', false)->assertDontSee('Foreign Cap');
});

it('changes retail and wholesale prices by their own percentages', function (): void {
    ProductTierPrice::query()->create(['workspace_id' => $this->store->id, 'product_id' => $this->product->id, 'min_quantity' => 100, 'unit_price' => 8]);
    $this->product->update(['ws_pack_prices' => [['packs' => 5, 'price' => '200']]]);
    $this->usa->update(['retail_percent' => 0, 'wholesale_percent' => 50]);
    $usa = [...$this->headers, 'X-Store-Country' => 'US'];

    $this->getJson('/api/storefront/v1/catalog/products/shirt', $usa)->assertOk()
        ->assertJsonPath('data.price', '20.0000')->assertJsonPath('data.variants.0.price', '20.0000')->assertJsonPath('data.wholesale_price', '15.0000');
    $priced = app(CountryPricingService::class)->productFor($this->product->fresh(), 'US');
    expect($priced->tierPrices->first()->unit_price)->toBe('12.0000')->and($priced->packPrices())->toBe([['packs' => 5, 'price' => '300.00']]);
    $this->getJson('/api/storefront/v1/catalog/products?price_min=21', $usa)->assertOk()->assertJsonPath('data', []);

    $this->usa->update(['retail_percent' => 10, 'wholesale_percent' => 0]);
    app()->forgetScopedInstances();
    $this->getJson('/api/storefront/v1/catalog/products/shirt', $usa)->assertOk()->assertJsonPath('data.price', '22.0000')->assertJsonPath('data.wholesale_price', '10.0000');
});

it('estimates box shipping for the shopper country unless a delivery country is sent', function (): void {
    $this->product->update(['default_unit_weight_kg' => 0.5]);
    $method = ShippingMethod::query()->create(['workspace_id' => $this->store->id, 'name' => 'Delivery', 'code' => 'standard', 'type' => 'standard', 'is_active' => true]);
    foreach (['CA' => 5, 'BD' => 9] as $code => $price) {
        $zone = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => $code, 'code' => $code, 'is_active' => true]);
        $zone->countries()->create(['workspace_id' => $this->store->id, 'country_code' => $code]);
        ShippingRate::query()->create(['workspace_id' => $this->store->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'price' => $price, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);
    }
    $template = PackTemplate::query()->create(['workspace_id' => $this->store->id, 'name' => 'Box', 'slug' => 'box', 'min_weight_kg' => 0, 'max_weight_kg' => 10, 'min_quantity' => 1, 'published' => true]);
    $body = ['boxes' => [['template_id' => $template->id, 'pack_count' => 1, 'items' => [['variant_id' => $this->variant->id, 'quantity' => 2]]]]];
    $estimate = fn (array $headers, array $extra = []) => $this->postJson('/api/storefront/v1/pack-boxes/estimate', [...$body, ...$extra], [...$this->headers, ...$headers])->assertOk();

    $estimate(['X-Store-Country' => 'BD'])->assertJsonPath('data.shipping_estimate.country', 'BD')->assertJsonPath('data.shipping_estimate.price', '9.00');
    $estimate(['X-Store-Country' => 'BD'], ['country' => 'CA'])->assertJsonPath('data.shipping_estimate.country', 'CA');
    $estimate(['X-Store-Country' => 'FR'])->assertJsonPath('data.shipping_estimate', null);
    $estimate([])->assertJsonPath('data.shipping_estimate.country', 'CA');
});

it('warns the owner when a priced country has no usable shipping rate', function (): void {
    $index = fn () => $this->actingAs($this->owner)->get(route('user.commerce.country-prices.index'))->assertOk();
    $show = fn () => $this->actingAs($this->owner)->get(route('user.commerce.country-prices.show', $this->usa->id))->assertOk();
    $index()->assertSee('No shipping rates');
    $show()->assertSee('You have no active shipping rates for United States');

    countryCheckout($this, 'US', 'US');
    $index()->assertDontSee('No shipping rates');
    $show()->assertDontSee('You have no active shipping rates');

    ShippingRate::query()->update(['is_sample' => true]);
    $index()->assertSee('No shipping rates');
});

it('does not warn about a country that pays the USA shipping rate, unless its zone is switched off', function (): void {
    $germany = PriceCountry::query()->create(['workspace_id' => $this->store->id, 'country_code' => 'DE', 'retail_percent' => 0, 'wholesale_percent' => 0]);
    countryCheckout($this, 'US', 'US');
    $warning = 'You have no active shipping rates for Germany';
    $show = fn () => $this->actingAs($this->owner)->get(route('user.commerce.country-prices.show', $germany->id))->assertOk();
    $show()->assertSee($warning);

    $this->store->forceFill(['settings' => [...$this->store->settings, 'shipping' => ['usa_fallback' => true]]])->save();
    $show()->assertDontSee($warning);

    $zone = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => 'Off', 'code' => 'OFF', 'is_active' => false]);
    $zone->countries()->create(['workspace_id' => $this->store->id, 'country_code' => 'DE']);
    $show()->assertSee($warning);

    $zone->delete();
    ShippingRate::query()->update(['is_sample' => true]);
    $show()->assertSee($warning);
});

it('saves country pack prices from the product form', function (): void {
    $this->actingAs($this->owner)->withoutMiddleware(ValidateCsrfToken::class);
    $save = fn (mixed $rows) => $this->put(route('user.commerce.products.details.update', $this->product), ['name' => 'Shirt', 'ws_moq_unit' => 'packs', 'ws_pack_prices' => $rows]);
    $packs = fn (string $code): ?array => PriceCountry::query()->where('workspace_id', $this->store->id)->where('country_code', $code)->first()?->productPrices()->first()?->pack_prices;
    $this->usa->productPrices()->create(['product_id' => $this->product->id, 'single_piece_price' => 33]);

    $save([['packs' => 10, 'price' => '500', 'countries' => ['US' => '700', 'GB' => '650', 'FR' => '']], ['packs' => 20, 'price' => '900', 'countries' => ['US' => '']]])->assertSessionHasNoErrors();
    expect($this->product->fresh()->ws_pack_prices)->toBe([['packs' => 10, 'price' => '500'], ['packs' => 20, 'price' => '900']])
        ->and($packs('US'))->toBe([10 => '700'])->and($packs('GB'))->toBe([10 => '650'])
        ->and(PriceCountry::query()->where('country_code', 'FR')->exists())->toBeFalse()
        ->and($this->usa->productPrices()->sole()->single_piece_price)->toBe('33.0000');

    app()->forgetScopedInstances();
    $pricing = app(CountryPricingService::class);
    expect($pricing->productFor($this->product->fresh(), 'US')->packPrices())->toBe([['packs' => 10, 'price' => '700'], ['packs' => 20, 'price' => '1125.00']])
        ->and($pricing->productFor($this->product->fresh(), 'FR')->packPrices()[0]['price'])->toBe('500');

    // A client that does not know about country prices, such as the mobile app, leaves them alone.
    $save([['packs' => 10, 'price' => '510']])->assertSessionHasNoErrors();
    expect($packs('US'))->toBe([10 => '700']);

    $save([['packs' => 10, 'price' => '', 'countries' => ['US' => '700']]])->assertSessionHasErrors('ws_pack_prices.0.price');
    $save([['packs' => 10, 'price' => '500', 'countries' => ['ZZ' => '700']]])->assertSessionHasErrors('ws_pack_prices.0.countries');
    $save([['packs' => 10, 'price' => '500', 'countries' => ['US' => '-1']]])->assertSessionHasErrors('ws_pack_prices.0.countries.US');

    $save([['packs' => 12, 'price' => '600', 'countries' => ['US' => '', 'GB' => '']]])->assertSessionHasNoErrors();
    expect($packs('US'))->toBeNull()->and($packs('GB'))->toBeNull()->and($this->usa->productPrices()->count())->toBe(1);
});

it('copies country prices to a duplicated product', function (): void {
    $this->usa->productPrices()->create(['product_id' => $this->product->id, 'single_piece_price' => 33, 'wholesale_price' => 15, 'pack_prices' => ['10' => '700']]);

    $this->actingAs($this->owner)->withoutMiddleware(ValidateCsrfToken::class)->post(route('user.commerce.products.duplicate', $this->product))->assertSessionHasNoErrors()->assertRedirect();

    $copy = Product::query()->where('workspace_id', $this->store->id)->whereKeyNot($this->product->id)->sole();
    $price = $this->usa->productPrices()->where('product_id', $copy->id)->sole();
    expect($price->single_piece_price)->toBe('33.0000')->and($price->wholesale_price)->toBe('15.0000')->and($price->pack_prices)->toBe([10 => '700'])
        ->and($this->usa->productPrices()->where('product_id', $this->product->id)->count())->toBe(1);
});
