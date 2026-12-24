<?php

use App\Models\User;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Events\LiveSalesRingEvent;
use App\Modules\Commerce\Storefront\Jobs\SendLiveSalesAlert;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveSalesAlertService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\NotificationTemplates\Notifications\BrowserAlert;
use App\Modules\NotificationTemplates\Services\OwnerAlertService;
use App\Modules\SystemNotifications\Models\SystemNotification;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use App\Modules\Workspaces\Services\WorkspacePermissionResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Queue::fake();
    Notification::fake();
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
    config(['webpush.database_connection' => 'sqlite', 'webpush.vapid.public_key' => 'public', 'webpush.vapid.private_key' => 'private']);
    (require database_path('migrations/2026_03_30_062644_create_push_subscriptions_table.php'))->up();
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

/** Runs the alerts queued so far, as the worker would, and returns the kinds that were queued. */
function runAlerts(object $test): array
{
    $jobs = Queue::pushed(SendLiveSalesAlert::class);
    Queue::fake();
    $jobs->each(fn (SendLiveSalesAlert $job) => $job->handle(app(LiveSalesAlertService::class)));

    return $jobs->pluck('type')->all();
}

function pageView(object $test, string $path = '/', array $headers = [], ?string $key = null): void
{
    $test->postJson('/api/storefront/v1/track/page-view', ['visitor_key' => $key ?? $test->visitor->visitor_key, 'path' => $path], [...$test->headers, ...$headers])->assertNoContent();
}

function alertTitles(): array
{
    return SystemNotification::query()->orderBy('created_at')->get()->map(fn ($n): string => $n->data['title'])->all();
}

it('alerts once about unread messages and not about ones an agent has read', function (): void {
    $write = fn (string $body) => $this->postJson("{$this->shop}/messages", [...$this->key, 'body' => $body], $this->headers)->assertCreated();
    $write('Do you have size L?');
    $write('My OTP is 482913');
    expect(runAlerts($this))->toBe(['message', 'message']);

    $alert = SystemNotification::query()->sole();
    expect($alert->notifiable_id)->toBe($this->agent->id)
        ->and($alert->data['alert'])->toBe('message')
        ->and($alert->data['title'])->toBe('New message from Guest #'.$this->visitor->id)
        ->and($alert->data['body'])->toBe('Do you have size L?')
        ->and($alert->data['url'])->toContain('live-chat?visitor='.$this->visitor->id);

    $write('Hello?');
    $this->getJson("{$this->owner}/chat")->assertOk();
    runAlerts($this);
    expect(SystemNotification::query()->count())->toBe(1);
});

it('alerts about a call only while it rings', function (): void {
    $this->postJson("{$this->shop}/calls", [...$this->key, 'media' => 'video'], $this->headers)->assertSuccessful();
    $job = Queue::pushed(SendLiveSalesAlert::class)->sole();
    runAlerts($this);
    expect(alertTitles())->toBe(['Guest #'.$this->visitor->id.' is video calling'])
        ->and(SystemNotification::query()->sole()->data['url'])->toContain('answer='.$job->subjectId);

    $this->travel(2)->minutes();
    $job->handle(app(LiveSalesAlertService::class));
    expect(SystemNotification::query()->count())->toBe(1);
});

it('tells a returning customer from a VIP, once a visit', function (): void {
    $contact = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Maya', 'phone' => '+14155550100']);
    $customer = Customer::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $contact->id, 'source' => 'website']);
    $this->visitor->update(['customer_id' => $customer->id]);

    pageView($this);
    pageView($this, '/products/shirt');
    expect(runAlerts($this))->toBe(['customer_back'])->and(alertTitles())->toBe(['Maya is back in your store']);

    $contacts = app(ContactService::class);
    $contacts->attachTags($contact, $contacts->tagIdsForNames($this->store->id, ['VIP Customer']));
    $this->travel(2)->hours();
    pageView($this);
    runAlerts($this);
    expect(alertTitles())->toBe(['Maya is back in your store', 'Maya (VIP) is online'])
        ->and(SystemNotification::query()->get()->last(fn ($n) => $n->data['alert'] === 'vip_online')->data['sound'])->toBeTrue();
});

it('keeps new visitor alerts off until they are turned on', function (): void {
    pageView($this, '/', [], (string) Str::uuid());
    expect(runAlerts($this))->toBe(['visitor_new'])->and(SystemNotification::query()->count())->toBe(0);

    $this->put('/dashboard/system-notifications/settings', ['alerts' => ['visitor_new' => ['on' => 1]]])->assertRedirect();
    pageView($this, '/', [], (string) Str::uuid());
    runAlerts($this);
    $alert = SystemNotification::query()->sole();
    expect($alert->data['title'])->toBe('New visitor in your store')->and($alert->data['sound'])->toBeFalse();
    Notification::assertNothingSent();
});

it('alerts about a new cart and about a customer stuck at checkout', function (): void {
    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $this->m->id, 'quantity' => 2], [...$this->headers, 'X-Cart-Token' => $token])->assertOk();
    $cart = ['X-Cart-Token' => $token];
    pageView($this, '/cart', $cart);
    pageView($this, '/checkout', $cart);
    expect(runAlerts($this))->toContain('cart')
        ->and(alertTitles())->toBe(['Guest #'.$this->visitor->id.' started a cart']);

    $alerts = app(LiveSalesAlertService::class);
    expect($alerts->stuckCheckouts())->toBe(0);
    $this->travel(6)->minutes();
    // Gone: the abandoned cart alert covers customers who left.
    expect($alerts->stuckCheckouts())->toBe(0);
    $this->postJson('/api/storefront/v1/track/heartbeat', [...$this->key, 'path' => '/checkout'], [...$this->headers, ...$cart])->assertNoContent();
    expect($alerts->stuckCheckouts())->toBe(1)->and($alerts->stuckCheckouts())->toBe(0)
        ->and(alertTitles()[1])->toBe('Guest #'.$this->visitor->id.' is stuck at checkout')
        ->and(LiveSalesVisitorState::query()->sole()->checkout_status)->toBe('checkout');
});

it('sends push only to people who want it for that alert', function (): void {
    $endpoint = 'https://fcm.googleapis.com/fcm/send/abc';
    $this->postJson('/dashboard/system-notifications/push', ['endpoint' => 'https://internal.example.com/x', 'keys' => ['p256dh' => 'a', 'auth' => 'b']])->assertUnprocessable();
    $this->postJson('/dashboard/system-notifications/push', ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'a', 'auth' => 'b']])->assertNoContent();
    $alerts = app(OwnerAlertService::class);
    $data = ['title' => 'Order placed', 'body' => 'USD 20', 'url' => 'https://store.test'];

    $alerts->send($this->agent, 'order', $data, [], $this->store->id);
    Notification::assertSentToTimes($this->agent, BrowserAlert::class, 1);

    $this->put('/dashboard/system-notifications/settings', ['alerts' => ['order' => ['on' => 1, 'sound' => 1]]])->assertRedirect();
    expect($alerts->send($this->agent, 'order', $data, [], $this->store->id))->toBeTrue()
        ->and($alerts->send($this->agent, 'payment', $data, [], $this->store->id))->toBeFalse();
    Notification::assertSentToTimes($this->agent, BrowserAlert::class, 1);

    $this->deleteJson('/dashboard/system-notifications/push', ['endpoint' => $endpoint])->assertNoContent();
    expect($this->agent->pushSubscriptions()->count())->toBe(0);
});

it('gives open pages only this person\'s fresh alerts', function (): void {
    $alerts = app(OwnerAlertService::class);
    $alerts->send($this->agent, 'order', ['title' => 'Mine', 'body' => '', 'url' => 'https://store.test']);
    $alerts->send(User::factory()->create(), 'order', ['title' => 'Theirs', 'body' => '', 'url' => 'https://store.test']);

    $this->getJson('/dashboard/system-notifications/alerts?after='.now()->subMinute()->getTimestamp())->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Mine')->assertJsonPath('data.0.sound', true);
    $this->getJson('/dashboard/system-notifications/alerts?after='.now()->addMinute()->getTimestamp())->assertOk()->assertJsonCount(0, 'data');
    $this->get('/dashboard/system-notifications/settings')->assertOk()->assertSee('Stuck at checkout');
});

it('alerts the agent of a chat only while they are in the team and may see it', function (): void {
    $helper = StorefrontDatabase::salesAgent($this->store);
    LiveSalesChat::query()->create(['workspace_id' => $this->store->id, 'visitor_id' => $this->visitor->id, 'agent_user_id' => $helper->id]);
    $told = function (): array {
        $recipients = new ReflectionMethod(LiveSalesAlertService::class, 'recipients');
        app()->forgetInstance(WorkspacePermissionResolver::class);

        return array_map(fn (bool $both): array => $recipients->invoke(app(LiveSalesAlertService::class), $this->visitor, $both)->pluck('id')->all(), [false, true]);
    };
    expect($told())->toBe([[$helper->id], [$helper->id, $this->agent->id]]);

    WorkspaceRolePermission::query()->update(['permission_name' => 'commerce.products.view']);
    expect($told())->toBe([[$this->agent->id], [$this->agent->id]]);

    WorkspaceRolePermission::query()->update(['permission_name' => 'commerce.live-sales.view']);
    $this->store->members()->detach($helper->id);
    expect($told())->toBe([[$this->agent->id], [$this->agent->id]]);
});
