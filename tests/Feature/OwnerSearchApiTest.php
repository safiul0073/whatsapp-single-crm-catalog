<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Contacts\Models\Contact;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;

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
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => User::factory()->create()->id]);
    foreach ([$this->store, $this->other] as $store) {
        $contact = Contact::query()->create(['workspace_id' => $store->id, 'name' => 'Maya Denim', 'phone' => '+1555000'.$store->id, 'email' => "maya{$store->id}@example.com"]);
        Customer::query()->create(['workspace_id' => $store->id, 'contact_id' => $contact->id, 'source' => 'website']);
        Order::query()->create(['workspace_id' => $store->id, 'contact_id' => $contact->id, 'number' => 'ORD-77'.$store->id, 'status' => 'paid', 'currency' => 'USD', 'subtotal' => '10', 'total' => '10', 'payment_state' => 'paid']);
        Product::query()->create(['workspace_id' => $store->id, 'name' => 'Denim Jacket', 'slug' => 'denim-jacket', 'sku' => 'DNM-'.$store->id, 'selling_mode' => 'retail']);
    }
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}/search";
});

it('finds orders, products and customers of this store only', function (): void {
    $response = $this->actingAs($this->owner, 'web')->getJson("{$this->url}?q=denim")->assertOk()->assertJsonCount(3, 'data');

    expect(collect($response->json('data'))->pluck('type')->all())->toBe(['orders', 'products', 'customers'])
        ->and(collect($response->json('data'))->every(fn (array $group): bool => count($group['items']) === 1))->toBeTrue()
        ->and($response->getContent())->toContain('ORD-77'.$this->store->id)->not->toContain('ORD-77'.$this->other->id);
});

it('treats wildcards as plain text and needs two letters', function (): void {
    $this->actingAs($this->owner, 'web');
    $this->getJson("{$this->url}?q=%25%25")->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("{$this->url}?q=a")->assertUnprocessable();
});

it('finds nothing a role may not see', function (): void {
    $role = WorkspaceRole::query()->create(['workspace_id' => $this->store->id, 'name' => 'Packer', 'is_system' => false]);
    WorkspaceRolePermission::query()->create(['workspace_id' => $this->store->id, 'workspace_role_id' => $role->id, 'permission_name' => 'commerce.orders.view']);
    $staff = User::factory()->create();
    $this->store->members()->attach($staff, ['workspace_role_id' => $role->id, 'status' => 'active']);
    $this->actingAs($staff->fresh(), 'web');

    $this->getJson("{$this->url}?q=maya")->assertOk()->assertJsonCount(0, 'data');
    $response = $this->getJson("{$this->url}?q=ORD-77")->assertOk()->assertJsonCount(1, 'data');
    expect($response->getContent())->not->toContain('Maya');
});
