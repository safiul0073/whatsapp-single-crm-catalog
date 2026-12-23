<?php

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderReservation;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductTierPrice;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Services\OrderWorkflowService;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CartGroup;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Commerce\Storefront\Models\CustomerAddress;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Commerce\Storefront\Services\CustomerService;
use App\Modules\Commerce\Storefront\Services\InvoiceService;
use App\Modules\Commerce\Storefront\Services\PackSelectionService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'storefront.preview_secret' => str_repeat('v', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Queue::fake();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active']);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    foreach ([$this->store, $this->other] as $w) {
        StoreDomain::query()->create(['workspace_id' => $w->id, 'host' => $w->slug.'.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    }
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];
    $this->contact = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Customer', 'phone' => '+8801700000000', 'source' => 'website', 'opt_in_status' => 'unknown']));
    $this->customer = app(CustomerService::class)->enroll($this->contact, true);
    $this->auth = [...$this->headers, 'Authorization' => 'Bearer '.$this->customer->createToken('test', ['storefront'], now()->addDay())->plainTextToken];
    $this->product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirt', 'slug' => 'shirt', 'sku' => 'shirt', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'retail', 'single_piece_price' => 20]);
    $this->variant = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $this->product->id, 'sku' => 'shirt-m', 'meta_retailer_id' => 'shirt-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 500, 'status' => 'active']);
});
afterEach(function (): void {
    DB::disconnect('sqlite');
});

function mixedPackFixture($test): array
{
    $items = [];
    $ids = [];
    foreach (['Shirt', 'Trouser'] as $name) {
        $p = Product::query()->create(['workspace_id' => $test->store->id, 'name' => $name, 'slug' => strtolower($name).'-pack', 'sku' => strtolower($name).'-pack', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'ws_enabled' => true, 'single_piece_price' => 20, 'wholesale_price' => 10, 'ws_main_moq' => 100, 'ws_color_moq' => 10, 'ws_min_sizes' => 2, 'default_unit_weight_kg' => 0.5]);
        $ids[] = $p->id;
        $color = ProductColor::query()->create(['workspace_id' => $test->store->id, 'product_id' => $p->id, 'name' => 'Black', 'slug' => 'black']);
        foreach (['S', 'M'] as $size) {
            $v = ProductVariant::query()->create(['workspace_id' => $test->store->id, 'product_id' => $p->id, 'color_id' => $color->id, 'sku' => $name.$size, 'meta_retailer_id' => $name.$size, 'size' => $size, 'price' => 20, 'stock_quantity' => 500, 'status' => 'active']);
            $items[] = ['variant_id' => $v->id, 'quantity' => 2];
        }
    }
    $t = PackTemplate::query()->create(['workspace_id' => $test->store->id, 'name' => 'Mixed starter', 'published' => true, 'max_weight_kg' => 20]);

    return ['type' => 'custom_pack', 'template_id' => $t->id, 'pack_count' => 1, 'items' => $items];
}

it('adds mixed packs atomically and preserves retail identity and retry keys', function () {
    $selection = mixedPackFixture($this);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token, 'Idempotency-Key' => (string) Str::uuid()];
    $response = $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], $h)->assertOk()->assertJsonPath('data.subtotal', '160.00')->assertJsonPath('data.checkout_allowed', true)
        ->assertJsonPath('data.items.0.mode', 'retail')->assertJsonPath('data.shipping_required', true);
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], $h)->assertOk()->assertJsonCount(1, 'data.groups');
    $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $selection['items'][0]['variant_id'], 'quantity' => 1], $h)->assertOk()->assertJsonPath('data.subtotal', '180.00')->assertJsonCount(2, 'data.groups');
    $this->patchJson('/api/storefront/v1/cart/items/'.$response->json('data.items.0.id'), ['quantity' => 99], $h)->assertUnprocessable();
    $bad = $selection;
    $bad['pack_count'] = 2;
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $bad], $h)->assertConflict();
    $this->deleteJson('/api/storefront/v1/cart/groups/'.$response->json('data.groups.0.id'), [], $h)->assertOk();
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], $h)->assertOk()->assertJsonCount(1, 'data.groups');
});

it('keeps one custom box per cart', function () {
    $selection = mixedPackFixture($this);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token];
    $first = $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], [...$h, 'Idempotency-Key' => (string) Str::uuid()])->assertOk();
    $other = $selection;
    $other['items'][0]['quantity'] = 1;
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $other], [...$h, 'Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonPath('message', 'Your cart already has a box. Edit it or remove it to start a new one.');
    $this->putJson('/api/storefront/v1/cart/groups/'.$first->json('data.groups.0.id'), ['selection' => $other], $h)->assertOk()->assertJsonCount(1, 'data.groups');
});

it('does not let pack count rescue invalid contents or mutate a rejected cart', function () {
    $selection = mixedPackFixture($this);
    $selection['items'][0]['quantity'] = 100;
    $selection['pack_count'] = 100;
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token, 'Idempotency-Key' => (string) Str::uuid()];
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], $h)->assertUnprocessable();
    $this->getJson('/api/storefront/v1/cart', $h)->assertJsonCount(0, 'data.groups')->assertJsonCount(0, 'data.items');
});

it('revalidates rules and combined stock without downgrading packs', function () {
    $selection = mixedPackFixture($this);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token, 'Idempotency-Key' => (string) Str::uuid()];
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], $h)->assertOk();
    PackTemplate::query()->find($selection['template_id'])->update(['max_weight_kg' => 2]);
    $this->getJson('/api/storefront/v1/cart', $h)->assertOk()->assertJsonPath('data.checkout_allowed', false)->assertJsonPath('data.items.0.mode', 'retail');
    $this->getJson('/api/storefront/v1/pack-templates', [...$this->headers, 'X-Store-Host' => 'two.localhost'])->assertJsonCount(0, 'data');
});

it('enforces box weight limits and rejects tampered prices, foreign or unfinished boxes, and wholesale-only variants', function () {
    $selection = mixedPackFixture($this);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token];
    $post = fn (array $selection) => $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], [...$h, 'Idempotency-Key' => (string) Str::uuid()]);

    $otherTemplate = PackTemplate::query()->create(['workspace_id' => $this->other->id, 'name' => 'Foreign box', 'published' => true, 'max_weight_kg' => 50]);
    $post([...$selection, 'template_id' => $otherTemplate->id])->assertUnprocessable();

    $post([...$selection, 'price' => 1.00])->assertUnprocessable();

    $bulk = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Bulk only', 'slug' => 'bulk-only', 'sku' => 'bulk-only', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'wholesale', 'ws_enabled' => true, 'wholesale_price' => 5]);
    $bulkVariant = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $bulk->id, 'sku' => 'bulk-m', 'meta_retailer_id' => 'bulk-m', 'size' => 'M', 'price' => 5, 'stock_quantity' => 500, 'status' => 'active']);
    $ineligible = $selection;
    $ineligible['items'][0]['variant_id'] = $bulkVariant->id;
    $post($ineligible)->assertUnprocessable()->assertJsonValidationErrors(['selection' => 'Bulk only is not sold at retail.']);

    $standalone = $selection;
    $standalone['items'][0]['variant_id'] = $this->variant->id;
    $added = $post($standalone)->assertOk();
    // One custom box per cart: clear it before trying the weight limits.
    $this->deleteJson('/api/storefront/v1/cart/groups/'.$added->json('data.groups.0.id'), [], $h)->assertOk();

    $template = PackTemplate::query()->find($selection['template_id']);
    // 8 pieces x 0.5 kg = 4 kg
    $template->update(['max_weight_kg' => 3.99]);
    $post($selection)->assertUnprocessable()->assertJsonValidationErrors(['selection' => 'This box holds up to 3.99 kg; your items weigh 4.00 kg. Remove items or choose a bigger box.']);
    $template->update(['max_weight_kg' => 4, 'min_weight_kg' => 4.01]);
    $post($selection)->assertUnprocessable()->assertJsonValidationErrors(['selection' => 'Fill this box to at least 4.01 kg; your items weigh 4.00 kg.']);
    $template->update(['min_weight_kg' => 4]);
    $post($selection)->assertOk();

    $template->update(['max_weight_kg' => null]);
    $post($selection)->assertUnprocessable();
    $template->update(['max_weight_kg' => 20, 'published' => false]);
    $post($selection)->assertUnprocessable();
});

it('prices custom box lines at retail and keeps them out of wholesale tier pricing', function () {
    $selection = mixedPackFixture($this);
    // A wholesale tier on Shirt: 8+ pieces -> $6.00. Custom boxes are retail, so it must not apply to them.
    $shirtId = $selection['items'][0]['variant_id'];
    $shirtVariant = ProductVariant::query()->with('product')->find($shirtId);
    $shirtProduct = $shirtVariant->product;
    ProductTierPrice::query()->create([
        'workspace_id' => $this->store->id,
        'product_id' => $shirtProduct->id,
        'min_quantity' => 8,
        'max_quantity' => null,
        'unit_price' => 6.00,
    ]);

    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token];

    // First add retail shirt: 5 pieces @ retail price $20.00
    $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $shirtVariant->id, 'quantity' => 5], $h)->assertOk();

    // Two boxes: Shirt has 2 variants x 2 qty x 2 boxes = 8 pieces, all at the retail price.
    $selection['pack_count'] = 2;
    $res = $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], [...$h, 'Idempotency-Key' => (string) Str::uuid()])->assertOk();

    // The retail shirt item should remain at $20.00
    $retailItem = collect($res->json('data.items'))->firstWhere('mode', 'retail');
    expect($retailItem['price'])->toBe('20.00');

    $boxShirtItems = collect($res->json('data.items'))->filter(fn ($i) => $i['product_id'] === $shirtProduct->id);
    expect($boxShirtItems)->toHaveCount(3)
        ->and($boxShirtItems->pluck('price')->unique()->values()->all())->toBe(['20.00'])
        ->and($boxShirtItems->pluck('mode')->unique()->values()->all())->toBe(['retail'])
        ->and($res->json('data.subtotal'))->toBe('420.00');
});

it('migrates legacy unconfirmed cart items to retail groups via confirm-retail', function () {
    $cart = Cart::query()->create([
        'workspace_id' => $this->store->id,
        'token_hash' => hash('sha256', 'legacy-cart-token'),
        'currency' => 'USD',
        'expires_at' => now()->addDays(30),
    ]);
    // Insert a legacy line item with group_id = null
    $legacyItem = CartItem::query()->create([
        'workspace_id' => $this->store->id,
        'cart_id' => $cart->id,
        'product_id' => $this->product->id,
        'variant_id' => $this->variant->id,
        'quantity' => 2,
        'price_snapshot' => 20.00,
        'group_id' => null,
    ]);

    $h = [...$this->headers, 'X-Cart-Token' => 'legacy-cart-token'];
    $summary = $this->getJson('/api/storefront/v1/cart', $h)->assertOk()->json('data');
    expect($summary['checkout_allowed'])->toBeFalse()
        ->and($summary['items'][0]['mode'])->toBe('unconfirmed');

    // Confirm as retail
    $confirmed = $this->postJson('/api/storefront/v1/cart/items/'.$legacyItem->id.'/confirm-retail', [], $h)->assertOk()->json('data');
    expect($confirmed['checkout_allowed'])->toBeTrue()
        ->and($confirmed['items'][0]['mode'])->toBe('retail')
        ->and($confirmed['groups'])->toHaveCount(1)
        ->and($confirmed['groups'][0]['type'])->toBe('retail');
});

it('creates order with custom pack snapshot, shared packing box, and invoice formatting', function () {
    $selection = mixedPackFixture($this);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->auth)->json('data.cart_token');
    $h = [...$this->auth, 'X-Cart-Token' => $token];

    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], [...$h, 'Idempotency-Key' => (string) Str::uuid()])->assertOk();

    // Configure workspace payment methods & shipping zone
    $this->store->update(['settings' => ['commerce' => ['currency' => 'USD', 'payment_methods' => [['id' => 'bank', 'name' => 'Bank transfer', 'active' => '1', 'recipient_details' => 'Test account', 'instructions' => 'Transfer and upload proof', 'sort_order' => 0, 'fields' => []]]]]]);
    $zone = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => 'Bangladesh', 'code' => 'BD', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $this->store->id, 'country_code' => 'BD']);
    $method = ShippingMethod::query()->create(['workspace_id' => $this->store->id, 'name' => 'Delivery', 'code' => 'standard', 'type' => 'standard', 'is_active' => true]);
    ShippingRate::query()->create(['workspace_id' => $this->store->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 100, 'price' => 5, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);

    $addr = CustomerAddress::query()->create([
        'workspace_id' => $this->store->id,
        'customer_id' => $this->customer->id,
        'label' => 'Home',
        'address' => [
            'name' => 'Jane Doe',
            'line1' => '123 Market St',
            'city' => 'Dhaka',
            'country' => 'BD',
            'phone' => '+8801700000000',
        ],
    ]);

    $orderRes = $this->postJson('/api/storefront/v1/checkout/orders', [
        'address_id' => $addr->id,
        'shipping_method_id' => $method->id,
        'payment_method_id' => 'bank',
    ], [...$this->auth, 'X-Cart-Token' => $token, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    $orderId = $orderRes->json('data.id');
    $order = Order::query()->with(['groups', 'boxes.contents.item'])->findOrFail($orderId);

    expect((float) $order->shipping_amount)->toBe(5.0)
        ->and($order->groups->every(fn ($group) => $group->mode === 'retail'))->toBeTrue();

    expect($order->groups->first()->pack_snapshot)->not->toBeNull()
        ->and($order->groups->first()->pack_snapshot['name'])->toBe('Mixed starter');

    // Verify packing boxes span the products in the custom pack
    expect($order->boxes)->not->toBeEmpty();
    $boxContents = $order->boxes->first()->contents;
    $distinctProducts = $boxContents->map(fn ($c) => $c->item->product_name)->unique();
    expect($distinctProducts->count())->toBe(2);

    // Verify PDF invoice generation formats the custom pack without errors
    $pdf = app(InvoiceService::class)->pdf($order);
    expect($pdf)->toContain('%PDF-1.4')
        ->and($pdf)->toContain('Mixed starter');
});

it('counts 100 mixed packs with multiple colors as 100 physical boxes and rejects genuine overflow', function () {
    // Create 2 products with 3 colors each = 6 color groups
    $items = [];
    $ids = [];
    foreach (['Jacket', 'Pants'] as $name) {
        $p = Product::query()->create(['workspace_id' => $this->store->id, 'name' => $name, 'slug' => strtolower($name).'-box-test', 'sku' => strtolower($name).'-box-test', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'ws_enabled' => true, 'single_piece_price' => 50, 'wholesale_price' => 25, 'ws_main_moq' => 10, 'ws_color_moq' => 5, 'ws_min_sizes' => 1, 'default_unit_weight_kg' => 0.5]);
        $ids[] = $p->id;
        foreach (['Red', 'Green', 'Blue'] as $colorName) {
            $color = ProductColor::query()->create(['workspace_id' => $this->store->id, 'product_id' => $p->id, 'name' => $colorName, 'slug' => strtolower($name.'-'.$colorName)]);
            $v = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $p->id, 'color_id' => $color->id, 'sku' => $name.$colorName.'M', 'meta_retailer_id' => $name.$colorName.'M', 'size' => 'M', 'price' => 25, 'stock_quantity' => 10000, 'status' => 'active']);
            $items[] = ['variant_id' => $v->id, 'quantity' => 1];
        }
    }
    $t = PackTemplate::query()->create(['workspace_id' => $this->store->id, 'name' => '6-color mix', 'published' => true, 'max_weight_kg' => 5]);

    $selection = ['type' => 'custom_pack', 'template_id' => $t->id, 'pack_count' => 100, 'items' => $items];

    $packService = app(PackSelectionService::class);
    $validated = $packService->validate($this->store->id, $selection);
    // 6 order groups are created (2 products x 3 colors)
    expect($validated['orders'])->toHaveCount(6);

    // Box count MUST be 100, NOT 600!
    $boxCount = $packService->physicalBoxCount($validated['orders']);
    expect($boxCount)->toBe(100);

    // Adding 100 packs to cart should succeed and allow checkout
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token, 'Idempotency-Key' => (string) Str::uuid()];
    $cartRes = $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], $h)->assertOk();
    expect($cartRes->json('data.checkout_allowed'))->toBeTrue();

    // 501 packs exceeds 500-box limit
    $selectionOverflow = $selection;
    $selectionOverflow['pack_count'] = 501;
    expect(fn () => $packService->validate($this->store->id, $selectionOverflow))->toThrow(ValidationException::class);
});

it('releases all constituent inventory upon cancellation', function () {
    $selection = mixedPackFixture($this);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->auth)->json('data.cart_token');
    $h = [...$this->auth, 'X-Cart-Token' => $token];

    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], [...$h, 'Idempotency-Key' => (string) Str::uuid()])->assertOk();

    $this->store->update(['settings' => ['commerce' => ['currency' => 'USD', 'payment_methods' => [['id' => 'bank', 'name' => 'Bank transfer', 'active' => '1', 'recipient_details' => 'Test account', 'instructions' => 'Transfer and upload proof', 'sort_order' => 0, 'fields' => []]]]]]);
    $zone = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => 'BD Zone', 'code' => 'BDZ', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $this->store->id, 'country_code' => 'BD']);
    $method = ShippingMethod::query()->create(['workspace_id' => $this->store->id, 'name' => 'Standard', 'code' => 'std', 'type' => 'standard', 'is_active' => true]);
    ShippingRate::query()->create(['workspace_id' => $this->store->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 100, 'price' => 5, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);

    $addr = CustomerAddress::query()->create([
        'workspace_id' => $this->store->id,
        'customer_id' => $this->customer->id,
        'label' => 'Office',
        'address' => ['name' => 'Jane', 'line1' => '123 Market', 'city' => 'Dhaka', 'country' => 'BD', 'phone' => '+8801700000000'],
    ]);

    $orderRes = $this->postJson('/api/storefront/v1/checkout/orders', [
        'address_id' => $addr->id,
        'shipping_method_id' => $method->id,
        'payment_method_id' => 'bank',
    ], [...$this->auth, 'X-Cart-Token' => $token, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    $order = Order::query()->findOrFail($orderRes->json('data.id'));
    // Reservations are held
    $variantIds = collect($selection['items'])->pluck('variant_id')->all();
    $initialReservations = OrderReservation::query()->where('order_id', $order->id)->get();
    expect($initialReservations)->toHaveCount(count($variantIds));
    foreach ($initialReservations as $r) {
        expect($r->state)->toBe('reserved');
    }

    // Cancel order
    $workflow = app(OrderWorkflowService::class);
    $workflow->transition($order, 'cancelled');

    // All reservations must be released
    $cancelledReservations = OrderReservation::query()->where('order_id', $order->id)->get();
    foreach ($cancelledReservations as $r) {
        expect($r->state)->toBe('released');
    }
});

it('provides non-persistent preview with explicit group data and validates replace_group_id', function () {
    $selection = mixedPackFixture($this);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token];

    // Preview non-existing replace_group_id
    $this->postJson('/api/storefront/v1/cart/groups/preview', [
        'selection' => $selection,
        'replace_group_id' => 99999,
    ], $h)->assertStatus(422);

    // Valid preview
    $res = $this->postJson('/api/storefront/v1/cart/groups/preview', [
        'selection' => $selection,
    ], $h)->assertOk();

    // Verify explicit previewed group data and cart totals
    expect($res->json('data.group.price'))->toBe('160.00')
        ->and($res->json('data.group.total_pieces'))->toBe(8)
        ->and($res->json('data.subtotal'))->toBe('160.00')
        ->and($res->json('data.checkout_allowed'))->toBeTrue();

    // Verify non-persistence: cart database still has 0 items and 0 groups
    $this->getJson('/api/storefront/v1/cart', $h)->assertOk()
        ->assertJsonCount(0, 'data.groups')
        ->assertJsonCount(0, 'data.items');
});

it('lists retail-only products only on open deals when both modes are on', function () {
    Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Retail only', 'slug' => 'retail-only', 'sku' => 'retail-only', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'retail', 'single_piece_price' => 10]);
    Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Bulk only', 'slug' => 'bulk-only', 'sku' => 'bulk-only', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'wholesale', 'ws_enabled' => true, 'wholesale_price' => 5]);

    foreach (['', '?selling_mode=wholesale'] as $query) {
        $this->getJson('/api/storefront/v1/catalog/products'.$query, $this->headers)->assertOk()
            ->assertJsonMissing(['slug' => 'retail-only'])
            ->assertJsonFragment(['slug' => 'bulk-only']);
    }
    $this->getJson('/api/storefront/v1/catalog/products?selling_mode=retail', $this->headers)->assertOk()
        ->assertJsonFragment(['slug' => 'retail-only'])
        ->assertJsonMissing(['slug' => 'bulk-only']);
});

it('sells retail and custom boxes when the owner switches wholesale off', function () {
    $selection = mixedPackFixture($this);
    $wholesaleOnly = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Bulk only', 'slug' => 'bulk-only', 'sku' => 'bulk-only', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'wholesale', 'ws_enabled' => true, 'wholesale_price' => 5]);
    $this->getJson('/api/storefront/v1/cms/settings', $this->headers)->assertOk()->assertJsonPath('data.wholesale_enabled', true);

    StorefrontSetting::query()->updateOrCreate(['workspace_id' => $this->store->id], ['config' => ['wholesale_enabled' => false]]);
    StoreFeatures::flush();

    $this->getJson('/api/storefront/v1/cms/settings', $this->headers)->assertOk()->assertJsonPath('data.wholesale_enabled', false);
    $this->getJson('/api/storefront/v1/pack-templates', $this->headers)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/storefront/v1/catalog/products/'.$wholesaleOnly->slug, $this->headers)->assertNotFound();
    $this->getJson('/api/storefront/v1/catalog/products?selling_mode=wholesale', $this->headers)->assertOk()->assertJsonMissing(['slug' => 'bulk-only']);
    $this->getJson('/api/storefront/v1/catalog/products/shirt-pack', $this->headers)->assertOk()
        ->assertJsonPath('data.selling_mode', 'retail')
        ->assertJsonPath('data.ws_enabled', false)
        ->assertJsonPath('data.wholesale_price', '0')
        ->assertJsonCount(0, 'data.tier_prices');

    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token, 'Idempotency-Key' => (string) Str::uuid()];
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], $h)->assertOk()->assertJsonPath('data.subtotal', '160.00');
    $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $selection['items'][0]['variant_id'], 'quantity' => 1], $h)->assertOk()->assertJsonPath('data.subtotal', '180.00');
});

it('sells wholesale only, without custom boxes, when the owner switches retail off', function () {
    $selection = mixedPackFixture($this);
    $this->getJson('/api/storefront/v1/cms/settings', $this->headers)->assertOk()->assertJsonPath('data.retail_enabled', true);

    StorefrontSetting::query()->updateOrCreate(['workspace_id' => $this->store->id], ['config' => ['retail_enabled' => false]]);
    StoreFeatures::flush();

    $this->getJson('/api/storefront/v1/cms/settings', $this->headers)->assertOk()
        ->assertJsonPath('data.retail_enabled', false)
        ->assertJsonPath('data.wholesale_enabled', true);
    $this->getJson('/api/storefront/v1/catalog/products/'.$this->product->slug, $this->headers)->assertNotFound();
    $this->getJson('/api/storefront/v1/catalog/products?selling_mode=retail', $this->headers)->assertOk()
        ->assertJsonMissing(['slug' => 'shirt'])
        ->assertJsonFragment(['slug' => 'shirt-pack']);
    $this->getJson('/api/storefront/v1/catalog/products/shirt-pack', $this->headers)->assertOk()->assertJsonPath('data.selling_mode', 'wholesale');

    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token, 'Idempotency-Key' => (string) Str::uuid()];
    $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $this->variant->id, 'quantity' => 1], $h)->assertUnprocessable();
    $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $selection['items'][0]['variant_id'], 'quantity' => 1], $h)->assertUnprocessable();
    $this->getJson('/api/storefront/v1/pack-templates', $this->headers)->assertOk()->assertJsonCount(0, 'data');
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], $h)->assertUnprocessable();
    [, , $wholesale] = standardPackFixture($this);
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $wholesale], [...$h, 'Idempotency-Key' => (string) Str::uuid()])->assertOk();
});

it('keeps retail on when both switches are stored off', function () {
    StorefrontSetting::query()->updateOrCreate(['workspace_id' => $this->store->id], ['config' => ['retail_enabled' => false, 'wholesale_enabled' => false]]);
    StoreFeatures::flush();

    expect(StoreFeatures::retailEnabled($this->store->id))->toBeTrue()
        ->and(StoreFeatures::wholesaleEnabled($this->store->id))->toBeFalse();
    $this->getJson('/api/storefront/v1/cms/settings', $this->headers)->assertOk()->assertJsonPath('data.retail_enabled', true);
});

it('prices pack-mode standard wholesale from the pack price list and skips shipping for wholesale-only carts', function () {
    $p = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Set', 'slug' => 'set', 'sku' => 'set', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'ws_enabled' => true, 'single_piece_price' => 20, 'wholesale_price' => 10, 'ws_main_moq' => 1, 'ws_color_moq' => 1, 'ws_moq_unit' => 'packs', 'ws_pack_prices' => [['packs' => 2, 'price' => '500'], ['packs' => 3, 'price' => '600']]]);
    $colors = [];
    foreach (['Red', 'Blue'] as $name) {
        $color = ProductColor::query()->create(['workspace_id' => $this->store->id, 'product_id' => $p->id, 'name' => $name, 'slug' => strtolower($name)]);
        $colors[] = $color->id;
        foreach (['S', 'M', 'L'] as $size) {
            ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $p->id, 'color_id' => $color->id, 'sku' => $name.$size, 'meta_retailer_id' => $name.$size, 'size' => $size, 'price' => 20, 'stock_quantity' => 500, 'status' => 'active']);
        }
        $ratios[$color->id] = ['S' => 2, 'M' => 2, 'L' => 2];
    }
    $p->update(['ws_size_ratios' => $ratios]);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token];

    $oneColor = ['type' => 'standard_wholesale', 'product_id' => $p->id, 'colors' => [['color_id' => $colors[0], 'box_count' => 1]]];
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $oneColor], [...$h, 'Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable();

    $twoColors = ['type' => 'standard_wholesale', 'product_id' => $p->id, 'colors' => [['color_id' => $colors[0], 'box_count' => 1], ['color_id' => $colors[1], 'box_count' => 1]]];
    $res = $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $twoColors], [...$h, 'Idempotency-Key' => (string) Str::uuid()])->assertOk();
    expect($res->json('data.subtotal'))->toBe('500.00')->and($res->json('data.shipping_required'))->toBeFalse();
    $this->getJson('/api/storefront/v1/catalog/products/set', $this->headers)->assertJsonPath('data.wholesale_settings.moq_unit', 'packs')->assertJsonPath('data.wholesale_settings.min_packs', 2);

    $res = $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $this->variant->id, 'quantity' => 1], $h)->assertOk();
    expect($res->json('data.subtotal'))->toBe('520.00')->and($res->json('data.shipping_required'))->toBeTrue();
});

it('lets only customers with a confirmed or delivered order of the product rate it', function () {
    $url = '/api/storefront/v1/catalog/products/shirt/reviews';
    $this->getJson('/api/storefront/v1/catalog/products/shirt/review-eligibility', $this->headers)->assertUnauthorized();
    $this->getJson('/api/storefront/v1/catalog/products/shirt/review-eligibility', $this->auth)->assertOk()->assertJsonPath('data.can_review', false);
    $this->postJson($url, ['rating' => 5, 'body' => 'Great'], $this->auth)->assertForbidden();

    $ref = (string) Str::uuid();
    $order = Order::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $this->contact->id, 'source' => 'storefront', 'submission_reference' => $ref, 'payload_hash' => 'x', 'number' => 'ORD-R1', 'tracking_code' => 'TRK-R1', 'status' => 'requested', 'currency' => 'USD', 'subtotal' => 20, 'total' => 20, 'customer_snapshot' => [], 'shipping_address' => []]);
    $order->items()->create(['workspace_id' => $this->store->id, 'variant_id' => $this->variant->id, 'retailer_id' => 'shirt-m', 'sku' => 'shirt-m', 'product_name' => 'Shirt', 'quantity' => 1, 'unit_price' => 20, 'line_total' => 20]);
    $this->postJson($url, ['rating' => 5, 'body' => 'Great'], $this->auth)->assertForbidden();
    $this->getJson("/api/storefront/v1/me/orders/{$ref}", $this->auth)->assertOk()->assertJsonPath('data.can_review', false);

    $order->update(['status' => 'cancelled']);
    $this->postJson($url, ['rating' => 5, 'body' => 'Great'], $this->auth)->assertForbidden();

    $order->update(['status' => 'processing']);
    $this->getJson('/api/storefront/v1/catalog/products/shirt/review-eligibility', $this->auth)->assertOk()->assertJsonPath('data.can_review', true);
    $this->postJson($url, ['rating' => 4, 'body' => 'Great'], $this->auth)->assertCreated()->assertJsonPath('data.status', 'pending');

    $this->getJson("/api/storefront/v1/me/orders/{$ref}", $this->auth)->assertOk()
        ->assertJsonPath('data.can_review', true)
        ->assertJsonPath('data.reviews.shirt.rating', 4)
        ->assertJsonPath('data.reviews.shirt.status', 'pending');
    $this->getJson('/api/storefront/v1/me/orders', $this->auth)->assertOk()
        ->assertJsonPath('data.0.reviews.shirt.rating', 4);
});

function standardPackFixture($test): array
{
    $p = Product::query()->create(['workspace_id' => $test->store->id, 'name' => 'Tracksuit', 'slug' => 'tracksuit', 'sku' => 'tracksuit', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'ws_enabled' => true, 'single_piece_price' => 40, 'wholesale_price' => 34, 'ws_main_moq' => 1, 'ws_color_moq' => 1]);
    $color = ProductColor::query()->create(['workspace_id' => $test->store->id, 'product_id' => $p->id, 'name' => 'Green', 'slug' => 'green']);
    foreach (['S', 'M', 'L'] as $size) {
        ProductVariant::query()->create(['workspace_id' => $test->store->id, 'product_id' => $p->id, 'color_id' => $color->id, 'sku' => 'g'.$size, 'meta_retailer_id' => 'g'.$size, 'size' => $size, 'price' => 40, 'stock_quantity' => 500, 'status' => 'active']);
    }
    $p->update(['ws_size_ratios' => [$color->id => ['S' => 1, 'M' => 2, 'L' => 1]]]);

    return [$p, $color, ['type' => 'standard_wholesale', 'product_id' => $p->id, 'colors' => [['color_id' => $color->id, 'box_count' => 1]]]];
}

it('refreshes a wholesale pack when the owner changes the ratio after it was added', function () {
    [$p, $color, $selection] = standardPackFixture($this);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token];
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], [...$h, 'Idempotency-Key' => (string) Str::uuid()])->assertOk();

    $p->update(['ws_size_ratios' => [$color->id => ['S' => 2, 'M' => 2, 'L' => 2]]]);

    $res = $this->getJson('/api/storefront/v1/cart', $h)->assertOk()
        ->assertJsonPath('data.checkout_allowed', true)
        ->assertJsonPath('data.groups.0.violations', [])
        ->assertJsonCount(1, 'data.notices')
        ->assertJsonPath('data.notices.0.before', ['S' => 1, 'M' => 2, 'L' => 1])
        ->assertJsonPath('data.notices.0.after', ['S' => 2, 'M' => 2, 'L' => 2]);
    expect(array_sum(array_column($res->json('data.items'), 'quantity')))->toBe(6);

    $this->getJson('/api/storefront/v1/cart', $h)->assertOk()->assertJsonCount(0, 'data.notices');
});

it('does not refresh or notify when a wholesale pack is unchanged', function () {
    [, , $selection] = standardPackFixture($this);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token];
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], [...$h, 'Idempotency-Key' => (string) Str::uuid()])->assertOk();
    $ids = CartItem::query()->pluck('id')->all();

    $this->getJson('/api/storefront/v1/cart', $h)->assertOk()->assertJsonCount(0, 'data.notices')->assertJsonPath('data.checkout_allowed', true);
    expect(CartItem::query()->pluck('id')->all())->toBe($ids);
});

it('keeps the pack untouched and blocked when the changed pack is no longer valid', function () {
    [$p, $color, $selection] = standardPackFixture($this);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token];
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], [...$h, 'Idempotency-Key' => (string) Str::uuid()])->assertOk();
    $ids = CartItem::query()->pluck('id')->all();

    $p->update(['ws_color_moq' => 100]);

    $this->getJson('/api/storefront/v1/cart', $h)->assertOk()->assertJsonCount(0, 'data.notices')->assertJsonPath('data.checkout_allowed', false);
    expect(CartItem::query()->pluck('id')->all())->toBe($ids);
});

it('builds a standard pack from the remaining sizes when the owner sets a sold-out size to zero', function () {
    [$p, $color, $selection] = standardPackFixture($this);
    $p->variants()->where('size', 'L')->update(['stock_quantity' => 0]);
    $p->update(['ws_size_ratios' => [$color->id => ['S' => 0, 'M' => 2, 'L' => 0]]]);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token];
    $selection['colors'][0]['box_count'] = 3;

    $res = $this->postJson('/api/storefront/v1/cart/groups', ['selection' => $selection], [...$h, 'Idempotency-Key' => (string) Str::uuid()])->assertOk();

    expect($res->json('data.items'))->toHaveCount(1)
        ->and($res->json('data.items.0.quantity'))->toBe(6);
});

function weightPackFixture($test, float $max, ?float $min = null): array
{
    $selection = mixedPackFixture($test);
    PackTemplate::query()->whereKey($selection['template_id'])->update(['max_weight_kg' => $max, 'min_weight_kg' => $min]);
    ProductVariant::query()->whereIn('id', array_column($selection['items'], 'variant_id'))->update(['weight_kg' => 3.75]);

    return $selection;
}

it('accepts a custom box only when its weight sits between the box minimum and maximum', function () {
    // 4 variants x 2 pcs x 3.75 kg = 30 kg
    $box = weightPackFixture($this, 30, 25);
    expect(app(PackSelectionService::class)->validate($this->store->id, $box)['requirements'])
        ->toBe(['max_weight_kg' => 30.0, 'min_weight_kg' => 25.0, 'pack_weight_kg' => 30.0]);

    PackTemplate::query()->whereKey($box['template_id'])->update(['max_weight_kg' => 29.9]);
    expect(fn () => app(PackSelectionService::class)->validate($this->store->id, $box))
        ->toThrow(ValidationException::class, 'your items weigh 30.00 kg');

    PackTemplate::query()->whereKey($box['template_id'])->update(['max_weight_kg' => 40, 'min_weight_kg' => 31]);
    expect(fn () => app(PackSelectionService::class)->validate($this->store->id, $box))
        ->toThrow(ValidationException::class, 'Fill this box to at least 31.00 kg');
});

it('falls back to the product default unit weight when a variant has no weight', function () {
    $selection = mixedPackFixture($this);
    Product::query()->whereIn('slug', ['shirt-pack', 'trouser-pack'])->update(['default_unit_weight_kg' => 1.5]);

    expect(app(PackSelectionService::class)->validate($this->store->id, $selection)['requirements']['pack_weight_kg'])->toBe(12.0);
});

it('previews a custom box weight with per-box and total shipping estimates', function () {
    $selection = weightPackFixture($this, 40, 20);
    $selection['pack_count'] = 2;

    $zone = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => 'Bangladesh', 'code' => 'BD', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $this->store->id, 'country_code' => 'BD']);
    $method = ShippingMethod::query()->create(['workspace_id' => $this->store->id, 'name' => 'Cargo', 'code' => 'cargo', 'type' => 'standard', 'is_active' => true]);
    ShippingRate::query()->create(['workspace_id' => $this->store->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 100, 'price' => 10, 'price_per_kg' => 2, 'currency' => 'USD', 'is_active' => true]);

    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $res = $this->postJson('/api/storefront/v1/cart/groups/preview', ['selection' => $selection], [...$this->headers, 'X-Cart-Token' => $token])->assertOk();

    expect($res->json('data.pack_weight.per_pack_kg'))->toEqual(30)
        ->and($res->json('data.pack_weight.total_kg'))->toEqual(60)
        ->and($res->json('data.pack_weight.max_kg'))->toEqual(40)
        ->and($res->json('data.pack_weight.min_kg'))->toEqual(20)
        ->and($res->json('data.pack_weight.shipping_estimate.price'))->toBe('70.00')
        ->and($res->json('data.pack_weight.shipping_estimate.country'))->toBe('BD')
        ->and($res->json('data.pack_weight.total_shipping_estimate.price'))->toBe('130.00')
        ->and($res->json('data.group.price'))->toBe('320.00');
});

it('lists boxes lightest first and only those with a weight limit', function () {
    PackTemplate::query()->create(['workspace_id' => $this->store->id, 'name' => 'Large', 'published' => true, 'max_weight_kg' => 20, 'position' => 0]);
    PackTemplate::query()->create(['workspace_id' => $this->store->id, 'name' => 'Small', 'published' => true, 'max_weight_kg' => 5, 'position' => 1]);
    PackTemplate::query()->create(['workspace_id' => $this->store->id, 'name' => 'Legacy', 'published' => true, 'max_weight_kg' => null]);
    PackTemplate::query()->create(['workspace_id' => $this->store->id, 'name' => 'Draft', 'published' => false, 'max_weight_kg' => 1]);

    $this->getJson('/api/storefront/v1/pack-templates', $this->headers)->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.name', 'Small')
        ->assertJsonPath('data.1.name', 'Large')
        ->assertJsonPath('data.0.products', []);

    $selection = weightPackFixture($this, 40);
    $this->getJson('/api/storefront/v1/catalog/products?selling_mode=retail', $this->headers)->assertOk()
        ->assertJsonFragment(['slug' => 'shirt-pack', 'default_unit_weight_kg' => 0.5])
        ->assertJsonFragment(['id' => $selection['items'][0]['variant_id'], 'weight_kg' => 3.75]);
});

it('estimates several boxes at once with per-box errors and one combined shipping quote', function () {
    $large = weightPackFixture($this, 40, 20);
    $large['pack_count'] = 2;
    $small = PackTemplate::query()->create(['workspace_id' => $this->store->id, 'name' => 'Small', 'published' => true, 'max_weight_kg' => 5]);
    $variantId = $large['items'][0]['variant_id'];
    $fits = ['template_id' => $small->id, 'pack_count' => 1, 'items' => [['variant_id' => $variantId, 'quantity' => 1]]];
    $tooHeavy = ['template_id' => $small->id, 'pack_count' => 1, 'items' => [['variant_id' => $variantId, 'quantity' => 2]]];

    $zone = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => 'Bangladesh', 'code' => 'BD', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $this->store->id, 'country_code' => 'BD']);
    $method = ShippingMethod::query()->create(['workspace_id' => $this->store->id, 'name' => 'Cargo', 'code' => 'cargo', 'type' => 'standard', 'is_active' => true]);
    ShippingRate::query()->create(['workspace_id' => $this->store->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 100, 'price' => 10, 'price_per_kg' => 2, 'currency' => 'USD', 'is_active' => true]);

    $boxes = [
        ['template_id' => $large['template_id'], 'pack_count' => 2, 'items' => $large['items']],
        $fits,
        $tooHeavy,
    ];
    $res = $this->postJson('/api/storefront/v1/pack-boxes/estimate', ['boxes' => $boxes], $this->headers)->assertOk();

    // 2 x 30 kg + 3.75 kg = 63.75 kg -> 10 + 2 x 63.75 = 137.50; the over-capacity box is left out.
    expect($res->json('data.boxes.0'))->toMatchArray(['index' => 0, 'valid' => true, 'per_pack_kg' => 30, 'total_kg' => 60])
        ->and($res->json('data.boxes.1'))->toMatchArray(['index' => 1, 'valid' => true, 'total_kg' => 3.75])
        ->and($res->json('data.boxes.2.valid'))->toBeFalse()
        ->and($res->json('data.boxes.2.errors.0'))->toContain('This box holds up to 5.00 kg')
        ->and($res->json('data.total_kg'))->toEqual(63.75)
        ->and($res->json('data.shipping_estimate.price'))->toBe('137.50')
        ->and($res->json('data.shipping_estimate.country'))->toBe('BD')
        ->and($res->json('data.shipping_estimate.chargeable_kg'))->toEqual(63.75)
        ->and($res->json('data.shipping_estimate.slab_max_kg'))->toEqual(100)
        ->and($res->json('data.shipping_estimate.flat'))->toBeFalse();
    expect(CartGroup::query()->count())->toBe(0);
});

it('sends the flat weight slab with the box estimate so shoppers see the room left', function () {
    $box = weightPackFixture($this, 40);
    $zone = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => 'Bangladesh', 'code' => 'BD', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $this->store->id, 'country_code' => 'BD']);
    $method = ShippingMethod::query()->create(['workspace_id' => $this->store->id, 'name' => 'DHL', 'code' => 'dhl', 'type' => 'standard', 'is_active' => true]);
    foreach ([[0, 5, 40], [5, 10, 70]] as [$min, $max, $price]) {
        ShippingRate::query()->create(['workspace_id' => $this->store->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => $min, 'max_weight_kg' => $max, 'price' => $price, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);
    }

    $one = ['template_id' => $box['template_id'], 'pack_count' => 1, 'items' => [['variant_id' => $box['items'][0]['variant_id'], 'quantity' => 1]]];
    $res = $this->postJson('/api/storefront/v1/pack-boxes/estimate', ['boxes' => [$one]], $this->headers)->assertOk();

    // 3.75 kg sits in the 0-5 kg slab: 40.00 flat, 1.25 kg more costs nothing extra.
    expect($res->json('data.shipping_estimate'))->toMatchArray(['price' => '40.00', 'flat' => true])
        ->and($res->json('data.shipping_estimate.chargeable_kg'))->toEqual(3.75)
        ->and($res->json('data.shipping_estimate.slab_max_kg'))->toEqual(5);
});

it('rejects box estimates when retail is off or too many boxes are sent', function () {
    $selection = mixedPackFixture($this);
    $box = ['template_id' => $selection['template_id'], 'pack_count' => 1, 'items' => $selection['items']];

    $this->postJson('/api/storefront/v1/pack-boxes/estimate', ['boxes' => array_fill(0, 21, $box)], $this->headers)
        ->assertUnprocessable()->assertJsonValidationErrors('boxes');

    StorefrontSetting::query()->updateOrCreate(['workspace_id' => $this->store->id], ['config' => ['wholesale_enabled' => true, 'retail_enabled' => false]]);
    StoreFeatures::flush();
    $this->postJson('/api/storefront/v1/pack-boxes/estimate', ['boxes' => [$box]], $this->headers)->assertStatus(422);
});

it('names box items that are no longer sold at retail so the shopper can drop them', function () {
    $box = weightPackFixture($this, 40);
    $variantId = $box['items'][0]['variant_id'];
    $one = ['template_id' => $box['template_id'], 'pack_count' => 1, 'items' => [['variant_id' => $variantId, 'quantity' => 1]]];

    $this->postJson('/api/storefront/v1/pack-boxes/estimate', ['boxes' => [$one]], $this->headers)
        ->assertOk()->assertJsonPath('data.unavailable_variant_ids', []);

    ProductVariant::query()->findOrFail($variantId)->product->update(['selling_mode' => 'wholesale']);
    $res = $this->postJson('/api/storefront/v1/pack-boxes/estimate', ['boxes' => [$one]], $this->headers)->assertOk();

    expect($res->json('data.unavailable_variant_ids'))->toBe([$variantId])
        ->and($res->json('data.boxes.0.valid'))->toBeFalse();
});

it('compares shipping per kg for a full box of each size', function () {
    $box = weightPackFixture($this, 10);
    PackTemplate::query()->create(['workspace_id' => $this->store->id, 'name' => 'Small box', 'published' => true, 'max_weight_kg' => 5]);
    $zone = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => 'Bangladesh', 'code' => 'BD', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $this->store->id, 'country_code' => 'BD']);
    $method = ShippingMethod::query()->create(['workspace_id' => $this->store->id, 'name' => 'DHL', 'code' => 'dhl', 'type' => 'standard', 'is_active' => true]);
    foreach ([[0, 5, 40], [5, 10, 60]] as [$min, $max, $price]) {
        ShippingRate::query()->create(['workspace_id' => $this->store->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => $min, 'max_weight_kg' => $max, 'price' => $price, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);
    }

    $one = ['template_id' => $box['template_id'], 'pack_count' => 1, 'items' => [['variant_id' => $box['items'][0]['variant_id'], 'quantity' => 1]]];
    $sizes = collect($this->postJson('/api/storefront/v1/pack-boxes/estimate', ['boxes' => [$one]], $this->headers)->assertOk()->json('data.size_shipping'))->keyBy('weight_kg');

    // 5 kg for 40.00 is 8.00 a kg; 10 kg for 60.00 is 6.00 a kg.
    expect($sizes[5]['price'])->toBe('40.00')->and($sizes[5]['per_kg'])->toBe('8.00')
        ->and($sizes[10]['price'])->toBe('60.00')->and($sizes[10]['per_kg'])->toBe('6.00');
});

function wholeLotProduct(int $workspaceId): array
{
    $p = Product::query()->create(['workspace_id' => $workspaceId, 'name' => 'Lot jacket', 'slug' => 'lot-jacket', 'sku' => 'lot-jacket', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'wholesale', 'ws_enabled' => true, 'single_piece_price' => 20, 'wholesale_price' => 10, 'ws_main_moq' => 500, 'ws_color_moq' => 500]);
    $variants = [];
    foreach (['Red' => [3, 2], 'Blue' => [4, 0]] as $name => $stock) {
        $color = ProductColor::query()->create(['workspace_id' => $workspaceId, 'product_id' => $p->id, 'name' => $name, 'slug' => strtolower($name)]);
        foreach (['M', 'L'] as $i => $size) {
            $variants[] = ProductVariant::query()->create(['workspace_id' => $workspaceId, 'product_id' => $p->id, 'color_id' => $color->id, 'sku' => $name.$size, 'meta_retailer_id' => $name.$size, 'size' => $size, 'price' => 20, 'stock_quantity' => $stock[$i], 'status' => 'active']);
        }
    }

    return [$p, $variants];
}

it('prices the whole available stock as one lot', function () {
    [$p] = wholeLotProduct($this->store->id);

    $this->getJson('/api/storefront/v1/catalog/products/lot-jacket/lot', $this->headers)->assertOk()
        ->assertJsonPath('data.mode', 'wholesale')
        ->assertJsonPath('data.total_pieces', 9)
        ->assertJsonPath('data.total', '90.00')
        ->assertJsonPath('data.available', true)
        ->assertJsonCount(4, 'data.cells');
    $this->getJson('/api/storefront/v1/catalog/products/lot-jacket/lot', [...$this->headers, 'X-Store-Host' => 'two.localhost'])->assertNotFound();
});

it('adds the whole lot to the cart and checks it out without pack minimums', function () {
    [$p, $variants] = wholeLotProduct($this->store->id);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->auth)->json('data.cart_token');
    $h = [...$this->auth, 'X-Cart-Token' => $token];
    $items = collect($variants)->filter(fn ($v) => $v->stock_quantity > 0)->map(fn ($v) => ['variant_id' => $v->id, 'quantity' => $v->stock_quantity])->values()->all();

    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => ['type' => 'whole_lot', 'product_id' => $p->id, 'items' => $items]], [...$h, 'Idempotency-Key' => (string) Str::uuid()])
        ->assertOk()
        ->assertJsonPath('data.subtotal', '90.00')
        ->assertJsonPath('data.checkout_allowed', true)
        ->assertJsonPath('data.groups.0.type', 'whole_lot')
        ->assertJsonPath('data.groups.0.total_pieces', 9);

    $this->store->update(['settings' => ['commerce' => ['currency' => 'USD', 'payment_methods' => [['id' => 'bank', 'name' => 'Bank transfer', 'active' => '1', 'recipient_details' => 'Test', 'instructions' => 'Pay', 'sort_order' => 0, 'fields' => []]]]]]);
    $zone = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => 'Bangladesh', 'code' => 'BD', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $this->store->id, 'country_code' => 'BD']);
    $method = ShippingMethod::query()->create(['workspace_id' => $this->store->id, 'name' => 'Delivery', 'code' => 'standard', 'type' => 'standard', 'is_active' => true]);
    ShippingRate::query()->create(['workspace_id' => $this->store->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 100, 'price' => 5, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);
    $addr = CustomerAddress::query()->create(['workspace_id' => $this->store->id, 'customer_id' => $this->customer->id, 'label' => 'Home', 'address' => ['name' => 'Jane Doe', 'line1' => '123 Market St', 'city' => 'Dhaka', 'country' => 'BD', 'phone' => '+8801700000000']]);

    $orderId = $this->postJson('/api/storefront/v1/checkout/orders', ['address_id' => $addr->id, 'shipping_method_id' => $method->id, 'payment_method_id' => 'bank'], [...$h, 'Idempotency-Key' => (string) Str::uuid()])
        ->assertCreated()->json('data.id');
    $order = Order::query()->with(['groups', 'items', 'boxes'])->findOrFail($orderId);

    expect((float) $order->subtotal)->toBe(90.0)
        ->and($order->items->sum('quantity'))->toBe(9)
        ->and($order->groups->every(fn ($g) => $g->mode === 'wholesale' && $g->pack_snapshot['type'] === 'whole_lot'))->toBeTrue()
        ->and($order->boxes)->toHaveCount(1);
});

it('refuses a lot snapshot that exceeds current stock and leaves the cart empty', function () {
    [$p, $variants] = wholeLotProduct($this->store->id);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $h = [...$this->headers, 'X-Cart-Token' => $token];

    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => ['type' => 'whole_lot', 'product_id' => $p->id, 'items' => [['variant_id' => $variants[0]->id, 'quantity' => 99]]]], [...$h, 'Idempotency-Key' => (string) Str::uuid()])
        ->assertUnprocessable();
    $this->getJson('/api/storefront/v1/cart', $h)->assertOk()->assertJsonPath('data.items', []);

    [$foreign] = [ProductVariant::query()->create(['workspace_id' => $this->other->id, 'product_id' => Product::query()->create(['workspace_id' => $this->other->id, 'name' => 'X', 'slug' => 'x', 'sku' => 'x', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 1])->id, 'sku' => 'x1', 'meta_retailer_id' => 'x1', 'size' => 'M', 'price' => 1, 'stock_quantity' => 5, 'status' => 'active'])];
    $this->postJson('/api/storefront/v1/cart/groups', ['selection' => ['type' => 'whole_lot', 'product_id' => $p->id, 'items' => [['variant_id' => $foreign->id, 'quantity' => 1]]]], [...$h, 'Idempotency-Key' => (string) Str::uuid()])
        ->assertUnprocessable();
});

it('replaces a whole lot already in the cart instead of exceeding stock', function () {
    [$p, $variants] = wholeLotProduct($this->store->id);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->auth)->json('data.cart_token');
    $h = [...$this->auth, 'X-Cart-Token' => $token];
    $items = collect($variants)->filter(fn ($v) => $v->stock_quantity > 0)->map(fn ($v) => ['variant_id' => $v->id, 'quantity' => $v->stock_quantity])->values()->all();

    foreach ([1, 2] as $attempt) {
        $this->postJson('/api/storefront/v1/cart/groups', ['selection' => ['type' => 'whole_lot', 'product_id' => $p->id, 'items' => $items]], [...$h, 'Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()
            ->assertJsonCount(1, 'data.groups')
            ->assertJsonPath('data.subtotal', '90.00')
            ->assertJsonPath('data.groups.0.total_pieces', 9);
    }
});

it('shows current stock and pieces on hold, and leaves held pieces out of the lot', function () {
    [$p, $variants] = wholeLotProduct($this->store->id);
    $contact = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Holder', 'phone' => '+15550001111']);
    $order = Order::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $contact->id, 'source' => 'storefront', 'submission_reference' => (string) Str::uuid(), 'payload_hash' => 'x', 'number' => 'ORD-LOT1', 'tracking_code' => 'TRK-LOT1', 'status' => 'pending', 'currency' => 'USD', 'subtotal' => 20, 'total' => 20, 'customer_snapshot' => [], 'shipping_address' => []]);
    OrderReservation::query()->create(['order_id' => $order->id, 'variant_id' => $variants[0]->id, 'quantity' => 2, 'state' => 'reserved', 'generation' => 1, 'expires_at' => now()->addHour(), 'operation_key' => 'test:lot-hold']);

    $cells = collect($this->getJson('/api/storefront/v1/catalog/products/lot-jacket/lot', $this->headers)->assertOk()
        ->assertJsonPath('data.total_pieces', 7)
        ->assertJsonPath('data.total', '70.00')
        ->json('data.cells'))->keyBy('variant_id');

    expect($cells[$variants[0]->id])->toMatchArray(['stock' => 3, 'on_hold' => 2, 'available' => 1]);
});
