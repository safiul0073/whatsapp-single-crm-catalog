<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveSalesAlertService;
use App\Modules\Commerce\Storefront\Services\LiveSalesProposalService;
use App\Modules\Commerce\Storefront\Services\LiveSalesService;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\SystemNotifications\Models\SystemNotification;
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
    Gate::before(fn ($user, $ability) => $user->is($this->agent) ? true : null);
    $this->agent = User::factory()->create();
    $this->store->update(['owner_id' => $this->agent->id]);
    WorkspaceMember::query()->create(['workspace_id' => $this->store->id, 'user_id' => $this->agent->id, 'role' => 'owner', 'is_active' => true]);
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

/** A chatbot conversation the visitor had through the store widget, which shares the visitor id. */
function botConversation(object $test, array $messages = []): Conversation
{
    Schema::disableForeignKeyConstraints();
    $conversation = Conversation::query()->forceCreate(['workspace_id' => $test->store->id, 'provider' => 'web_widget', 'status' => 'open']);
    DB::table('chatbot_widget_sessions')->insert(['workspace_id' => $test->store->id, 'widget_id' => 1, 'chatbot_id' => 1, 'conversation_id' => $conversation->id, 'session_token' => Str::random(64), 'visitor_uid' => $test->visitor->visitor_key, 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    foreach ($messages as [$direction, $body]) {
        DB::table('messages')->insert(['workspace_id' => $test->store->id, 'provider' => 'web_widget', 'conversation_id' => $conversation->id, 'direction' => $direction, 'type' => 'text', 'body' => $body, 'status' => $direction === 'inbound' ? 'received' : 'sent', 'created_at' => now(), 'updated_at' => now()]);
    }
    Schema::enableForeignKeyConstraints();

    return $conversation;
}

/** A visitor cart with one item, tied to the visitor's live state. */
function visitorCart(object $test, string $status = 'checkout'): LiveSalesVisitorState
{
    $token = $test->postJson('/api/storefront/v1/cart', [], $test->headers)->json('data.cart_token');
    $test->postJson('/api/storefront/v1/cart/items', ['variant_id' => $test->m->id, 'quantity' => 2], [...$test->headers, 'X-Cart-Token' => $token])->assertOk();

    return LiveSalesVisitorState::query()->create(['workspace_id' => $test->store->id, 'visitor_id' => $test->visitor->id, 'cart_id' => Cart::query()->latest('id')->value('id'), 'checkout_status' => $status, 'session_started_at' => now()]);
}

it('pauses the chatbot and assigns its conversation when an agent writes to the visitor', function (): void {
    $conversation = botConversation($this, [['inbound', 'Do you have size L? my OTP is 482913'], ['outbound', 'Yes, size L is in stock.']]);
    $this->actingAs($this->agent);

    $this->getJson('/dashboard/commerce/visitors/live')->assertOk()->assertJsonPath('visitors.0.bot', 'bot');
    $this->getJson("/dashboard/commerce/visitors/{$this->visitor->id}/chat")->assertOk()
        ->assertJsonPath('bot.state', 'bot')
        ->assertJsonPath('bot.messages.0.from', 'customer')
        ->assertJsonPath('bot.messages.0.body', 'Do you have size L? my OTP is ••••••')
        ->assertJsonPath('bot.messages.1.from', 'bot');

    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/chat", ['body' => 'Hi, I can help with sizes'])->assertCreated();

    $conversation->refresh();
    expect($conversation->isAiPaused())->toBeTrue()
        ->and($conversation->ai_pause_reason)->toBe(Conversation::AI_PAUSE_MANUAL)
        ->and($conversation->assigned_to)->toBe($this->agent->id)
        ->and(app(LiveSalesService::class)->botStates($this->store->id, collect([$this->visitor->visitor_key]))->all())->toBe([$this->visitor->visitor_key => 'agent']);
});

it('flags a visitor the chatbot handed to a person', function (): void {
    botConversation($this)->pauseAi(Conversation::AI_PAUSE_CUSTOMER_REQUEST);

    expect(app(LiveSalesService::class)->botStates($this->store->id, collect([$this->visitor->visitor_key]))->all())->toBe([$this->visitor->visitor_key => 'human'])
        ->and(app(LiveSalesService::class)->botStates($this->other->id, collect([$this->visitor->visitor_key]))->all())->toBe([]);
});

it('masks card numbers, OTPs, PINs and CVVs in chat text', function (string $text, string $masked): void {
    expect(LiveSalesService::maskSensitive($text))->toBe($masked);
})->with([
    ['card 4111 1111 1111 1234', 'card ••••••••••••1234'],
    ['OTP: 123456', 'OTP: ••••••'],
    ['my pin is 1234', 'my pin is ••••'],
    ['CVV 987', 'CVV •••'],
    ['আমার ওটিপি ৫৬৭৮', 'আমার ওটিপি ••••'],
    ['কার্ড ৪১১১ ১১১১ ১১১১ ১২৩৪', 'কার্ড ••••••••••••১২৩৪'],
    ['2 shirts for 1200 taka', '2 shirts for 1200 taka'],
    ['pay 2 4111111111111111 today', 'pay 2 ••••••••••••1111 today'],
    ['amex 3782 822463 10005', 'amex •••••••••••0005'],
    ['your one time password is 4821', 'your one time password is ••••'],
    ['ওটিপিটা ৫৬৭৮', 'ওটিপিটা ••••'],
    ['PIN code: 4821', 'PIN code: ••••'],
    // Ordinary shop talk stays as written.
    ['My WhatsApp is +8801712345678', 'My WhatsApp is +8801712345678'],
    ['call +4915123456789 or 8801712345678', 'call +4915123456789 or 8801712345678'],
    ['Is shipping 1500 for Shopping bag 250 pcs?', 'Is shipping 1500 for Shopping bag 250 pcs?'],
    ['pink 12345, hotpink 300 pcs, happiness 500, opinion 100', 'pink 12345, hotpink 300 pcs, happiness 500, opinion 100'],
    ['hair pin 100 pcs', 'hair pin 100 pcs'],
    ['my pin code is 560001', 'my pin code is 560001'],
    ['OTP not received, I paid $1500', 'OTP not received, I paid $1500'],
    ['কোড 4521', 'কোড 4521'],
    ['sizes 38 40 42 44 46 48 50 52', 'sizes 38 40 42 44 46 48 50 52'],
]);

it('carries the order summary address, with postal code and country, to the customer', function (): void {
    $this->actingAs($this->agent);
    $address = ['name' => 'Rahim', 'phone' => '+8801700000000', 'address' => 'Road 1', 'city' => 'Dhaka', 'postal_code' => '1207', 'country' => 'bd'];
    $token = $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/proposals", ['kind' => 'order', 'items' => [['variant_id' => $this->m->id, 'quantity' => 1]], 'shipping_address' => $address])
        ->assertCreated()->json('data.token');

    $this->getJson("/api/storefront/v1/live-sales/proposals/{$token}", $this->headers)
        ->assertJsonPath('data.shipping_address.postal_code', '1207')
        ->assertJsonPath('data.shipping_address.country', 'BD');
    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/proposals", ['kind' => 'order', 'items' => [['variant_id' => $this->m->id, 'quantity' => 1]], 'shipping_address' => [...$address, 'country' => 'Bangladesh']])
        ->assertUnprocessable()->assertJsonValidationErrors('shipping_address.country');
});

it('marks the visitor payment pending when their assisted order is placed unpaid', function (): void {
    $state = visitorCart($this);
    $order = Order::query()->create(['workspace_id' => $this->store->id, 'number' => 'ORD-7', 'status' => 'pending', 'currency' => 'USD', 'subtotal' => 40, 'total' => 40, 'payment_state' => 'unpaid']);

    app(LiveSalesProposalService::class)->orderPlaced(Cart::query()->findOrFail($state->cart_id), $order);

    expect($state->refresh()->only(['checkout_status', 'order_id']))->toBe(['checkout_status' => 'payment_pending', 'order_id' => $order->id]);
});

it('alerts the store once about a cart left in checkout', function (): void {
    $state = visitorCart($this);
    LiveSalesVisitorState::query()->whereKey($state->id)->update(['updated_at' => now()->subMinutes(10)]);
    $sweep = app(LiveSalesAlertService::class);

    expect($sweep->sweep()['abandoned'])->toBe(0);
    LiveSalesVisitorState::query()->whereKey($state->id)->update(['updated_at' => now()->subMinutes(45)]);
    expect($sweep->sweep()['abandoned'])->toBe(1)
        ->and($sweep->sweep()['abandoned'])->toBe(0)
        ->and($state->refresh()->checkout_status)->toBe('abandoned');

    $note = SystemNotification::query()->sole();
    expect($note->notifiable_id)->toBe($this->agent->id)
        ->and($note->data['title'])->toBe('A visitor left checkout without ordering')
        ->and($note->data['body'])->toStartWith('2 items, USD 40.00');
});

it('alerts the agent once about an assisted order still waiting for payment', function (): void {
    $agentTwo = StorefrontDatabase::salesAgent($this->store);
    $state = visitorCart($this, 'payment_pending');
    $order = Order::query()->create(['workspace_id' => $this->store->id, 'number' => 'ORD-8', 'status' => 'pending', 'currency' => 'USD', 'subtotal' => 40, 'total' => 40, 'payment_state' => 'unpaid']);
    $paid = Order::query()->create(['workspace_id' => $this->store->id, 'number' => 'ORD-9', 'status' => 'pending', 'currency' => 'USD', 'subtotal' => 40, 'total' => 40, 'payment_state' => 'paid']);
    Order::query()->whereKey([$order->id, $paid->id])->update(['created_at' => now()->subMinutes(40)]);
    $state->update(['order_id' => $order->id, 'abandoned_alerted_at' => now()]);
    $other = StorefrontVisitor::query()->create(['workspace_id' => $this->store->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);
    LiveSalesVisitorState::query()->create(['workspace_id' => $this->store->id, 'visitor_id' => $other->id, 'order_id' => $paid->id, 'checkout_status' => 'completed', 'session_started_at' => now()]);
    DB::table('commerce_live_sales_chats')->insert(['workspace_id' => $this->store->id, 'visitor_id' => $this->visitor->id, 'agent_user_id' => $agentTwo->id, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

    $sweep = app(LiveSalesAlertService::class);
    expect($sweep->sweep()['payment_pending'])->toBe(1)
        ->and($sweep->sweep()['payment_pending'])->toBe(0);
    $note = SystemNotification::query()->sole();
    expect($note->notifiable_id)->toBe($agentTwo->id)
        ->and($note->data['title'])->toBe('Order ORD-8 is waiting for payment');
});

it('keeps live sales behind its own permissions', function (): void {
    $middleware = fn (string $name): array => app('router')->getRoutes()->getByName($name)->gatherMiddleware();

    expect($middleware('user.commerce.visitors.live-page'))->toContain('permission:commerce.customers.view|commerce.live-sales.view')
        ->and($middleware('user.commerce.visitors.live'))->toContain('permission:commerce.customers.view|commerce.live-sales.view')
        ->and($middleware('user.commerce.visitors.sales'))->toContain('permission:commerce.live-sales.view')
        ->and($middleware('user.commerce.visitors.chat'))->toContain('permission:commerce.live-sales.view');
    foreach (['chat.send', 'chat.typing', 'proposals.preview', 'proposals.store', 'help', 'calls.store', 'calls.action'] as $action) {
        expect($middleware('user.commerce.visitors.'.$action))->toContain('permission:commerce.live-sales.manage');
    }
});
