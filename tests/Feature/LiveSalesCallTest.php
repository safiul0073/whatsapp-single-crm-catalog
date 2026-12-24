<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\LiveSalesCall;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveSalesCallService;
use App\Modules\Commerce\Storefront\Services\LiveSalesDashboardService;
use App\Modules\Currencies\Models\Currency;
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
    (require app_path('Modules/Currencies/Database/Migrations/2026_04_01_000001_create_currencies_table.php'))->up();
    Gate::before(fn ($user, $ability) => true);
    $this->agent = User::factory()->create();
    $this->store->update(['owner_id' => $this->agent->id]);
    WorkspaceMember::query()->create(['workspace_id' => $this->store->id, 'user_id' => $this->agent->id, 'role' => 'owner', 'is_active' => true]);
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

it('rings the visitor, relays the WebRTC signals both ways and logs the call', function (): void {
    config(['commerce.live_sales.turn_urls' => 'turn:turn.test:3478', 'commerce.live_sales.turn_secret' => 'shh']);
    $this->actingAs($this->agent);
    $key = ['visitor_key' => $this->visitor->visitor_key];

    $call = $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/calls", ['media' => 'video'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'ringing')
        ->assertJsonPath('data.direction', 'outbound')
        ->json('data');
    $turn = collect($call['ice_servers'])->firstWhere('urls', ['turn:turn.test:3478']);
    expect($turn['credential'])->toBe(base64_encode(hash_hmac('sha1', $turn['username'], 'shh', true)))
        ->and((int) explode(':', $turn['username'])[0])->toBeGreaterThan(time());

    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/calls", ['media' => 'audio'])->assertStatus(409);
    $this->getJson('/api/storefront/v1/live-sales/chat?'.http_build_query($key), $this->headers)->assertJsonPath('data.call.status', 'ringing');

    // Signals only flow once the customer answers, and each side sends only its own kind.
    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/calls/{$call['id']}/signal", ['type' => 'offer', 'payload' => ['type' => 'offer', 'sdp' => 'v=0']])->assertStatus(409);
    $this->postJson("/api/storefront/v1/live-sales/calls/{$call['id']}/accept", $key, $this->headers)->assertOk()->assertJsonPath('data.status', 'accepted')->assertJsonStructure(['data' => ['ice_servers']]);
    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/calls/{$call['id']}/signal", ['type' => 'offer', 'payload' => ['type' => 'offer', 'sdp' => 'v=0']])->assertOk();
    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/calls/{$call['id']}/signal", ['type' => 'answer', 'payload' => ['type' => 'answer', 'sdp' => 'v=0']])->assertUnprocessable();
    $this->postJson("/api/storefront/v1/live-sales/calls/{$call['id']}/signal", [...$key, 'type' => 'answer', 'payload' => ['type' => 'answer', 'sdp' => 'v=0']], $this->headers)->assertOk();
    // Each side fetches what the other sent; the public socket channel never carries it.
    $this->postJson("/api/storefront/v1/live-sales/calls/{$call['id']}/ping", $key, $this->headers)->assertJsonCount(1, 'data.signals')->assertJsonPath('data.signals.0', ['n' => 1, 'type' => 'offer', 'payload' => ['type' => 'offer', 'sdp' => "v=0\r\n"]]);
    $this->postJson("/api/storefront/v1/live-sales/calls/{$call['id']}/ping", [...$key, 'after' => 1], $this->headers)->assertJsonPath('data.signals', []);
    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/calls/{$call['id']}/ping")->assertJsonPath('data.signals.0.type', 'answer');
    Event::assertNotDispatched(LiveSalesChatEvent::class, fn (LiveSalesChatEvent $e): bool => $e->type === 'signal' && array_key_exists('payload', $e->payload));
    $this->postJson("/api/storefront/v1/live-sales/calls/{$call['id']}/signal", [...$key, 'type' => 'offer', 'payload' => ['type' => 'offer', 'sdp' => 'v=0']], $this->headers)->assertUnprocessable();
    Event::assertDispatched(LiveSalesChatEvent::class, fn (LiveSalesChatEvent $e): bool => $e->type === 'signal' && $e->payload['from'] === 'customer' && $e->payload['type'] === 'answer');

    $this->travel(60)->seconds();
    $this->postJson("/api/storefront/v1/live-sales/calls/{$call['id']}/ping", $key, $this->headers)->assertOk();
    $this->travel(30)->seconds();
    $this->postJson("/api/storefront/v1/live-sales/calls/{$call['id']}/end", $key, $this->headers)->assertOk()->assertJsonPath('data.status', 'ended');
    $logged = LiveSalesCall::query()->find($call['id']);
    expect($logged->duration_seconds)->toBeGreaterThanOrEqual(90)->and($logged->agent_user_id)->toBe($this->agent->id);
});

it('lets a customer call sales, which agents answer, and lets a ring go unanswered', function (): void {
    $key = ['visitor_key' => $this->visitor->visitor_key];
    $this->getJson('/api/storefront/v1/live-sales/chat?'.http_build_query($key), $this->headers)->assertJsonPath('data.agents_online', false);

    $this->actingAs($this->agent)->getJson('/dashboard/commerce/visitors/live')->assertOk();
    $this->getJson('/api/storefront/v1/live-sales/chat?'.http_build_query($key), $this->headers)->assertJsonPath('data.agents_online', true);

    $call = $this->postJson('/api/storefront/v1/live-sales/calls', [...$key, 'media' => 'audio'], $this->headers)->assertCreated()->assertJsonPath('data.direction', 'inbound')->json('data');
    $this->getJson('/dashboard/commerce/visitors/live')->assertJsonPath('visitors.0.incoming_call.id', $call['id']);
    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/calls/{$call['id']}/accept")->assertOk()->assertJsonPath('data.status', 'accepted');
    expect(LiveSalesCall::query()->find($call['id'])->agent_user_id)->toBe($this->agent->id);
    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/calls/{$call['id']}/end")->assertJsonPath('data.status', 'ended');

    $ring = $this->postJson('/api/storefront/v1/live-sales/calls', [...$key, 'media' => 'audio'], $this->headers)->assertCreated()->json('data');
    $this->travel(60)->seconds();
    $this->getJson('/api/storefront/v1/live-sales/chat?'.http_build_query($key), $this->headers)->assertJsonPath('data.call', null);
    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/calls/{$ring['id']}/accept")->assertStatus(409);
    $this->postJson("/api/storefront/v1/live-sales/calls/{$ring['id']}/end", $key, $this->headers)->assertJsonPath('data.status', 'missed');
});

it('keeps calls inside their store and their visitor', function (): void {
    $this->actingAs($this->agent);
    $stranger = StorefrontVisitor::query()->create(['workspace_id' => $this->other->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);
    $this->postJson("/dashboard/commerce/visitors/{$stranger->id}/calls", ['media' => 'audio'])->assertNotFound();

    $call = $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/calls", ['media' => 'audio'])->assertCreated()->json('data');
    $neighbour = StorefrontVisitor::query()->create(['workspace_id' => $this->store->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);
    $this->postJson("/api/storefront/v1/live-sales/calls/{$call['id']}/accept", ['visitor_key' => $neighbour->visitor_key], $this->headers)->assertNotFound();
    $this->postJson("/api/storefront/v1/live-sales/calls/{$call['id']}/accept", ['visitor_key' => $this->visitor->visitor_key], [...$this->headers, 'X-Store-Host' => 'two.localhost'])->assertNotFound();
    $this->postJson("/dashboard/commerce/visitors/{$neighbour->id}/calls/{$call['id']}/end")->assertNotFound();
});

it('reports reach, replies, calls, offers and assisted sales in USD per agent', function (): void {
    Currency::query()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'exchange_rate' => 1, 'is_active' => true]);
    Currency::query()->create(['code' => 'BDT', 'name' => 'Taka', 'symbol' => '৳', 'exchange_rate' => 120, 'is_active' => true]);
    $this->actingAs($this->agent);
    $quiet = StorefrontVisitor::query()->create(['workspace_id' => $this->store->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);

    $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/chat", ['body' => 'Hi, need help?'])->assertCreated();
    $this->postJson("/dashboard/commerce/visitors/{$quiet->id}/chat", ['body' => 'Hello!'])->assertCreated();
    $this->postJson('/api/storefront/v1/live-sales/messages', ['visitor_key' => $this->visitor->visitor_key, 'body' => 'Yes please'], $this->headers)->assertCreated();
    $call = $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/calls", ['media' => 'audio'])->json('data');
    $this->postJson("/api/storefront/v1/live-sales/calls/{$call['id']}/accept", ['visitor_key' => $this->visitor->visitor_key], $this->headers)->assertOk();

    $proposal = $this->postJson("/dashboard/commerce/visitors/{$this->visitor->id}/proposals", ['kind' => 'cart', 'items' => [['variant_id' => $this->m->id, 'quantity' => 1]]])->assertCreated()->json('data');
    $this->postJson("/dashboard/commerce/visitors/{$quiet->id}/proposals", ['kind' => 'cart', 'items' => [['variant_id' => $this->m->id, 'quantity' => 1]]])->assertCreated();
    $order = Order::query()->create(['workspace_id' => $this->store->id, 'number' => 'ORD-9', 'status' => 'pending', 'currency' => 'BDT', 'subtotal' => 2400, 'total' => 2400, 'payment_state' => 'paid']);
    LiveSalesProposal::query()->whereKey($proposal['id'])->update(['status' => LiveSalesProposal::ORDERED, 'order_id' => $order->id]);
    $cancelled = Order::query()->create(['workspace_id' => $this->store->id, 'number' => 'ORD-10', 'status' => 'cancelled', 'currency' => 'BDT', 'subtotal' => 1200, 'total' => 1200, 'payment_state' => 'unpaid']);
    LiveSalesProposal::query()->where('visitor_id', $quiet->id)->update(['status' => LiveSalesProposal::ORDERED, 'order_id' => $cancelled->id]);

    $report = app(LiveSalesDashboardService::class)->report($this->store->id, now()->subDay(), now()->addMinute());
    expect($report['totals'])->toMatchArray([
        'contacted' => 2, 'messaged' => 2, 'replied' => 1, 'reply_rate' => 50.0, 'calls' => 1, 'calls_answered' => 1,
        'offers' => 2, 'orders' => 1, 'orders_paid' => 1, 'revenue' => '20.00', 'conversion' => 50.0,
    ])->and($report['agents'])->toHaveCount(1)
        ->and($report['agents'][0]['name'])->toBe($this->agent->name)
        ->and($report['agents'][0]['revenue'])->toBe('20.00')
        ->and($report['unconverted'])->toBe(0);

    expect(app(LiveSalesDashboardService::class)->report($this->other->id, now()->subDay(), now()->addMinute())['totals']['messaged'])->toBe(0);

    $this->get('/dashboard/commerce/visitors/sales?range=today')->assertOk()->assertSee('$20.00')->assertSee($this->agent->name);
});

it('lets a shopper place only so many calls an hour', function (): void {
    $key = ['visitor_key' => $this->visitor->visitor_key];
    $call = fn () => $this->postJson('/api/storefront/v1/live-sales/calls', [...$key, 'media' => 'video'], $this->headers);
    foreach (range(1, LiveSalesCallService::CALLS_PER_HOUR) as $n) {
        $id = $call()->assertCreated()->assertJsonPath('data.media', 'video')->json('data.id');
        $this->postJson("/api/storefront/v1/live-sales/calls/{$id}/end", $key, $this->headers)->assertOk();
    }
    $call()->assertTooManyRequests();
});
