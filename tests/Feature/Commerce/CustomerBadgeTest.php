<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Services\OrderWorkflowService;
use App\Modules\Commerce\Storefront\Jobs\RefreshCustomerBadges;
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerAddress;
use App\Modules\Commerce\Storefront\Models\CustomerBadge;
use App\Modules\Commerce\Storefront\Models\CustomerBadgeAward;
use App\Modules\Commerce\Storefront\Models\Referral;
use App\Modules\Commerce\Storefront\Models\ReferralTransaction;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Services\CustomerBadgeService;
use App\Modules\Commerce\Storefront\Services\CustomerService;
use App\Modules\Commerce\Storefront\Services\ReferralService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'storefront.preview_secret' => str_repeat('v', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Schema::dropIfExists('users');
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_02_09_055051_create_permission_tables.php'))->up();
    (require app_path('Modules/SystemNotifications/Database/Migrations/2026_03_29_000001_create_system_notifications_table.php'))->up();
    Queue::fake()->except([RefreshCustomerBadges::class]);
    Gate::before(fn () => true);

    $this->owner = User::query()->create(['id' => 1, 'name' => 'Store Owner', 'email' => 'owner@example.com', 'password' => bcrypt('secret123'), 'email_verified_at' => now()]);
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'owner_id' => $this->owner->id, 'status' => 'active', 'settings' => ['commerce' => ['currency' => 'USD', 'payment_methods' => [['id' => 'bank', 'name' => 'Bank transfer', 'active' => '1', 'recipient_details' => 'Test bank', 'instructions' => 'Transfer', 'sort_order' => 0, 'fields' => []]]]]]);
    WorkspaceMember::query()->create(['workspace_id' => $this->store->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'is_active' => true]);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    StoreDomain::query()->create(['workspace_id' => $this->store->id, 'host' => 'one.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];
    [$this->customer, $this->auth] = badgeCustomer($this, 'Customer', '+8801700000000');
    $product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirt', 'slug' => 'shirt', 'sku' => 'shirt', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20]);
    $this->variant = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $product->id, 'sku' => 'shirt-m', 'meta_retailer_id' => 'shirt-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 50, 'status' => 'active']);
});
afterEach(function (): void {
    DB::disconnect('sqlite');
});

/**
 * @return array{0: Customer, 1: array<string, string>}
 */
function badgeCustomer($test, string $name, string $phone): array
{
    $contact = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $test->store->id, 'name' => $name, 'phone' => $phone, 'source' => 'website', 'opt_in_status' => 'subscribed']));
    $customer = app(CustomerService::class)->enroll($contact, true);

    return [$customer, [...$test->headers, 'Authorization' => 'Bearer '.$customer->createToken('test', ['storefront'], now()->addDay())->plainTextToken]];
}

function makeBadge(int $workspace, array $attributes = []): CustomerBadge
{
    $badge = CustomerBadge::query()->create(['workspace_id' => $workspace, 'name' => 'Silver', 'color' => '#C0C0C0', 'rank' => 1, 'match' => 'any', 'discount_type' => 'none', 'applies_to' => 'all', 'active' => true, ...$attributes]);
    app(CustomerBadgeService::class)->refreshWorkspace($workspace);

    return $badge;
}

function deliveredOrder($test, Customer $customer, string $total, string $refunded = '0'): Order
{
    return Order::query()->create(['workspace_id' => $test->store->id, 'contact_id' => $customer->contact_id, 'number' => 'T-'.Str::random(6), 'status' => 'completed', 'currency' => 'USD', 'subtotal' => $total, 'total' => $total, 'refunded_amount' => $refunded]);
}

/**
 * A signed-in cart with two shirts (40.00) and a 5.00 delivery rate.
 *
 * @return array{0: array<string, string>, 1: array<string, mixed>}
 */
function badgeCheckout($test, int $quantity = 2): array
{
    $zone = ShippingZone::query()->create(['workspace_id' => $test->store->id, 'name' => 'Bangladesh', 'code' => 'BD', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $test->store->id, 'country_code' => 'BD']);
    $method = ShippingMethod::query()->create(['workspace_id' => $test->store->id, 'name' => 'Delivery', 'code' => 'standard', 'type' => 'standard', 'is_active' => true]);
    ShippingRate::query()->create(['workspace_id' => $test->store->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 100, 'price' => 5, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);
    $address = CustomerAddress::query()->create(['workspace_id' => $test->store->id, 'customer_id' => $test->customer->id, 'label' => 'Home', 'address' => ['name' => 'Customer', 'phone' => '+8801700000000', 'line1' => '1 Road', 'city' => 'Dhaka', 'country' => 'BD']]);
    $token = $test->postJson('/api/storefront/v1/cart', [], $test->auth)->assertCreated()->json('data.cart_token');
    $headers = [...$test->auth, 'X-Cart-Token' => $token, 'Idempotency-Key' => (string) Str::uuid()];
    $test->postJson('/api/storefront/v1/cart/items', ['variant_id' => $test->variant->id, 'quantity' => $quantity], $headers)->assertOk();

    return [$headers, ['address_id' => $address->id, 'shipping_method_id' => $method->id, 'payment_method_id' => 'bank']];
}

it('gives every customer the starting badge, including new sign-ups', function (): void {
    $this->getJson('/api/storefront/v1/me', $this->auth)->assertOk()->assertJsonPath('data.badge', null);

    $silver = makeBadge($this->store->id);
    $this->getJson('/api/storefront/v1/me', $this->auth)->assertOk()->assertJsonPath('data.badge.name', 'Silver')->assertJsonPath('data.badge.color', '#C0C0C0')->assertJsonPath('data.badge.icon', 'medal');

    [$newcomer] = badgeCustomer($this, 'Newcomer', '+8801700000001');
    expect(CustomerBadgeAward::query()->where('customer_id', $newcomer->id)->where('current', true)->value('badge_id'))->toBe($silver->id)
        ->and(CustomerBadgeAward::query()->where('customer_id', $newcomer->id)->value('reason'))->toBe('starting');
});

it('moves customers up on delivery when any or all targets are reached, and never down', function (): void {
    makeBadge($this->store->id);
    $gold = makeBadge($this->store->id, ['name' => 'Gold', 'rank' => 2, 'match' => 'any', 'min_orders' => 3, 'min_spend' => 100]);
    $platinum = makeBadge($this->store->id, ['name' => 'Platinum', 'rank' => 3, 'match' => 'all', 'min_orders' => 2, 'min_spend' => 300]);
    $badges = app(CustomerBadgeService::class);

    deliveredOrder($this, $this->customer, '60.00');
    $badges->refresh($this->customer);
    expect($badges->current($this->customer)->name)->toBe('Silver');

    // Gold needs 3 orders OR 100 paid: 60 + 50 = 110 paid reaches it.
    $order = Order::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $this->customer->contact_id, 'number' => 'T-2', 'status' => 'shipped', 'currency' => 'USD', 'subtotal' => '50.00', 'total' => '50.00', 'shipping_quote_required' => false]);
    app(OrderWorkflowService::class)->transition($order, 'completed');
    expect($badges->current($this->customer->fresh())->id)->toBe($gold->id);

    // Platinum needs 2 orders AND 300 paid: 2 orders but only 110 paid is not enough.
    expect($badges->refresh($this->customer->fresh())->id)->toBe($gold->id);
    deliveredOrder($this, $this->customer, '200.00');
    expect($badges->refresh($this->customer->fresh())->id)->toBe($platinum->id);

    // A refund drops the paid total below the target, but the badge stays.
    Order::query()->where('number', 'T-2')->update(['refunded_amount' => '50.00']);
    expect($badges->metrics($this->customer)['spend_minor'])->toBe(26000)
        ->and($badges->refresh($this->customer->fresh())->id)->toBe($platinum->id);

    // Turning Platinum off moves holders to the best badge they still have.
    $platinum->update(['active' => false]);
    expect($badges->refresh($this->customer->fresh())->id)->toBe($gold->id)
        ->and(CustomerBadgeAward::query()->where('customer_id', $this->customer->id)->where('current', true)->count())->toBe(1);
});

it('counts only credited referrals toward a referral target', function (): void {
    makeBadge($this->store->id);
    $ambassador = makeBadge($this->store->id, ['name' => 'Ambassador', 'rank' => 2, 'min_referrals' => 1]);
    [$friend] = badgeCustomer($this, 'Friend', '+8801700000002');
    $referral = Referral::query()->create(['workspace_id' => $this->store->id, 'referrer_customer_id' => $this->customer->id, 'referee_customer_id' => $friend->id, 'code' => 'ABC']);
    $order = deliveredOrder($this, $friend, '40.00');
    $transaction = ReferralTransaction::query()->create(['workspace_id' => $this->store->id, 'referral_id' => $referral->id, 'order_id' => $order->id, 'order_amount_minor' => 4000, 'reward_minor' => 0, 'currency' => 'USD', 'status' => 'pending']);
    $badges = app(CustomerBadgeService::class);

    expect($badges->refresh($this->customer)->name)->toBe('Silver');

    app(ReferralService::class)->credit($transaction);
    expect($badges->current($this->customer->fresh())->id)->toBe($ambassador->id)
        ->and(CustomerBadgeAward::query()->where('customer_id', $this->customer->id)->where('current', true)->value('reason'))->toBe('referral');
});

it('applies a capped percent badge discount before the coupon and waives shipping at checkout', function (): void {
    makeBadge($this->store->id, ['name' => 'Gold', 'discount_type' => 'percentage', 'discount_value' => 10, 'max_discount' => 3, 'free_shipping' => true]);
    Coupon::query()->create(['workspace_id' => $this->store->id, 'code' => 'SAVE10', 'type' => 'percentage', 'value' => 10, 'min_order' => 0, 'active' => true]);
    [$headers, $data] = badgeCheckout($this);
    $this->postJson('/api/storefront/v1/cart/coupon', ['code' => 'SAVE10'], $headers)->assertOk();

    // 10% of 40.00 is 4.00, capped at 3.00; the coupon takes 10% of the remaining 37.00.
    $this->getJson('/api/storefront/v1/cart', $headers)->assertOk()
        ->assertJsonPath('data.badge.name', 'Gold')
        ->assertJsonPath('data.badge_discount', '3.00')
        ->assertJsonPath('data.discount', '3.70')
        ->assertJsonPath('data.free_shipping', true)
        ->assertJsonPath('data.total', '33.30')
        ->assertJsonPath('data.breakdown.open_deals.subtotal', '40.00');

    $this->getJson('/api/storefront/v1/cart', [...$headers, 'X-Store-Country' => 'BD'])->assertOk()
        ->assertJsonPath('data.breakdown.open_deals.free_shipping', true)
        ->assertJsonPath('data.breakdown.open_deals.shipping', '0.00')
        ->assertJsonPath('data.estimated_total', '33.30');

    $this->postJson('/api/storefront/v1/checkout/preview', $data, $headers)->assertOk()
        ->assertJsonPath('data.discount_amount', '6.70')
        ->assertJsonPath('data.shipping_amount', '0.00')
        ->assertJsonPath('data.free_shipping', true)
        ->assertJsonPath('data.shipping_options.0.price', '0.00')
        ->assertJsonPath('data.shipping_options.0.original_price', '5.00')
        ->assertJsonPath('data.total', '33.30');

    $order = Order::query()->findOrFail($this->postJson('/api/storefront/v1/checkout/orders', $data, $headers)->assertCreated()->json('data.id'));
    expect($order->badgeDiscount())->toBe(['name' => 'Gold', 'amount' => '3.00'])
        ->and($order->hasFreeShipping())->toBeTrue()
        ->and((string) $order->shipping_amount)->toBe('0.0000')
        ->and(collect($order->adjustments)->pluck('type')->all())->toBe(['customer_badge', 'free_shipping', 'coupon']);
});

it('respects the badge minimum order, fixed amounts and the retail or wholesale choice', function (): void {
    $badge = makeBadge($this->store->id, ['discount_type' => 'fixed', 'discount_value' => 5, 'discount_min_order' => 50, 'free_shipping' => true, 'free_shipping_min_order' => 50]);
    [$headers] = badgeCheckout($this);

    $this->getJson('/api/storefront/v1/cart', $headers)->assertOk()->assertJsonPath('data.badge_discount', '0.00')->assertJsonPath('data.free_shipping', false)->assertJsonPath('data.total', '40.00');

    $badge->update(['discount_min_order' => 40]);
    $this->getJson('/api/storefront/v1/cart', $headers)->assertOk()->assertJsonPath('data.badge_discount', '5.00')->assertJsonPath('data.total', '35.00');

    $badge->update(['applies_to' => 'wholesale']);
    $this->getJson('/api/storefront/v1/cart', $headers)->assertOk()->assertJsonPath('data.badge_discount', '0.00');
});

it('gives guests no badge benefits', function (): void {
    makeBadge($this->store->id, ['discount_type' => 'percentage', 'discount_value' => 10]);
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->assertCreated()->json('data.cart_token');
    $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $this->variant->id, 'quantity' => 2], [...$this->headers, 'X-Cart-Token' => $token])->assertOk();

    $this->getJson('/api/storefront/v1/cart', [...$this->headers, 'X-Cart-Token' => $token])->assertOk()
        ->assertJsonPath('data.badge', null)->assertJsonPath('data.badge_discount', '0.00')->assertJsonPath('data.total', '40.00');
});

it('shows the customer their badge, progress to the next badge and every level', function (): void {
    makeBadge($this->store->id, ['description' => 'Welcome']);
    makeBadge($this->store->id, ['name' => 'Gold', 'rank' => 2, 'match' => 'all', 'min_orders' => 2, 'min_spend' => 100, 'discount_type' => 'percentage', 'discount_value' => 5]);
    deliveredOrder($this, $this->customer, '30.00');

    $this->getJson('/api/storefront/v1/me/badge', $this->auth)->assertOk()
        ->assertJsonPath('data.currency', 'USD')
        ->assertJsonPath('data.badge.name', 'Silver')
        ->assertJsonPath('data.metrics', ['orders' => 1, 'spend' => '30.00', 'referrals' => 0])
        ->assertJsonPath('data.next.name', 'Gold')
        ->assertJsonPath('data.next.discount_value', '5')
        ->assertJsonPath('data.next.targets', [
            ['type' => 'orders', 'current' => 1, 'required' => 2, 'met' => false],
            ['type' => 'spend', 'current' => '30.00', 'required' => '100.00', 'met' => false],
        ])
        ->assertJsonCount(2, 'data.levels');
});

it('lets the owner create, edit, turn off and delete badges', function (): void {
    $this->actingAs($this->owner)->get(route('user.commerce.badges.index'))->assertOk()->assertSee('Customer Badges');

    $this->actingAs($this->owner)->post(route('user.commerce.badges.store'), ['name' => 'Silver', 'color' => '#c0c0c0', 'rank' => 1, 'match' => 'any', 'discount_type' => 'none', 'applies_to' => 'all', 'active' => 1])
        ->assertRedirect(route('user.commerce.badges.index'));
    $silver = CustomerBadge::query()->where('workspace_id', $this->store->id)->firstOrFail();
    expect($silver->color)->toBe('#C0C0C0')
        ->and(CustomerBadgeAward::query()->where('customer_id', $this->customer->id)->where('current', true)->value('badge_id'))->toBe($silver->id);

    // A second badge without targets, a used level and a percent over 100 are refused.
    $this->actingAs($this->owner)->post(route('user.commerce.badges.store'), ['name' => 'Bronze', 'color' => '#CD7F32', 'rank' => 1, 'match' => 'any', 'discount_type' => 'percentage', 'discount_value' => 150, 'applies_to' => 'all', 'active' => 1])
        ->assertSessionHasErrors(['rank', 'min_orders', 'discount_value']);

    $this->actingAs($this->owner)->post(route('user.commerce.badges.store'), ['name' => 'Gold', 'color' => '#FFD700', 'rank' => 2, 'match' => 'any', 'min_orders' => 1, 'discount_type' => 'percentage', 'discount_value' => 10, 'max_discount' => '', 'free_shipping' => 1, 'applies_to' => 'retail', 'active' => 1])
        ->assertSessionHasNoErrors();
    $gold = CustomerBadge::query()->where('name', 'Gold')->firstOrFail();
    expect($gold->max_discount)->toBeNull()->and($gold->free_shipping)->toBeTrue();

    // Each badge has its own icon from the list; anything else is refused.
    $platinum = ['name' => 'Platinum', 'color' => '#E5E4E2', 'rank' => 3, 'match' => 'any', 'min_orders' => 9, 'discount_type' => 'none', 'applies_to' => 'all', 'active' => 1];
    $this->actingAs($this->owner)->post(route('user.commerce.badges.store'), [...$platinum, 'icon' => 'x" onclick="'])->assertSessionHasErrors('icon');
    $this->actingAs($this->owner)->post(route('user.commerce.badges.store'), [...$platinum, 'icon' => 'crown'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->get(route('user.commerce.badges.index'))->assertOk()->assertSee('ph ph-crown text-xl', false);
    expect(CustomerBadge::query()->where('name', 'Platinum')->value('icon'))->toBe('crown');

    $this->actingAs($this->owner)->get(route('user.commerce.badges.index', ['edit' => $gold->id]))->assertOk()->assertSee('Edit Gold');
    $this->actingAs($this->owner)->put(route('user.commerce.badges.update', $gold->id), ['name' => 'Gold+', 'color' => '#FFD700', 'rank' => 2, 'match' => 'all', 'min_orders' => 2, 'discount_type' => 'fixed', 'discount_value' => 7, 'max_discount' => 3, 'applies_to' => 'all', 'active' => 1])
        ->assertSessionHasNoErrors();
    expect($gold->fresh()->only(['name', 'match', 'discount_type']))->toBe(['name' => 'Gold+', 'match' => 'all', 'discount_type' => 'fixed'])
        // The hidden percent limit no longer caps the fixed amount.
        ->and($gold->fresh()->max_discount)->toBeNull();

    $this->actingAs($this->owner)->post(route('user.commerce.badges.toggle', $gold->id))->assertRedirect();
    expect($gold->fresh()->active)->toBeFalse();

    $foreign = CustomerBadge::query()->create(['workspace_id' => $this->other->id, 'name' => 'Theirs', 'rank' => 1, 'match' => 'any', 'discount_type' => 'none', 'applies_to' => 'all', 'active' => true]);
    $this->actingAs($this->owner)->delete(route('user.commerce.badges.destroy', $foreign->id))->assertNotFound();
    $this->actingAs($this->owner)->put(route('user.commerce.badges.update', $foreign->id), ['name' => 'Mine', 'color' => '#000000', 'rank' => 9, 'match' => 'any', 'min_orders' => 1, 'discount_type' => 'none', 'applies_to' => 'all'])->assertNotFound();

    $this->actingAs($this->owner)->delete(route('user.commerce.badges.destroy', $gold->id))->assertRedirect();
    expect(CustomerBadge::query()->whereKey($gold->id)->exists())->toBeFalse();
});

it('shows badges on the owner customer list and customer page', function (): void {
    makeBadge($this->store->id, ['name' => 'Silver']);
    makeBadge($this->store->id, ['name' => 'Gold', 'rank' => 2, 'min_orders' => 5]);

    $this->actingAs($this->owner)->get(route('user.commerce.customers.index'))->assertOk()->assertSee('Silver')->assertSee('All badges');
    $this->actingAs($this->owner)->get(route('user.commerce.customers.index', ['badge' => CustomerBadge::query()->where('name', 'Gold')->value('id')]))->assertOk()->assertDontSee('+8801700000000');
    $this->actingAs($this->owner)->get(route('user.commerce.customers.show', $this->customer))->assertOk()->assertSee('Customer Badge')->assertSee('Next: Gold');
});

it('backfills badges for existing customers from the command line', function (): void {
    $silver = CustomerBadge::query()->create(['workspace_id' => $this->store->id, 'name' => 'Silver', 'rank' => 1, 'match' => 'any', 'discount_type' => 'none', 'applies_to' => 'all', 'active' => true]);
    expect(CustomerBadgeAward::query()->count())->toBe(0);

    $this->artisan('commerce:badges-recalculate')->assertSuccessful();

    expect(CustomerBadgeAward::query()->where('customer_id', $this->customer->id)->where('current', true)->value('badge_id'))->toBe($silver->id);
});
