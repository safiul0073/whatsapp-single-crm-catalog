<?php

use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductMedia;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Services\SmartBoxJourneyService;
use App\Modules\Media\Models\Media;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Shipping\Services\RateSheetImportService;
use App\Modules\Shipping\Services\ShippingCalculatorService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'storefront.preview_secret' => str_repeat('v', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Queue::fake();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active']);
    StoreDomain::query()->create(['workspace_id' => $this->store->id, 'host' => 'one.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];

    $this->zone = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => 'North America', 'code' => 'NA', 'is_active' => true]);
    $this->zone->countries()->create(['workspace_id' => $this->store->id, 'country_code' => 'US']);
    $this->method = ShippingMethod::query()->create(['workspace_id' => $this->store->id, 'name' => 'DHL', 'code' => 'dhl', 'type' => 'air', 'is_active' => true]);
    $this->boxes = collect([2, 5, 10])->mapWithKeys(fn (int $kg): array => [$kg => PackTemplate::query()->create(['workspace_id' => $this->store->id, 'name' => "{$kg} kg box", 'published' => true, 'max_weight_kg' => $kg])]);
});
afterEach(function (): void {
    DB::disconnect('sqlite');
});

function smartBoxProduct($test, string $name, float $price, float $kg, int $stock = 500, ?float $resale = null): ProductVariant
{
    $product = Product::query()->create(['workspace_id' => $test->store->id, 'name' => $name, 'slug' => strtolower($name), 'sku' => strtolower($name), 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'retail', 'single_piece_price' => $price, 'default_unit_weight_kg' => $kg, 'suggested_resale_price' => $resale]);

    return ProductVariant::query()->create(['workspace_id' => $test->store->id, 'product_id' => $product->id, 'sku' => strtolower($name).'-m', 'meta_retailer_id' => strtolower($name).'-m', 'size' => 'M', 'price' => $price, 'weight_kg' => $kg, 'stock_quantity' => $stock, 'status' => 'active']);
}

function smartBoxRate($test, float $price, float $perKg, bool $sample = false): ShippingRate
{
    return ShippingRate::query()->create(['workspace_id' => $test->store->id, 'shipping_zone_id' => $test->zone->id, 'shipping_method_id' => $test->method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 100, 'price' => $price, 'price_per_kg' => $perKg, 'currency' => 'USD', 'is_active' => true, 'is_sample' => $sample]);
}

function smartBoxJourney($test, int $boxKg, array $items): array
{
    $box = ['template_id' => $test->boxes[$boxKg]->id, 'pack_count' => 1, 'items' => $items];

    return $test->postJson('/api/storefront/v1/pack-boxes/estimate', ['country' => 'US', 'boxes' => [$box]], $test->headers)->assertOk()->json('data.boxes.0.journey');
}

it('shows the shipping-inclusive cost per item now and the savings in a full bigger box', function () {
    $hoodie = smartBoxProduct($this, 'Hoodie', 10, 0.5, resale: 25);
    smartBoxRate($this, 20, 5);

    $journey = smartBoxJourney($this, 2, [['variant_id' => $hoodie->id, 'quantity' => 2]]);

    // Now: 1 kg, shipping 20 + 5 = 25, goods 20, so 45 / 2 = 22.50 per item.
    expect($journey['current'])->toMatchArray(['pieces' => 2, 'product_kg' => 1, 'shipping' => '25.00', 'order_cost' => '45.00', 'unit_cost' => '22.50'])
        ->and($journey['current']['skus'][0]['suggested_resale_price'])->toBe('25.00')
        ->and($journey['next_level_id'])->toBe($this->boxes[5]->id)
        ->and($journey['remaining_kg'])->toEqual(1)
        ->and($journey['rates_are_sample'])->toBeFalse();

    $five = collect($journey['levels'])->firstWhere('template_id', $this->boxes[5]->id);
    // Full 5 kg box: 10 pieces, shipping 20 + 25 = 45, goods 100, so 145 / 10 = 14.50 per item.
    expect($five)->toMatchArray(['pieces' => 10, 'unit_cost' => '14.50', 'utilization_percent' => 100.0, 'limited_by_stock' => false])
        ->and($five['savings'])->toBe(['per_item' => '8.00', 'percent' => 35.6, 'total' => '80.00']);
    expect(collect($journey['levels'])->firstWhere('template_id', $this->boxes[2]->id)['is_current'])->toBeTrue();
});

it('reports no savings when a bigger box does not lower the cost per item', function () {
    $hoodie = smartBoxProduct($this, 'Hoodie', 10, 0.5);
    smartBoxRate($this, 0, 10);

    $journey = smartBoxJourney($this, 2, [['variant_id' => $hoodie->id, 'quantity' => 2]]);

    expect(collect($journey['levels'])->pluck('savings')->filter()->all())->toBe([])
        ->and($journey['current']['unit_cost'])->toBe('15.00');
});

it('caps the projected box at the stock left and says so', function () {
    $hoodie = smartBoxProduct($this, 'Hoodie', 10, 0.5, stock: 6);
    smartBoxRate($this, 20, 5);

    $journey = smartBoxJourney($this, 2, [['variant_id' => $hoodie->id, 'quantity' => 2]]);
    $ten = collect($journey['levels'])->firstWhere('template_id', $this->boxes[10]->id);

    expect($ten['pieces'])->toBe(6)->and($ten['limited_by_stock'])->toBeTrue()->and($ten['utilization_percent'])->toEqual(30.0);
});

it('splits shipping across mixed products by weight so the shares add up to the shipping', function () {
    $jacket = smartBoxProduct($this, 'Jacket', 30, 1.0);
    $tee = smartBoxProduct($this, 'Tee', 5, 0.25);
    smartBoxRate($this, 10, 3.33);

    $journey = smartBoxJourney($this, 5, [['variant_id' => $jacket->id, 'quantity' => 1], ['variant_id' => $tee->id, 'quantity' => 3]]);
    $skus = collect($journey['current']['skus']);

    // 1.75 kg: 10 + 3.33 x 1.75 = 15.83; the jacket weighs 1 of 1.75 kg.
    expect($journey['current']['shipping'])->toBe('15.83')
        ->and($skus->sum(fn (array $sku): int => (int) round((float) $sku['shipping_share'] * 100)))->toBe(1583)
        ->and($skus->firstWhere('variant_id', $jacket->id)['shipping_share'])->toBe('9.04');
});

it('recommends in-stock products that fit the room left in the box', function () {
    $hoodie = smartBoxProduct($this, 'Hoodie', 10, 0.5);
    smartBoxProduct($this, 'Cap', 4, 0.4);
    smartBoxProduct($this, 'Coat', 60, 3);
    smartBoxRate($this, 20, 5);

    $journey = smartBoxJourney($this, 2, [['variant_id' => $hoodie->id, 'quantity' => 2]]);
    $names = collect($journey['recommendations'])->pluck('name');

    expect($names)->toContain('Cap')->not->toContain('Coat')
        ->and(collect($journey['recommendations'])->firstWhere('name', 'Cap')['fits_pieces'])->toBe(2);
});

it('still suggests retail products when many newer wholesale products exist', function () {
    $hoodie = smartBoxProduct($this, 'Hoodie', 10, 0.5);
    smartBoxProduct($this, 'Cap', 4, 0.4);
    foreach (range(1, 125) as $i) {
        smartBoxProduct($this, "Bulk{$i}", 4, 0.4)->product->update(['selling_mode' => 'wholesale']);
    }
    smartBoxRate($this, 20, 5);

    $journey = smartBoxJourney($this, 2, [['variant_id' => $hoodie->id, 'quantity' => 2]]);

    expect(collect($journey['recommendations'])->pluck('name')->all())->toBe(['Cap']);
});

it('lists the boxes checkout cannot price, matching the rates checkout would use', function () {
    $gaps = fn (): array => app(SmartBoxJourneyService::class)->shippingGaps($this->store);
    $atCheckout = fn (float $kg): bool => app(ShippingCalculatorService::class)->getAvailableRates($this->store, 'US', ['total_physical_weight_kg' => $kg, 'total_volumetric_air_kg' => $kg, 'total_volumetric_sea_kg' => $kg])->isNotEmpty();
    $all = [['zone' => 'North America', 'countries' => ['US'], 'boxes' => ['2 kg box', '5 kg box', '10 kg box']]];
    expect($gaps())->toBe($all);

    $rate = smartBoxRate($this, 20, 5, sample: true);
    expect($gaps())->toBe($all);

    $rate->update(['is_sample' => false, 'currency' => 'EUR']);
    expect($gaps())->toBe($all);

    // Exactly the biggest box: covered, until packaging pushes a full one past the last bracket.
    $rate->update(['currency' => 'USD', 'max_weight_kg' => 10]);
    expect($gaps())->toBe([])->and($atCheckout(10))->toBeTrue();
    $this->boxes[10]->update(['packaging_weight_kg' => 0.4]);
    expect(array_column($gaps(), 'boxes'))->toBe([['10 kg box']])->and($atCheckout(10.4))->toBeFalse();

    // The carrier's billing step counts too, and so does a hole between two brackets.
    $rate->update(['max_weight_kg' => 10.4]);
    expect($gaps())->toBe([]);
    $this->method->update(['round_up_to_kg' => 0.5]);
    expect(array_column($gaps(), 'boxes'))->toBe([['10 kg box']])->and($atCheckout(10.4))->toBeFalse();
    $rate->update(['max_weight_kg' => 3]);
    smartBoxRate($this, 30, 5)->update(['min_weight_kg' => 4]);
    expect(array_column($gaps(), 'boxes'))->toBe([['5 kg box']])->and($atCheckout(3.2))->toBeFalse()->and($atCheckout(4.2))->toBeTrue();

    $this->method->update(['is_active' => false]);
    expect($gaps())->toBe($all);
});

it('counts the USA rates for other zones only when the store lets them pay the USA rate', function () {
    smartBoxRate($this, 20, 5)->update(['max_weight_kg' => 5]);
    $europe = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => 'Europe', 'code' => 'EU', 'is_active' => true]);
    $europe->countries()->create(['workspace_id' => $this->store->id, 'country_code' => 'DE']);
    $gaps = fn (): array => array_column(app(SmartBoxJourneyService::class)->shippingGaps($this->store), 'boxes', 'zone');
    expect($gaps())->toBe(['Europe' => ['2 kg box', '5 kg box', '10 kg box'], 'North America' => ['10 kg box']]);

    $this->store->forceFill(['settings' => ['shipping' => ['usa_fallback' => true]]])->save();
    expect($gaps())->toBe(['Europe' => ['10 kg box'], 'North America' => ['10 kg box']]);
});

it('counts the billed weight of the bulkiest product when it looks for missing rates', function () {
    $rate = smartBoxRate($this, 20, 5);
    $gaps = fn (): array => array_column(app(SmartBoxJourneyService::class)->shippingGaps($this->store), 'boxes');
    // 30 x 30 x 30 cm bills as 5.4 kg by air, so a full 10 kg box of these 0.4 kg pillows bills as 135 kg.
    $pillow = smartBoxProduct($this, 'Pillow', 4, 0.4);
    $pillow->update(['package_dimensions' => ['length_cm' => 30, 'width_cm' => 30, 'height_cm' => 30]]);
    expect($gaps())->toBe([['10 kg box']]);

    $rate->update(['max_weight_kg' => 135]);
    expect($gaps())->toBe([]);

    $rate->update(['max_weight_kg' => 100]);
    $pillow->update(['stock_quantity' => 0]);
    expect($gaps())->toBe([]);
});

it('marks a suggestion as same shipping only when its billed weight keeps the price', function () {
    $hoodie = smartBoxProduct($this, 'Hoodie', 10, 0.5);
    smartBoxProduct($this, 'Cap', 4, 0.4);
    // 0.4 kg on the scale, but 30 x 30 x 30 cm bills as 5.4 kg by air.
    smartBoxProduct($this, 'Pillow', 4, 0.4)->update(['package_dimensions' => ['length_cm' => 30, 'width_cm' => 30, 'height_cm' => 30]]);
    $flat = smartBoxRate($this, 20, 0);
    $flat->update(['max_weight_kg' => 5]);
    smartBoxRate($this, 35, 0)->update(['min_weight_kg' => 5.001]);
    $items = [['variant_id' => $hoodie->id, 'quantity' => 2]];
    $same = fn (): array => collect(smartBoxJourney($this, 2, $items)['recommendations'])->pluck('same_shipping', 'name')->only(['Cap', 'Pillow'])->all();

    expect($same())->toEqual(['Cap' => true, 'Pillow' => false]);
    $flat->update(['price_per_kg' => 2]);
    expect($same())->toEqual(['Cap' => false, 'Pillow' => false]);
    $flat->update(['price_per_kg' => 0, 'is_sample' => true]);
    expect($same())->toEqual(['Cap' => false, 'Pillow' => false]);
});

it('lists every product light enough to fill the weight left, beyond the recommendation cap', function () {
    $hoodie = smartBoxProduct($this, 'Hoodie', 10, 0.5);
    foreach (range(1, 10) as $i) {
        smartBoxProduct($this, "Sock{$i}", 2, 0.1);
    }
    smartBoxProduct($this, 'Tee', 5, 0.2);
    smartBoxProduct($this, 'Jacket', 30, 0.6);
    smartBoxProduct($this, 'Gone', 3, 0.1, stock: 0);

    $query = http_build_query(['remaining_kg' => 0.4, 'exclude_variant_ids' => [$hoodie->id]]);
    $response = $this->getJson("/api/storefront/v1/pack-boxes/fill-options?{$query}", $this->headers)->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($response->json('meta.total'))->toBe(11)
        ->and($names)->toContain('Tee')->toContain('Sock10')->not->toContain('Jacket')->not->toContain('Gone')->not->toContain('Hoodie')
        ->and(collect($response->json('data'))->firstWhere('name', 'Tee')['fits_pieces'])->toBe(2);

    $search = $this->getJson('/api/storefront/v1/pack-boxes/fill-options?remaining_kg=0.4&q=tee', $this->headers)->assertOk();
    expect(collect($search->json('data'))->pluck('name')->all())->toBe(['Tee']);
    $this->getJson('/api/storefront/v1/pack-boxes/fill-options?remaining_kg=0', $this->headers)->assertUnprocessable();
});

it('uses sample rates for Open Deals estimates but never for checkout', function () {
    $hoodie = smartBoxProduct($this, 'Hoodie', 10, 0.5);
    smartBoxRate($this, 20, 5, sample: true);

    $journey = smartBoxJourney($this, 2, [['variant_id' => $hoodie->id, 'quantity' => 2]]);
    expect($journey['rates_are_sample'])->toBeTrue()->and($journey['current']['shipping'])->toBe('25.00');

    $quote = app(ShippingCalculatorService::class)->getQuote($this->store, [['product_id' => $hoodie->product_id, 'variant_id' => $hoodie->id, 'quantity' => 2]], 'US');
    expect($quote['selected_rate'])->toBeNull();

    $preview = app(UnifiedOrderService::class)->preview($this->store, ['groups' => [['mode' => 'retail', 'product_id' => $hoodie->product_id, 'variant_id' => $hoodie->id, 'quantity' => 2]], 'shipping_address' => ['country' => 'US']]);
    expect($preview['shipping_quote_required'])->toBeTrue()->and($preview['shipping_options'])->toBe([]);
});

it('prefers real rates over sample rates for the same weight', function () {
    $hoodie = smartBoxProduct($this, 'Hoodie', 10, 0.5);
    smartBoxRate($this, 1, 1, sample: true);
    smartBoxRate($this, 20, 5);

    $journey = smartBoxJourney($this, 2, [['variant_id' => $hoodie->id, 'quantity' => 2]]);

    expect($journey['rates_are_sample'])->toBeFalse()->and($journey['current']['shipping'])->toBe('25.00');
});

it('prices a rate with billing steps, fuel surcharge and extra charge the same at checkout', function () {
    $hoodie = smartBoxProduct($this, 'Hoodie', 10, 0.6);
    $this->method->update(['round_up_to_kg' => 0.5]);
    $this->zone->update(['fuel_surcharge_percent' => 10, 'extra_charge' => 2]);
    smartBoxRate($this, 10, 4);

    // 1.2 kg bills as 1.5 kg: 10 + 6 = 16, fuel 1.60, extra 2.00 = 19.60.
    $preview = app(UnifiedOrderService::class)->preview($this->store, ['groups' => [['mode' => 'retail', 'product_id' => $hoodie->product_id, 'variant_id' => $hoodie->id, 'quantity' => 2]], 'shipping_address' => ['country' => 'US']]);
    expect($preview['shipping_amount'])->toBe('19.60')->and((float) $preview['chargeable_weight_kg'])->toEqual(1.5);

    $journey = smartBoxJourney($this, 2, [['variant_id' => $hoodie->id, 'quantity' => 2]]);
    expect($journey['current'])->toMatchArray(['shipping' => '19.60', 'chargeable_kg' => 1.5]);
});

it('imports a rate sheet into zones by country or zone name and reports what did not match', function () {
    $europe = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => 'Europe', 'code' => 'EU', 'is_active' => true]);
    $old = smartBoxRate($this, 99, 0);
    $path = tempnam(sys_get_temp_dir(), 'rates').'.csv';
    file_put_contents($path, "country,zone,min weight,max weight,price,price per kg\nUS,,0,0.5,28,0\nUS,,0.5,1,34,0\n,Europe,0,1,24,0\nZZ,,0,1,50,0\n");

    $result = app(RateSheetImportService::class)->import($this->store->id, $path, $this->method->id, 'USD', true);

    expect($result)->toMatchArray(['imported' => 3, 'zones' => 2, 'unmatched' => ['ZZ']])
        ->and(ShippingRate::query()->find($old->id))->toBeNull()
        ->and(ShippingRate::query()->where('shipping_zone_id', $this->zone->id)->where('is_sample', true)->count())->toBe(2)
        ->and(ShippingRate::query()->where('shipping_zone_id', $europe->id)->value('price'))->toEqual('24.0000');
    @unlink($path);
});

it('sends every color photo in the product list only when asked', function () {
    $variant = smartBoxProduct($this, 'Hoodie', 10, 0.5);
    $color = ProductColor::query()->create(['workspace_id' => $this->store->id, 'product_id' => $variant->product_id, 'name' => 'Red', 'position' => 0]);
    foreach (['front', 'back'] as $position => $angle) {
        $media = Media::query()->create(['name' => $angle, 'file_name' => "{$angle}.jpg", 'original_name' => "{$angle}.jpg", 'extension' => 'jpg', 'disk' => 'public', 'path' => "https://example.test/{$angle}.jpg", 'mime_type' => 'image/jpeg', 'type' => 'image', 'size' => 10]);
        ProductMedia::query()->create(['workspace_id' => $this->store->id, 'product_id' => $variant->product_id, 'media_id' => $media->id, 'color_id' => $color->id, 'media_type' => 'image', 'position' => $position, 'is_primary' => $position === 0]);
    }

    $gallery = $this->getJson('/api/storefront/v1/catalog/products?selling_mode=retail&with_gallery=1', $this->headers)->assertOk()->json('data.0.gallery');
    expect($gallery)->toHaveCount(2)->and($gallery[1]['color_id'])->toBe($color->id)->and($gallery[1]['url'])->toContain('back.jpg');

    expect($this->getJson('/api/storefront/v1/catalog/products?selling_mode=retail', $this->headers)->assertOk()->json('data.0'))->not->toHaveKey('gallery');
});

it('sends the how-it-works video as an embed link, or nothing', function () {
    expect($this->getJson('/api/storefront/v1/pack-templates', $this->headers)->assertOk()->json('meta.smartbox.video_embed_url'))->toBeNull();

    $this->store->forceFill(['settings' => ['commerce' => ['smartbox' => ['video_url' => 'https://youtu.be/abcdefghijk']]]])->save();

    expect($this->getJson('/api/storefront/v1/pack-templates', $this->headers)->assertOk()->json('meta.smartbox.video_embed_url'))->toBe('https://www.youtube-nocookie.com/embed/abcdefghijk');
});
