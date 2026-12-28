<?php

use App\Models\User;
use App\Modules\AuditLog\Models\AuditLog;
use App\Modules\Commerce\Services\WhatsAppCustomerAuthService;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Contacts\Models\Contact;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['storefront.platform_secret' => str_repeat('p', 40), 'storefront.url' => 'http://localhost:3000']);
    $this->staff = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->staff);
    staffLoginDomain($this->workspace, 'one');
    $this->customer = staffLoginCustomer($this->workspace, '+15551112222');
});

function staffLoginDomain(Workspace $workspace, string $handle): void
{
    StoreDomain::query()->where('workspace_id', $workspace->id)->update(['is_primary' => false]);
    StoreDomain::query()->updateOrCreate(['host' => "{$handle}.localhost"], ['workspace_id' => $workspace->id, 'handle' => $handle, 'type' => 'system', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'token-'.$handle, 'verified_at' => now()]);
}

function staffLoginCustomer(Workspace $workspace, string $phone): Customer
{
    $contact = Contact::query()->create(['workspace_id' => $workspace->id, 'name' => 'Rahim', 'phone' => $phone]);

    // Added by staff: never verified, so the customer has no login of their own yet.
    return Customer::query()->create(['workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'source' => 'admin']);
}

function staffLoginMember(Workspace $workspace, array $permissions): User
{
    $role = WorkspaceRole::query()->create(['workspace_id' => $workspace->id, 'name' => 'Role '.uniqid(), 'is_system' => false]);
    foreach (['workspace.view', ...$permissions] as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $workspace->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);

    return $member;
}

function staffLoginCode(object $test): string
{
    $location = $test->actingAs($test->staff)->post(route('user.commerce.customers.login', $test->customer))->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith('http://one.localhost:3000/api/auth/staff?code=');

    return str($location)->after('code=')->toString();
}

function staffLoginApi(object $test, string $method, string $path, array $data = [], ?string $token = null, string $host = 'one.localhost'): TestResponse
{
    $headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => $host];

    return $test->json($method, '/api/storefront/v1/'.$path, $data, $token ? [...$headers, 'Authorization' => 'Bearer '.$token] : $headers);
}

it('signs staff in as the customer once, for a short time, and records it', function (): void {
    $code = staffLoginCode($this);
    $session = staffLoginApi($this, 'POST', 'auth/staff/login', ['code' => $code])->assertOk()->assertJsonPath('data.customer.name', 'Rahim');

    staffLoginApi($this, 'GET', 'me', [], $session->json('data.token'))->assertOk()->assertJsonPath('data.id', $this->customer->id);
    staffLoginApi($this, 'POST', 'auth/staff/login', ['code' => $code])->assertStatus(422);

    expect($this->customer->refresh()->last_login_at)->toBeNull()
        ->and(AuditLog::query()->where('action', 'commerce.customer.staff_login')->where('user_id', $this->staff->id)->count())->toBe(1);

    $this->travel(61)->minutes();
    staffLoginApi($this, 'GET', 'me', [], $session->json('data.token'))->assertUnauthorized();
});

it('does not ask staff to verify the phone of the customer they order for', function (): void {
    $this->mock(WhatsAppCustomerAuthService::class)->shouldReceive('available')->andReturn(true);
    $staff = staffLoginApi($this, 'POST', 'auth/staff/login', ['code' => staffLoginCode($this)])->json('data.token');
    $this->customer->update(['facebook_id' => 'fb-1']);
    $own = $this->customer->createToken('storefront', ['storefront'], now()->addDay())->plainTextToken;
    $order = fn (string $token): TestResponse => $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/storefront/v1/checkout/orders', ['address_id' => 1, 'payment_method_id' => 'missing'], ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost', 'Authorization' => 'Bearer '.$token]);

    $order($own)->assertForbidden();
    // Past the phone check: the staff session is stopped only by the unknown payment method.
    $order($staff)->assertStatus(422)->assertJsonPath('message', 'Choose an available manual payment method.');
});

it('rejects expired codes, other stores and the public mobile api', function (): void {
    staffLoginDomain(Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']), 'two');
    staffLoginApi($this, 'POST', 'auth/staff/login', ['code' => staffLoginCode($this)], null, 'two.localhost')->assertStatus(422);

    $this->postJson('/api/v1/mobile/storefront/auth/staff/login', ['code' => staffLoginCode($this)], ['X-Store-Host' => 'one.localhost'])->assertNotFound();

    $code = staffLoginCode($this);
    $this->travel(61)->seconds();
    staffLoginApi($this, 'POST', 'auth/staff/login', ['code' => $code])->assertStatus(422);
});

it('blocks customer-only actions in a staff session', function (string $method, string $path): void {
    $token = staffLoginApi($this, 'POST', 'auth/staff/login', ['code' => staffLoginCode($this)])->json('data.token');

    staffLoginApi($this, $method, $path, [], $token)->assertForbidden();
    expect(Customer::query()->whereKey($this->customer->id)->exists())->toBeTrue();
})->with([
    ['PUT', 'auth/password'],
    ['POST', 'auth/whatsapp/challenges/0b2f1c1e-0000-4000-8000-000000000000/link'],
    ['POST', 'auth/facebook/callback'],
    ['PUT', 'me/preferences'],
    ['DELETE', 'me'],
    ['POST', 'me/withdrawals'],
    ['POST', 'catalog/products/any/reviews'],
]);

it('is refused without permission, for another workspace and for blocked customers', function (): void {
    $other = staffLoginCustomer(Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']), '+15553334444');
    $this->actingAs($this->staff)->post(route('user.commerce.customers.login', $other))->assertNotFound();

    $this->customer->contact->update(['blocked_at' => now()]);
    $this->actingAs($this->staff)->post(route('user.commerce.customers.login', $this->customer))->assertStatus(422);
    $this->customer->contact->update(['blocked_at' => null]);

    $this->actingAs($this->staff)->get(route('user.commerce.customers.index'))->assertSee('Log in as customer');
    $this->withSession(['active_workspace_id' => $this->workspace->id]);
    $manager = staffLoginMember($this->workspace, ['commerce.customers.view', 'commerce.customers.manage']);
    $this->actingAs($manager)->get(route('user.commerce.customers.index'))->assertOk()->assertDontSee('Log in as customer');
    $this->actingAs($manager)->post(route('user.commerce.customers.login', $this->customer))->assertForbidden();
    $allowed = staffLoginMember($this->workspace, ['commerce.customers.view', 'commerce.customers.login']);
    $this->actingAs($allowed)->post(route('user.commerce.customers.login', $this->customer))->assertRedirectContains('/api/auth/staff?code=');
});
