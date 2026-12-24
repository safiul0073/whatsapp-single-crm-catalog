<?php

use App\Models\User;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Events\LiveSalesRingEvent;
use App\Modules\Commerce\Storefront\Models\LiveSalesAssist;
use App\Modules\Commerce\Storefront\Models\LiveSalesCall;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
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
    Event::fake([LiveSalesChatEvent::class, LiveSalesRingEvent::class]);
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active']);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    foreach ([$this->store, $this->other] as $w) {
        StoreDomain::query()->create(['workspace_id' => $w->id, 'host' => $w->slug.'.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    }
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];
    $this->product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirt', 'slug' => 'shirt', 'sku' => 'shirt', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20]);
    $this->m = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $this->product->id, 'sku' => 'shirt-m', 'meta_retailer_id' => 'shirt-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 9, 'status' => 'active']);
    $this->black = ProductColor::query()->create(['workspace_id' => $this->store->id, 'product_id' => $this->product->id, 'name' => 'Black', 'slug' => 'black']);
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
    $this->actingAs($this->agent);
    $this->owner = "/dashboard/commerce/visitors/{$this->visitor->id}";
    $this->shop = '/api/storefront/v1/live-sales';
    $this->key = ['visitor_key' => $this->visitor->visitor_key];
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

/** What the shopper's browser reports: the page, the pick, and the cart from its token. */
function share(object $test, array $body, ?string $cart = null): void
{
    $test->postJson($test->shop.'/assist/activity', [...$test->key, ...$body], [...$test->headers, ...($cart ? ['X-Cart-Token' => $cart] : [])])->assertNoContent();
}

it('shows the team nothing until the shopper presses Start Order', function (): void {
    $pick = ['path' => '/en/products/shirt', 'selection' => ['product_id' => $this->product->id, 'mode' => 'wholesale', 'lines' => [['color_id' => $this->black->id, 'quantity' => 3]]]];
    $this->postJson($this->shop.'/assist/accept', $this->key, $this->headers)->assertStatus(409);

    $this->postJson($this->owner.'/assist/invite')->assertOk()->assertJsonPath('data.status', 'invited');
    $this->getJson($this->shop.'/chat?'.http_build_query($this->key), $this->headers)->assertJsonPath('data.assist.status', 'invited');
    share($this, $pick);
    $this->getJson($this->owner.'/chat')->assertJsonPath('assist.selection', null)->assertJsonPath('assist.events', []);

    $this->postJson($this->shop.'/assist/accept', $this->key, $this->headers)->assertOk()->assertJsonPath('data.status', 'active');
    $this->postJson($this->owner.'/assist/invite')->assertStatus(409);
    share($this, $pick);
    $this->getJson($this->owner.'/chat')
        ->assertJsonPath('assist.selection.product', 'Shirt')
        ->assertJsonPath('assist.selection.lines.0', ['color' => 'Black', 'size' => null, 'quantity' => 3]);

    // Stopping hides the pick at once, and later picks are not kept.
    $this->postJson($this->shop.'/assist/stop', $this->key, $this->headers)->assertOk()->assertJsonPath('data.status', 'ended');
    share($this, $pick);
    $this->getJson($this->owner.'/chat')->assertJsonPath('assist.status', 'ended')->assertJsonPath('assist.ended_by', 'customer')->assertJsonPath('assist.selection', null);
    expect(LiveSalesAssist::query()->sole()->selection)->toBeNull();
});

it('lists the product, cart and checkout steps as the shopper takes them', function (): void {
    $this->postJson($this->owner.'/assist/invite')->assertOk();
    $this->postJson($this->shop.'/assist/accept', $this->key, $this->headers)->assertOk();
    $cart = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $headers = [...$this->headers, 'X-Cart-Token' => $cart];

    share($this, ['path' => '/en/products/shirt'], $cart);
    $item = $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $this->m->id, 'quantity' => 1], $headers)->assertSuccessful()->json('data.items.0.id');
    share($this, ['path' => '/en/products/shirt'], $cart);
    $this->patchJson("/api/storefront/v1/cart/items/{$item}", ['quantity' => 3], $headers)->assertSuccessful();
    share($this, ['path' => '/en/checkout'], $cart);
    $this->deleteJson("/api/storefront/v1/cart/items/{$item}", [], $headers)->assertSuccessful();
    share($this, ['path' => '/en/cart'], $cart);

    $texts = array_column($this->getJson($this->owner.'/chat')->json('assist.events'), 'text');
    expect(array_reverse($texts))->toBe(['Opened Shirt', 'Added Shirt · M × 1', 'Changed Shirt · M from 1 to 3', 'Started checkout', 'Removed Shirt · M']);
});

it('accepts no other details from the shopper and keeps sessions inside the store', function (): void {
    $this->postJson($this->owner.'/assist/invite')->assertOk();
    $this->postJson($this->shop.'/assist/accept', $this->key, [...$this->headers, 'X-Store-Host' => 'two.localhost'])->assertNotFound();
    $this->postJson($this->shop.'/assist/accept', $this->key, $this->headers)->assertOk();
    $this->postJson($this->shop.'/assist/activity', [...$this->key, 'selection' => ['product_id' => $this->product->id, 'mode' => 'retail', 'card_number' => '4242']], $this->headers)->assertUnprocessable();

    $foreign = Product::query()->create(['workspace_id' => $this->other->id, 'name' => 'Secret', 'slug' => 'secret', 'sku' => 'secret', 'status' => 'active', 'visibility' => 'published']);
    share($this, ['path' => '/en/products/secret', 'selection' => ['product_id' => $foreign->id, 'mode' => 'retail']]);
    $this->getJson($this->owner.'/chat')->assertJsonPath('assist.selection', null)->assertJsonPath('assist.events', []);

    $stranger = StorefrontVisitor::query()->create(['workspace_id' => $this->other->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);
    $this->postJson("/dashboard/commerce/visitors/{$stranger->id}/assist/invite")->assertNotFound();
});

it('lets an unanswered invitation and an idle session end by themselves', function (): void {
    $this->postJson($this->owner.'/assist/invite')->assertOk();
    $this->travel(LiveSalesAssist::INVITE_MINUTES + 1)->minutes();
    $this->postJson($this->shop.'/assist/accept', $this->key, $this->headers)->assertStatus(409);

    $this->postJson($this->owner.'/assist/invite')->assertOk();
    $this->postJson($this->shop.'/assist/accept', $this->key, $this->headers)->assertOk();
    $this->travel(LiveSalesAssist::IDLE_MINUTES + 1)->minutes();
    share($this, ['path' => '/en/products/shirt']);
    $this->getJson($this->owner.'/chat')->assertJsonPath('assist.status', 'ended')->assertJsonPath('assist.events', []);
});

it('rings on every owner page and keeps the team reachable while one is open', function (): void {
    $this->getJson($this->shop.'/chat?'.http_build_query($this->key), $this->headers)->assertJsonPath('data.agents_online', false);
    $channel = $this->getJson('/dashboard/commerce/live-chat/ringing')->assertOk()->assertJsonPath('data', [])->json('channel');
    expect($channel)->not->toBe(LiveSalesRingEvent::channelName($this->other->id));
    $this->getJson($this->shop.'/chat?'.http_build_query($this->key), $this->headers)->assertJsonPath('data.agents_online', true);

    $call = $this->postJson($this->shop.'/calls', [...$this->key, 'media' => 'audio'], $this->headers)->assertCreated()->json('data');
    Event::assertDispatched(LiveSalesRingEvent::class, fn (LiveSalesRingEvent $e): bool => $e->workspaceId === $this->store->id && $e->broadcastWith() === []);
    $this->getJson('/dashboard/commerce/live-chat/ringing')->assertJsonPath('data.0.id', $call['id'])->assertJsonPath('data.0.visitor_id', $this->visitor->id)->assertJsonPath('data.0.name', "Guest #{$this->visitor->id}");
    $this->postJson($this->owner."/calls/{$call['id']}/decline")->assertOk();
    $this->getJson('/dashboard/commerce/live-chat/ringing')->assertJsonPath('data', []);
});

it('lets either side come back into a call, and ends one both sides left', function (): void {
    $id = $this->postJson($this->owner.'/calls', ['media' => 'video'])->assertCreated()->json('data.id');
    $this->postJson($this->owner."/calls/{$id}/rejoin")->assertStatus(409);
    $this->postJson($this->shop."/calls/{$id}/accept", $this->key, $this->headers)->assertOk();

    $this->postJson($this->shop."/calls/{$id}/rejoin", $this->key, $this->headers)->assertOk()->assertJsonStructure(['data' => ['ice_servers', 'answered_at']]);
    Event::assertDispatched(LiveSalesChatEvent::class, fn (LiveSalesChatEvent $e): bool => $e->type === 'signal' && $e->payload['type'] === 'restart' && $e->payload['from'] === 'customer');
    $this->postJson($this->owner."/calls/{$id}/rejoin")->assertOk()->assertJsonStructure(['data' => ['ice_servers']]);

    // Another agent cannot step into the conversation.
    LiveSalesCall::query()->whereKey($id)->update(['agent_user_id' => $this->agent->id + 1]);
    $this->postJson($this->owner."/calls/{$id}/rejoin")->assertForbidden();
    LiveSalesCall::query()->whereKey($id)->update(['agent_user_id' => $this->agent->id]);

    $this->travel(60)->seconds();
    $this->postJson($this->owner."/calls/{$id}/ping")->assertJsonPath('data.status', 'accepted');
    $this->travel(60)->seconds();
    $this->postJson($this->shop."/calls/{$id}/ping", $this->key, $this->headers)->assertJsonPath('data.status', 'accepted');
    $this->travel(LiveSalesCall::SILENT_SECONDS + 5)->seconds();
    $this->postJson($this->owner."/calls/{$id}/ping")->assertJsonPath('data.status', 'ended');

    // The next call is not blocked, and the old one lasted until it was last heard from.
    $this->postJson($this->owner.'/calls', ['media' => 'audio'])->assertCreated();
    expect(LiveSalesCall::query()->find($id))->status->toBe('ended')->duration_seconds->toBeGreaterThanOrEqual(119)->duration_seconds->toBeLessThan(150);
});
