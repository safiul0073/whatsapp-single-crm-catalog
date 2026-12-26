<?php

use App\Models\User;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Commerce\Storefront\Models\LiveSalesCall;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveSalesCallService;
use App\Modules\Commerce\Storefront\Services\LiveSalesService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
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
    $this->product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirt', 'slug' => 'shirt', 'sku' => 'shirt', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20]);
    $this->m = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $this->product->id, 'sku' => 'shirt-m', 'meta_retailer_id' => 'shirt-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 5, 'status' => 'active']);
    $this->l = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $this->product->id, 'sku' => 'shirt-l', 'meta_retailer_id' => 'shirt-l', 'size' => 'L', 'price' => 20, 'stock_quantity' => 5, 'status' => 'active']);
    $this->visitor = StorefrontVisitor::query()->create(['workspace_id' => $this->store->id, 'visitor_key' => (string) Str::uuid(), 'city' => 'Dhaka', 'first_seen_at' => now(), 'last_seen_at' => now()]);
    $this->stranger = StorefrontVisitor::query()->create(['workspace_id' => $this->other->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);

    Schema::dropIfExists('users');
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_02_09_055051_create_permission_tables.php'))->up();
    (require app_path('Modules/Settings/Database/Migrations/2026_02_09_120000_create_settings_table.php'))->up();
    (require app_path('Modules/SystemNotifications/Database/Migrations/2026_03_29_000001_create_system_notifications_table.php'))->up();
    (require app_path('Modules/Currencies/Database/Migrations/2026_04_01_000001_create_currencies_table.php'))->up();
    (require app_path('Modules/Crm/Database/Migrations/2026_07_14_000001_create_crm_tables.php'))->up();
    $this->owner = User::factory()->create();
    $this->store->update(['owner_id' => $this->owner->id]);
    WorkspaceMember::query()->create(['workspace_id' => $this->store->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'is_active' => true]);
    $this->base = "/api/v1/mobile/workspaces/{$this->store->id}/live-sales";
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

it('needs a signed-in member of the store', function (): void {
    $this->getJson("{$this->base}/visitors")->assertUnauthorized();

    Sanctum::actingAs($this->owner);
    $this->getJson("/api/v1/mobile/workspaces/{$this->other->id}/live-sales/visitors")->assertNotFound();
});

it('keeps visitors and calls inside the store', function (): void {
    Sanctum::actingAs($this->owner);
    $theirCall = app(LiveSalesCallService::class)->request($this->stranger, 'audio');

    $this->getJson("{$this->base}/visitors/{$this->stranger->id}")->assertNotFound();
    $this->getJson("{$this->base}/visitors/{$this->stranger->id}/chat")->assertNotFound();
    $this->postJson("{$this->base}/visitors/{$this->stranger->id}/chat", ['body' => 'Hi'])->assertNotFound();
    $this->postJson("{$this->base}/visitors/{$this->stranger->id}/calls", ['media' => 'audio'])->assertNotFound();
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/calls/{$theirCall->id}/accept")->assertNotFound();
    $this->postJson("{$this->base}/visitors/{$this->stranger->id}/proposals", ['kind' => 'cart', 'items' => [['variant_id' => $this->l->id, 'quantity' => 1]]])->assertNotFound();
    expect(collect($this->getJson("{$this->base}/visitors")->assertOk()->json('data'))->pluck('id')->all())->toBe([$this->visitor->id]);
});

it('lets staff with view rights read live sales but not act on it', function (): void {
    $viewer = StorefrontDatabase::salesAgent($this->store);
    Sanctum::actingAs($viewer);

    $this->getJson("{$this->base}/visitors")->assertOk();
    $this->getJson("{$this->base}/visitors/{$this->visitor->id}/chat")->assertOk();
    $this->getJson("{$this->base}/conversations")->assertOk();
    $this->getJson("{$this->base}/presence")->assertOk();
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/chat", ['body' => 'Hi'])->assertForbidden();
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/chat/typing")->assertForbidden();
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/proposals/preview", ['kind' => 'cart', 'items' => [['variant_id' => $this->l->id, 'quantity' => 1]]])->assertForbidden();
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/calls", ['media' => 'audio'])->assertForbidden();
    $this->postJson("{$this->base}/presence")->assertForbidden();
    $this->deleteJson("{$this->base}/presence")->assertForbidden();

    WorkspaceRolePermission::query()->where('permission_name', 'commerce.live-sales.view')->update(['permission_name' => 'workspace.view']);
    $this->getJson("{$this->base}/visitors")->assertForbidden();
    $this->getJson("{$this->base}/conversations")->assertForbidden();
});

it('lists who is online with what they view and carry, filtered by cart and returning', function (): void {
    Sanctum::actingAs($this->owner);
    $this->product->colors()->createMany([['workspace_id' => $this->store->id, 'name' => 'Red', 'position' => 1], ['workspace_id' => $this->store->id, 'name' => 'Blue', 'position' => 2]]);
    $cart = Cart::query()->create(['workspace_id' => $this->store->id, 'token_hash' => hash('sha256', 'cart-one'), 'currency' => 'USD', 'expires_at' => now()->addDay()]);
    CartItem::query()->create(['workspace_id' => $this->store->id, 'cart_id' => $cart->id, 'product_id' => $this->product->id, 'variant_id' => $this->m->id, 'quantity' => 2, 'price_snapshot' => '19.99']);
    CartItem::query()->create(['workspace_id' => $this->store->id, 'cart_id' => $cart->id, 'product_id' => $this->product->id, 'variant_id' => $this->l->id, 'quantity' => 1, 'price_snapshot' => '20.00']);
    LiveSalesVisitorState::query()->create(['workspace_id' => $this->store->id, 'visitor_id' => $this->visitor->id, 'cart_id' => $cart->id, 'current_path' => '/products/shirt', 'checkout_status' => 'cart', 'session_started_at' => now()->subMinutes(3)]);
    $returning = StorefrontVisitor::query()->create(['workspace_id' => $this->store->id, 'visitor_key' => (string) Str::uuid(), 'city' => 'Chattogram', 'first_seen_at' => now()->subDays(3), 'last_seen_at' => now()->subMinute()]);
    LiveSalesVisitorState::query()->create(['workspace_id' => $this->store->id, 'visitor_id' => $returning->id, 'current_path' => '/', 'checkout_status' => 'browsing', 'session_started_at' => now()->subMinutes(2)]);
    StorefrontVisitor::query()->create(['workspace_id' => $this->store->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now()->subHours(2), 'last_seen_at' => now()->subHour()]);

    $all = $this->getJson("{$this->base}/visitors")->assertOk()
        ->assertJsonPath('online_count', 2)
        ->assertJsonPath('counts', ['all' => 2, 'in_cart' => 1, 'returning' => 1])
        ->assertJsonPath('agents_online', false);
    $shopper = collect($all->json('data'))->firstWhere('id', $this->visitor->id);
    expect($shopper['name'])->toBe('Guest #'.$this->visitor->id)
        ->and($shopper['key'])->toBe('v'.$this->visitor->id)
        ->and($shopper['city'])->toBe('Dhaka')
        ->and($shopper['returning'])->toBeFalse()
        ->and($shopper['viewing'])->toMatchArray(['id' => $this->product->id, 'name' => 'Shirt', 'price' => '20.00', 'colors' => 2])
        ->and($shopper['cart'])->toBe(['items' => 3, 'total' => '59.98', 'currency' => 'USD']);

    expect(collect($this->getJson("{$this->base}/visitors?filter=in_cart")->assertOk()->json('data'))->pluck('id')->all())->toBe([$this->visitor->id])
        ->and(collect($this->getJson("{$this->base}/visitors?filter=returning")->assertOk()->json('data'))->pluck('id')->all())->toBe([$returning->id]);
    $this->getJson("{$this->base}/visitors?filter=nope")->assertUnprocessable();

    $this->getJson("{$this->base}/visitors/{$returning->id}")->assertOk()
        ->assertJsonPath('data.id', $returning->id)
        ->assertJsonPath('data.returning', true)
        ->assertJsonPath('data.cart.items', 0)
        ->assertJsonPath('data.views', []);
});

it('chats with a visitor and counts what they wrote as unread until opened', function (): void {
    Sanctum::actingAs($this->owner);

    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/chat", ['body' => 'Hello, can I help?'])->assertCreated()
        ->assertJsonPath('data.body', 'Hello, can I help?')
        ->assertJsonPath('data.sender', 'agent');
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/chat", [])->assertUnprocessable();
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/chat/typing")->assertOk()->assertJsonPath('data.ok', true);
    app(LiveSalesService::class)->customerSend($this->visitor, 'Do you have size L?');

    $this->getJson("{$this->base}/conversations")->assertOk()
        ->assertJsonPath('data.0.id', $this->visitor->id)
        ->assertJsonPath('data.0.unread', 1)
        ->assertJsonPath('counts.unread', 1);
    expect(collect($this->getJson("{$this->base}/visitors")->json('data'))->firstWhere('id', $this->visitor->id)['unread'])->toBe(1);

    $thread = $this->getJson("{$this->base}/visitors/{$this->visitor->id}/chat")->assertOk()
        ->assertJsonPath('data.visitor_id', $this->visitor->id)
        ->assertJsonPath('data.call', null)
        ->json('data.thread');
    expect(collect($thread['messages'] ?? $thread)->pluck('body')->all())->toBe(['Hello, can I help?', 'Do you have size L?'])
        ->and(LiveSalesMessage::query()->where('sender', 'customer')->whereNull('seen_at')->count())->toBe(0);
    $this->getJson("{$this->base}/conversations?filter=unread")->assertOk()->assertJsonPath('data', [])->assertJsonPath('counts.unread', 0);
});

it('prices and sends offers with a percentage or a fixed discount', function (): void {
    Sanctum::actingAs($this->owner);
    $items = [['variant_id' => $this->l->id, 'quantity' => 2]];

    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/proposals/preview", ['kind' => 'cart', 'items' => $items, 'discount_type' => 'percentage', 'discount_value' => 15])->assertOk()
        ->assertJsonPath('data.subtotal', '40.00')
        ->assertJsonPath('data.discount', '6.00')
        ->assertJsonPath('data.total', '34.00');
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/proposals/preview", ['kind' => 'cart', 'items' => $items, 'discount_type' => 'fixed', 'discount_value' => 5])->assertOk()
        ->assertJsonPath('data.discount', '5.00')
        ->assertJsonPath('data.total', '35.00');
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/proposals/preview", ['kind' => 'cart', 'items' => $items, 'discount_type' => 'percentage', 'discount_value' => 95])->assertUnprocessable();
    expect(LiveSalesProposal::query()->count())->toBe(0);

    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/proposals", ['kind' => 'cart', 'items' => $items, 'discount_type' => 'percentage', 'discount_value' => 10, 'note' => 'Just for you'])->assertCreated()
        ->assertJsonPath('data.total', '36.00')
        ->assertJsonPath('data.status', 'pending');
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/proposals", ['kind' => 'order', 'items' => $items, 'discount_type' => 'fixed', 'discount_value' => 5])->assertCreated()
        ->assertJsonPath('data.total', '35.00');

    expect(LiveSalesProposal::query()->where('workspace_id', $this->store->id)->count())->toBe(2)
        ->and(LiveSalesMessage::query()->where('kind', 'proposal')->count())->toBe(2);
    $this->getJson("{$this->base}/visitors/{$this->visitor->id}/chat")->assertOk()->assertJsonCount(2, 'data.proposals');
});

it('places and answers voice and video calls', function (): void {
    Sanctum::actingAs($this->owner);

    $call = $this->postJson("{$this->base}/visitors/{$this->visitor->id}/calls", ['media' => 'video'])->assertCreated()
        ->assertJsonPath('data.status', 'ringing')
        ->assertJsonPath('data.direction', 'outbound')
        ->assertJsonPath('data.media', 'video')
        ->json('data');
    expect($call['ice_servers'])->not->toBeEmpty();
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/calls", ['media' => 'audio'])->assertStatus(409);
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/calls/{$call['id']}/signal", ['type' => 'offer', 'payload' => ['sdp' => 'v=0']])->assertStatus(409);
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/calls/{$call['id']}/end")->assertOk()->assertJsonPath('data.status', 'missed');
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/calls/{$call['id']}/hold")->assertClientError();

    $incoming = app(LiveSalesCallService::class)->request($this->visitor, 'audio');
    expect(collect($this->getJson("{$this->base}/visitors")->json('data'))->firstWhere('id', $this->visitor->id)['incoming_call']['id'])->toBe($incoming->id);
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/calls/{$incoming->id}/accept")->assertOk()
        ->assertJsonPath('data.status', 'accepted')
        ->assertJsonStructure(['data' => ['ice_servers', 'after']]);
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/calls/{$incoming->id}/signal", ['type' => 'offer', 'payload' => ['sdp' => 'v=0']])->assertOk()->assertJsonPath('data.ok', true);
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/calls/{$incoming->id}/signal", ['type' => 'answer', 'payload' => ['sdp' => 'v=0']])->assertUnprocessable();
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/calls/{$incoming->id}/ping?after=0")->assertOk()->assertJsonPath('data.signals', []);
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/calls/{$incoming->id}/end")->assertOk()->assertJsonPath('data.status', 'ended');
    expect(LiveSalesCall::query()->find($incoming->id)->agent_user_id)->toBe($this->owner->id);
});

it('turns the owner online and offline, and shows who is calling', function (): void {
    Sanctum::actingAs($this->owner);
    $this->getJson("{$this->base}/presence")->assertOk()->assertJsonPath('data.online', false);
    $incoming = app(LiveSalesCallService::class)->request($this->visitor, 'video');

    $this->postJson("{$this->base}/presence")->assertOk()
        ->assertJsonPath('data.online', true)
        ->assertJsonPath('data.online_seconds', LiveSalesCallService::AGENT_ONLINE_SECONDS)
        ->assertJsonPath('data.ringing.0.id', $incoming->id)
        ->assertJsonPath('data.ringing.0.visitor_id', $this->visitor->id)
        ->assertJsonStructure(['data' => ['heartbeat_seconds', 'ring_channel', 'reverb']]);
    expect(app(LiveSalesCallService::class)->agentsOnline($this->store->id))->toBeTrue()
        ->and(app(LiveSalesCallService::class)->agentsOnline($this->other->id))->toBeFalse();
    $this->getJson("{$this->base}/visitors")->assertJsonPath('agents_online', true);

    $this->deleteJson("{$this->base}/presence")->assertOk()->assertJsonPath('data.online', false);
    expect(app(LiveSalesCallService::class)->agentsOnline($this->store->id))->toBeFalse();
    $this->getJson("{$this->base}/visitors")->assertJsonPath('agents_online', false);
});

it('opens a shopper photo or voice note with the owner app token, and only in that store', function (): void {
    Storage::fake('local');
    Sanctum::actingAs($this->owner);
    $this->postJson("{$this->base}/visitors/{$this->visitor->id}/chat", ['body' => 'Send me a picture'])->assertCreated();
    $samples = 800;
    $wav = 'RIFF'.pack('V', 36 + $samples).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8).'data'.pack('V', $samples).str_repeat("\x80", $samples);
    $voice = app(LiveSalesService::class)->customerSend($this->visitor, '', UploadedFile::fake()->createWithContent('note.wav', $wav), true, 4);
    expect($voice->kind)->toBe('audio');

    $file = "{$this->base}/visitors/{$this->visitor->id}/chat/files/{$voice->id}";
    $message = collect($this->getJson("{$this->base}/visitors/{$this->visitor->id}/chat")->assertOk()->json('data.thread.messages'))->firstWhere('id', $voice->id);
    expect($message['file_url'])->toBe(url($file))
        ->and($message['meta']['seconds'])->toBe(4);
    $this->get($file)->assertOk()->assertHeader('Content-Type', 'audio/wav');

    $this->get("/api/v1/mobile/workspaces/{$this->store->id}/live-sales/visitors/{$this->stranger->id}/chat/files/{$voice->id}")->assertNotFound();
    $this->get("/api/v1/mobile/workspaces/{$this->other->id}/live-sales/visitors/{$this->visitor->id}/chat/files/{$voice->id}")->assertNotFound();
});
