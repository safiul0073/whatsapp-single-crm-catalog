<?php

use App\Models\User;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

function categoryHierarchyOwner(): array
{
    Permission::findOrCreate('commerce.view', 'web');
    Permission::findOrCreate('commerce.manage', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo(['commerce.view', 'commerce.manage']);
    $workspace = app(WorkspaceResolver::class)->current($user);

    $make = fn (string $name, ?int $parentId = null): Category => Category::query()->create([
        'workspace_id' => $workspace->id,
        'parent_id' => $parentId,
        'name' => $name,
        'slug' => str($name)->slug()->toString(),
        'is_active' => true,
    ]);

    return [$user, $workspace, $make];
}

it('moves categories under a new parent and to the top level', function (): void {
    [$user, , $make] = categoryHierarchyOwner();
    $men = $make('Men');
    $accessories = $make('Accessories');
    $watches = $make('Watches', $accessories->id);

    $this->actingAs($user)
        ->put(route('user.commerce.categories.hierarchy'), ['moves' => [
            ['id' => $watches->id, 'parent_id' => $men->id],
            ['id' => $accessories->id, 'parent_id' => $men->id],
        ]])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($watches->fresh()->parent_id)->toBe($men->id)
        ->and($accessories->fresh()->parent_id)->toBe($men->id);

    $this->put(route('user.commerce.categories.hierarchy'), ['moves' => [
        ['id' => $watches->id, 'parent_id' => ''],
    ]])->assertSessionHasNoErrors();

    expect($watches->fresh()->parent_id)->toBeNull();
});

it('rejects moving a category inside its own descendant', function (): void {
    [$user, , $make] = categoryHierarchyOwner();
    $kids = $make('Kids');
    $boys = $make('Boys', $kids->id);
    $tops = $make('Tops', $boys->id);

    $this->actingAs($user)
        ->put(route('user.commerce.categories.hierarchy'), ['moves' => [['id' => $kids->id, 'parent_id' => $tops->id]]])
        ->assertSessionHasErrors('moves');

    $this->put(route('user.commerce.categories.update', $kids), ['name' => 'Kids', 'parent_id' => $boys->id, 'is_active' => true])
        ->assertSessionHasErrors('parent_id');

    expect($kids->fresh()->parent_id)->toBeNull();
});

it('rejects categories from another workspace', function (): void {
    [$user, , $make] = categoryHierarchyOwner();
    [, , $makeOther] = categoryHierarchyOwner();
    $mine = $make('Mine');
    $theirs = $makeOther('Theirs');

    $this->actingAs($user)
        ->put(route('user.commerce.categories.hierarchy'), ['moves' => [['id' => $theirs->id, 'parent_id' => $mine->id]]])
        ->assertSessionHasErrors('moves.0.id');

    $this->put(route('user.commerce.categories.hierarchy'), ['moves' => [['id' => $mine->id, 'parent_id' => $theirs->id]]])
        ->assertSessionHasErrors('moves.0.parent_id');

    expect($theirs->fresh()->parent_id)->toBeNull()->and($mine->fresh()->parent_id)->toBeNull();
});

it('renders drag and drop controls on the category page', function (): void {
    [$user, , $make] = categoryHierarchyOwner();
    $make('Men');

    $this->actingAs($user)
        ->get(route('user.commerce.categories.index'))
        ->assertOk()
        ->assertSee('categoryTreeDnd', false)
        ->assertSee('Save structure');
});

it('refreshes the storefront once after saving a new category structure', function (): void {
    [$user, $workspace, $make] = categoryHierarchyOwner();
    $men = $make('Men');
    $winter = $make('Winter');
    $jackets = $make('Jackets');
    Bus::fake([RevalidateStorefront::class]);

    $this->actingAs($user)
        ->put(route('user.commerce.categories.hierarchy'), ['moves' => [
            ['id' => $jackets->id, 'parent_id' => $winter->id],
            ['id' => $winter->id, 'parent_id' => $men->id],
        ]])
        ->assertSessionHasNoErrors();

    Bus::assertDispatchedTimes(RevalidateStorefront::class, 1);
    Bus::assertDispatched(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->workspace === $workspace->id);
});

it('refreshes the storefront when a category is saved or deleted', function (): void {
    [, $workspace, $make] = categoryHierarchyOwner();
    Bus::fake([RevalidateStorefront::class]);

    $winter = $make('Winter');
    $winter->update(['name' => 'Winter Wear']);
    $winter->delete();

    Bus::assertDispatchedTimes(RevalidateStorefront::class, 3);
    Bus::assertDispatched(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->workspace === $workspace->id);
});
