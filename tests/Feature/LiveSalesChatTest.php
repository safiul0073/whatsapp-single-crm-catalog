<?php

use App\Models\User;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveSalesService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Events\Dispatcher;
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
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost', 'X-Client-Ip' => '8.8.8.8', 'X-Client-User-Agent' => 'Mozilla/5.0 (iPhone; Mobile)'];
    $this->key = (string) Str::uuid();
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

function liveSalesAgent(Workspace $store): User
{
    Schema::dropIfExists('users');
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_02_09_055051_create_permission_tables.php'))->up();
    (require app_path('Modules/Settings/Database/Migrations/2026_02_09_120000_create_settings_table.php'))->up();
    (require app_path('Modules/SystemNotifications/Database/Migrations/2026_03_29_000001_create_system_notifications_table.php'))->up();
    Gate::before(fn ($user, $ability) => true);
    $owner = User::factory()->create();
    $store->update(['owner_id' => $owner->id]);
    WorkspaceMember::query()->create(['workspace_id' => $store->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

    return $owner;
}

it('tracks the current page, session start and heartbeat for live sales', function (): void {
    $this->postJson('/api/storefront/v1/track/page-view', ['visitor_key' => $this->key, 'path' => '/en/products/shirt'], $this->headers)->assertNoContent();
    $this->postJson('/api/storefront/v1/track/heartbeat', ['visitor_key' => $this->key, 'path' => '/en/checkout'], $this->headers)->assertNoContent();

    $state = LiveSalesVisitorState::query()->sole();
    expect($state->current_path)->toBe('/en/checkout')
        ->and($state->workspace_id)->toBe($this->store->id)
        ->and($state->checkout_status)->toBe('browsing')
        ->and($state->session_started_at)->not->toBeNull();

    // Unknown visitors and bad keys are ignored or rejected.
    $this->postJson('/api/storefront/v1/track/heartbeat', ['visitor_key' => (string) Str::uuid()], $this->headers)->assertNoContent();
    $this->postJson('/api/storefront/v1/track/heartbeat', ['visitor_key' => 'nope'], $this->headers)->assertUnprocessable();
    expect(LiveSalesVisitorState::query()->count())->toBe(1);
});

it('lets an agent message a visitor first and tracks delivered, seen and replies', function (): void {
    $this->postJson('/api/storefront/v1/track/page-view', ['visitor_key' => $this->key, 'path' => '/en'], $this->headers)->assertNoContent();
    $visitor = StorefrontVisitor::query()->sole();
    $agent = liveSalesAgent($this->store);
    $this->actingAs($agent);

    $this->postJson("/dashboard/commerce/visitors/{$visitor->id}/chat", ['body' => 'Hi! Need help with sizes?'])->assertCreated()->assertJsonPath('message.status', 'sent');
    Event::assertDispatched(LiveSalesChatEvent::class, fn (LiveSalesChatEvent $e): bool => $e->visitorKey === $this->key && $e->type === 'message');

    $this->getJson('/dashboard/commerce/visitors/live')->assertOk()->assertJsonPath('visitors.0.checkout_status', 'browsing')->assertJsonPath('visitors.0.unread', 0);

    // The visitor's poll delivers it; opening the chat marks it seen.
    $this->getJson('/api/storefront/v1/live-sales/chat?visitor_key='.$this->key, $this->headers)->assertOk()->assertJsonPath('data.messages.0.body', 'Hi! Need help with sizes?');
    expect(LiveSalesMessage::query()->sole()->delivered_at)->not->toBeNull()->and(LiveSalesMessage::query()->sole()->seen_at)->toBeNull();
    $this->getJson('/api/storefront/v1/live-sales/chat?seen=1&visitor_key='.$this->key, $this->headers)->assertOk()->assertJsonPath('data.messages.0.status', 'seen');

    $this->postJson('/api/storefront/v1/live-sales/messages', ['visitor_key' => $this->key, 'body' => 'Yes, M or L?'], $this->headers)->assertCreated();
    $this->postJson('/api/storefront/v1/live-sales/typing', ['visitor_key' => $this->key], $this->headers)->assertNoContent();
    $this->getJson('/dashboard/commerce/visitors/live')->assertJsonPath('visitors.0.unread', 1);

    $this->getJson("/dashboard/commerce/visitors/{$visitor->id}/chat")->assertOk()
        ->assertJsonPath('thread.messages.1.body', 'Yes, M or L?')
        ->assertJsonPath('thread.typing', true)
        ->assertJsonPath('cart', null);
    $this->getJson('/dashboard/commerce/visitors/live')->assertJsonPath('visitors.0.unread', 0);
});

it('keeps chats inside their store', function (): void {
    $foreign = StorefrontVisitor::query()->create(['workspace_id' => $this->other->id, 'visitor_key' => $this->key, 'first_seen_at' => now(), 'last_seen_at' => now()]);
    $this->actingAs(liveSalesAgent($this->store));

    $this->postJson("/dashboard/commerce/visitors/{$foreign->id}/chat", ['body' => 'Hi'])->assertNotFound();
    $this->getJson("/dashboard/commerce/visitors/{$foreign->id}/chat")->assertNotFound();
    // The same cookie key on another store's host does not reach that store's visitor.
    $this->postJson('/api/storefront/v1/live-sales/messages', ['visitor_key' => $this->key, 'body' => 'Hi'], $this->headers)->assertNotFound();
});

it('masks card numbers before a chat message is stored', function (): void {
    expect(LiveSalesService::maskSensitive('my card 4111 1111 1111 1234 ok'))->toBe('my card ••••••••••••1234 ok')
        ->and(LiveSalesService::maskSensitive('call 01700000000, order 12345'))->toBe('call 01700000000, order 12345');
});

it('still sends chat messages when the socket server is down', function (): void {
    $this->postJson('/api/storefront/v1/track/page-view', ['visitor_key' => $this->key, 'path' => '/en'], $this->headers)->assertNoContent();
    $visitor = StorefrontVisitor::query()->sole();
    Event::swap(new Dispatcher(app()));
    Event::listen(LiveSalesChatEvent::class, fn () => throw new RuntimeException('Pusher error: cURL error 7'));

    $this->actingAs(liveSalesAgent($this->store))->postJson("/dashboard/commerce/visitors/{$visitor->id}/chat", ['body' => 'hi'])->assertCreated();
    $this->postJson('/api/storefront/v1/live-sales/messages', ['visitor_key' => $this->key, 'body' => 'hello'], $this->headers)->assertCreated();

    expect(LiveSalesMessage::query()->count())->toBe(2);
});

it('counts live chat requests for each shopper, not for the whole store', function (): void {
    $beat = fn (string $key, string $ip) => $this->postJson('/api/storefront/v1/track/heartbeat', ['visitor_key' => $key], [...$this->headers, 'X-Storefront-Client-IP' => $ip]);
    $headers = $beat($this->key, '203.0.113.1')->assertNoContent()->headers;
    expect($headers->get('X-RateLimit-Limit'))->toBe('120')->and($headers->get('X-RateLimit-Remaining'))->toBe('119');

    foreach (range(2, 120) as $n) {
        $beat($this->key, '203.0.113.1')->assertNoContent();
    }
    $beat($this->key, '203.0.113.1')->assertTooManyRequests();
    // Someone else, also on the same mobile network, is not held back.
    $beat((string) Str::uuid(), '203.0.113.1')->assertNoContent();
    $beat((string) Str::uuid(), '203.0.113.2')->assertNoContent();
});

it('limits sign-in and page loads per shopper, once the storefront server is recognised', function (): void {
    $login = fn (string $ip) => $this->postJson('/api/storefront/v1/newsletter', [], [...$this->headers, 'X-Storefront-Client-IP' => $ip]);
    foreach (range(1, 20) as $n) {
        $login('203.0.113.1')->assertUnprocessable();
    }
    $login('203.0.113.1')->assertTooManyRequests();
    $login('203.0.113.2')->assertUnprocessable();
    // A caller without the secret cannot pick a bucket; it is turned away first.
    $this->postJson('/api/storefront/v1/newsletter', [], ['X-Store-Host' => 'one.localhost', 'X-Storefront-Client-IP' => '203.0.113.3'])->assertUnauthorized();
});

it('lets a guest write first, but only a few messages before the store replies', function (): void {
    $this->postJson('/api/storefront/v1/track/page-view', ['visitor_key' => $this->key, 'path' => '/en'], $this->headers)->assertNoContent();
    $write = fn () => $this->postJson('/api/storefront/v1/live-sales/messages', ['visitor_key' => $this->key, 'body' => 'Hello'], $this->headers);
    foreach (range(1, LiveSalesService::GUEST_FIRST_MESSAGES) as $n) {
        $write()->assertCreated();
    }
    $write()->assertUnprocessable();
    expect(LiveSalesMessage::query()->count())->toBe(LiveSalesService::GUEST_FIRST_MESSAGES);

    $this->actingAs(liveSalesAgent($this->store))->postJson('/dashboard/commerce/visitors/'.StorefrontVisitor::query()->sole()->id.'/chat', ['body' => 'Hi!'])->assertCreated();
    $write()->assertCreated();
});
