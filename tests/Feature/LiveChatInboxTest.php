<?php

use App\Models\User;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontPageView;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveSalesService;
use App\Modules\Commerce\Storefront\Services\VisitorTrackingService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Crm\Models\CrmActivity;
use App\Modules\Crm\Models\CrmTask;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Services\WorkspacePermissionResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
    Schema::dropIfExists('users');
    foreach ([
        database_path('migrations/0001_01_01_000000_create_users_table.php'),
        database_path('migrations/2026_02_09_055051_create_permission_tables.php'),
        app_path('Modules/Settings/Database/Migrations/2026_02_09_120000_create_settings_table.php'),
        app_path('Modules/SystemNotifications/Database/Migrations/2026_03_29_000001_create_system_notifications_table.php'),
        app_path('Modules/Crm/Database/Migrations/2026_07_14_000001_create_crm_tables.php'),
    ] as $migration) {
        (require $migration)->up();
    }
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active']);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    StoreDomain::query()->create(['workspace_id' => $this->store->id, 'host' => 'one.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];
    $this->agent = User::factory()->create();
    $this->store->update(['owner_id' => $this->agent->id]);
    WorkspaceMember::query()->create(['workspace_id' => $this->store->id, 'user_id' => $this->agent->id, 'role' => 'owner', 'is_active' => true]);
    $this->actingAs($this->agent);
    $this->chats = app(LiveSalesService::class);
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

function inboxCustomer(Workspace $store, string $name, string $phone): Customer
{
    $contact = Contact::query()->create(['workspace_id' => $store->id, 'name' => $name, 'phone' => $phone, 'email' => Str::slug($name).'@example.com']);

    return Customer::query()->create(['workspace_id' => $store->id, 'contact_id' => $contact->id, 'verified_phone' => $phone, 'verified_at' => now(), 'last_login_at' => now(), 'source' => 'storefront']);
}

function inboxVisitor(Workspace $store, ?Customer $customer = null, array $data = []): StorefrontVisitor
{
    return StorefrontVisitor::query()->create(['workspace_id' => $store->id, 'visitor_key' => (string) Str::uuid(), 'customer_id' => $customer?->id, 'first_seen_at' => now(), 'last_seen_at' => now(), ...$data]);
}

/** The signed-in agent becomes a team member without these permissions. */
function denyAgent(array $abilities): void
{
    $resolver = Mockery::mock(app(WorkspacePermissionResolver::class))->makePartial();
    $resolver->shouldReceive('can')->andReturnUsing(fn ($user, $ability): bool => ! in_array($ability, $abilities, true));
    app()->instance(WorkspacePermissionResolver::class, $resolver);
}

function inboxAuth(object $test, Customer $customer): array
{
    return [...$test->headers, 'Authorization' => 'Bearer '.$customer->createToken('test', ['storefront'], now()->addDay())->plainTextToken];
}

it('shows one conversation per customer across their devices', function (): void {
    $sara = inboxCustomer($this->store, 'Sara Khan', '+14155552671');
    $laptop = inboxVisitor($this->store, $sara, ['last_seen_at' => now()->subDay()]);
    $phone = inboxVisitor($this->store, $sara);
    $guest = inboxVisitor($this->store);
    $this->chats->customerSend($laptop, 'From my laptop');
    $this->chats->customerSend($phone, 'From my phone');
    $this->chats->customerSend($guest, 'Hello');
    $this->chats->customerSend(inboxVisitor($this->other), 'Another store');

    $response = $this->getJson('/dashboard/commerce/live-chat/conversations')->assertOk()->assertJsonCount(2, 'conversations')->assertJsonPath('counts.unread', 2);
    $row = collect($response->json('conversations'))->firstWhere('key', 'c'.$sara->id);
    expect($row['id'])->toBe($phone->id)
        ->and($row['unread'])->toBe(2)
        ->and($row['customer'])->toBe('Sara Khan')
        ->and($row['last_message']['body'])->toBe('From my phone');
    expect(collect($response->json('conversations'))->firstWhere('key', 'v'.$guest->id)['guest_id'])->toBe($guest->id);

    // Opening the chat reads the messages from both devices.
    $thread = $this->getJson("/dashboard/commerce/visitors/{$phone->id}/chat")->assertOk()->json('thread.messages');
    expect(array_column($thread, 'body'))->toBe(['From my laptop', 'From my phone']);
    $this->getJson('/dashboard/commerce/live-chat/conversations?filter=unread')->assertOk()->assertJsonCount(1, 'conversations');
});

it('filters and searches conversations', function (): void {
    $sara = inboxCustomer($this->store, 'Sara Khan', '+14155552671');
    inboxVisitor($this->store, $sara, ['last_seen_at' => now()->subDay()]);
    $guest = inboxVisitor($this->store, null, ['city' => 'Lyon']);
    $keys = fn (string $query): array => array_column($this->getJson('/dashboard/commerce/live-chat/conversations?'.$query)->assertOk()->json('conversations'), 'key');

    expect($keys(''))->toBe([])
        ->and($keys('filter=online'))->toBe(['v'.$guest->id])
        ->and($keys('q=sara'))->toBe(['c'.$sara->id])
        ->and($keys('q=5552671'))->toBe(['c'.$sara->id])
        ->and($keys('q=Guest%20%23'.$guest->id))->toBe(['v'.$guest->id])
        ->and($keys('q=%25'))->toBe([]);

    CrmTask::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $sara->contact_id, 'title' => 'Call', 'status' => 'pending', 'priority' => 'normal', 'due_at' => now()->subHour()]);
    expect($keys('filter=follow_up'))->toBe(['c'.$sara->id]);

    // Without access to customer details, a phone number finds nobody.
    denyAgent(['commerce.customers.view', 'crm.view']);
    expect($keys('q=5552671'))->toBe([])->and($keys('filter=follow_up'))->toBe([]);
    $this->getJson('/dashboard/commerce/live-chat/conversations?filter=nope')->assertUnprocessable();
});

it('gives a signed-in customer their history on every device but never shows it to a guest', function (): void {
    $sara = inboxCustomer($this->store, 'Sara Khan', '+14155552671');
    $laptop = inboxVisitor($this->store, $sara);
    $phone = inboxVisitor($this->store, $sara);
    $this->chats->agentSend($laptop, $this->agent, 'Your size is back');
    $url = '/api/storefront/v1/live-sales/chat?visitor_key='.$phone->visitor_key;

    $this->getJson($url, $this->headers)->assertOk()->assertDontSee('Your size is back');
    $this->getJson($url, inboxAuth($this, inboxCustomer($this->store, 'Ali', '+14155552672')))->assertOk()->assertDontSee('Your size is back');
    $this->getJson($url, inboxAuth($this, $sara))->assertOk()->assertSee('Your size is back');
});

it('starts a new visitor when another customer signs in on the same browser', function (): void {
    $sara = inboxCustomer($this->store, 'Sara Khan', '+14155552671');
    $ali = inboxCustomer($this->store, 'Ali', '+14155552672');
    $shared = inboxVisitor($this->store, $sara);
    $key = $shared->visitor_key;
    $this->chats->customerSend($shared, 'Private question');

    $this->postJson('/api/storefront/v1/track/page-view', ['visitor_key' => $key, 'path' => '/en'], inboxAuth($this, $ali))->assertNoContent();

    $now = StorefrontVisitor::query()->where('visitor_key', $key)->sole();
    expect($now->customer_id)->toBe($ali->id)
        ->and($now->id)->not->toBe($shared->id)
        ->and($shared->fresh()->customer_id)->toBe($sara->id)
        ->and($shared->fresh()->visitor_key)->not->toBe($key);
    $this->getJson('/api/storefront/v1/live-sales/chat?visitor_key='.$key, inboxAuth($this, $ali))->assertOk()->assertDontSee('Private question');
});

it('keeps customers and chats when old visits are removed', function (): void {
    $old = ['last_seen_at' => now()->subDays(100)];
    $customer = inboxVisitor($this->store, inboxCustomer($this->store, 'Sara Khan', '+14155552671'), $old);
    $chatted = inboxVisitor($this->store, null, $old);
    $this->chats->customerSend($chatted, 'Hi');
    $stranger = inboxVisitor($this->store, null, $old);
    StorefrontPageView::query()->create(['workspace_id' => $this->store->id, 'visitor_id' => $customer->id, 'path' => '/en', 'viewed_at' => now()->subDays(100)]);

    app(VisitorTrackingService::class)->prune(now()->subDays(90));

    expect(StorefrontVisitor::query()->pluck('id')->all())->toBe([$customer->id, $chatted->id])
        ->and(StorefrontVisitor::query()->whereKey($stranger->id)->exists())->toBeFalse()
        ->and(StorefrontPageView::query()->count())->toBe(0)
        ->and(LiveSalesChat::query()->count())->toBe(1);
});

it('saves a guest as a customer and keeps the details an existing contact already has', function (): void {
    $guest = inboxVisitor($this->store);
    $this->chats->customerSend($guest, 'Hi');
    $url = "/dashboard/commerce/live-chat/{$guest->id}";

    $this->postJson($url.'/contact', ['name' => 'Mina'])->assertUnprocessable()->assertJsonValidationErrors(['phone', 'email']);
    $this->postJson($url.'/categories', ['name' => 'Hot Lead', 'on' => true])->assertUnprocessable();
    $this->postJson($url.'/contact', ['name' => 'Mina', 'phone' => '+14155552673'])->assertCreated()->assertJsonPath('data.name', 'Mina');
    $contact = Contact::query()->sole();
    expect($contact->opt_in_status->value)->toBe('unknown')
        ->and($guest->fresh()->customer->contact_id)->toBe($contact->id);
    $this->postJson($url.'/contact', ['name' => 'Again', 'phone' => '+14155552674'])->assertUnprocessable();

    // A second guest gives a phone number the store already knows.
    $sara = inboxCustomer($this->store, 'Sara Khan', '+14155552671');
    $second = inboxVisitor($this->store);
    $this->postJson("/dashboard/commerce/live-chat/{$second->id}/contact", ['name' => 'Someone', 'phone' => '+14155552671', 'email' => 'new@example.com'])->assertCreated();
    expect($second->fresh()->customer_id)->toBe($sara->id)
        ->and($sara->contact->fresh()->email)->toBe('sara-khan@example.com')
        ->and($sara->contact->fresh()->name)->toBe('Sara Khan');
});

it('keeps categories, notes and follow-ups on the customer profile', function (): void {
    $sara = inboxCustomer($this->store, 'Sara Khan', '+14155552671');
    $visitor = inboxVisitor($this->store, $sara);
    $url = "/dashboard/commerce/live-chat/{$visitor->id}";

    $this->postJson($url.'/categories', ['name' => 'Wholesale Buyer', 'on' => true])->assertOk()->assertJsonPath('data.0.name', 'Wholesale Buyer');
    $this->postJson("/dashboard/crm/contacts/{$sara->contact_id}/notes", ['description' => 'Likes linen'])->assertCreated();
    $this->postJson('/dashboard/crm/tasks', ['contact_id' => $sara->contact_id, 'title' => 'Send prices', 'priority' => 'normal', 'due_at' => '2030-01-05T04:00:00.000Z'])->assertCreated();

    foreach (['http://one.localhost/en', 'https://l.instagram.com/', 'https://www.google.com/'] as $i => $referrer) {
        StorefrontPageView::query()->create(['workspace_id' => $this->store->id, 'visitor_id' => $visitor->id, 'path' => '/en', 'referrer' => $referrer, 'viewed_at' => now()->subMinutes(10 - $i)]);
    }

    $profile = $this->getJson($url.'/profile')->assertOk()->json('data');
    expect($profile['phone'])->toBe('+14155552671')
        ->and($profile['source'])->toBe('Instagram')
        ->and($profile['categories'][0]['name'])->toBe('Wholesale Buyer')
        ->and($profile['crm']['tasks'][0]['title'])->toBe('Send prices')
        ->and($profile['crm']['tasks'][0]['due_at'])->toStartWith('2030-01-05T04:00:00')
        ->and(collect($profile['crm']['timeline'])->pluck('description'))->toContain('Likes linen');

    $this->postJson($url.'/categories', ['name' => 'Wholesale Buyer', 'on' => false])->assertOk()->assertJsonCount(0, 'data');
    denyAgent(['commerce.customers.view', 'commerce.orders.view', 'crm.view']);
    $this->getJson($url.'/profile')->assertOk()->assertJsonPath('data.phone', null)->assertJsonPath('data.email', null)->assertJsonPath('data.orders', null)->assertJsonPath('data.crm', null);
});

it('keeps profiles and notes inside their store', function (): void {
    $stranger = inboxCustomer($this->other, 'Other', '+14155552675');
    $visitor = inboxVisitor($this->other, $stranger);

    $this->getJson("/dashboard/commerce/live-chat/{$visitor->id}/profile")->assertNotFound();
    $this->postJson("/dashboard/commerce/live-chat/{$visitor->id}/contact", ['name' => 'X', 'phone' => '+14155552676'])->assertNotFound();
    $this->postJson("/dashboard/commerce/live-chat/{$visitor->id}/categories", ['name' => 'Hot Lead', 'on' => true])->assertNotFound();
    $this->postJson("/dashboard/crm/contacts/{$stranger->contact_id}/notes", ['description' => 'X'])->assertNotFound();
    $this->getJson('/dashboard/commerce/live-chat/conversations?visitor='.$visitor->id)->assertOk()->assertJsonCount(0, 'conversations');
    expect(CrmActivity::query()->count())->toBe(0);
});

it('requires live sales permissions', function (): void {
    $middleware = fn (string $name): array => app('router')->getRoutes()->getByName('user.commerce.live-chat.'.$name)->gatherMiddleware();

    foreach (['index', 'conversations', 'profile'] as $name) {
        expect($middleware($name))->toContain('permission:commerce.live-sales.view');
    }
    foreach (['contact', 'categories'] as $name) {
        expect($middleware($name))->toContain('permission:commerce.live-sales.manage');
    }
});

it('counts days and due follow-ups in the store timezone', function (): void {
    $this->store->update(['timezone' => 'Asia/Dhaka']);
    $sara = inboxCustomer($this->store, 'Sara Khan', '+14155552671');
    $visitor = inboxVisitor($this->store, $sara);
    // 01:00 on 6 January in Dhaka is still the 5th in UTC.
    $this->travelTo('2027-01-05 19:00:00');
    $visitor->forceFill(['first_seen_at' => now()])->save();
    foreach (['2027-01-05 17:30:00', '2027-01-05 18:30:00', '2027-01-05 18:40:00'] as $at) {
        StorefrontPageView::query()->create(['workspace_id' => $this->store->id, 'visitor_id' => $visitor->id, 'path' => '/en', 'viewed_at' => $at]);
    }
    $this->getJson("/dashboard/commerce/live-chat/{$visitor->id}/profile")->assertOk()
        ->assertJsonPath('data.days_visited', 2)
        ->assertJsonPath('data.first_seen', 'Jan 6, 2027');

    $due = fn (): int => $this->getJson('/dashboard/commerce/live-chat/conversations?filter=follow_up')->assertOk()->json('counts.follow_up');
    $task = CrmTask::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $sara->contact_id, 'title' => 'Call', 'status' => 'pending', 'priority' => 'normal', 'due_at' => '2027-01-06 17:00:00']);
    expect($due())->toBe(1);
    $task->update(['due_at' => '2027-01-06 18:30:00']);
    expect($due())->toBe(0);
});

it('takes category names in any script that makes a slug', function (): void {
    $visitor = inboxVisitor($this->store, inboxCustomer($this->store, 'Sara Khan', '+14155552671'));
    $url = "/dashboard/commerce/live-chat/{$visitor->id}/categories";

    $this->postJson($url, ['name' => 'নতুন ক্রেতা', 'on' => true])->assertOk()->assertJsonPath('data.0.name', 'নতুন ক্রেতা');
    $this->postJson($url, ['name' => 'নতুন ক্রেতা', 'on' => false])->assertOk()->assertJsonCount(0, 'data');
    $this->postJson($url, ['name' => '🙂', 'on' => true])->assertJsonValidationErrors('name');
});

it('stores times in UTC when the agent works in another timezone', function (): void {
    $this->agent->update(['timezone' => 'Asia/Dhaka']);
    $this->travelTo('2027-01-05 19:00:00');
    $sara = inboxCustomer($this->store, 'Sara Khan', '+14155552671');
    $visitor = inboxVisitor($this->store, $sara);

    // Dhaka is six hours ahead, but the visitor is online now.
    $this->getJson('/dashboard/commerce/live-chat/conversations?filter=online')->assertOk()->assertJsonPath('counts.online', 1);
    expect(date_default_timezone_get())->toBe('UTC');

    // A typed date is in the agent's timezone; one from a script names its own.
    $task = ['contact_id' => $sara->contact_id, 'title' => 'Call', 'priority' => 'normal'];
    $this->postJson('/dashboard/crm/tasks', [...$task, 'due_at' => '2027-01-07T10:00'])->assertCreated();
    $this->postJson('/dashboard/crm/tasks', [...$task, 'due_at' => '2027-01-07T04:00:00.000Z'])->assertCreated();
    $this->postJson('/dashboard/crm/tasks', [...$task, 'due_at' => 'soon'])->assertJsonValidationErrors('due_at');
    expect(DB::table('crm_tasks')->pluck('due_at')->all())->toBe(['2027-01-07 04:00:00', '2027-01-07 04:00:00'])
        ->and(DB::table('crm_tasks')->value('created_at'))->toBe('2027-01-05 19:00:00')
        ->and($visitor->first_seen_at->local()->format('M j H:i'))->toBe('Jan 6 01:00')
        ->and($visitor->first_seen_at->format('H:i'))->toBe('19:00')
        ->and(format_date('2027-01-05 19:00:00', true))->toContain('01:00 AM');
});
