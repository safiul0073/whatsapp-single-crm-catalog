<?php

use App\Models\User;
use App\Modules\AuthApi\Notifications\LoginOtpNotification;
use App\Modules\AuthApi\Notifications\OwnerResetPasswordNotification;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Settings\Models\Setting;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sanctum.stateful' => ['owner.test'], 'owner.url' => 'https://owner.test']);
    $this->withHeader('Origin', 'https://owner.test');
    $this->owner = User::factory()->create(['email' => 'owner@example.com', 'password' => 'password123']);
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id]);
});

function ownerApiStaff(Workspace $store, array $permissions): User
{
    $role = WorkspaceRole::query()->create(['workspace_id' => $store->id, 'name' => 'Role '.Str::random(6), 'is_system' => false]);
    foreach ($permissions as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $store->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    $store->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);

    return $member;
}

function allowOwnerApiSubscription(bool $usable = true): void
{
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn($usable);
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);
}

it('tells the sign-in screen the theme colour of the marketing app', function (): void {
    Setting::query()->updateOrCreate(['key' => 'primary_color'], ['value' => '#2148ff']);
    app('cache')->forget('app_settings');

    $this->getJson('/api/v1/owner/auth/config')->assertOk()->assertJsonPath('data.primary_color', '#2148ff');
});

it('signs in with a cookie session and signs out again', function (): void {
    $this->postJson('/api/v1/owner/auth/login', ['email' => 'OWNER@example.com', 'password' => 'password123'])
        ->assertOk()
        ->assertJsonPath('data.state', 'ready')
        ->assertJsonPath('data.user.email', 'owner@example.com')
        ->assertJsonMissingPath('data.token');
    $this->assertAuthenticatedAs($this->owner, 'web');
    expect($this->owner->tokens()->count())->toBe(0);

    $this->getJson('/api/v1/owner/auth/session')->assertOk()->assertJsonPath('data.state', 'ready');
    $this->postJson('/api/v1/owner/auth/logout')->assertOk();
    $this->assertGuest('web');
});

it('rejects wrong passwords, inactive accounts and too many tries', function (): void {
    User::factory()->create(['email' => 'off@example.com', 'password' => 'password123', 'is_active' => false]);
    $this->postJson('/api/v1/owner/auth/login', ['email' => 'off@example.com', 'password' => 'password123'])
        ->assertUnprocessable()->assertJsonValidationErrors(['email' => 'inactive']);

    foreach (range(1, 5) as $try) {
        $this->postJson('/api/v1/owner/auth/login', ['email' => 'owner@example.com', 'password' => 'wrong'])->assertUnprocessable();
    }
    $this->postJson('/api/v1/owner/auth/login', ['email' => 'owner@example.com', 'password' => 'password123'])->assertStatus(429);
    $this->assertGuest('web');
});

it('refuses calls from an address that is not the owner app', function (): void {
    $this->withHeader('Origin', 'https://elsewhere.test')
        ->postJson('/api/v1/owner/auth/login', ['email' => 'owner@example.com', 'password' => 'password123'])
        ->assertForbidden()->assertJsonPath('code', 'origin_not_allowed');
});

it('asks for a code before signing in, allows another try, then locks after five wrong codes', function (): void {
    Notification::fake();
    $this->owner->forceFill(['otp_two_factor_enabled' => true, 'otp_two_factor_channel' => 'email'])->save();

    $this->postJson('/api/v1/owner/auth/login', ['email' => 'owner@example.com', 'password' => 'password123'])
        ->assertOk()->assertJsonPath('data.state', 'two_factor_required')->assertJsonPath('data.delivery.channel', 'email')
        ->assertJsonMissingPath('data.user');
    Notification::assertSentOnDemand(LoginOtpNotification::class);
    $this->assertGuest('web');
    $this->getJson("/api/v1/owner/workspaces/{$this->store->id}")->assertUnauthorized();

    $this->postJson('/api/v1/owner/auth/2fa/verify', ['otp' => '000000'])->assertUnprocessable();
    $this->assertGuest('web');
    $this->postJson('/api/v1/owner/auth/2fa/verify', ['otp' => '123456'])->assertOk()->assertJsonPath('data.state', 'ready');
    $this->assertAuthenticatedAs($this->owner, 'web');

    $this->postJson('/api/v1/owner/auth/logout')->assertOk();
    $this->postJson('/api/v1/owner/auth/login', ['email' => 'owner@example.com', 'password' => 'password123'])->assertOk();
    foreach (range(1, 5) as $try) {
        $this->postJson('/api/v1/owner/auth/2fa/verify', ['otp' => '000000'])->assertUnprocessable();
    }
    $this->postJson('/api/v1/owner/auth/2fa/verify', ['otp' => '123456'])->assertStatus(429);
    $this->assertGuest('web');
});

it('cannot verify a code without entering the password first', function (): void {
    $this->owner->forceFill(['otp_two_factor_enabled' => true, 'otp_two_factor_channel' => 'email'])->save();
    $this->postJson('/api/v1/owner/auth/2fa/verify', ['otp' => '123456'])->assertUnprocessable();
    $this->assertGuest('web');
});

it('holds back a remembered login that has not passed two-factor in this session', function (): void {
    $this->owner->forceFill(['otp_two_factor_enabled' => true, 'otp_two_factor_channel' => 'email'])->save();
    $this->actingAs($this->owner->fresh(), 'web');

    $this->getJson('/api/v1/owner/auth/session')->assertOk()->assertJsonPath('data.state', 'two_factor_required')->assertJsonPath('data.user', null);
    $this->getJson('/api/v1/owner/workspaces')->assertForbidden()->assertJsonPath('code', 'two_factor_required');
    $this->postJson('/api/v1/owner/auth/2fa/disable', ['password' => 'password123'])->assertForbidden();
    $this->postJson('/api/v1/owner/auth/2fa/setup', ['channel' => 'email'])->assertForbidden();
});

it('holds back unverified and deactivated accounts', function (): void {
    $this->actingAs(User::factory()->unverified()->create()->fresh(), 'web');
    $this->getJson('/api/v1/owner/workspaces')->assertForbidden()->assertJsonPath('code', 'email_unverified');

    $this->flushSession();
    $this->owner->forceFill(['is_active' => false])->save();
    $this->actingAs($this->owner->fresh(), 'web');
    $this->getJson('/api/v1/owner/workspaces')->assertForbidden()->assertJsonPath('code', 'account_inactive');
});

it('turns two-factor on and off', function (): void {
    Notification::fake();
    $this->actingAs($this->owner->fresh(), 'web');

    $this->postJson('/api/v1/owner/auth/2fa/setup', ['channel' => 'email'])->assertOk();
    $this->postJson('/api/v1/owner/auth/2fa/confirm', ['otp' => '123456'])->assertOk()->assertJsonPath('data.user.two_factor.enabled', true);
    $this->getJson('/api/v1/owner/workspaces')->assertOk();
    $this->postJson('/api/v1/owner/auth/2fa/disable', ['password' => 'nope'])->assertUnprocessable();
    $this->postJson('/api/v1/owner/auth/2fa/disable', ['password' => 'password123'])->assertOk()->assertJsonPath('data.user.two_factor.enabled', false);
});

it('emails a reset link to the owner app without revealing who has an account', function (): void {
    Notification::fake();
    $known = $this->postJson('/api/v1/owner/auth/forgot-password', ['email' => 'owner@example.com'])->assertOk()->json('message');
    $unknown = $this->postJson('/api/v1/owner/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk()->json('message');

    expect($known)->toBe($unknown);
    Notification::assertSentTo($this->owner, OwnerResetPasswordNotification::class, fn ($notification): bool => str_starts_with($notification->toMail($this->owner)->actionUrl, 'https://owner.test/reset-password?token='));
});

it('lists only the stores a person belongs to', function (): void {
    allowOwnerApiSubscription();
    Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => User::factory()->create()->id]);
    $this->actingAs($this->owner->fresh(), 'web');

    $this->getJson('/api/v1/owner/workspaces')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->store->id);
});

it('uses the role of the store in the address, not of another store', function (): void {
    allowOwnerApiSubscription();
    $member = ownerApiStaff($this->store, ['workspace.view', 'commerce.orders.view']);
    $own = Workspace::query()->create(['name' => 'Mine', 'slug' => 'mine', 'status' => 'active', 'owner_id' => $member->id]);
    $this->actingAs($member->fresh(), 'web');

    $limited = $this->getJson("/api/v1/owner/workspaces/{$this->store->id}")->assertOk()->assertJsonPath('data.is_owner', false)->json('data');
    expect($limited['permissions'])->toEqualCanonicalizing(['workspace.view', 'commerce.orders.view']);
    $keys = collect($limited['navigation'])->flatMap(fn ($module) => collect($module['groups'])->flatMap(fn ($group) => array_column($group['items'], 'key')));
    expect($keys)->toContain('commerce.orders.index')->not->toContain('commerce.products.index', 'workspaces.team');

    $this->getJson("/api/v1/owner/workspaces/{$own->id}")->assertOk()->assertJsonPath('data.is_owner', true)
        ->assertJsonFragment(['key' => 'workspaces.team']);
});

it('protects every store route from guests and from people outside the store', function (): void {
    allowOwnerApiSubscription();
    $routes = collect(Route::getRoutes())->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/v1/owner/workspaces/{workspace}'));
    expect($routes)->not->toBeEmpty();
    $url = fn ($route): string => '/'.preg_replace('/\{[^}]+\}/', '999999', str_replace(['{workspace}', '{action}', '{report}'], [(string) $this->store->id, Str::before($route->wheres['action'] ?? '', '|'), Str::before($route->wheres['report'] ?? '', '|')], $route->uri()));

    foreach ($routes as $route) {
        expect($route->gatherMiddleware())->toContain('owner.store');
        $this->json($route->methods()[0], $url($route))->assertUnauthorized();
    }

    $this->actingAs(User::factory()->create()->fresh(), 'web');
    foreach ($routes as $route) {
        $this->json($route->methods()[0], $url($route))->assertNotFound();
    }
});

it('names every store route after a panel route so plan limits apply', function (): void {
    $own = ['stores.show', 'commerce.orders.chat', 'commerce.orders.form.contacts', 'commerce.orders.form.products', 'commerce.custom-invoices.products', 'commerce.custom-invoices.preview', 'commerce.receivers.entries.index', 'commerce.receivers.settlements.index',
        'contacts.show', 'contacts.search', 'groups.contacts.attach', 'groups.contacts.detach', 'crm.leads.show', 'crm.tasks.create',
        'inbox.conversations.read', 'inbox.contacts.telegram-link', 'campaigns.audience', 'auto-replies.files'];
    $names = collect(Route::getRoutes())->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/v1/owner/workspaces/{workspace}'))
        ->map(fn ($route): string => Str::after((string) $route->getName(), 'api.v1.owner.'))->reject(fn (string $name): bool => in_array($name, $own, true));

    expect($names)->toBeCollection();
    foreach ($names as $name) {
        expect(Route::has('user.'.$name))->toBeTrue("user.{$name} is not a panel route");
    }
});

it('keeps the store open for reading after the subscription ends', function (): void {
    allowOwnerApiSubscription(false);
    $this->actingAs($this->owner->fresh(), 'web');

    $this->getJson("/api/v1/owner/workspaces/{$this->store->id}")->assertOk()->assertJsonPath('data.subscription_expired', true);
});
