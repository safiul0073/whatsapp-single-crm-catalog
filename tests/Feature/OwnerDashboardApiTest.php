<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sanctum.stateful' => ['owner.test']]);
    $this->withHeader('Origin', 'https://owner.test');
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn(true);
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);

    $this->owner = User::factory()->create()->fresh();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id]);
    foreach (['10.10', '20.20'] as $total) {
        Order::query()->create(['workspace_id' => $this->store->id, 'number' => 'ORD-'.Str::random(6), 'status' => 'paid', 'currency' => 'USD', 'subtotal' => $total, 'total' => $total, 'payment_state' => 'paid']);
    }
});

it('reports sales for the chosen range', function (): void {
    $this->actingAs($this->owner, 'web')->getJson("/api/v1/owner/workspaces/{$this->store->id}/dashboard?range=7d")
        ->assertOk()
        ->assertJsonPath('data.range', '7d')
        ->assertJsonPath('data.orders.count', 2)
        ->assertJsonPath('data.orders.sales', 'USD 30.30')
        ->assertJsonCount(7, 'data.orders.series.labels');
});

it('hides money from staff who may only see orders', function (): void {
    $role = WorkspaceRole::query()->create(['workspace_id' => $this->store->id, 'name' => 'Packer', 'is_system' => false]);
    WorkspaceRolePermission::query()->create(['workspace_id' => $this->store->id, 'workspace_role_id' => $role->id, 'permission_name' => 'commerce.orders.view']);
    $staff = User::factory()->create();
    $this->store->members()->attach($staff, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);

    $response = $this->actingAs($staff->fresh(), 'web')->getJson("/api/v1/owner/workspaces/{$this->store->id}/dashboard")
        ->assertOk()
        ->assertJsonPath('data.orders.count', 2)
        ->assertJsonPath('data.orders.sales', null)
        ->assertJsonPath('data.customers', null)
        ->assertJsonMissingPath('data.orders.series.sales');
    expect($response->getContent())->not->toContain('30.30')->not->toContain('20.20');
});
