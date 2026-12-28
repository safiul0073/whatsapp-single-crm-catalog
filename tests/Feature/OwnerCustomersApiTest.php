<?php

use App\Models\User;
use App\Modules\Commerce\Models\FollowUpSetting;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Jobs\RefreshCustomerBadges;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerBadge;
use App\Modules\Commerce\Storefront\Models\CustomerBadgeAward;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Services\CartService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Crm\Models\CrmTask;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    config(['sanctum.stateful' => ['owner.test'], 'owner.url' => 'https://owner.test']);
    $this->withHeader('Origin', 'https://owner.test');
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn(true);
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);

    $this->owner = User::factory()->create();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id]);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => User::factory()->create()->id]);
    StoreOrderSetting::forWorkspace($this->store->id)->update(['currency' => 'USD']);
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}";
    $this->actingAs($this->owner->fresh(), 'web');
});

function storeCustomer(Workspace $store, string $name, string $phone, array $values = []): Customer
{
    $contact = Contact::query()->create(['workspace_id' => $store->id, 'name' => $name, 'phone' => $phone]);

    return Customer::query()->create(['workspace_id' => $store->id, 'contact_id' => $contact->id, 'verified_phone' => $phone, 'verified_at' => now(), 'registered_at' => now(), 'source' => 'storefront', 'password' => 'secret-pass', ...$values]);
}

function storeCustomerOrder(Customer $customer, string $status, string $total, int $daysAgo = 0): Order
{
    $order = Order::query()->create([
        'workspace_id' => $customer->workspace_id, 'contact_id' => $customer->contact_id, 'number' => 'ORD-'.Str::random(8), 'meta_message_id' => 'test:'.Str::random(12),
        'source' => 'storefront', 'status' => $status, 'currency' => 'USD', 'subtotal' => $total, 'total' => $total,
    ]);
    $order->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();

    return $order;
}

function storeShirt(Workspace $store, int $stock = 10): ProductVariant
{
    $product = Product::query()->create(['workspace_id' => $store->id, 'name' => 'Linen Shirt', 'slug' => 'linen-'.Str::random(5), 'sku' => Str::random(8), 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'retail', 'single_piece_price' => 20, 'default_unit_weight_kg' => 0.5]);

    return ProductVariant::query()->create(['workspace_id' => $store->id, 'product_id' => $product->id, 'sku' => Str::random(8), 'meta_retailer_id' => Str::random(8), 'size' => 'M', 'price' => 20, 'stock_quantity' => $stock, 'status' => 'active']);
}

function storeCart(Workspace $store, ?Customer $customer, ProductVariant $variant, int $quantity): Cart
{
    [$cart] = app(CartService::class)->create($store->id, $customer?->id);
    app(CartService::class)->addRetail($cart, $variant->id, $quantity);

    return $cart;
}

function storeBadge(Workspace $store, string $name, int $rank, array $values = []): CustomerBadge
{
    return CustomerBadge::query()->create(['workspace_id' => $store->id, 'name' => $name, 'rank' => $rank, 'color' => '#C0C0C0', 'match' => 'any', 'discount_type' => 'none', 'discount_value' => 0, 'applies_to' => 'all', 'free_shipping' => false, 'active' => true, ...$values]);
}

function customerStaff(Workspace $store, array $permissions): User
{
    $role = WorkspaceRole::query()->create(['workspace_id' => $store->id, 'name' => 'Role '.Str::random(6), 'is_system' => false]);
    foreach ($permissions as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $store->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    $store->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);

    return $member->fresh();
}

it('lists customers with what they spent, their badge and cart, and filters them', function (): void {
    $maya = storeCustomer($this->store, 'Maya Khan', '+14155550100');
    storeCustomerOrder($maya, 'completed', '40.00');
    storeCustomerOrder($maya, 'paid', '10.50');
    storeCustomerOrder($maya, 'cancelled', '99.00');
    storeCart($this->store, $maya, storeShirt($this->store), 3);
    $gold = storeBadge($this->store, 'Gold', 2, ['min_orders' => 1]);
    CustomerBadgeAward::query()->create(['workspace_id' => $this->store->id, 'customer_id' => $maya->id, 'badge_id' => $gold->id, 'reason' => 'order', 'current' => true, 'awarded_at' => now()]);
    $omar = storeCustomer($this->store, 'Omar Ali', '+14155550101', ['verified_at' => null, 'source' => 'admin', 'registered_at' => now()->subDays(40)]);
    storeCustomer($this->other, 'Other Store', '+14155550102');

    $response = $this->getJson($this->url.'/customers')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $maya->id)->assertJsonPath('data.0.name', 'Maya Khan')->assertJsonPath('data.0.orders', 3)
        ->assertJsonPath('data.0.spent', [['currency' => 'USD', 'amount' => '50.50']])->assertJsonPath('data.0.badge.name', 'Gold')
        ->assertJsonPath('data.0.cart_pieces', 3)->assertJsonPath('data.0.verified', true)
        ->assertJsonPath('data.1.source', 'admin')->assertJsonPath('data.1.verified', false)->assertJsonPath('data.1.spent', [])
        ->assertJsonPath('meta.badges.0.name', 'Gold');
    expect($response->content())->not->toContain('password')->not->toContain('Other Store');

    $this->getJson($this->url.'/customers?sales=sold')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $maya->id);
    $this->getJson($this->url.'/customers?sales=unsold')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $omar->id);
    $this->getJson($this->url.'/customers?badge='.$gold->id)->assertJsonCount(1, 'data');
    $this->getJson($this->url.'/customers?search=omar')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $omar->id);
    $this->getJson($this->url.'/customers?from='.now()->subDays(2)->toDateString())->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $maya->id);
    $this->getJson($this->url.'/customers?to='.now()->subDays(10)->toDateString())->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $omar->id);
    $this->getJson($this->url.'/customers?sales=maybe')->assertJsonValidationErrors('sales');
});

it('adds, changes and removes a customer but keeps the contact and orders', function (): void {
    $id = $this->postJson($this->url.'/customers', ['name' => 'Nadia Noor', 'phone' => '+8801711000000', 'email' => 'Nadia@Example.test', 'address' => ['line1' => 'Road 5', 'line2' => 'Floor 2', 'city' => 'Dhaka', 'country' => 'bd']])
        ->assertCreated()->json('data.id');
    $customer = Customer::query()->findOrFail($id);
    storeCustomerOrder($customer, 'paid', '15.00');

    $this->getJson($this->url."/customers/{$id}")->assertOk()
        ->assertJsonPath('data.email', 'nadia@example.test')->assertJsonPath('data.source', 'admin')->assertJsonPath('data.addresses.0.city', 'Dhaka')->assertJsonPath('data.addresses.0.country', 'BD')
        ->assertJsonPath('data.orders.0.total', fn (string $total): bool => (float) $total === 15.0)->assertJsonPath('data.can.manage', true)->assertJsonMissingPath('data.password');

    $this->postJson($this->url.'/customers', ['name' => 'Twin', 'phone' => '+8801711000000'])->assertJsonValidationErrors('phone');
    $this->postJson($this->url.'/customers', ['name' => 'Short', 'phone' => '+8801711000001', 'password' => 'short', 'password_confirmation' => 'short', 'address' => ['line1' => 'Road 5']])
        ->assertJsonValidationErrors(['password', 'address.city']);

    $customer->forceFill(['verified_phone' => '+8801711000000', 'verified_at' => now()])->save();
    $this->putJson($this->url."/customers/{$id}", ['name' => 'Nadia N', 'phone' => '+8801711000009', 'email' => null])->assertOk()
        ->assertJsonPath('data.name', 'Nadia N')->assertJsonPath('data.phone', '+8801711000009')->assertJsonPath('data.verified_at', null)->assertJsonPath('data.addresses.0.line1', 'Road 5')->assertJsonPath('data.addresses.0.line2', 'Floor 2');
    $this->putJson($this->url."/customers/{$id}", ['name' => 'Nadia N', 'phone' => '+8801711000009', 'address' => ['line1' => 'Road 6', 'line2' => '', 'city' => 'Dhaka', 'country' => 'BD']])->assertOk()
        ->assertJsonPath('data.addresses.0.line1', 'Road 6')->assertJsonPath('data.addresses.0.line2', null);

    $this->deleteJson($this->url."/customers/{$id}")->assertOk();
    expect(Customer::query()->whereKey($id)->exists())->toBeFalse()
        ->and(Contact::query()->whereKey($customer->contact_id)->exists())->toBeTrue()
        ->and(Order::query()->where('contact_id', $customer->contact_id)->count())->toBe(1);
});

it('saves message choices and opens the store as the customer', function (): void {
    StoreDomain::query()->create(['workspace_id' => $this->store->id, 'host' => 'one.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    $maya = storeCustomer($this->store, 'Maya Khan', '+14155550100');

    $this->putJson($this->url."/customers/{$maya->id}/preferences", ['email' => true, 'whatsapp' => false, 'app' => false])->assertOk()
        ->assertJsonPath('data.choices.email', true)->assertJsonPath('data.choices.whatsapp', false)->assertJsonPath('data.choices.source', 'staff');
    $this->putJson($this->url."/customers/{$maya->id}/preferences", ['email' => true])->assertJsonValidationErrors('whatsapp');

    expect($this->postJson($this->url."/customers/{$maya->id}/login")->assertOk()->json('data.url'))->toContain('api/auth/staff?code=');
    $maya->contact->forceFill(['blocked_at' => now()])->save();
    $this->postJson($this->url."/customers/{$maya->id}/login")->assertUnprocessable();
    $this->getJson($this->url."/customers/{$maya->id}")->assertJsonPath('data.can.login', false)->assertJsonPath('data.blocked', true);
});

it('shows who to contact, saves a list as a category and sets a reminder', function (): void {
    $maya = storeCustomer($this->store, 'Maya Khan', '+14155550100');
    storeCustomerOrder($maya, 'completed', '40.00', 40);
    $regular = storeCustomer($this->store, 'Omar Ali', '+14155550101');
    storeCustomerOrder($regular, 'completed', '10.00', 5);
    storeCustomerOrder($regular, 'completed', '10.00', 9);

    $this->getJson($this->url.'/customers/retention')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Maya Khan')->assertJsonPath('data.0.customer_id', $maya->id)->assertJsonPath('data.0.reminder_at', null)
        ->assertJsonPath('meta.list', 'quiet_30')->assertJsonPath('meta.lists.0.count', 1)->assertJsonPath('meta.customers', 2)->assertJsonPath('meta.can.remind', true);
    $this->getJson($this->url.'/customers/retention?list=regular&search=omar')->assertJsonCount(1, 'data')->assertJsonPath('data.0.spent', 'USD 20.00');
    $this->getJson($this->url.'/customers/retention?list=nope')->assertJsonValidationErrors('list');

    $this->postJson($this->url.'/customers/retention/category', ['list' => 'quiet_30'])->assertOk()->assertJsonPath('data.campaign_url', fn (?string $url): bool => str_contains((string) $url, 'audience_ids'));
    expect($maya->contact->tags()->pluck('name')->all())->toBe(['No order in 30 days']);

    $this->postJson($this->url.'/reminders', ['contact_id' => $maya->contact_id, 'title' => 'Call Maya', 'priority' => 'normal', 'due_at' => now()->addDay()->format('Y-m-d\TH:i')])->assertCreated();
    expect(CrmTask::query()->sole()->contact_id)->toBe($maya->contact_id);
    $this->getJson($this->url.'/customers/retention')->assertJsonPath('data.0.reminder_at', fn (?string $at): bool => $at !== null);

    $stranger = storeCustomer($this->other, 'Other Store', '+14155550102');
    $this->postJson($this->url.'/reminders', ['contact_id' => $stranger->contact_id, 'title' => 'Call', 'priority' => 'normal', 'due_at' => now()->addDay()->toDateTimeString()])->assertNotFound();
});

it('reads and saves the follow-up messages', function (): void {
    $data = $this->getJson($this->url.'/customers/follow-ups')->assertOk()->assertJsonPath('data.enabled', false)->assertJsonCount(7, 'data.steps')
        ->assertJsonPath('data.steps.0.days', 3)->assertJsonPath('data.steps.0.offer', false)->assertJsonPath('data.steps.2.offer', true)->json('data');
    $steps = collect($data['steps'])->mapWithKeys(fn (array $step): array => [$step['days'] => ['mode' => $step['mode'], 'subject' => $step['subject'], 'message' => $step['message']]])->all();
    $steps[3]['subject'] = 'All good?';
    $body = ['enabled' => true, 'first_channel' => 'email', 'task_when_unreachable' => false, 'whatsapp_template_id' => null, 'steps' => $steps];

    $this->putJson($this->url.'/customers/follow-ups', $body)->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.steps.0.subject', 'All good?');
    expect(FollowUpSetting::query()->where('workspace_id', $this->store->id)->sole()->first_channel)->toBe('email');

    $theirs = MessageTemplate::query()->create(['workspace_id' => $this->other->id, 'provider' => 'whatsapp', 'name' => 'theirs', 'language' => 'en', 'category' => 'marketing', 'components' => []]);
    $this->putJson($this->url.'/customers/follow-ups', [...$body, 'whatsapp_template_id' => $theirs->id])->assertNotFound();
    $steps[7]['message'] = '';
    $this->putJson($this->url.'/customers/follow-ups', [...$body, 'steps' => $steps])->assertJsonValidationErrors('steps.7.message');
});

it('manages badges and keeps one starting badge', function (): void {
    $badge = ['name' => 'Silver', 'color' => '#c0c0c0', 'icon' => 'medal', 'rank' => 1, 'match' => 'any', 'discount_type' => 'none', 'applies_to' => 'all', 'active' => true];
    $silver = $this->postJson($this->url.'/badges', $badge)->assertCreated()->json('data.id');
    $this->postJson($this->url.'/badges', [...$badge, 'name' => 'Bronze'])->assertJsonValidationErrors(['rank', 'min_orders']);
    $gold = $this->postJson($this->url.'/badges', [...$badge, 'name' => 'Gold', 'icon' => 'star', 'rank' => 2, 'min_spend' => '500', 'discount_type' => 'percentage', 'discount_value' => 10, 'free_shipping' => true])->assertCreated()->json('data.id');
    Queue::assertPushed(RefreshCustomerBadges::class);

    $this->getJson($this->url.'/badges')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.starting', true)->assertJsonPath('data.0.holders', 0)->assertJsonPath('data.0.message_url', null)
        ->assertJsonPath('data.1.min_spend', '500.00')->assertJsonPath('data.1.discount_value', '10')->assertJsonPath('data.1.free_shipping', true)
        ->assertJsonPath('meta.next_rank', 3)->assertJsonPath('meta.next_icon', 'crown')->assertJsonPath('meta.currency', 'USD');

    $this->postJson($this->url."/badges/{$silver}/toggle")->assertOk();
    $this->putJson($this->url."/badges/{$gold}", [...$badge, 'name' => 'Gold', 'rank' => 2])->assertOk();
    $this->postJson($this->url."/badges/{$silver}/toggle")->assertJsonValidationErrors('active');
    $this->deleteJson($this->url."/badges/{$gold}")->assertOk();
    $this->postJson($this->url."/badges/{$silver}/toggle")->assertOk();
    expect(CustomerBadge::query()->sole()->active)->toBeTrue();

    $theirs = storeBadge($this->other, 'Theirs', 1);
    $this->deleteJson($this->url."/badges/{$theirs->id}")->assertNotFound();
});

it('lists open carts and lets staff change them', function (): void {
    $variant = storeShirt($this->store);
    $maya = storeCustomer($this->store, 'Maya Khan', '+14155550100');
    $cart = storeCart($this->store, $maya, $variant, 2);
    storeCart($this->store, null, $variant, 1);
    storeCart($this->store, null, $variant, 1)->update(['completed_at' => now()]);
    storeCart($this->other, null, storeShirt($this->other), 1);

    $this->getJson($this->url.'/carts')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.stats', ['open' => 2, 'customers' => 1, 'pieces' => 3])->assertJsonPath('meta.currency', 'USD');
    $this->getJson($this->url.'/carts?who=customers')->assertJsonCount(1, 'data')->assertJsonPath('data.0.customer.name', 'Maya Khan')->assertJsonPath('data.0.value', '40.00');
    $this->getJson($this->url.'/carts?who=guests')->assertJsonCount(1, 'data')->assertJsonPath('data.0.customer', null);
    $this->getJson($this->url.'/carts?search=maya')->assertJsonCount(1, 'data');

    $line = $this->getJson($this->url."/carts/{$cart->id}")->assertOk()->assertJsonPath('data.products.0.name', 'Linen Shirt')->assertJsonPath('data.products.0.lines.0.quantity', 2)
        ->assertJsonPath('data.total', '40.00')->assertJsonPath('data.can.add', true)->json('data.products.0.lines.0.id');
    $this->putJson($this->url."/carts/{$cart->id}/items/{$line}", ['quantity' => 5])->assertOk()->assertJsonPath('data.total', '100.00');
    $this->putJson($this->url."/carts/{$cart->id}/items/{$line}", ['quantity' => 50])->assertUnprocessable()->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'left in stock'));
    expect($cart->items()->sole()->quantity)->toBe(5);

    $this->getJson($this->url.'/carts/products?search=linen')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.variants.0.id', $variant->id);
    $this->postJson($this->url."/carts/{$cart->id}/items", ['variant_id' => $variant->id, 'quantity' => 1])->assertOk()->assertJsonPath('data.pieces', 6);
    $this->deleteJson($this->url."/carts/{$cart->id}/items/{$line}")->assertOk()->assertJsonPath('data.products', []);
    $this->postJson($this->url."/carts/{$cart->id}/items", ['variant_id' => $variant->id, 'quantity' => 1])->assertOk();
    $this->deleteJson($this->url."/carts/{$cart->id}/items")->assertOk()->assertJsonPath('data.pieces', 0);
    $this->getJson($this->url."/carts/{$cart->id}/order")->assertUnprocessable();
});

it('orders from a cart only at the total staff saw', function (): void {
    $zone = ShippingZone::query()->create(['workspace_id' => $this->store->id, 'name' => 'Bangladesh', 'code' => 'BD', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $this->store->id, 'country_code' => 'BD']);
    $method = ShippingMethod::query()->create(['workspace_id' => $this->store->id, 'name' => 'Delivery', 'code' => 'standard', 'type' => 'standard', 'is_active' => true]);
    ShippingRate::query()->create(['workspace_id' => $this->store->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 100, 'price' => 5, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);
    Coupon::query()->create(['workspace_id' => $this->store->id, 'code' => 'SAVE10', 'type' => 'percentage', 'value' => 10, 'active' => true]);
    $maya = storeCustomer($this->store, 'Maya Khan', '+8801711000000');
    $address = $maya->addresses()->create(['workspace_id' => $this->store->id, 'label' => 'Home', 'is_default' => true, 'address' => ['name' => 'Maya Khan', 'phone' => '+8801711000000', 'line1' => 'Road 5', 'city' => 'Dhaka', 'country' => 'BD']]);
    $cart = storeCart($this->store, $maya, storeShirt($this->store), 2);
    $cart->update(['coupon_code' => 'SAVE10']);

    $form = $this->getJson($this->url."/carts/{$cart->id}/order")->assertOk()->assertJsonPath('data.addresses.0.line1', 'Road 5')->assertJsonPath('data.coupon_discount', '4.00');
    expect(collect($form->json('data.payment_methods'))->flatMap(fn (array $method): array => array_keys($method))->unique()->diff(['id', 'name'])->all())->toBe([]);

    $this->postJson($this->url."/carts/{$cart->id}/order/preview", ['address_id' => $address->id])->assertOk()->assertJsonPath('data.total', '41.00')->assertJsonPath('data.discounts.0.label', 'Coupon');
    $this->postJson($this->url."/carts/{$cart->id}/order", ['address_id' => $address->id])->assertJsonValidationErrors('expected_total');
    $this->postJson($this->url."/carts/{$cart->id}/order", ['address_id' => $address->id, 'expected_total' => '40.00'])->assertJsonValidationErrors('cart');
    expect(Order::query()->count())->toBe(0);

    $id = $this->postJson($this->url."/carts/{$cart->id}/order", ['address_id' => $address->id, 'expected_total' => '41.00'])->assertCreated()->json('data.id');
    expect((float) Order::query()->findOrFail($id)->total)->toBe(41.0)->and($cart->fresh()->completed_at)->not->toBeNull();
    $this->getJson($this->url."/carts/{$cart->id}")->assertNotFound();
});

it('keeps other stores out and follows each role', function (): void {
    $maya = storeCustomer($this->store, 'Maya Khan', '+14155550100');
    storeCustomerOrder($maya, 'paid', '15.00');
    $cart = storeCart($this->store, $maya, storeShirt($this->store), 1);
    $line = $cart->items()->sole()->id;
    $theirs = storeCustomer($this->other, 'Other Store', '+14155550102');
    $theirCart = storeCart($this->other, $theirs, storeShirt($this->other), 1);

    $this->getJson($this->url."/customers/{$theirs->id}")->assertNotFound();
    $this->putJson($this->url."/customers/{$theirs->id}", ['name' => 'X', 'phone' => '+14155550199'])->assertNotFound();
    $this->deleteJson($this->url."/customers/{$theirs->id}")->assertNotFound();
    $this->postJson($this->url."/customers/{$theirs->id}/login")->assertNotFound();
    $this->getJson($this->url."/carts/{$theirCart->id}")->assertNotFound();
    $this->deleteJson($this->url."/carts/{$theirCart->id}/items")->assertNotFound();
    $this->postJson($this->url."/carts/{$theirCart->id}/order/preview", [])->assertNotFound();

    $this->actingAs(customerStaff($this->store, ['commerce.customers.view']), 'web');
    $this->getJson($this->url."/customers/{$maya->id}")->assertOk()->assertJsonPath('data.orders', null)->assertJsonPath('data.can', ['manage' => false, 'login' => false, 'order' => false, 'badges' => false]);
    $this->getJson($this->url."/carts/{$cart->id}")->assertOk()->assertJsonPath('data.can', ['manage' => false, 'add' => false, 'order' => false]);
    $this->getJson($this->url.'/customers/retention')->assertOk()->assertJsonPath('meta.can', ['save_category' => false, 'remind' => false]);
    $this->postJson($this->url.'/customers', ['name' => 'X', 'phone' => '+14155550199'])->assertForbidden();
    $this->deleteJson($this->url."/customers/{$maya->id}")->assertForbidden();
    $this->putJson($this->url."/customers/{$maya->id}/preferences", ['email' => true, 'whatsapp' => true, 'app' => true])->assertForbidden();
    $this->postJson($this->url."/customers/{$maya->id}/login")->assertForbidden();
    $this->putJson($this->url."/carts/{$cart->id}/items/{$line}", ['quantity' => 2])->assertForbidden();
    $this->getJson($this->url."/carts/{$cart->id}/order")->assertForbidden();
    $this->getJson($this->url.'/badges')->assertForbidden();
    $this->postJson($this->url.'/reminders', [])->assertForbidden();

    $this->actingAs(customerStaff($this->store, ['commerce.customers.view', 'commerce.orders.view', 'commerce.badges.view']), 'web');
    $this->getJson($this->url."/customers/{$maya->id}")->assertOk()->assertJsonCount(1, 'data.orders')->assertJsonPath('data.orders.0.total', null);
    $this->getJson($this->url.'/badges')->assertOk();
    $this->postJson($this->url.'/badges', [])->assertForbidden();

    $this->actingAs(customerStaff($this->store, ['commerce.orders.view']), 'web');
    $this->getJson($this->url.'/customers')->assertForbidden();
    $this->getJson($this->url.'/carts')->assertForbidden();
});
