<?php

use App\Models\User;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\StorefrontMenu;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

function seasonalWorkspaceId(): int
{
    $workspace = app(WorkspaceResolver::class)->current(User::factory()->create());
    $make = fn (string $name, string $slug, ?int $parentId = null): Category => Category::query()->create([
        'workspace_id' => $workspace->id, 'parent_id' => $parentId, 'name' => $name, 'slug' => $slug, 'is_active' => true,
    ]);
    $men = $make('Men', 'men');
    $tops = $make('Tops', 'men-tops', $men->id);
    $make('Polos', 'men-tops-polos', $tops->id);
    $make('Accessories', 'accessories');

    return $workspace->id;
}

it('copies the category tree under Winter and Summer and is idempotent', function (): void {
    $id = seasonalWorkspaceId();
    Bus::fake([RevalidateStorefront::class]);

    $this->artisan('commerce:seasonal-categories', ['workspace' => $id])->assertSuccessful();
    Bus::assertDispatchedSync(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->workspace === $id && $job->tags === ['all']);
    $this->artisan('commerce:seasonal-categories', ['workspace' => $id])->assertSuccessful();

    $slugs = Category::query()->where('workspace_id', $id)->pluck('slug');
    expect($slugs)->toHaveCount(4 + 2 * 5)
        ->and($slugs)->toContain('winter', 'summer', 'winter-men-tops-polos', 'summer-accessories');

    $polos = Category::query()->where('workspace_id', $id)->where('slug', 'summer-men-tops-polos')->first();
    expect($polos->parent->slug)->toBe('summer-men-tops')
        ->and($polos->parent->parent->parent->slug)->toBe('summer')
        ->and(Category::query()->where('slug', 'men')->value('parent_id'))->toBeNull();

    $header = StorefrontMenu::query()->where('workspace_id', $id)->where('slot', 'header')->first();
    $hrefs = collect($header->items)->pluck('href');
    expect($hrefs->filter(fn ($h) => in_array($h, ['/category/winter', '/category/summer'], true)))->toHaveCount(2)
        ->and($hrefs->search('/category/winter'))->toBe($hrefs->search('/products') + 1);
});

it('changes nothing on a dry run', function (): void {
    $id = seasonalWorkspaceId();

    $this->artisan('commerce:seasonal-categories', ['workspace' => $id, '--dry-run' => true])->assertSuccessful();

    expect(Category::query()->where('workspace_id', $id)->count())->toBe(4)
        ->and(StorefrontMenu::query()->where('workspace_id', $id)->exists())->toBeFalse();
});
