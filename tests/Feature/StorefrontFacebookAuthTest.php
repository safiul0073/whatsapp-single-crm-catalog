<?php

use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\FacebookProvider;
use Laravel\Socialite\Two\User as SocialUser;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
        'storefront.platform_secret' => str_repeat('p', 40),
        'cache.default' => 'array',
    ]);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();

    $this->store = facebookStore('one');
    $this->redirect = 'https://one.localhost/api/auth/facebook/callback';
});

function facebookStore(string $handle, bool $enabled = true): Workspace
{
    $workspace = Workspace::query()->create(['name' => ucfirst($handle), 'slug' => $handle, 'status' => 'active']);
    StoreDomain::query()->create(['workspace_id' => $workspace->id, 'host' => "{$handle}.localhost", 'handle' => $handle, 'type' => 'system', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'token-'.$handle, 'verified_at' => now()]);
    StorefrontSetting::query()->updateOrCreate(['workspace_id' => $workspace->id], ['config' => ['name' => ucfirst($handle), 'facebook_login' => $enabled, 'facebook_app_id' => '123456789', 'facebook_app_secret' => Crypt::encryptString('app-secret')]]);

    return $workspace;
}

function fakeFacebookUser(string $id, ?string $email = 'fb@example.com', string $name = 'FB Customer'): void
{
    $provider = Mockery::mock(FacebookProvider::class);
    $provider->shouldReceive('stateless')->andReturnSelf();
    $provider->shouldReceive('user')->andReturn((new SocialUser)->map(['id' => $id, 'name' => $name, 'email' => $email]));
    Socialite::shouldReceive('buildProvider')->andReturn($provider);
}

function facebookCallback(object $test, string $host = 'one.localhost', ?string $token = null): TestResponse
{
    $headers = ['X-Store-Host' => $host, 'Accept' => 'application/json'];
    if ($token) {
        $headers['Authorization'] = 'Bearer '.$token;
    }

    return $test->withHeaders($headers)->postJson('/api/v1/mobile/storefront/auth/facebook/callback', ['code' => 'oauth-code', 'redirect_uri' => "https://{$host}/api/auth/facebook/callback"]);
}

test('status reports facebook login only when the store has it configured', function (): void {
    $this->withHeaders(['X-Store-Host' => 'one.localhost'])->getJson('/api/v1/mobile/storefront/auth/status')->assertJsonPath('data.facebook', true);

    facebookStore('two', false);
    $this->withHeaders(['X-Store-Host' => 'two.localhost'])->getJson('/api/v1/mobile/storefront/auth/status')->assertJsonPath('data.facebook', false);
});

test('redirect returns the store app authorize url and rejects foreign redirect uris', function (): void {
    $response = $this->withHeaders(['X-Store-Host' => 'one.localhost'])->postJson('/api/v1/mobile/storefront/auth/facebook/redirect', ['state' => str_repeat('a', 64), 'redirect_uri' => $this->redirect])->assertOk();
    expect($response->json('data.url'))->toContain('facebook.com')->toContain('client_id=123456789')->toContain('state='.str_repeat('a', 64));

    $this->withHeaders(['X-Store-Host' => 'one.localhost'])->postJson('/api/v1/mobile/storefront/auth/facebook/redirect', ['state' => str_repeat('a', 64), 'redirect_uri' => 'https://evil.test/api/auth/facebook/callback'])->assertStatus(422);
});

test('redirect uses the login configuration for facebook login for business apps', function (): void {
    $setting = StorefrontSetting::query()->where('workspace_id', $this->store->id)->firstOrFail();
    $setting->update(['config' => [...$setting->config, 'facebook_config_id' => '987654321']]);

    $url = $this->withHeaders(['X-Store-Host' => 'one.localhost'])->postJson('/api/v1/mobile/storefront/auth/facebook/redirect', ['state' => str_repeat('a', 64), 'redirect_uri' => $this->redirect])->assertOk()->json('data.url');

    expect($url)->toContain('config_id=987654321')->not->toContain('scope=email');
});

test('a new facebook user gets a phone-less customer and a working session', function (): void {
    fakeFacebookUser('fb-1');

    $response = facebookCallback($this)->assertOk()->assertJsonPath('data.customer.name', 'FB Customer')->assertJsonPath('data.customer.phone', null);
    $customer = Customer::query()->where('facebook_id', 'fb-1')->firstOrFail();
    expect($customer->workspace_id)->toBe($this->store->id)->and($customer->contact->email)->toBe('fb@example.com');

    $this->withHeaders(['X-Store-Host' => 'one.localhost', 'Authorization' => 'Bearer '.$response->json('data.token')])->getJson('/api/v1/mobile/storefront/me')->assertOk();
});

test('a returning facebook user signs in to the same customer', function (): void {
    fakeFacebookUser('fb-1');
    $first = facebookCallback($this)->json('data.customer.id');
    $second = facebookCallback($this)->json('data.customer.id');

    expect($second)->toBe($first)->and(Customer::query()->count())->toBe(1);
});

test('an existing contact email is not linked automatically', function (): void {
    $existing = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Owner', 'phone' => '+8801700000000', 'email' => 'fb@example.com', 'source' => 'website', 'opt_in_status' => 'unknown']));
    fakeFacebookUser('fb-1');

    facebookCallback($this)->assertOk();
    $customer = Customer::query()->where('facebook_id', 'fb-1')->firstOrFail();
    expect($customer->contact_id)->not->toBe($existing->id)->and($customer->contact->email)->toBeNull();
});

test('a signed-in customer links facebook to their account', function (): void {
    $contact = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Phone user', 'phone' => '+8801700000000', 'source' => 'website', 'opt_in_status' => 'unknown']));
    $customer = Customer::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $contact->id, 'verified_phone' => '+8801700000000', 'verified_at' => now(), 'registered_at' => now()]);
    $token = $customer->createToken('storefront', ['storefront'], now()->addDay())->plainTextToken;
    fakeFacebookUser('fb-2');

    facebookCallback($this, token: $token)->assertOk()->assertJsonPath('data.customer.id', $customer->id);
    expect($customer->fresh()->facebook_id)->toBe('fb-2')->and(Customer::query()->count())->toBe(1);
});

test('blocked contacts cannot sign in with facebook', function (): void {
    fakeFacebookUser('fb-1');
    facebookCallback($this)->assertOk();
    Customer::query()->where('facebook_id', 'fb-1')->firstOrFail()->contact->update(['blocked_at' => now()]);

    facebookCallback($this)->assertForbidden();
});

test('facebook ids are scoped to each store', function (): void {
    facebookStore('two');
    fakeFacebookUser('fb-1');

    $one = facebookCallback($this)->json('data.customer.id');
    $two = facebookCallback($this, 'two.localhost')->json('data.customer.id');

    expect($one)->not->toBe($two)->and(Customer::query()->where('facebook_id', 'fb-1')->count())->toBe(2);
});

test('callback is refused when facebook login is disabled', function (): void {
    facebookStore('two', false);

    facebookCallback($this, 'two.localhost')->assertForbidden();
});
