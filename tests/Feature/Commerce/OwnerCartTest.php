<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderReservation;
use App\Modules\Commerce\Models\PriceCountry;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CartGroup;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\CouponUsage;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerAddress;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\CartService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    StoreOrderSetting::forWorkspace($this->workspace->id);
    $this->product = Product::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Linen Shirt', 'slug' => 'linen-shirt', 'sku' => 'linen', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'retail', 'single_piece_price' => 20]);
    $this->variant = ProductVariant::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $this->product->id, 'sku' => 'linen-m', 'meta_retailer_id' => 'linen-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 10, 'status' => 'active']);
    $this->actingAs($this->owner);
});

/**
 * @return array{0: Cart, 1: string}
 */
function ownerCartFixture(int $workspaceId, ?int $customerId, ProductVariant $variant, int $quantity): array
{
    [$cart, $token] = app(CartService::class)->create($workspaceId, $customerId);
    app(CartService::class)->addRetail($cart, $variant->id, $quantity);

    return [$cart, $token];
}

function ownerCartCustomer(int $workspaceId, string $name, string $phone): Customer
{
    $contact = Contact::query()->create(['workspace_id' => $workspaceId, 'name' => $name, 'phone' => $phone]);

    return Customer::query()->create(['workspace_id' => $workspaceId, 'contact_id' => $contact->id, 'verified_phone' => $phone, 'verified_at' => now(), 'registered_at' => now(), 'source' => 'storefront']);
}

it('lists open carts with the customer or guest who filled them', function (): void {
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    ownerCartFixture($this->workspace->id, $customer->id, $this->variant, 2);
    ownerCartFixture($this->workspace->id, null, $this->variant, 1);
    [$completed] = ownerCartFixture($this->workspace->id, null, $this->variant, 1);
    $completed->update(['completed_at' => now()]);
    [$expired] = ownerCartFixture($this->workspace->id, null, $this->variant, 1);
    $expired->update(['expires_at' => now()->subMinute()]);
    app(CartService::class)->create($this->workspace->id);

    $otherOwner = User::factory()->create();
    $otherWorkspace = app(WorkspaceResolver::class)->current($otherOwner);
    ownerCartFixture($otherWorkspace->id, ownerCartCustomer($otherWorkspace->id, 'Other Store Shopper', '+8801722000000')->id, ProductVariant::query()->create(['workspace_id' => $otherWorkspace->id, 'product_id' => Product::query()->create(['workspace_id' => $otherWorkspace->id, 'name' => 'Other', 'slug' => 'other', 'sku' => 'other', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'retail', 'single_piece_price' => 5])->id, 'sku' => 'other-m', 'meta_retailer_id' => 'other-m', 'size' => 'M', 'price' => 5, 'stock_quantity' => 5, 'status' => 'active']), 1);

    $response = $this->get(route('user.commerce.carts.index'))->assertOk();
    $response->assertSee('Ayesha Rahman')->assertSee('Guest')->assertDontSee('Other Store Shopper');
    expect($response->viewData('carts')->total())->toBe(2)
        ->and($response->viewData('stats'))->toBe(['open' => 2, 'customers' => 1, 'pieces' => 3]);

    expect($this->get(route('user.commerce.carts.index', ['who' => 'customers']))->viewData('carts')->total())->toBe(1)
        ->and($this->get(route('user.commerce.carts.index', ['who' => 'guests']))->viewData('carts')->total())->toBe(1)
        ->and($this->get(route('user.commerce.carts.index', ['search' => 'Ayesha']))->viewData('carts')->total())->toBe(1);
});

it('shows the cart contents to the owner', function (): void {
    [$cart] = ownerCartFixture($this->workspace->id, null, $this->variant, 3);

    $this->get(route('user.commerce.carts.show', $cart))->assertOk()->assertSee('Linen Shirt')->assertSee('Guest shopper.');
});

it('lets the owner change quantities within available stock', function (): void {
    [$cart] = ownerCartFixture($this->workspace->id, null, $this->variant, 2);
    $item = CartItem::query()->where('cart_id', $cart->id)->sole();

    $this->put(route('user.commerce.carts.items.update', [$cart, $item->id]), ['quantity' => 5])->assertRedirect(route('user.commerce.carts.show', $cart));
    expect($item->fresh()->quantity)->toBe(5);

    $this->variant->update(['stock_quantity' => 6]);
    $this->from(route('user.commerce.carts.show', $cart))
        ->put(route('user.commerce.carts.items.update', [$cart, $item->id]), ['quantity' => 7])
        ->assertRedirect(route('user.commerce.carts.show', $cart))
        ->assertSessionHasErrors(['cart' => 'Only 6 left in stock.']);
    expect($item->fresh()->quantity)->toBe(5);
});

it('lets the owner add, remove and clear items, and the shopper sees the change', function (): void {
    config(['storefront.platform_secret' => str_repeat('p', 40)]);
    StoreDomain::query()->create(['workspace_id' => $this->workspace->id, 'host' => 'owner-cart.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    [$cart, $token] = ownerCartFixture($this->workspace->id, null, $this->variant, 1);
    $second = ProductVariant::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $this->product->id, 'sku' => 'linen-l', 'meta_retailer_id' => 'linen-l', 'size' => 'L', 'price' => 20, 'stock_quantity' => 10, 'status' => 'active']);

    $this->post(route('user.commerce.carts.items.store', $cart), ['variant_id' => $second->id, 'quantity' => 2])->assertRedirect(route('user.commerce.carts.show', $cart));
    $shopper = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'owner-cart.localhost', 'X-Cart-Token' => $token];
    $items = $this->getJson('/api/storefront/v1/cart', $shopper)->assertOk()->json('data.items');
    expect(collect($items)->pluck('quantity', 'variant_id')->all())->toBe([$this->variant->id => 1, $second->id => 2]);

    $line = CartItem::query()->where('cart_id', $cart->id)->where('variant_id', $this->variant->id)->sole();
    $this->delete(route('user.commerce.carts.items.destroy', [$cart, $line->id]))->assertRedirect();
    expect(CartItem::query()->where('cart_id', $cart->id)->pluck('variant_id')->all())->toBe([$second->id]);

    $this->delete(route('user.commerce.carts.clear', $cart))->assertRedirect();
    expect(CartItem::query()->where('cart_id', $cart->id)->exists())->toBeFalse()
        ->and($this->getJson('/api/storefront/v1/cart', $shopper)->json('data.items'))->toBe([]);
});

it('removes a whole cart group', function (): void {
    [$cart] = ownerCartFixture($this->workspace->id, null, $this->variant, 2);
    $group = CartGroup::query()->where('cart_id', $cart->id)->sole();

    $this->delete(route('user.commerce.carts.groups.destroy', [$cart, $group->id]))->assertRedirect();

    expect(CartItem::query()->where('cart_id', $cart->id)->exists())->toBeFalse()
        ->and($group->fresh()->removed_at)->not->toBeNull();
});

it('refuses to add a wholesale-only product', function (): void {
    [$cart] = ownerCartFixture($this->workspace->id, null, $this->variant, 1);
    $wholesale = Product::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Bulk Tee', 'slug' => 'bulk-tee', 'sku' => 'bulk', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'wholesale', 'ws_enabled' => true, 'wholesale_price' => 5]);
    $variant = ProductVariant::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $wholesale->id, 'sku' => 'bulk-m', 'meta_retailer_id' => 'bulk-m', 'size' => 'M', 'price' => 5, 'stock_quantity' => 100, 'status' => 'active']);

    $this->from(route('user.commerce.carts.show', $cart))
        ->post(route('user.commerce.carts.items.store', $cart), ['variant_id' => $variant->id, 'quantity' => 1])
        ->assertSessionHasErrors('cart');
    expect(CartItem::query()->where('cart_id', $cart->id)->where('variant_id', $variant->id)->exists())->toBeFalse();

    $names = collect($this->getJson(route('user.commerce.carts.products'))->assertOk()->json('data'))->pluck('name');
    expect($names)->toContain('Linen Shirt')->not->toContain('Bulk Tee');
});

it('protects carts by workspace and permission', function (): void {
    [$cart] = ownerCartFixture($this->workspace->id, null, $this->variant, 1);
    $item = CartItem::query()->where('cart_id', $cart->id)->sole();

    $otherOwner = User::factory()->create();
    app(WorkspaceResolver::class)->current($otherOwner);
    $this->actingAs($otherOwner);
    $this->get(route('user.commerce.carts.show', $cart))->assertNotFound();
    $this->delete(route('user.commerce.carts.clear', $cart))->assertNotFound();

    $member = User::factory()->create();
    $this->workspace->members()->attach($member, ['status' => 'active']);
    $this->actingAs($member)->withSession(['active_workspace_id' => $this->workspace->id]);
    $this->put(route('user.commerce.carts.items.update', [$cart, $item->id]), ['quantity' => 2])->assertForbidden();
    $this->delete(route('user.commerce.carts.clear', $cart))->assertForbidden();

    expect($item->fresh()->quantity)->toBe(1);
});

function ownerCartVisitor(int $workspaceId, ?int $customerId, DateTimeInterface $lastSeen, ?string $country = null): StorefrontVisitor
{
    return StorefrontVisitor::query()->create(['workspace_id' => $workspaceId, 'customer_id' => $customerId, 'visitor_key' => (string) Str::uuid(), 'country_code' => $country, 'first_seen_at' => $lastSeen, 'last_seen_at' => $lastSeen]);
}

/** A cart holding an Open Deals box (2 boxes of 3 at 20), a wholesale pack (4 at 10) and a whole lot (30 at 10). */
function ownerCartWithBoxes(int $workspaceId, ?int $customerId, ProductVariant $retail): Cart
{
    [$cart] = app(CartService::class)->create($workspaceId, $customerId);
    $template = PackTemplate::query()->create(['workspace_id' => $workspaceId, 'name' => 'Starter box', 'published' => true, 'max_weight_kg' => 20]);
    app(CartService::class)->addPacks($cart, ['type' => 'custom_pack', 'template_id' => $template->id, 'pack_count' => 2, 'items' => [['variant_id' => $retail->id, 'quantity' => 3]]]);
    foreach (['Pack Tee', 'Lot Tee'] as $name) {
        $product = Product::query()->create(['workspace_id' => $workspaceId, 'name' => $name, 'slug' => Str::slug($name).$cart->id, 'sku' => Str::slug($name).$cart->id, 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'wholesale', 'ws_enabled' => true, 'wholesale_price' => 10, 'ws_main_moq' => 1, 'ws_color_moq' => 1]);
        $color = ProductColor::query()->create(['workspace_id' => $workspaceId, 'product_id' => $product->id, 'name' => 'Navy', 'slug' => 'navy']);
        $product->update(['ws_size_ratios' => [$color->id => ['L' => 2]]]);
        $variant = ProductVariant::query()->create(['workspace_id' => $workspaceId, 'product_id' => $product->id, 'color_id' => $color->id, 'sku' => $product->sku.'-l', 'meta_retailer_id' => $product->sku.'-l', 'size' => 'L', 'price' => 10, 'stock_quantity' => 30, 'status' => 'active']);
        app(CartService::class)->addPacks($cart, $name === 'Pack Tee'
            ? ['type' => 'standard_wholesale', 'product_id' => $product->id, 'colors' => [['color_id' => $color->id, 'box_count' => 2]]]
            : ['type' => 'whole_lot', 'product_id' => $product->id, 'items' => [['variant_id' => $variant->id, 'quantity' => 30]]]);
    }

    return $cart;
}

it('shows an offline customer\'s cart on the carts, customers and customer pages', function (): void {
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    ownerCartVisitor($this->workspace->id, $customer->id, now()->subDays(3));
    [$cart] = ownerCartFixture($this->workspace->id, $customer->id, $this->variant, 2);
    $empty = ownerCartCustomer($this->workspace->id, 'Empty Handed', '+8801733000000');
    app(CartService::class)->create($this->workspace->id, $empty->id);

    $this->get(route('user.commerce.customers.index'))->assertSee('href="'.route('user.commerce.carts.index').'"', false);
    $this->get(route('user.commerce.carts.index'))->assertOk()->assertSee('Ayesha Rahman')->assertSee('Offline')->assertSee('last seen 3 days ago')->assertDontSee('Online now')->assertDontSee('Empty Handed');
    $this->get(route('user.commerce.carts.show', $cart))->assertOk()->assertSee('last seen 3 days ago')->assertSee('Linen Shirt');
    $this->get(route('user.commerce.customers.show', $customer))->assertOk()->assertSee('Linen Shirt')->assertSee('last seen 3 days ago')->assertSee('40.00');
    $this->get(route('user.commerce.customers.show', $empty))->assertOk()->assertSee('This customer\'s cart is empty.');
    $list = $this->get(route('user.commerce.customers.index'))->assertOk()->assertSee('2 pieces')->assertSee('Empty Handed');
    expect($list->viewData('cartPieces')->all())->toBe([$customer->id => 2]);
});

it('marks shoppers online from their own browser', function (): void {
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    ownerCartVisitor($this->workspace->id, $customer->id, now()->subDays(3));
    ownerCartVisitor($this->workspace->id, $customer->id, now()->subMinute());
    [$cart] = ownerCartFixture($this->workspace->id, $customer->id, $this->variant, 1);
    [$guestCart] = ownerCartFixture($this->workspace->id, null, $this->variant, 1);
    [$unseen] = ownerCartFixture($this->workspace->id, null, $this->variant, 1);
    LiveSalesVisitorState::query()->create(['workspace_id' => $this->workspace->id, 'visitor_id' => ownerCartVisitor($this->workspace->id, null, now()->subMinute())->id, 'cart_id' => $guestCart->id, 'session_started_at' => now()]);

    $presence = $this->get(route('user.commerce.carts.index'))->assertOk()->assertSee('Online now')->viewData('presence');
    expect($presence[$cart->id]['online'])->toBeTrue()
        ->and($presence[$guestCart->id]['online'])->toBeTrue()
        ->and($presence[$unseen->id])->toBe(['online' => false, 'last_seen' => null, 'country' => null]);
});

it('hides ordered carts and other stores\' carts from a customer\'s page', function (): void {
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    [$cart] = ownerCartFixture($this->workspace->id, $customer->id, $this->variant, 2);
    $cart->update(['completed_at' => now()]);

    $this->get(route('user.commerce.carts.show', $cart))->assertNotFound();
    $this->get(route('user.commerce.customers.show', $customer))->assertOk()->assertSee('This customer\'s cart is empty.');
    expect($this->get(route('user.commerce.customers.index'))->viewData('cartPieces')->all())->toBe([]);

    $this->actingAs(User::factory()->create());
    $this->get(route('user.commerce.customers.show', $customer))->assertNotFound();
});

it('shows Open Deals boxes, wholesale packs and whole lots with their real value', function (): void {
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    $cart = ownerCartWithBoxes($this->workspace->id, $customer->id, $this->variant);

    $list = $this->get(route('user.commerce.carts.index'))->assertOk();
    expect($list->viewData('values'))->toBe([$cart->id => '460.00']);

    foreach ([route('user.commerce.carts.show', $cart), route('user.commerce.customers.show', $customer)] as $url) {
        $this->get($url)->assertOk()->assertSeeInOrder(['Open Deals box', 'Starter box', '2 boxes', '6 pieces', 'Linen Shirt', '20.00 each', 'Wholesale pack', 'Pack Tee', 'Navy', 'Whole lot', 'Lot Tee', '300.00', '460.00']);
    }
});

it('prices carts for the shopper\'s country the same way in the list and the cart', function (): void {
    PriceCountry::query()->create(['workspace_id' => $this->workspace->id, 'country_code' => 'BD', 'retail_percent' => 50, 'wholesale_percent' => 10]);
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    ownerCartVisitor($this->workspace->id, $customer->id, now()->subDay(), 'BD');
    $cart = ownerCartWithBoxes($this->workspace->id, $customer->id, $this->variant);

    $value = $this->get(route('user.commerce.carts.index'))->viewData('values')[$cart->id];
    expect($value)->toBe('554.00')
        ->and($this->get(route('user.commerce.carts.show', $cart))->viewData('summary')['subtotal'])->toBe($value);
});

it('still shows a cart whose coupon no longer works', function (): void {
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    [$cart] = ownerCartFixture($this->workspace->id, $customer->id, $this->variant, 2);
    $cart->update(['coupon_code' => 'GONE']);

    foreach ([route('user.commerce.carts.show', $cart), route('user.commerce.customers.show', $customer)] as $url) {
        $this->get($url)->assertOk()->assertSee('Linen Shirt')->assertSee('The coupon GONE in this cart is not counted');
    }
    expect($cart->fresh()->coupon_code)->toBe('GONE');
});

it('never changes a cart by looking at it', function (): void {
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    $cart = ownerCartWithBoxes($this->workspace->id, $customer->id, $this->variant);
    // The owner changed the pack and the price after it went in the cart; only the shopper's own visit may refresh it.
    $pack = Product::query()->where('name', 'Pack Tee')->sole();
    $pack->update(['ws_size_ratios' => [$pack->colors()->sole()->id => ['L' => 5]], 'wholesale_price' => 12]);
    $rows = fn (): array => [
        DB::table('commerce_carts')->orderBy('id')->get()->toArray(),
        DB::table('commerce_cart_groups')->orderBy('id')->get()->toArray(),
        DB::table('commerce_cart_items')->orderBy('id')->get()->toArray(),
    ];
    $before = $rows();

    $this->travel(2)->hours();
    $this->get(route('user.commerce.carts.index'))->assertOk();
    $this->get(route('user.commerce.carts.show', $cart))->assertOk()->assertSee('Pack contents have changed.');
    $this->get(route('user.commerce.customers.index'))->assertOk();
    $this->get(route('user.commerce.customers.show', $customer))->assertOk();

    expect($rows())->toEqual($before);
});

it('lists many carts without a query per cart', function (): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('user.commerce.carts.index'))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    ownerCartWithBoxes($this->workspace->id, ownerCartCustomer($this->workspace->id, 'Shopper 0', '+8801711000000')->id, $this->variant);
    $count();
    $one = $count();
    foreach (range(1, 4) as $i) {
        ownerCartWithBoxes($this->workspace->id, ownerCartCustomer($this->workspace->id, "Shopper {$i}", "+880171100000{$i}")->id, $this->variant);
    }

    expect($count())->toBe($one);
});

/** Delivery to Bangladesh for 5, whatever it weighs. */
function ownerCartShipping(int $workspaceId, Product $product): ShippingMethod
{
    $product->update(['default_unit_weight_kg' => 0.5]);
    $zone = ShippingZone::query()->create(['workspace_id' => $workspaceId, 'name' => 'Bangladesh', 'code' => 'BD', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $workspaceId, 'country_code' => 'BD']);
    $method = ShippingMethod::query()->create(['workspace_id' => $workspaceId, 'name' => 'Delivery', 'code' => 'standard', 'type' => 'standard', 'is_active' => true]);
    ShippingRate::query()->create(['workspace_id' => $workspaceId, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 100, 'price' => 5, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);

    return $method;
}

/**
 * @return array<string, string>
 */
function ownerCartAddress(): array
{
    return ['name' => 'Ayesha Rahman', 'phone' => '+8801711000000', 'line1' => 'Road 5', 'city' => 'Dhaka', 'country' => 'BD'];
}

it('places an order from an offline customer\'s cart at their saved address', function (): void {
    ownerCartShipping($this->workspace->id, $this->product);
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    $address = CustomerAddress::query()->create(['workspace_id' => $this->workspace->id, 'customer_id' => $customer->id, 'label' => 'Home', 'address' => ownerCartAddress(), 'is_default' => true]);
    [$cart] = ownerCartFixture($this->workspace->id, $customer->id, $this->variant, 2);
    Coupon::query()->create(['workspace_id' => $this->workspace->id, 'code' => 'SAVE10', 'type' => 'percentage', 'value' => 10, 'active' => true]);
    $cart->update(['coupon_code' => 'SAVE10']);

    $this->get(route('user.commerce.carts.show', $cart))->assertSee(route('user.commerce.carts.order', $cart));
    $this->get(route('user.commerce.carts.order', $cart))->assertOk()->assertSee('Road 5')->assertSee('Linen Shirt');
    $this->postJson(route('user.commerce.carts.order.preview', $cart), ['address_id' => $address->id])->assertOk()
        ->assertJsonPath('data.subtotal', '40.00')->assertJsonPath('data.discounts.0.amount', '4.00')->assertJsonPath('data.shipping_amount', '5.00')->assertJsonPath('data.total', '41.00');
    expect(Order::query()->count())->toBe(0)->and($cart->fresh()->completed_at)->toBeNull();

    $this->post(route('user.commerce.carts.order.store', $cart), ['address_id' => $address->id, 'expected_total' => '41.00']);
    $order = Order::query()->sole();
    expect($order->contact_id)->toBe($customer->contact_id)
        ->and($order->customer_reference)->toBe('storefront:'.$customer->id)
        ->and($order->status)->toBe('awaiting_payment')
        ->and((float) $order->total)->toBe(41.0)
        ->and($order->shipping_address['line1'])->toBe('Road 5')
        ->and($cart->fresh()->completed_at)->not->toBeNull()
        ->and((int) OrderReservation::query()->where('order_id', $order->id)->sum('quantity'))->toBe(2)
        ->and(CouponUsage::query()->where('order_id', $order->id)->where('customer_id', $customer->id)->exists())->toBeTrue();

    $this->post(route('user.commerce.carts.order.store', $cart), ['address_id' => $address->id, 'expected_total' => '41.00'])->assertNotFound();
    expect(Order::query()->count())->toBe(1);
});

it('orders boxes, packs and lots exactly as the cart holds them', function (): void {
    ownerCartShipping($this->workspace->id, $this->product);
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    $cart = ownerCartWithBoxes($this->workspace->id, $customer->id, $this->variant);

    $this->post(route('user.commerce.carts.order.store', $cart), ['shipping_address' => ownerCartAddress(), 'expected_total' => '465.00'])->assertSessionHasNoErrors();
    $order = Order::query()->with('items')->sole();
    expect($order->items->sum('quantity'))->toEqual(40)->and((float) $order->subtotal)->toBe(460.0);
});

it('orders for a guest once staff type their details', function (): void {
    $method = ownerCartShipping($this->workspace->id, $this->product);
    [$cart] = ownerCartFixture($this->workspace->id, null, $this->variant, 1);

    $this->post(route('user.commerce.carts.order.store', $cart), ['expected_total' => '25.00'])->assertSessionHasErrors(['shipping_address']);
    $this->post(route('user.commerce.carts.order.store', $cart), ['shipping_address' => ownerCartAddress(), 'shipping_method_id' => $method->id, 'expected_total' => '25.00'])->assertSessionHasNoErrors();

    expect(Order::query()->sole()->contact->phone)->toBe('+8801711000000')->and($cart->fresh()->completed_at)->not->toBeNull();
});

it('does not order when the total moved, stock ran out, shipping is missing or the customer is blocked', function (): void {
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    [$cart] = ownerCartFixture($this->workspace->id, $customer->id, $this->variant, 2);
    $place = fn (string $total) => $this->post(route('user.commerce.carts.order.store', $cart), ['shipping_address' => ownerCartAddress(), 'expected_total' => $total])->assertSessionHasErrors('cart');

    $this->product->update(['default_unit_weight_kg' => 0.5]);
    $place('45.00');
    ownerCartShipping($this->workspace->id, $this->product);
    $place('40.00');
    $this->variant->update(['stock_quantity' => 1]);
    $place('45.00');
    $this->variant->update(['stock_quantity' => 10]);
    $customer->contact->forceFill(['blocked_at' => now()])->save();
    $place('45.00');

    expect(Order::query()->count())->toBe(0)->and($cart->fresh()->completed_at)->toBeNull();
});

it('leaves out a coupon that no longer works when ordering', function (): void {
    ownerCartShipping($this->workspace->id, $this->product);
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    [$cart] = ownerCartFixture($this->workspace->id, $customer->id, $this->variant, 1);
    $cart->update(['coupon_code' => 'GONE']);

    $this->postJson(route('user.commerce.carts.order.preview', $cart), ['shipping_address' => ownerCartAddress()])->assertOk()->assertJsonPath('data.total', '25.00')->assertJsonPath('data.coupon_problem', 'Coupon is unavailable.');
    expect($cart->fresh()->coupon_code)->toBe('GONE');
    $this->post(route('user.commerce.carts.order.store', $cart), ['shipping_address' => ownerCartAddress(), 'expected_total' => '25.00'])->assertSessionHasNoErrors();
    expect(Order::query()->count())->toBe(1)->and(CouponUsage::query()->count())->toBe(0);
});

it('protects ordering by workspace, permission and address owner', function (): void {
    ownerCartShipping($this->workspace->id, $this->product);
    $customer = ownerCartCustomer($this->workspace->id, 'Ayesha Rahman', '+8801711000000');
    $other = ownerCartCustomer($this->workspace->id, 'Someone Else', '+8801722000000');
    $address = CustomerAddress::query()->create(['workspace_id' => $this->workspace->id, 'customer_id' => $other->id, 'label' => 'Home', 'address' => ownerCartAddress(), 'is_default' => true]);
    [$cart] = ownerCartFixture($this->workspace->id, $customer->id, $this->variant, 1);
    $body = ['shipping_address' => ownerCartAddress(), 'expected_total' => '25.00'];

    $this->post(route('user.commerce.carts.order.store', $cart), ['address_id' => $address->id, 'expected_total' => '25.00'])->assertSessionHasErrors('address_id');

    $member = User::factory()->create();
    $this->workspace->members()->attach($member, ['status' => 'active']);
    $this->actingAs($member)->withSession(['active_workspace_id' => $this->workspace->id])->post(route('user.commerce.carts.order.store', $cart), $body)->assertForbidden();

    $otherOwner = User::factory()->create();
    app(WorkspaceResolver::class)->current($otherOwner);
    $this->flushSession();
    $this->actingAs($otherOwner);
    $this->get(route('user.commerce.carts.order', $cart))->assertNotFound();
    $this->postJson(route('user.commerce.carts.order.preview', $cart), $body)->assertNotFound();
    $this->post(route('user.commerce.carts.order.store', $cart), $body)->assertNotFound();
    expect(Order::query()->count())->toBe(0);
});
