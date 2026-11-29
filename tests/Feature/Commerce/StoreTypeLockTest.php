<?php

use App\Models\Admin;
use App\Models\User;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    StoreOrderSetting::forWorkspace($this->workspace->id);
    $this->config = ['name' => 'Shop', 'primary' => '#0866FF', 'hover' => '#0055D4', 'footer_color' => '#0A2540'];
});

function storeTypeAdmin(array $permissions = ['users.view', 'users.edit']): Admin
{
    $admin = Admin::factory()->create();
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'admin');
        $admin->givePermissionTo($permission);
    }

    return $admin;
}

it('lets the owner choose the store type only once', function (): void {
    $this->actingAs($this->owner)->put(route('user.commerce.storefront.settings'), ['config' => $this->config, 'business_type' => 'referral'])->assertSessionHasNoErrors();
    expect(data_get($this->workspace->fresh()->settings, 'business_type'))->toBe('referral');

    $this->actingAs($this->owner)->put(route('user.commerce.storefront.settings'), ['config' => $this->config, 'business_type' => 'traditional'])->assertSessionHasNoErrors();
    StoreFeatures::flush();

    expect(data_get($this->workspace->fresh()->settings, 'business_type'))->toBe('referral')
        ->and(StoreFeatures::type($this->workspace->id))->toBe('referral');
});

it('shows the store type as locked on the settings page once chosen', function (): void {
    $this->actingAs($this->owner)->get(route('user.commerce.storefront.index'))
        ->assertOk()
        ->assertSee('name="business_type"', false)
        ->assertDontSee('Contact the platform admin to change it.');

    $this->workspace->update(['settings' => [...(array) $this->workspace->settings, 'business_type' => 'referral']]);

    $this->actingAs($this->owner)->get(route('user.commerce.storefront.index'))
        ->assertOk()
        ->assertSee('Contact the platform admin to change it.')
        ->assertSee('data-store-type-locked', false)
        ->assertDontSee('name="business_type"', false);
});

it('lets an admin change a locked store type', function (): void {
    $this->workspace->update(['settings' => [...(array) $this->workspace->settings, 'business_type' => 'referral']]);
    $admin = storeTypeAdmin();

    $this->actingAs($admin, 'admin')->get(route('admin.users.show', $this->owner))
        ->assertOk()
        ->assertSee(route('admin.users.workspaces.business-type', [$this->owner, $this->workspace]), false);

    $this->actingAs($admin, 'admin')
        ->put(route('admin.users.workspaces.business-type', [$this->owner, $this->workspace]), ['business_type' => 'traditional'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(data_get($this->workspace->fresh()->settings, 'business_type'))->toBe('traditional');
});

it('rejects invalid admin store type changes', function (): void {
    $other = User::factory()->create();
    $otherWorkspace = app(WorkspaceResolver::class)->current($other);

    $this->actingAs(storeTypeAdmin(), 'admin')
        ->put(route('admin.users.workspaces.business-type', [$this->owner, $this->workspace]), ['business_type' => 'spaceship'])
        ->assertSessionHasErrors('business_type');

    $this->actingAs(storeTypeAdmin(), 'admin')
        ->put(route('admin.users.workspaces.business-type', [$this->owner, $otherWorkspace]), ['business_type' => 'referral'])
        ->assertNotFound();

    $this->actingAs(storeTypeAdmin(['users.view']), 'admin')
        ->put(route('admin.users.workspaces.business-type', [$this->owner, $this->workspace]), ['business_type' => 'referral'])
        ->assertForbidden();

    expect(data_get($this->workspace->fresh()->settings, 'business_type'))->toBeNull();
});
