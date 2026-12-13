<?php

namespace App\Modules\Commerce\Storefront\Console;

use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\StorefrontMenu;
use App\Modules\Commerce\Storefront\Services\CmsService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class SeasonalCategories extends Command
{
    private const SEASONS = ['winter' => 'Winter', 'summer' => 'Summer'];

    protected $signature = 'commerce:seasonal-categories {workspace? : Only this workspace} {--dry-run : Show what would be created}';

    protected $description = 'Create Winter and Summer main categories with a copy of the category tree and add them to the header menu';

    private int $created = 0;

    public function handle(CmsService $cms): int
    {
        $workspaces = Workspace::query()->when($this->argument('workspace'), fn ($q, $id) => $q->whereKey($id))->get();
        if ($workspaces->isEmpty()) {
            $this->error('Workspace not found.');

            return self::FAILURE;
        }

        foreach ($workspaces as $workspace) {
            $this->created = 0;
            DB::transaction(function () use ($workspace, $cms): void {
                $all = Category::query()->where('workspace_id', $workspace->id)->get();
                $source = $all->filter(fn (Category $c): bool => $c->is_active)
                    ->reject(fn (Category $c): bool => $c->parent_id === null && array_key_exists($c->slug, self::SEASONS));
                $seasonIds = $all->whereNull('parent_id')->whereIn('slug', array_keys(self::SEASONS))->pluck('id')->all();
                $source = $source->reject(fn (Category $c): bool => $this->isUnder($c, $seasonIds, $all));

                foreach (self::SEASONS as $slug => $name) {
                    $root = $this->findOrCreate($workspace->id, null, $name, $slug, []);
                    $this->copyChildren($workspace->id, $source, null, $root, $slug);
                }
                if (! $this->option('dry-run')) {
                    $this->addMenuLinks($workspace->id, $cms);
                }
            });
            if (! $this->option('dry-run')) {
                try {
                    RevalidateStorefront::dispatchSync($workspace->id, ['all']);
                } catch (Throwable $e) {
                    $this->warn("Workspace {$workspace->id}: storefront cache not refreshed ({$e->getMessage()}).");
                }
            }
            $this->info(sprintf('Workspace %d: %d categor%s %s.', $workspace->id, $this->created, $this->created === 1 ? 'y' : 'ies', $this->option('dry-run') ? 'would be created' : 'created'));
        }

        return self::SUCCESS;
    }

    /** @param Collection<int, Category> $source */
    private function copyChildren(int $workspaceId, Collection $source, ?int $sourceParentId, ?Category $target, string $prefix): void
    {
        foreach ($source->where('parent_id', $sourceParentId) as $category) {
            $slug = $prefix.'-'.$category->slug;
            $copy = $this->findOrCreate($workspaceId, $target, $category->name, $slug, [
                'product_type_id' => $category->product_type_id,
                'image' => $category->image,
            ]);
            $this->copyChildren($workspaceId, $source, $category->id, $copy, $prefix);
        }
    }

    /** @param array<string, mixed> $extra */
    private function findOrCreate(int $workspaceId, ?Category $parent, string $name, string $slug, array $extra): ?Category
    {
        $existing = Category::query()->where('workspace_id', $workspaceId)->where('slug', $slug)->first();
        if ($existing) {
            return $existing;
        }
        $this->created++;
        $this->line(($this->option('dry-run') ? '[dry-run] ' : '').$slug);
        if ($this->option('dry-run')) {
            return null;
        }

        return Category::query()->create([
            'workspace_id' => $workspaceId, 'parent_id' => $parent?->id,
            'name' => $name, 'slug' => $slug, 'is_active' => true, ...$extra,
        ]);
    }

    /**
     * @param  array<int, int>  $rootIds
     * @param  Collection<int, Category>  $all
     */
    private function isUnder(Category $category, array $rootIds, Collection $all): bool
    {
        $parentId = $category->parent_id;
        for ($depth = 0; $parentId !== null && $depth < 20; $depth++) {
            if (in_array($parentId, $rootIds, true)) {
                return true;
            }
            $parentId = $all->firstWhere('id', $parentId)?->parent_id;
        }

        return false;
    }

    private function addMenuLinks(int $workspaceId, CmsService $cms): void
    {
        foreach (['header', 'mobile'] as $slot) {
            $menu = StorefrontMenu::query()->firstOrNew(['workspace_id' => $workspaceId, 'slot' => $slot]);
            $items = $menu->exists ? (array) $menu->items : $cms->defaultMenuItems($slot);
            $hrefs = array_map(fn (array $item): string => strtolower((string) ($item['href'] ?? '')), $items);
            $new = [];
            foreach (self::SEASONS as $slug => $name) {
                if (! in_array('/category/'.$slug, $hrefs, true)) {
                    $new[] = ['label' => $name, 'href' => '/category/'.$slug, 'mega' => 'none', 'badge' => '', 'children' => []];
                }
            }
            if ($new === []) {
                continue;
            }
            $brand = array_search('/products', $hrefs, true);
            $at = $brand === false ? 0 : $brand + 1;
            array_splice($items, $at, 0, $new);
            $menu->items = $items;
            $menu->save();
        }
    }
}
