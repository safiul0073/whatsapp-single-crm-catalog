<?php

use App\Models\User;
use App\Modules\PlansSubscriptions\Services\PlanFeatureGate;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Mail\TeamInvitationMail;
use App\Modules\Workspaces\Mail\TeamMemberWelcomeMail;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use App\Modules\Workspaces\Services\TeamManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sanctum.stateful' => ['owner.test']]);
    $this->withHeader('Origin', 'https://owner.test');
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn(true);
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);
    Mail::fake();
    $this->owner = User::factory()->create()->fresh();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id]);
    $this->role = WorkspaceRole::query()->create(['workspace_id' => $this->store->id, 'name' => 'Packer', 'is_system' => false]);
    $this->member = User::factory()->create(['email' => 'member@example.com']);
    $this->store->members()->attach($this->member, ['workspace_role_id' => $this->role->id, 'status' => 'active']);
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}/team";
    $this->actingAs($this->owner, 'web');
});

it('shows people, roles, permissions and seats without invitation secrets', function (): void {
    $this->postJson("{$this->url}/invite", ['email' => 'new@example.com', 'role' => $this->role->id])->assertCreated();
    Mail::assertQueued(TeamInvitationMail::class);

    $response = $this->getJson($this->url)->assertOk()
        ->assertJsonPath('data.members.0.email', 'member@example.com')
        ->assertJsonPath('data.members.0.can_edit_details', true)
        ->assertJsonPath('data.invitations.0.email', 'new@example.com')
        ->assertJsonPath('data.seats.used', 2);
    expect(collect($response->json('data.roles'))->firstWhere('id', $this->role->id)['members_count'])->toBe(1)
        ->and($response->getContent())->not->toContain($this->store->invitations()->value('token'))
        ->and(collect($response->json('data.permission_groups'))->flatMap(fn ($group) => array_column($group['permissions'], 'name')))
        ->toContain('commerce.orders.view')->not->toContain('team.manage');
});

it('is closed to staff, even with every other permission', function (): void {
    WorkspaceRolePermission::query()->create(['workspace_id' => $this->store->id, 'workspace_role_id' => $this->role->id, 'permission_name' => 'team.manage']);
    $this->flushSession();
    $this->actingAs($this->member->fresh(), 'web');

    $this->getJson($this->url)->assertForbidden();
    $this->postJson("{$this->url}/roles", ['name' => 'Boss'])->assertForbidden();
    $this->putJson("{$this->url}/roles/{$this->role->id}/permissions", ['permissions' => ['commerce.orders.view']])->assertForbidden();
});

it('adds, changes and removes a member', function (): void {
    $other = WorkspaceRole::query()->create(['workspace_id' => $this->store->id, 'name' => 'Seller', 'is_system' => false]);
    $person = ['first_name' => 'Ada', 'last_name' => 'Ray', 'email' => 'ada@example.com', 'password' => 'password123', 'role' => $this->role->id];

    $this->postJson($this->url, $person)->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->postJson($this->url, [...$person, 'password_confirmation' => 'password123'])->assertCreated();
    Mail::assertQueued(TeamMemberWelcomeMail::class);
    $ada = User::query()->where('email', 'ada@example.com')->sole();

    $this->putJson("{$this->url}/{$ada->id}", ['first_name' => 'Adele', 'role' => $other->id])->assertOk();
    expect($ada->fresh()->first_name)->toBe('Adele')
        ->and($this->store->members()->find($ada->id)->pivot->workspace_role_id)->toBe($other->id);

    $this->deleteJson("{$this->url}/{$ada->id}")->assertOk();
    expect($this->store->members()->whereKey($ada->id)->exists())->toBeFalse()->and($ada->fresh())->not->toBeNull();
});

it('never changes the login of someone who also has another store', function (): void {
    Workspace::query()->create(['name' => 'Theirs', 'slug' => 'theirs', 'status' => 'active', 'owner_id' => $this->member->id]);
    $other = WorkspaceRole::query()->create(['workspace_id' => $this->store->id, 'name' => 'Seller', 'is_system' => false]);

    $this->getJson($this->url)->assertJsonPath('data.members.0.can_edit_details', false);
    $this->putJson("{$this->url}/{$this->member->id}", ['email' => 'stolen@example.com', 'first_name' => 'X', 'role' => $other->id])->assertOk();

    expect($this->member->fresh()->email)->toBe('member@example.com')
        ->and($this->store->members()->find($this->member->id)->pivot->workspace_role_id)->toBe($other->id);
});

it('cannot reach people, roles or invitations of another store', function (): void {
    $elsewhere = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => User::factory()->create()->id]);
    $role = WorkspaceRole::query()->create(['workspace_id' => $elsewhere->id, 'name' => 'Theirs', 'is_system' => false]);
    $stranger = User::factory()->create();
    $elsewhere->members()->attach($stranger, ['workspace_role_id' => $role->id, 'status' => 'active']);
    $invitation = $elsewhere->invitations()->create(['email' => 'x@example.com', 'workspace_role_id' => $role->id, 'token' => 'secret', 'invited_by' => $elsewhere->owner_id, 'expires_at' => now()->addDay()]);

    $this->putJson("{$this->url}/{$stranger->id}", ['first_name' => 'X'])->assertNotFound();
    $this->deleteJson("{$this->url}/{$stranger->id}")->assertNotFound();
    $this->putJson("{$this->url}/roles/{$role->id}/permissions", ['permissions' => []])->assertNotFound();
    $this->deleteJson("{$this->url}/roles/{$role->id}")->assertNotFound();
    $this->postJson("{$this->url}/invitations/{$invitation->id}/resend")->assertNotFound();
    $this->deleteJson("{$this->url}/invitations/{$invitation->id}")->assertNotFound();
    $this->postJson("{$this->url}/invite", ['email' => 'y@example.com', 'role' => $role->id])->assertUnprocessable();
});

it('says when the plan has no free seats, but lets an open invitation be sent anew', function (): void {
    $this->partialMock(TeamManagementService::class)->shouldReceive('seatLimit')->andReturn(2);
    $this->postJson("{$this->url}/invite", ['email' => 'new@example.com', 'role' => $this->role->id])->assertCreated();

    $this->postJson("{$this->url}/invite", ['email' => 'third@example.com', 'role' => $this->role->id])->assertUnprocessable()->assertJsonValidationErrors('seats');
    $this->postJson("{$this->url}/invite", ['email' => 'new@example.com', 'role' => $this->role->id])->assertCreated();
    expect($this->store->invitations()->count())->toBe(1);
});

it('adds roles with unique names and protects roles in use', function (): void {
    $this->postJson("{$this->url}/roles", ['name' => 'Packer'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $id = $this->postJson("{$this->url}/roles", ['name' => 'Seller'])->assertCreated()->json('data.id');
    $this->putJson("{$this->url}/roles/{$id}/permissions", ['permissions' => ['commerce.orders.view']])->assertOk();
    $this->putJson("{$this->url}/roles/{$id}/permissions", ['permissions' => ['team.manage']])->assertUnprocessable();
    expect(WorkspaceRolePermission::query()->where('workspace_role_id', $id)->pluck('permission_name')->all())->toBe(['commerce.orders.view']);

    $this->deleteJson("{$this->url}/roles/{$this->role->id}")->assertUnprocessable();
    $this->postJson("{$this->url}/invite", ['email' => 'new@example.com', 'role' => $id])->assertCreated();
    $this->deleteJson("{$this->url}/roles/{$id}")->assertUnprocessable();
    $this->deleteJson("{$this->url}/invitations/{$this->store->invitations()->value('id')}")->assertOk();
    $this->deleteJson("{$this->url}/roles/{$id}")->assertOk();
});

it('keeps permissions the plan hides when a role is saved', function (): void {
    WorkspaceRolePermission::query()->create(['workspace_id' => $this->store->id, 'workspace_role_id' => $this->role->id, 'permission_name' => 'commerce.products.view']);
    $gate = Mockery::mock(PlanFeatureGate::class);
    $gate->shouldReceive('deniedFeatureLabel')->andReturn(null);
    $gate->shouldReceive('includesPermission')->andReturnUsing(fn (int $store, string $permission): bool => $permission !== 'commerce.products.view');
    app()->instance(PlanFeatureGate::class, $gate);

    expect(collect($this->getJson($this->url)->json('data.roles'))->firstWhere('id', $this->role->id)['permissions'])->toBe([]);
    $this->putJson("{$this->url}/roles/{$this->role->id}/permissions", ['permissions' => ['commerce.orders.view']])->assertOk();
    expect(WorkspaceRolePermission::query()->where('workspace_role_id', $this->role->id)->pluck('permission_name')->all())
        ->toEqualCanonicalizing(['commerce.orders.view', 'commerce.products.view']);
});
