<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveSalesProposalService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Queue::fake();
    Event::fake([LiveSalesChatEvent::class]);
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active']);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    foreach ([$this->store, $this->other] as $w) {
        StoreDomain::query()->create(['workspace_id' => $w->id, 'host' => $w->slug.'.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    }
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];
    $product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirt', 'slug' => 'shirt', 'sku' => 'shirt', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20]);
    $this->m = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $product->id, 'sku' => 'shirt-m', 'meta_retailer_id' => 'shirt-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 5, 'status' => 'active']);
    $this->l = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $product->id, 'sku' => 'shirt-l', 'meta_retailer_id' => 'shirt-l', 'size' => 'L', 'price' => 20, 'stock_quantity' => 5, 'status' => 'active']);
    Coupon::query()->create(['workspace_id' => $this->store->id, 'code' => 'SAVE10', 'type' => 'percentage', 'value' => 10, 'min_order' => 0, 'active' => true]);
    $this->visitor = StorefrontVisitor::query()->create(['workspace_id' => $this->store->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);

    Schema::dropIfExists('users');
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_02_09_055051_create_permission_tables.php'))->up();
    (require app_path('Modules/Settings/Database/Migrations/2026_02_09_120000_create_settings_table.php'))->up();
    (require app_path('Modules/SystemNotifications/Database/Migrations/2026_03_29_000001_create_system_notifications_table.php'))->up();
    Gate::before(fn ($user, $ability) => true);
    $this->agent = User::factory()->create();
    $this->store->update(['owner_id' => $this->agent->id]);
    WorkspaceMember::query()->create(['workspace_id' => $this->store->id, 'user_id' => $this->agent->id, 'role' => 'owner', 'is_active' => true]);
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

it('prices a draft offer with the cart engine and keeps nothing', function (): void {
    $this->actingAs($this->agent);

    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/proposals/preview", ['kind' => 'cart', 'items' => [['variant_id' => $this->l->id, 'quantity' => 2]], 'coupon_code' => 'save10'])
        ->assertOk()
        ->assertJsonPath('data.subtotal', '40.00')
        ->assertJsonPath('data.discount', '4.00')
        ->assertJsonPath('data.total', '36.00');
    expect(Cart::query()->count())->toBe(0)->and(CartItem::query()->count())->toBe(0);

    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/proposals/preview", ['kind' => 'cart', 'items' => [['variant_id' => $this->l->id, 'quantity' => 1]], 'coupon_code' => 'NOPE'])->assertStatus(422);
    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/proposals/preview", ['kind' => 'cart', 'items' => []])->assertUnprocessable();
});

it('sends an offer the customer accepts into their cart, keeping the server prices', function (): void {
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $cartHeaders = [...$this->headers, 'X-Cart-Token' => $token];
    $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $this->m->id, 'quantity' => 1], $cartHeaders)->assertOk();

    $this->actingAs($this->agent);
    $sent = $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/proposals", ['kind' => 'cart', 'items' => [['variant_id' => $this->l->id, 'quantity' => 2]], 'coupon_code' => 'SAVE10', 'note' => 'Size L fits better'])
        ->assertCreated()
        ->assertJsonPath('data.total', '36.00')
        ->assertJsonPath('data.status', 'pending');
    $proposalToken = $sent->json('data.token');
    expect($sent->json('data.link'))->toContain('/checkout?assist='.$proposalToken)
        ->and(LiveSalesMessage::query()->sole()->kind)->toBe('proposal');

    // The chat shows the card; the customer accepts it from there.
    $this->getJson('/api/storefront/v1/live-sales/chat?visitor_key='.$this->visitor->visitor_key, $this->headers)
        ->assertJsonPath('data.messages.0.proposal.items.0.size', 'L')
        ->assertJsonMissingPath('data.messages.0.proposal.link');
    $this->postJson("/api/storefront/v1/live-sales/proposals/{$proposalToken}/accept", [], $cartHeaders)
        ->assertOk()
        ->assertJsonPath('data.cart.total', '36.00')
        ->assertJsonPath('data.proposal.status', 'accepted')
        ->assertJsonMissingPath('data.cart_token');

    $cart = Cart::query()->sole();
    expect($cart->coupon_code)->toBe('SAVE10')
        ->and(CartItem::query()->where('cart_id', $cart->id)->pluck('quantity', 'variant_id')->all())->toBe([$this->l->id => 2]);

    // Accepting twice, or after a decline, is refused.
    $this->postJson("/api/storefront/v1/live-sales/proposals/{$proposalToken}/accept", [], $cartHeaders)->assertStatus(410);
    $this->postJson("/api/storefront/v1/live-sales/proposals/{$proposalToken}/decline", [], $cartHeaders)->assertStatus(410);
});

it('gives the price before the discount and how long it lasts', function (): void {
    $this->actingAs($this->agent);
    $url = "/dashboard/commerce/visitors/{$this->visitor->id}/proposals";
    $offer = ['kind' => 'cart', 'items' => [['variant_id' => $this->l->id, 'quantity' => 2]], 'discount_type' => 'fixed', 'discount_value' => 5, 'discount_minutes' => 1440];

    foreach (["{$url}/preview" => 200, $url => 201] as $path => $status) {
        $this->postJson($path, $offer)->assertStatus($status)
            ->assertJsonPath('data.total', '35.00')
            ->assertJsonPath('data.original_total', '40.00')
            ->assertJsonPath('data.offer_minutes', 1440);
    }
    $this->postJson($url, ['kind' => 'cart', 'items' => $offer['items']])->assertCreated()
        ->assertJsonPath('data.original_total', '40.00')
        ->assertJsonPath('data.offer_minutes', null);
});

it('opens a payment link without a cart, creates one and credits the order', function (): void {
    $this->actingAs($this->agent);
    $proposalToken = $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/proposals", [
        'kind' => 'order',
        'items' => [['variant_id' => $this->m->id, 'quantity' => 1]],
        'shipping_address' => ['name' => 'Rahim', 'phone' => '+8801700000000', 'address' => 'Road 1', 'city' => 'Dhaka'],
    ])->assertCreated()->json('data.token');

    $this->getJson("/api/storefront/v1/live-sales/proposals/{$proposalToken}", $this->headers)->assertOk()->assertJsonPath('data.shipping_address.city', 'Dhaka');
    $this->getJson("/api/storefront/v1/live-sales/proposals/{$proposalToken}", [...$this->headers, 'X-Store-Host' => 'two.localhost'])->assertNotFound();
    $cartToken = $this->postJson("/api/storefront/v1/live-sales/proposals/{$proposalToken}/accept", [], $this->headers)->assertOk()->json('data.cart_token');
    expect($cartToken)->toBeString();

    $cart = Cart::query()->sole();
    $order = Order::query()->create(['workspace_id' => $this->store->id, 'number' => 'ORD-1', 'status' => 'pending', 'currency' => 'USD', 'subtotal' => 20, 'total' => 20, 'payment_state' => 'unpaid']);
    app(LiveSalesProposalService::class)->orderPlaced($cart, $order);

    expect(LiveSalesProposal::query()->sole()->only(['status', 'order_id']))->toBe(['status' => 'ordered', 'order_id' => $order->id]);
    $this->getJson("/dashboard/commerce/visitors/{$this->visitor->id}/chat")->assertOk()
        ->assertJsonPath('proposals.0.order.number', 'ORD-1')
        ->assertJsonPath('proposals.0.order.payment_state', 'unpaid');
});

it('lets the customer decline, and expires old offers', function (): void {
    $this->actingAs($this->agent);
    $first = $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/proposals", ['kind' => 'cart', 'items' => [['variant_id' => $this->m->id, 'quantity' => 1]]])->json('data.token');
    $second = $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/proposals", ['kind' => 'cart', 'items' => [['variant_id' => $this->m->id, 'quantity' => 1]]])->json('data.token');

    $this->postJson("/api/storefront/v1/live-sales/proposals/{$first}/decline", [], $this->headers)->assertOk()->assertJsonPath('data.status', 'declined');
    LiveSalesProposal::query()->where('token', $second)->update(['expires_at' => now()->subMinute()]);
    $this->getJson("/api/storefront/v1/live-sales/proposals/{$second}", $this->headers)->assertJsonPath('data.status', 'expired');
    $this->postJson("/api/storefront/v1/live-sales/proposals/{$second}/accept", [], $this->headers)->assertStatus(410);
});

it('sends how-to-order help and keeps offers inside their store', function (): void {
    $this->actingAs($this->agent);
    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/help", ['type' => 'how_to_order'])->assertCreated()->assertJsonPath('message.kind', 'help');
    expect(LiveSalesMessage::query()->sole()->meta['url'])->toEndWith('/how-to-order');
    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/help", ['type' => 'payment', 'method_id' => 'nope'])->assertStatus(422);

    $foreign = StorefrontVisitor::query()->create(['workspace_id' => $this->other->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);
    $this->postJson("/dashboard/commerce/visitors/{$foreign->id}/proposals", ['kind' => 'cart', 'items' => [['variant_id' => $this->m->id, 'quantity' => 1]]])->assertNotFound();
});
