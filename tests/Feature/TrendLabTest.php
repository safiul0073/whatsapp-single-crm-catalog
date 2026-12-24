<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Commerce\Storefront\Http\Controllers\TrendLabController;
use App\Modules\Commerce\Storefront\Jobs\NotifyCustomerAlert;
use App\Modules\Commerce\Storefront\Jobs\NotifyTrendLabCustomers;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Commerce\Storefront\Models\TrendIdea;
use App\Modules\Commerce\Storefront\Models\TrendInterest;
use App\Modules\Commerce\Storefront\Services\TrendLabService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Services\ContactConsentService;
use App\Modules\SystemNotifications\Models\SystemNotification;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Queue::fake();
    Notification::fake();
    Mail::fake();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active']);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    foreach ([$this->store, $this->other] as $w) {
        StoreDomain::query()->create(['workspace_id' => $w->id, 'host' => $w->slug.'.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    }
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];
    $this->product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirt', 'slug' => 'shirt', 'sku' => 'shirt', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20]);
    $this->m = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $this->product->id, 'sku' => 'shirt-m', 'meta_retailer_id' => 'shirt-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 9, 'status' => 'active']);

    Schema::dropIfExists('users');
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_02_09_055051_create_permission_tables.php'))->up();
    (require app_path('Modules/Settings/Database/Migrations/2026_02_09_120000_create_settings_table.php'))->up();
    (require app_path('Modules/SystemNotifications/Database/Migrations/2026_03_29_000001_create_system_notifications_table.php'))->up();
    config(['webpush.database_connection' => 'sqlite', 'webpush.vapid.public_key' => 'public', 'webpush.vapid.private_key' => 'private']);
    (require database_path('migrations/2026_03_30_062644_create_push_subscriptions_table.php'))->up();
    (require app_path('Modules/Crm/Database/Migrations/2026_07_14_000001_create_crm_tables.php'))->up();
    Gate::before(fn ($user, $ability) => true);
    $this->agent = User::factory()->create();
    $this->store->update(['owner_id' => $this->agent->id]);
    WorkspaceMember::query()->create(['workspace_id' => $this->store->id, 'user_id' => $this->agent->id, 'role' => 'owner', 'is_active' => true]);
    $this->actingAs($this->agent);
    $this->travelTo(now()->setTime(12, 0));
    Storage::fake('public');
    app(TrendLabService::class)->setEnabled($this->store->id, true);
    $this->maya = trendCustomer($this, 'Maya Brooks');
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

const TREND = '/api/storefront/v1/trend-lab/ideas';

function trendCustomer(object $test, string $name, ?int $workspace = null): Customer
{
    $phone = '+1415555'.random_int(1000, 9999);
    $contact = Contact::query()->create(['workspace_id' => $workspace ?? $test->store->id, 'name' => $name, 'phone' => $phone, 'email' => Str::slug($name).'@example.test']);

    return Customer::query()->create(['workspace_id' => $contact->workspace_id, 'contact_id' => $contact->id, 'source' => 'website', 'verified_at' => now(), 'verified_phone' => $phone]);
}

/** Headers of a signed-in customer. */
function trendAs(object $test, Customer $customer, array $abilities = ['storefront']): array
{
    app('auth')->forgetGuards();

    return [...$test->headers, 'Authorization' => 'Bearer '.$customer->createToken('storefront', $abilities, now()->addDay())->plainTextToken];
}

function trendIdea(object $test, array $with = []): TrendIdea
{
    return TrendIdea::query()->create(['workspace_id' => $test->store->id, 'customer_id' => $test->maya->id, 'kind' => 'style', 'title' => 'Winter jacket', 'status' => 'published', 'stage' => 'collecting', 'published_at' => now()->subDay(), ...$with])->refresh();
}

it('takes a suggestion with photos, keeps it private until approved and tells the owner', function (): void {
    $auth = trendAs($this, $this->maya);
    $idea = $this->post(TREND, ['kind' => 'style', 'title' => 'Oversized jacket', 'description' => 'Will sell next winter', 'season' => 'winter', 'season_year' => now()->year + 1, 'sets' => 50, 'target_price' => '12.50', 'photos' => [UploadedFile::fake()->image('a.jpg', 2400, 1200)]], [...$auth, 'Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.mine', true)->json('data');

    $saved = TrendIdea::query()->sole();
    [$width, $height, $type] = getimagesizefromstring(Storage::disk('public')->get($saved->photos[0]));
    expect([$width, $height, $type])->toBe([1600, 800, IMAGETYPE_WEBP])
        ->and($saved->interests()->sole()->only(['voted', 'sets', 'currency']))->toBe(['voted' => true, 'sets' => 50, 'currency' => 'USD'])
        ->and(SystemNotification::query()->count())->toBe(1);

    app('auth')->forgetGuards();
    $this->getJson(TREND, $this->headers)->assertOk()->assertJsonCount(0, 'data.ideas');
    $this->getJson(TREND.'/'.$idea['id'], $this->headers)->assertNotFound();
    $this->getJson(TREND.'?mine=1', $auth)->assertJsonCount(1, 'data.ideas');

    $this->actingAs($this->agent)->put("/dashboard/commerce/trend-lab/{$saved->id}/status", ['status' => 'published'])->assertRedirect()->assertSessionHasNoErrors();
    app('auth')->forgetGuards();
    $this->getJson(TREND, $this->headers)->assertJsonCount(1, 'data.ideas')->assertJsonPath('data.ideas.0.sets', 50)->assertJsonPath('data.ideas.0.suggested_by', 'Maya')
        ->assertDontSee('Brooks')->assertDontSee('12.5');
    Queue::assertPushed(NotifyCustomerAlert::class, fn (NotifyCustomerAlert $job): bool => $job->customerId === $this->maya->id && $job->optional);
});

it('checks what is suggested', function (): void {
    $auth = [...trendAs($this, $this->maya), 'Accept' => 'application/json'];
    $this->post(TREND, ['kind' => 'color', 'title' => 'Hoodie'], $auth)->assertJsonValidationErrors('color');
    $this->post(TREND, ['kind' => 'season', 'title' => 'Hoodie'], $auth)->assertJsonValidationErrors('season');
    $this->post(TREND, ['kind' => 'design', 'title' => 'Hoodie'], $auth)->assertJsonValidationErrors('kind');
    $this->post(TREND, ['kind' => 'style', 'title' => 'Hoodie', 'target_price' => 5], $auth)->assertJsonValidationErrors('sets');
    $this->post(TREND, ['kind' => 'style', 'title' => 'Hoodie', 'photos' => [UploadedFile::fake()->create('a.svg', 5, 'image/svg+xml')]], $auth)->assertJsonValidationErrors('photos.0');
    foreach (range(1, TrendLabService::MAX_PENDING) as $n) {
        trendIdea($this, ['status' => 'pending', 'title' => 'Idea '.$n]);
    }
    $this->post(TREND, ['kind' => 'style', 'title' => 'One more'], $auth)->assertJsonValidationErrors('title');
    expect(TrendIdea::query()->count())->toBe(TrendLabService::MAX_PENDING);
});

it('counts one vote and one quantity per customer and lets them change or take it back', function (): void {
    $idea = trendIdea($this);
    $url = TREND.'/'.$idea->id;
    $this->putJson($url.'/vote', ['voted' => true], $this->headers)->assertUnauthorized();

    $katie = trendAs($this, trendCustomer($this, 'Katie Smith'));
    $this->putJson($url.'/vote', ['voted' => true], $katie)->assertOk();
    $this->putJson($url.'/vote', ['voted' => true], $katie)->assertJsonPath('data.votes', 1);
    $this->putJson($url.'/interest', ['sets' => 60, 'target_price' => 9.5], $katie)->assertJsonPath('data.sets', 60);
    $olivia = trendAs($this, trendCustomer($this, 'Olivia Reed'));
    $this->putJson($url.'/interest', ['sets' => 90], $olivia)->assertJsonPath('data.sets', 150)->assertJsonPath('data.votes', 1)->assertJsonPath('data.interested', 2)
        ->assertJsonPath('data.my_interest.sets', 90);

    app('auth')->forgetGuards();
    $this->putJson($url.'/interest', ['sets' => null], $olivia)->assertJsonPath('data.sets', 60);
    expect(TrendInterest::query()->count())->toBe(1);

    $idea->update(['stage' => 'production']);
    app('auth')->forgetGuards();
    $this->putJson($url.'/vote', ['voted' => false], $katie)->assertUnprocessable();
    expect(TrendInterest::query()->sole()->voted)->toBeTrue();
});

it('is closed until the store opens it, and separate per store', function (): void {
    $idea = trendIdea($this);
    $this->getJson(TREND.'/'.$idea->id, [...$this->headers, 'X-Store-Host' => 'two.localhost'])->assertNotFound();
    app(TrendLabService::class)->setEnabled($this->other->id, true);
    $this->getJson(TREND.'/'.$idea->id, [...$this->headers, 'X-Store-Host' => 'two.localhost'])->assertNotFound();
    $this->getJson(TREND.'/'.$idea->id, $this->headers)->assertOk();

    $foreign = trendIdea($this, ['workspace_id' => $this->other->id, 'customer_id' => null]);
    $this->get("/dashboard/commerce/trend-lab/{$foreign->id}")->assertNotFound();
    $this->put("/dashboard/commerce/trend-lab/{$foreign->id}/status", ['status' => 'hidden'])->assertNotFound();

    $this->put('/dashboard/commerce/trend-lab/settings', ['enabled' => 0])->assertRedirect();
    $this->getJson(TREND, $this->headers)->assertNotFound();
});

it('stops staff who are signed in as the customer from voting, and only the owner of a waiting idea can withdraw it', function (): void {
    $idea = trendIdea($this, ['status' => 'pending']);
    $this->deleteJson(TREND.'/'.$idea->id, [], trendAs($this, trendCustomer($this, 'Katie Smith')))->assertNotFound();
    $this->deleteJson(TREND.'/'.$idea->id, [], trendAs($this, $this->maya, ['storefront', 'staff-session']))->assertStatus(403);
    $idea->update(['status' => 'published']);
    $this->deleteJson(TREND.'/'.$idea->id, [], trendAs($this, $this->maya))->assertNotFound();
    $idea->update(['status' => 'pending']);
    $this->deleteJson(TREND.'/'.$idea->id, [], trendAs($this, $this->maya))->assertOk();
    expect(TrendIdea::query()->count())->toBe(0);
});

it('moves an idea on and tells everyone interested once, unless they said no', function (): void {
    $idea = trendIdea($this);
    $katie = trendCustomer($this, 'Katie Smith');
    foreach ([$this->maya, $katie] as $customer) {
        $idea->interests()->create(['workspace_id' => $this->store->id, 'customer_id' => $customer->id, 'voted' => true]);
    }
    $this->post("/dashboard/commerce/trend-lab/{$idea->id}/updates", ['stage' => 'review', 'notify' => 0])->assertRedirect();
    Queue::assertNotPushed(NotifyTrendLabCustomers::class);
    $this->post("/dashboard/commerce/trend-lab/{$idea->id}/updates", ['stage' => 'sample', 'message' => 'First sample is ready', 'notify' => 1])->assertRedirect();
    Queue::pushed(NotifyTrendLabCustomers::class)->sole()->handle(app(StorefrontUrl::class));
    $jobs = Queue::pushed(NotifyCustomerAlert::class);
    expect($jobs->pluck('customerId')->all())->toEqualCanonicalizing([$this->maya->id, $katie->id])
        ->and($jobs[0]->body)->toContain('Sample Development')->toContain('First sample is ready')->toContain('/trend-lab/'.$idea->id)
        ->and($idea->fresh()->stage)->toBe('sample');

    $consent = app(ContactConsentService::class);
    $consent->choose($katie->contact, ['email' => false], ContactConsentService::BY_CUSTOMER);
    $sent = [];
    Mail::shouldReceive('raw')->andReturnUsing(function (string $body) use (&$sent): void {
        $sent[] = $body;
    });
    $jobs->each(fn (NotifyCustomerAlert $job) => $job->handle($consent));
    expect($sent)->toHaveCount(1)->and($sent[0])->toContain('/message-preferences/'.$this->maya->contact_id);

    // News about their own money is still sent, without the unsubscribe line.
    (new NotifyCustomerAlert($this->store->id, $katie->id, 'Refund', 'Paid out'))->handle($consent);
    expect($sent[1])->toBe('Paid out');
});

it('shows interest apart from what was really ordered', function (): void {
    $idea = trendIdea($this, ['pieces_per_set' => 6]);
    $idea->interests()->create(['workspace_id' => $this->store->id, 'customer_id' => $this->maya->id, 'voted' => true, 'sets' => 50, 'target_price' => 10, 'currency' => 'USD']);
    $idea->interests()->create(['workspace_id' => $this->store->id, 'customer_id' => trendCustomer($this, 'Katie Smith')->id, 'sets' => 100, 'target_price' => 13, 'currency' => 'USD']);
    $this->put("/dashboard/commerce/trend-lab/{$idea->id}", ['title' => 'Winter jacket', 'pieces_per_set' => 6, 'product' => 'nothing-like-this'])->assertSessionHasErrors('product');
    $this->put("/dashboard/commerce/trend-lab/{$idea->id}", ['title' => 'Winter jacket', 'pieces_per_set' => 6, 'product' => 'http://one.localhost/en/products/shirt'])->assertSessionHasNoErrors();

    foreach ([['paid', 13, now()], ['cancelled', 99, now()], ['awaiting_payment', 99, now()], ['paid', 99, now()->subMonth()]] as [$status, $quantity, $at]) {
        $order = Order::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $this->maya->contact_id, 'number' => 'ORD-'.Str::random(6), 'source' => 'storefront_checkout', 'status' => $status, 'currency' => 'USD', 'total' => 20]);
        $order->items()->create(['workspace_id' => $this->store->id, 'variant_id' => $this->m->id, 'retailer_id' => 'shirt-m', 'product_name' => 'Shirt', 'quantity' => $quantity, 'unit_price' => 20, 'line_total' => 20]);
        $order->forceFill(['created_at' => $at])->save();
    }
    $demand = app(TrendLabService::class)->demand($idea->fresh());
    expect($demand)->toMatchArray(['sets' => 150, 'interested' => 2, 'votes' => 1, 'pieces' => 13, 'ordered_sets' => 2, 'orders' => 1])
        ->and($demand['prices'])->toBe(['USD' => ['low' => '10.00', 'average' => '11.50', 'high' => '13.00']]);

    $this->get("/dashboard/commerce/trend-lab/{$idea->id}")->assertOk()->assertSee('Maya Brooks')->assertSee('Katie Smith')->assertSee('150');
    $this->get('/dashboard/commerce/trend-lab')->assertOk()->assertSee('Winter jacket');
    $this->getJson(TREND.'/'.$idea->id, $this->headers)->assertJsonPath('data.product.slug', 'shirt');
});

it('lets staff open their own design for votes, edit photos and delete only what is taken down', function (): void {
    $this->get('/dashboard/commerce/trend-lab/create')->assertOk();
    $this->post('/dashboard/commerce/trend-lab', ['title' => 'Our hoodie', 'photos' => [UploadedFile::fake()->image('a.png', 300, 300), UploadedFile::fake()->image('b.png', 300, 300)]])->assertRedirect()->assertSessionHasNoErrors();
    $idea = TrendIdea::query()->sole();
    [$a, $b] = $idea->photos;
    $this->getJson(TREND, $this->headers)->assertJsonPath('data.ideas.0.by_store', true);

    $this->put("/dashboard/commerce/trend-lab/{$idea->id}", ['title' => 'Our hoodie', 'keep_photos' => [$b, '../../secret'], 'photos' => [UploadedFile::fake()->image('c.png', 300, 300)]])->assertSessionHasNoErrors();
    expect($idea->fresh()->photos)->toHaveCount(2)->toContain($b)->not->toContain($a);
    Storage::disk('public')->assertMissing($a);

    $this->delete("/dashboard/commerce/trend-lab/{$idea->id}")->assertStatus(422);
    $this->put("/dashboard/commerce/trend-lab/{$idea->id}/status", ['status' => 'hidden']);
    $this->getJson(TREND.'/'.$idea->id, $this->headers)->assertNotFound();
    $this->delete("/dashboard/commerce/trend-lab/{$idea->id}")->assertRedirect();
    Storage::disk('public')->assertMissing($b);
});

it('keeps the push key out of the public settings and out of reach of the settings form', function (): void {
    $setting = StorefrontSetting::query()->where('workspace_id', $this->store->id)->sole();
    $setting->update(['config' => [...$setting->config, 'push' => ['enabled' => true, 'service_account' => 'encrypted-key']]]);
    $this->getJson('/api/storefront/v1/cms/settings', $this->headers)->assertOk()->assertJsonPath('data.trend_lab.enabled', true)->assertDontSee('encrypted-key');

    $this->put('/dashboard/commerce/storefront/settings', ['config' => ['name' => 'One', 'primary' => '#0866FF', 'hover' => '#0055D4', 'canvas' => '#F0F2F5', 'footer_color' => '#111111']])->assertRedirect()->assertSessionHasNoErrors();
    expect($setting->fresh()->config)->toMatchArray(['name' => 'One', 'trend_lab' => ['enabled' => true]])
        ->and($setting->fresh()->config['push']['service_account'])->toBe('encrypted-key');
});

it('limits suggestions for each customer, not for the whole store', function (): void {
    $suggest = fn (array $auth) => $this->postJson(TREND, ['kind' => 'style', 'title' => 'Jacket'], $auth);
    $maya = trendAs($this, $this->maya);
    foreach (range(1, TrendLabController::IDEAS_PER_HOUR) as $n) {
        $suggest($maya)->assertCreated();
        TrendIdea::query()->update(['status' => 'published']);
    }
    $suggest($maya)->assertTooManyRequests();
    $suggest(trendAs($this, trendCustomer($this, 'Omar Ali')))->assertCreated();
});
