<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\Audience;
use App\Modules\Commerce\Models\Brand;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductType;
use App\Modules\Commerce\Models\VariantPreset;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Categories, brands, audiences, product types and variant options, shared by the classic panel and the owner web app. */
class CatalogSetupService
{
    /**
     * Every category of the store with its full path, for example "Men > Shirts".
     *
     * @return Collection<int, Category>
     */
    public function categories(int $workspaceId): Collection
    {
        $categories = Category::query()->withCount(['products', 'children'])->where('workspace_id', $workspaceId)->get();
        foreach ($categories as $category) {
            $path = [$category->name];
            $parent = $categories->firstWhere('id', $category->parent_id);
            while ($parent) {
                array_unshift($path, $parent->name);
                $parent = $categories->firstWhere('id', $parent->parent_id);
            }
            $category->path = implode(' > ', $path);
        }

        return $categories;
    }

    /** @param  array{name: string, parent_id?: ?int, product_type_id?: ?int, image?: ?string, is_active?: bool}  $data */
    public function createCategory(int $workspaceId, array $data): Category
    {
        return Category::query()->create([
            'workspace_id' => $workspaceId,
            'parent_id' => $data['parent_id'] ?? null,
            'product_type_id' => $data['product_type_id'] ?? null,
            'name' => $data['name'],
            'slug' => Str::slug($data['name']),
            'image' => $data['image'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }

    /** @param  array{name: string, parent_id: ?int, product_type_id: ?int, image?: ?string, is_active: bool}  $data  The image changes only when it is given */
    public function updateCategory(Category $category, array $data): Category
    {
        $parents = $this->parents($category->workspace_id);
        $parents[$category->id] = $data['parent_id'];
        $this->rejectCycle($parents, $category->id, 'parent_id');
        $category->update([...$data, 'slug' => Str::slug($data['name'])]);

        return $category;
    }

    /** @param  list<array{id: int|string, parent_id?: int|string|null}>  $moves */
    public function moveCategories(int $workspaceId, array $moves): void
    {
        $parents = $this->parents($workspaceId);
        $changes = [];
        foreach ($moves as $move) {
            $parentId = isset($move['parent_id']) ? (int) $move['parent_id'] : null;
            $parents[(int) $move['id']] = $parentId;
            $changes[(int) $move['id']] = $parentId;
        }
        foreach (array_keys($changes) as $id) {
            $this->rejectCycle($parents, $id, 'moves');
        }

        DB::transaction(function () use ($changes, $workspaceId): void {
            foreach ($changes as $id => $parentId) {
                Category::query()->where('workspace_id', $workspaceId)->whereKey($id)->update(['parent_id' => $parentId]);
            }
        });
        RevalidateStorefront::dispatch($workspaceId, ['all'])->afterCommit();
    }

    /** @param  class-string<Brand|Audience>  $model */
    public function createTerm(string $model, int $workspaceId, string $name, bool $active = true): Brand|Audience
    {
        return $model::query()->create(['workspace_id' => $workspaceId, 'name' => $name, 'slug' => $this->slug($model, $workspaceId, $name), 'is_active' => $active]);
    }

    /** Renames a brand or audience, also on the products that carry a copy of its name. */
    public function updateTerm(Brand|Audience $term, string $name, bool $active): Brand|Audience
    {
        $term->update(['name' => $name, 'slug' => $this->slug($term::class, $term->workspace_id, $name, $term->id), 'is_active' => $active]);
        $column = $term instanceof Brand ? 'brand' : 'audience';
        Product::query()->where('workspace_id', $term->workspace_id)->where($column.'_id', $term->id)->update([$column => $name]);

        return $term;
    }

    /** Deletes a category, brand or audience that no product uses. */
    public function delete(Category|Brand|Audience $record): void
    {
        [$field, $message] = match (true) {
            $record instanceof Category => ['category', __('Move its products before deleting this category.')],
            $record instanceof Brand => ['brand', __('Move its products before deleting this brand.')],
            default => ['audience', __('Move its products before deleting this audience.')],
        };
        if ($record->products()->exists()) {
            throw ValidationException::withMessages([$field => $message]);
        }
        $record->delete();
    }

    /**
     * Deletes categories, brands or audiences together, or none when a product still uses one of them.
     *
     * @param  class-string<Category|Brand|Audience>  $model
     * @param  array<int, int|string>  $ids
     */
    public function deleteMany(string $model, int $workspaceId, array $ids): int
    {
        $records = $this->records($model, $workspaceId, $ids)->loadCount('products');
        if ($records->contains(fn (Model $record): bool => $record->products_count > 0)) {
            throw ValidationException::withMessages(['ids' => match ($model) {
                Category::class => __('Move products before deleting the selected categories.'),
                Brand::class => __('Move products before deleting the selected brands.'),
                default => __('Move products before deleting the selected audiences.'),
            }]);
        }
        $model::query()->whereKey($records->modelKeys())->delete();
        if ($model === Category::class) {
            RevalidateStorefront::dispatch($workspaceId, ['all']);
        }

        return $records->count();
    }

    /** @param  array<string, mixed>  $data  From ProductTypeRequest::typeData() */
    public function createProductType(int $workspaceId, array $data): ProductType
    {
        return ProductType::query()->create([...$data, 'workspace_id' => $workspaceId, 'slug' => $this->slug(ProductType::class, $workspaceId, $data['name'])]);
    }

    public function deleteProductType(ProductType $type): void
    {
        if ($type->categories()->exists()) {
            throw ValidationException::withMessages(['product_type' => __('Move its categories to another type before deleting this one.')]);
        }
        $type->delete();
    }

    /** @param  array<string, mixed>  $data  From VariantPresetRequest */
    public function savePreset(int $workspaceId, array $data, ?VariantPreset $preset = null): VariantPreset
    {
        $preset ??= new VariantPreset(['workspace_id' => $workspaceId]);
        $preset->fill([
            'name' => $data['name'],
            'sku_suffix' => ($data['sku_suffix'] ?? '') ?: null,
            'price_delta' => (float) ($data['price_delta'] ?? 0),
            'weight' => filled($data['weight'] ?? null) ? (float) $data['weight'] : null,
            'weight_unit' => $data['weight_unit'] ?? 'kg',
            'type' => $data['type'] ?? 'size',
            'values' => $data['values'] ?? [],
            'is_active' => (bool) ($data['is_active'] ?? true),
        ])->save();

        return $preset;
    }

    /**
     * The store's records with these ids. Any id of another store answers 404.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @param  array<int, int|string>  $ids
     * @return Collection<int, T>
     */
    public function records(string $model, int $workspaceId, array $ids): Collection
    {
        $uniqueIds = collect($ids)->map(fn (int|string $id): int => (int) $id)->unique()->values();
        $records = $model::query()->where('workspace_id', $workspaceId)->whereIn('id', $uniqueIds)->get();
        abort_unless($records->count() === $uniqueIds->count(), 404);

        return $records;
    }

    /** @return array<int, int|null> */
    private function parents(int $workspaceId): array
    {
        return Category::query()->where('workspace_id', $workspaceId)->pluck('parent_id', 'id')
            ->map(fn ($parentId): ?int => $parentId === null ? null : (int) $parentId)->all();
    }

    /** @param  array<int, int|null>  $parents */
    private function rejectCycle(array $parents, int $id, string $field): void
    {
        $seen = [];
        $current = $parents[$id] ?? null;
        while ($current !== null) {
            if ($current === $id || isset($seen[$current])) {
                throw ValidationException::withMessages([$field => __('A category cannot be placed inside its own sub-category.')]);
            }
            $seen[$current] = true;
            $current = $parents[$current] ?? null;
        }
    }

    private function slug(string $model, int $workspaceId, string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'item';
        $slug = $base;
        $suffix = 2;
        while ($model::query()->where('workspace_id', $workspaceId)->where('slug', $slug)->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
