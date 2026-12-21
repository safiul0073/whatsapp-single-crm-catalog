@php
    $canManage = auth()->user()->can('commerce.products.manage');
    $tabs = [
        'all' => ['label' => __('All'), 'key' => 'total'],
        'out' => ['label' => __('Out of stock'), 'key' => 'out'],
        'low' => ['label' => __('Low stock'), 'key' => 'low'],
        'in' => ['label' => __('In stock'), 'key' => 'in'],
    ];
    $kindLabels = ['wholesale' => __('Wholesale'), 'retail' => __('Retail'), 'both' => __('Not sorted')];
    $kindIcons = ['wholesale' => 'ph-package', 'retail' => 'ph-t-shirt', 'both' => 'ph-warning-circle'];
@endphp
<x-layouts.user :title="__('Inventory')">
    <div
        class="space-y-3"
        x-data="commerceInventory(@js(['mode' => $filters['mode'], 'summary' => $summary, 'threshold' => $threshold, 'labels' => ['discardTitle' => __('Discard unsaved changes?'), 'discard' => __('You changed stock for some sizes but did not save. Closing now will throw those changes away.'), 'discardButton' => __('Discard changes'), 'keepEditing' => __('Keep editing'), 'cancel' => __('Cancel'), 'removeColorTitle' => __('Remove :color?'), 'removeColorButton' => __('Remove'), 'removeColorConfirm' => __('Its :variants sizes (:units units in stock) will no longer be sold. Sizes with past orders are archived to keep order history.'), 'removeColorDirty' => __('Your unsaved stock changes will be lost.'), 'removeColorError' => __('Could not remove this color'), 'historyError' => __('Could not load the stock history.'), 'productError' => __('Could not load this product.'), 'saved' => __('Stock updated'), 'saveError' => __('Could not update stock'), 'moveRetailDirty' => __('Save or reset your stock changes before moving sizes to retail.'), 'moveRetailError' => __('Could not move these sizes to retail')]]))"
        @inventory-updated.window="onUpdated($event)"
    >
        <header class="flex flex-col gap-2 lg:flex-row lg:items-center lg:justify-between">
            <div>
                <h1 class="text-xl font-bold leading-tight text-title">{{ __('Inventory') }}</h1>
                <p class="text-xs text-body">{{ __('See what is running out and update stock for every size and color in one place.') }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if (count($kindTabs) > 1)
                    <nav class="app-card flex max-w-full flex-wrap items-center gap-0.5 p-0.5" aria-label="{{ __('Product kind') }}" data-kind-tabs>
                        @foreach ([null, ...$kindTabs] as $kind)
                            <a href="{{ route('user.commerce.inventory.index', array_filter(['mode' => $kind, 'status' => $filters['status'] === 'all' ? null : $filters['status'], 'q' => $filters['q'] ?: null, 'category_id' => $filters['category_id']])) }}"
                               @class(['inline-flex h-8 items-center gap-1.5 rounded-sm px-2.5 text-sm font-semibold transition', 'bg-primary/10 text-primary' => $filters['mode'] === $kind, 'text-body hover:text-primary' => $filters['mode'] !== $kind])
                               @if ($filters['mode'] === $kind) aria-current="page" @endif data-kind-tab="{{ $kind ?? 'all' }}">
                                <i class="ph {{ $kind ? $kindIcons[$kind] : 'ph-stack' }}"></i>
                                {{ $kind ? $kindLabels[$kind] : __('All products') }}
                                <span class="rounded-full bg-neutral-100 px-1.5 text-xs font-medium text-body">{{ number_format($kind ? ($kindCounts[$kind] ?? 0) : array_sum($kindCounts)) }}</span>
                            </a>
                        @endforeach
                    </nav>
                @endif
                <x-ui.button variant="outline" size="sm" href="{{ route('user.commerce.products.index') }}"><i class="ph ph-package"></i> {{ __('Products') }}</x-ui.button>
            </div>
        </header>

        <section class="grid grid-cols-2 gap-2 lg:grid-cols-4" aria-label="{{ __('Stock summary') }}">
            <a href="{{ route('user.commerce.inventory.index', array_filter(['mode' => $filters['mode'], 'status' => 'out'])) }}" @class(['app-card flex items-center gap-2.5 px-3 py-2 transition hover:border-error', 'ring-2 ring-error/40' => $filters['status'] === 'out'])>
                <span class="grid h-8 w-8 shrink-0 place-items-center rounded-md bg-error/10 text-base text-error"><i class="ph ph-prohibit"></i></span>
                <span>
                    <span class="block text-xs leading-tight font-medium text-body">{{ __('Out of stock') }}</span>
                    <span class="block text-lg leading-tight font-bold text-error" x-text="summary.out.toLocaleString()">{{ number_format($summary['out']) }}</span>
                </span>
            </a>
            <a href="{{ route('user.commerce.inventory.index', array_filter(['mode' => $filters['mode'], 'status' => 'low'])) }}" @class(['app-card flex items-center gap-2.5 px-3 py-2 transition hover:border-warning', 'ring-2 ring-warning/40' => $filters['status'] === 'low'])>
                <span class="grid h-8 w-8 shrink-0 place-items-center rounded-md bg-warning/10 text-base text-warning"><i class="ph ph-warning"></i></span>
                <span>
                    <span class="block text-xs leading-tight font-medium text-body">{{ __('Low stock') }}</span>
                    <span class="block text-lg leading-tight font-bold text-warning" x-text="summary.low.toLocaleString()">{{ number_format($summary['low']) }}</span>
                </span>
            </a>
            <a href="{{ route('user.commerce.inventory.index', array_filter(['mode' => $filters['mode'], 'status' => 'in'])) }}" @class(['app-card flex items-center gap-2.5 px-3 py-2 transition hover:border-success', 'ring-2 ring-success/40' => $filters['status'] === 'in'])>
                <span class="grid h-8 w-8 shrink-0 place-items-center rounded-md bg-success/10 text-base text-success"><i class="ph ph-check-circle"></i></span>
                <span>
                    <span class="block text-xs leading-tight font-medium text-body">{{ __('In stock') }}</span>
                    <span class="block text-lg leading-tight font-bold text-title" x-text="summary.in.toLocaleString()">{{ number_format($summary['in']) }}</span>
                </span>
            </a>
            <div class="app-card flex items-center gap-2.5 px-3 py-2">
                <span class="grid h-8 w-8 shrink-0 place-items-center rounded-md bg-primary/10 text-base text-primary"><i class="ph ph-stack"></i></span>
                <span>
                    <span class="block text-xs leading-tight font-medium text-body">{{ match ($filters['mode']) { 'wholesale' => __('Wholesale units on hand'), 'retail' => __('Retail units on hand'), default => __('Total units on hand') } }}</span>
                    <span class="block text-lg leading-tight font-bold text-title" x-text="summary.units.toLocaleString()">{{ number_format($summary['units']) }}</span>
                </span>
            </div>
        </section>

        <section class="app-card overflow-hidden">
            <div class="flex flex-col gap-2 border-b border-border-soft px-3 py-2 2xl:flex-row 2xl:items-center 2xl:justify-between">
                <nav class="flex flex-wrap items-center gap-0.5 rounded-md bg-section p-0.5" aria-label="{{ __('Stock status') }}">
                    @foreach ($tabs as $key => $tab)
                        <a href="{{ route('user.commerce.inventory.index', array_filter(['mode' => $filters['mode'], 'status' => $key === 'all' ? null : $key, 'q' => $filters['q'] ?: null, 'category_id' => $filters['category_id']])) }}"
                           @class(['inline-flex items-center gap-1.5 rounded-sm px-2.5 py-1 text-sm font-medium transition', 'bg-neutral-0 text-primary shadow-sm' => $filters['status'] === $key, 'text-body hover:text-primary' => $filters['status'] !== $key])
                           @if ($filters['status'] === $key) aria-current="page" @endif>
                            {{ $tab['label'] }}
                            <span class="rounded-full bg-neutral-100 px-1.5 text-xs text-title" x-text="summary.{{ $tab['key'] }}">{{ $summary[$tab['key']] }}</span>
                        </a>
                    @endforeach
                </nav>
                <form method="GET" action="{{ route('user.commerce.inventory.index') }}" class="grid grid-cols-[1fr_auto] items-center gap-2 sm:flex sm:flex-nowrap">
                    @if ($filters['mode'])
                        <input type="hidden" name="mode" value="{{ $filters['mode'] }}">
                    @endif
                    @if ($filters['status'] !== 'all')
                        <input type="hidden" name="status" value="{{ $filters['status'] }}">
                    @endif
                    <label class="sr-only" for="inventory-search">{{ __('Search products or SKU') }}</label>
                    <div class="relative w-full sm:w-64"><i class="ph ph-magnifying-glass pointer-events-none absolute top-1/2 left-3.5 -translate-y-1/2 text-base text-neutral-400"></i><input id="inventory-search" type="search" name="q" value="{{ $filters['q'] }}" class="form-input input-search !h-8 !py-0 text-sm" placeholder="{{ __('Search product or SKU') }}"></div>
                    <label class="sr-only" for="inventory-category">{{ __('Category') }}</label>
                    <div class="col-span-2 row-start-2 w-full sm:w-52"><select id="inventory-category" name="category_id" class="form-input !h-8 !py-0 text-sm" @change="$el.form.submit()">
                        <option value="">{{ __('All categories') }}</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" @selected($filters['category_id'] === $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select></div>
                    <button type="submit" class="btn btn-sm btn-outline"><i class="ph ph-magnifying-glass"></i> {{ __('Search') }}</button>
                </form>
            </div>

            <p class="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-border-soft bg-section/60 px-3 py-1 text-xs text-body">
                <i class="ph ph-info text-sm"></i>
                {{ __('Low stock means :count units or fewer.', ['count' => $threshold]) }}
                @can('commerce.orders.settings')
                    <a href="{{ route('user.commerce.orders.settings') }}" class="font-medium text-primary hover:underline">{{ __('Change') }}</a>
                @endcan
                <span class="w-full sm:ml-auto sm:w-auto">{{ __('Reserved = held for unpaid orders. Available = what shoppers can still buy.') }}@if ($filters['mode'] !== 'retail') {{ __('Pack = one full size set of a color.') }}@endif</span>
            </p>

            @if ($products->isEmpty())
                <div class="px-3 py-8 text-center">
                    <span class="mx-auto grid h-14 w-14 place-items-center rounded-full bg-section text-2xl text-neutral-300"><i class="ph ph-package"></i></span>
                    <p class="mt-3 font-semibold text-title">{{ __('No products match these filters') }}</p>
                    <p class="mt-1 text-sm text-body">{{ __('Try another tab or clear the search.') }}</p>
                </div>
            @else
                <div class="grid grid-cols-2 gap-2 p-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-7">
                    @foreach ($products as $product)
                        @php
                            $packs = $packStock[$product->id] ?? null;
                            $units = (int) $product->variants->sum('stock_quantity');
                            $outCount = $product->variants->where('stock_quantity', '<=', 0)->count();
                            $lowCount = $product->variants->filter(fn ($v) => $v->stock_quantity > 0 && $v->stock_quantity <= $threshold)->count();
                        @endphp
                        <button type="button"
                                @class(['app-card group flex flex-col overflow-hidden text-left transition hover:border-primary hover:shadow-md', 'border-error/50' => $outCount > 0])
                                @click="openProduct(@js(route('user.commerce.inventory.product', $product)))"
                                data-inventory-product="{{ $product->id }}">
                            <span class="relative block aspect-square w-full overflow-hidden bg-section">
                                @if ($product->primaryMedia)
                                    <img src="{{ $product->primaryMedia->url }}" alt="{{ $product->name }}" class="absolute inset-0 h-full w-full object-cover" loading="lazy">
                                @else
                                    <span class="grid h-full w-full place-items-center text-4xl text-neutral-300"><i class="ph ph-t-shirt"></i></span>
                                @endif
                                <span class="absolute top-2 left-2 flex flex-wrap gap-1">
                                    @if ($outCount > 0)
                                        <span class="rounded-md bg-error px-1.5 py-0.5 text-[11px] font-semibold text-neutral-0">{{ trans_choice(':count out|:count out', $outCount) }}</span>
                                    @endif
                                    @if ($lowCount > 0)
                                        <span class="rounded-md bg-warning px-1.5 py-0.5 text-[11px] font-semibold text-neutral-0">{{ trans_choice(':count low|:count low', $lowCount) }}</span>
                                    @endif
                                </span>
                                @if (! $filters['mode'] && count($kindTabs) > 1)
                                    <span class="absolute bottom-2 left-2 inline-flex items-center gap-1 rounded-md bg-neutral-0 px-1.5 py-0.5 text-[11px] font-semibold text-title shadow-sm" data-kind-badge="{{ $product->selling_mode }}"><i class="ph {{ $kindIcons[$product->selling_mode] ?? 'ph-package' }}"></i> {{ $kindLabels[$product->selling_mode] ?? $product->selling_mode }}</span>
                                @endif
                            </span>
                            <span class="block px-2.5 py-2">
                                <span class="block truncate text-sm font-semibold text-title group-hover:text-primary" title="{{ $product->name }}">{{ $product->name }}</span>
                                <span class="mt-0.5 flex flex-wrap items-center justify-between gap-x-2 text-xs text-body">
                                    <span>{{ trans_choice(':count variant|:count variants', $product->variants->count()) }}</span>
                                    <span class="font-semibold text-title">{{ __(':count in stock', ['count' => number_format($units)]) }}</span>
                                </span>
                                @if ($packs)
                                    <span class="mt-0.5 flex flex-wrap items-center justify-between gap-x-2 text-xs" data-pack-stock>
                                        <span @class(['font-semibold', 'text-primary' => $packs['packs'] > 0, 'text-error' => $packs['packs'] === 0])>{{ trans_choice(':count full pack|:count full packs', $packs['packs']) }}</span>
                                        @if ($packs['broken'] > 0)
                                            <span class="text-warning">{{ trans_choice(':count color short|:count colors short', $packs['broken']) }}</span>
                                        @endif
                                    </span>
                                @elseif ($product->retail_source_product_id)
                                    <span class="mt-0.5 block truncate text-xs font-medium text-primary">{{ __('Moved from wholesale') }}</span>
                                @endif
                            </span>
                        </button>
                    @endforeach
                </div>
                <x-tables.pagination :paginator="$products" />
            @endif
        </section>

        <x-ui.drawer id="inventory-product-drawer" size="lg" :title="__('Inventory by Color & Size')">
            <div class="space-y-2 sm:pr-3">
                <div class="flex items-start justify-between gap-3">
                    <p class="text-base font-semibold text-title" x-text="product.name"></p>
                    <a x-show="product.edit_url" :href="product.edit_url" class="inline-flex shrink-0 items-center gap-1 text-xs font-medium text-primary hover:underline"><i class="ph ph-pencil-simple"></i> {{ __('Product editor') }}</a>
                </div>
                <p class="text-sm text-body" x-show="product.loading"><i class="ph ph-spinner animate-spin"></i> {{ __('Loading…') }}</p>
                <p class="text-sm text-error" x-show="product.error" x-text="product.error"></p>
                <p class="text-sm text-body" x-show="! product.loading && ! product.error && ! product.colors.length" x-cloak>{{ __('This product has no color or size variants yet.') }}</p>
                <template x-if="! product.loading && ! product.error && product.colors.length">
                    <div class="space-y-2">
                        <div class="flex flex-wrap items-center gap-2 text-xs">
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-primary/10 px-2.5 py-1 font-semibold text-primary"><i class="ph ph-stack"></i> <span x-text="grandTotal().toLocaleString()"></span> {{ __('units') }}</span>
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-primary/10 px-2.5 py-1 font-semibold text-primary" x-show="hasPacks()"><i class="ph ph-package"></i> <span x-text="totalPacks().toLocaleString()"></span> {{ __('full packs') }}</span>
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-section px-2.5 py-1 font-semibold text-title" x-show="product.selling_mode === 'retail'"><i class="ph ph-t-shirt"></i> {{ __('Retail, sold per piece') }}</span>
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-error/10 px-2.5 py-1 font-semibold text-error" x-show="outCount()"><i class="ph ph-prohibit"></i> <span x-text="outCount()"></span> {{ __('out') }}</span>
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-warning/10 px-2.5 py-1 font-semibold text-warning" x-show="lowCount()"><i class="ph ph-warning"></i> <span x-text="lowCount()"></span> {{ __('low') }}</span>
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-success/10 px-2.5 py-1 font-semibold text-success" x-show="! outCount() && ! lowCount()"><i class="ph ph-check-circle"></i> {{ __('All sizes in stock') }}</span>
                            @if ($canManage)
                                <form class="ml-auto flex items-center gap-1.5" @submit.prevent="setAll()">
                                    <label for="inventory-bulk-value" class="whitespace-nowrap text-body">{{ __('Set all to') }}</label>
                                    <input id="inventory-bulk-value" type="number" min="0" max="100000" inputmode="numeric" class="form-input form-input-sm w-20 text-center tabular-nums" x-model="bulkValue" :disabled="product.saving">
                                    <button type="submit" class="btn btn-sm btn-outline" :disabled="product.saving || bulkValue === ''">{{ __('Apply') }}</button>
                                </form>
                            @endif
                        </div>

                        <div class="overflow-x-auto rounded-lg border border-border-soft shadow-sm">
                            <table class="w-full border-separate border-spacing-0 text-sm">
                                <thead>
                                    <tr>
                                        <th class="sticky left-0 z-10 bg-section px-3 py-2 text-left text-[11px] font-semibold uppercase tracking-wider text-neutral-500">{{ __('Color') }}</th>
                                        <template x-for="(size, si) in product.sizes" :key="si">
                                            <th class="bg-section px-1 py-2 text-center text-[11px] font-semibold uppercase tracking-wider text-neutral-500" x-text="size || '—'"></th>
                                        </template>
                                        <th x-show="hasPacks()" class="bg-section px-2 py-2 text-center text-[11px] font-semibold uppercase tracking-wider text-neutral-500">{{ __('Packs') }}</th>
                                        <th class="sticky right-0 z-10 border-l border-border-soft bg-section px-3 py-2 text-right text-[11px] font-semibold uppercase tracking-wider text-neutral-500">{{ __('Total') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="(color, ci) in product.colors" :key="color.name">
                                        <tr class="group/row" :class="{ 'opacity-50': product.removingColor === ci }">
                                            <td class="sticky left-0 z-10 border-t border-border-soft bg-neutral-0 px-3 py-1.5 font-medium whitespace-nowrap text-title group-hover/row:bg-section">
                                                <span class="inline-flex items-center gap-2">
                                                    <span class="h-3.5 w-3.5 shrink-0 rounded-full border border-border" :class="color.hex ? '' : 'bg-neutral-100'" :style="color.hex ? { backgroundColor: color.hex } : {}"></span>
                                                    <span x-text="color.name || '—'"></span>
                                                    @if ($canManage)
                                                        <button type="button" x-show="canRemoveColor(color)"
                                                                class="grid h-6 w-6 place-items-center rounded-sm text-neutral-400 transition hover:bg-error/10 hover:text-error focus:opacity-100 disabled:cursor-not-allowed sm:opacity-0 sm:group-hover/row:opacity-100"
                                                                @click="removeColor(ci)" :disabled="product.saving || product.removingColor !== null"
                                                                :aria-label="'{{ __('Remove color') }} ' + color.name" :title="'{{ __('Remove color') }} ' + color.name">
                                                            <i class="ph" :class="product.removingColor === ci ? 'ph-spinner animate-spin' : 'ph-trash'"></i>
                                                        </button>
                                                        <button type="button" x-show="canMoveToRetail(ci)"
                                                                class="grid h-6 w-6 place-items-center rounded-sm text-neutral-400 transition hover:bg-primary/10 hover:text-primary focus:opacity-100 disabled:cursor-not-allowed sm:opacity-0 sm:group-hover/row:opacity-100"
                                                                :class="{ 'sm:opacity-100 text-warning': colorPacks(ci) === 0 }"
                                                                @click="openMoveToRetail(ci)" :disabled="product.saving || product.removingColor !== null"
                                                                :aria-label="'{{ __('Move to retail') }} · ' + color.name" :title="'{{ __('Move to retail') }} · ' + color.name">
                                                            <i class="ph ph-storefront"></i>
                                                        </button>
                                                    @endif
                                                    <span x-show="colorPacks(ci) === 0" x-cloak class="rounded-full bg-warning/10 px-2 py-0.5 text-[10px] font-semibold text-warning" title="{{ __('Some sizes are too low to fill a wholesale pack. Move the rest to retail to sell them.') }}">{{ __('Ratio broken') }}</span>
                                                </span>
                                            </td>
                                            <template x-for="(cell, si) in product.cells[ci]" :key="si">
                                                <td class="min-w-[5.5rem] border-t border-border-soft px-1 py-1.5 text-center align-top group-hover/row:bg-section/60">
                                                    <template x-if="cell">
                                                        <div class="flex flex-col items-center gap-0.5">
                                                            @if ($canManage)
                                                                <input type="number" min="0" max="100000" inputmode="numeric"
                                                                       class="form-input form-input-sm w-20 px-1 text-center font-semibold tabular-nums"
                                                                       :class="{ 'is-stock-out': stateOf(cell) === 'out', 'is-stock-low': stateOf(cell) === 'low', 'is-edited': isDirty(cell) }"
                                                                       x-model.number="cell.draft" :disabled="product.saving" :aria-label="cell.sku" :title="cell.sku">
                                                            @else
                                                                <span class="inline-block min-w-10 rounded-sm px-2 py-1 font-semibold tabular-nums"
                                                                      :class="{ 'bg-error/10 text-error': stateOf(cell) === 'out', 'bg-warning/10 text-warning': stateOf(cell) === 'low', 'text-title': stateOf(cell) === 'ok' }"
                                                                      x-text="cell.stock" :title="cell.sku"></span>
                                                            @endif
                                                            <span class="flex items-center gap-1 text-[11px] leading-none text-body">
                                                                <span class="text-primary" x-show="isDirty(cell)" x-text="'{{ __('was') }} ' + cell.stock"></span>
                                                                <span class="text-warning" x-show="! isDirty(cell) && cell.reserved > 0" x-text="cell.reserved + ' {{ __('held') }}'" title="{{ __('Reserved for unpaid orders') }}"></span>
                                                                <button type="button" class="grid h-5 w-5 place-items-center rounded-sm text-neutral-400 transition hover:bg-primary/10 hover:text-primary"
                                                                        @click="openHistory(cell.history_url, product.name, cell.sku)"
                                                                        :aria-label="'{{ __('Stock history') }} · ' + cell.sku" :title="'{{ __('Stock history') }} · ' + cell.sku">
                                                                    <i class="ph ph-clock-counter-clockwise"></i>
                                                                </button>
                                                            </span>
                                                        </div>
                                                    </template>
                                                    <template x-if="! cell"><span class="inline-block py-1.5 text-neutral-300">—</span></template>
                                                </td>
                                            </template>
                                            <td x-show="hasPacks()" class="border-t border-border-soft px-2 py-1.5 text-center whitespace-nowrap group-hover/row:bg-section/60">
                                                <span class="block font-bold tabular-nums" :class="colorPacks(ci) === 0 ? 'text-error' : 'text-title'" x-text="colorPacks(ci) === null ? '—' : colorPacks(ci).toLocaleString()"></span>
                                                <span class="block text-[11px] text-body" x-show="color.pack" x-text="packPieces(color) + ' {{ __('pcs each') }}'"></span>
                                            </td>
                                            <td class="sticky right-0 z-10 border-t border-l border-border-soft bg-neutral-0 px-3 py-2 text-right font-bold tabular-nums text-title group-hover/row:bg-section" x-text="rowTotal(ci).toLocaleString()"></td>
                                        </tr>
                                    </template>
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td class="sticky left-0 z-10 border-t border-border-soft bg-section px-3 py-1.5 text-xs font-semibold uppercase text-body">{{ __('Total') }}</td>
                                        <template x-for="(size, si) in product.sizes" :key="si">
                                            <td class="border-t border-border-soft bg-section px-1 py-1.5 text-center font-semibold tabular-nums text-title" x-text="colTotal(si).toLocaleString()"></td>
                                        </template>
                                        <td x-show="hasPacks()" class="border-t border-border-soft bg-section px-2 py-1.5 text-center font-semibold tabular-nums text-title" x-text="totalPacks().toLocaleString()"></td>
                                        <td class="sticky right-0 z-10 border-t border-l border-border-soft bg-section px-3 py-1.5 text-right font-bold tabular-nums text-primary" x-text="grandTotal().toLocaleString()"></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>

                        <p class="flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-body">
                            <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-error"></span> {{ __('Out of stock') }}</span>
                            <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-warning"></span> {{ __('Low (:count or fewer)', ['count' => $threshold]) }}</span>
                            @if ($canManage)
                                <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-primary"></span> {{ __('Edited, not saved') }}</span>
                            @endif
                            <span class="inline-flex items-center gap-1.5"><i class="ph ph-clock-counter-clockwise"></i> {{ __('Stock history') }}</span>
                        </p>
                    </div>
                </template>
            </div>
            @if ($canManage)
                <x-slot:footer>
                    <div class="flex w-full items-center justify-end gap-2" x-show="! product.loading && ! product.error && product.colors.length">
                        <span class="mr-auto text-xs text-body" x-show="dirtyCount()" x-text="dirtyCount() + ' {{ __('unsaved changes') }}'"></span>
                        <button type="button" class="btn btn-sm btn-outline" @click="resetMatrix()" :disabled="product.saving || ! dirtyCount()">{{ __('Reset') }}</button>
                        <button type="button" class="btn btn-sm btn-primary" @click="saveMatrix()" :disabled="product.saving || ! dirtyCount()">
                            <i class="ph ph-spinner animate-spin" x-show="product.saving" x-cloak></i>
                            <span x-text="dirtyCount() > 1 ? '{{ __('Save :count changes', ['count' => '__N__']) }}'.replace('__N__', dirtyCount()) : '{{ __('Save changes') }}'"></span>
                        </button>
                    </div>
                </x-slot:footer>
            @endif
        </x-ui.drawer>

        @if ($canManage)
            @include('commerce::user.inventory.move-to-retail-modal')
        @endif

        <x-ui.drawer id="inventory-history-drawer" :title="__('Stock history')">
            <div class="space-y-4">
                <div>
                    <p class="font-semibold text-title" x-text="history.title"></p>
                    <p class="font-mono text-xs text-body" x-text="history.sku"></p>
                </div>
                <p class="text-sm text-body" x-show="history.loading"><i class="ph ph-spinner animate-spin"></i> {{ __('Loading…') }}</p>
                <p class="text-sm text-error" x-show="history.error" x-text="history.error"></p>
                <p class="text-sm text-body" x-show="! history.loading && ! history.error && history.rows.length === 0">{{ __('No stock changes recorded yet.') }}</p>
                <ol class="divide-y divide-border-soft">
                    <template x-for="entry in history.rows" :key="entry.id">
                        <li class="flex items-start justify-between gap-3 py-3">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-title">
                                    <span x-text="entry.reason"></span>
                                    <a x-show="entry.order_url" :href="entry.order_url" class="ml-1 text-xs font-normal text-primary hover:underline">{{ __('View order') }}</a>
                                </p>
                                <p class="text-xs text-body"><span x-text="entry.at"></span><span x-show="entry.by"> · <span x-text="entry.by"></span></span></p>
                                <p class="mt-1 text-xs text-body" x-show="entry.note" x-text="entry.note"></p>
                            </div>
                            <div class="shrink-0 text-right">
                                <p class="text-sm font-bold" :class="entry.delta > 0 ? 'text-success' : 'text-error'" x-text="(entry.delta > 0 ? '+' : '') + entry.delta"></p>
                                <p class="text-xs text-body" x-show="entry.after !== null" x-text="'→ ' + entry.after"></p>
                            </div>
                        </li>
                    </template>
                </ol>
            </div>
        </x-ui.drawer>
    </div>
</x-layouts.user>
