<x-layouts.user :title="__('Commerce products')">
    <div
        class="space-y-3"
        x-data="{
            view: localStorage.getItem('commerce-product-view') || 'table',
            selectedProducts: [],
            productIds: @js($products->pluck('id')->map(fn ($id) => (string) $id)->values()),
            setView(mode) { this.view = mode; localStorage.setItem('commerce-product-view', mode) },
            toggleAllProducts(event) { this.selectedProducts = event.target.checked ? [...this.productIds] : [] },
            allProductsSelected() { return this.productIds.length > 0 && this.selectedProducts.length === this.productIds.length },
        }"
    >
        <header class="space-y-1">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div class="min-w-0">
                    <p class="text-sm font-semibold text-primary">{{ __('Store commerce') }}</p>
                    <h1 class="heading-3 text-title">{{ __('Products and inventory') }}</h1>
                    <p class="mt-1 text-sm text-body">{{ __('Manage any product category, option, and sellable variant.') }}</p>
                </div>
                <div class="shrink-0">
                    <x-ui.button variant="primary" href="{{ route('user.commerce.products.create', ['mode' => in_array($mode, $kinds, true) ? $mode : $kinds[0]]) }}" data-add-product><i class="ph ph-plus"></i> {{ in_array($mode, $kinds, true) && count($kinds) > 1 ? ($mode === 'retail' ? __('Add retail product') : __('Add wholesale product')) : __('Add product') }}</x-ui.button>
                </div>
            </div>
            <nav class="flex w-fit max-w-full items-center gap-0 overflow-x-auto rounded-md bg-section p-0" aria-label="{{ __('Commerce sections') }}">
                <a href="{{ route('user.commerce.inventory.index') }}" class="inline-flex h-8 shrink-0 items-center gap-2 rounded-sm px-2 text-sm font-semibold text-body transition hover:bg-neutral-0 hover:text-primary"><i class="ph ph-stack"></i> {{ __('Inventory') }}</a>
                <a href="{{ route('user.commerce.categories.index') }}" class="inline-flex h-8 shrink-0 items-center gap-2 rounded-sm px-2 text-sm font-semibold text-body transition hover:bg-neutral-0 hover:text-primary"><i class="ph ph-tree-structure"></i> {{ __('Categories') }}</a>
                <a href="{{ route('user.commerce.product-types.index') }}" class="inline-flex h-8 shrink-0 items-center gap-2 rounded-sm px-2 text-sm font-semibold text-body transition hover:bg-neutral-0 hover:text-primary"><i class="ph ph-shapes"></i> {{ __('Product types') }}</a>
                <a href="{{ route('user.commerce.catalog') }}" class="inline-flex h-8 shrink-0 items-center gap-2 rounded-sm px-2 text-sm font-semibold text-body transition hover:bg-neutral-0 hover:text-primary"><i class="ph ph-storefront"></i> {{ __('Meta catalog') }}</a>
                <a href="{{ route('user.commerce.orders.index') }}" class="inline-flex h-8 shrink-0 items-center gap-2 rounded-sm px-2 text-sm font-semibold text-body transition hover:bg-neutral-0 hover:text-primary"><i class="ph ph-receipt"></i> {{ __('Orders') }}</a>
            </nav>
        </header>


        <section class="app-card overflow-hidden">
            <div class="flex flex-col gap-3 border-b border-border-soft px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                <div class="flex flex-wrap items-center gap-3">
                    @if (count($kindTabs) > 1)
                        <nav class="flex items-center gap-1 rounded-md bg-section p-1" aria-label="{{ __('Product kind') }}" data-kind-tabs>
                            @foreach ($kindTabs as $tab)
                                <a href="{{ route('user.commerce.products.index', ['mode' => $tab]) }}" @class([
                                    'inline-flex h-9 items-center gap-2 rounded-sm px-3 text-sm font-semibold transition',
                                    'bg-neutral-0 text-primary shadow-sm' => $mode === $tab,
                                    'text-body hover:text-primary' => $mode !== $tab,
                                ]) @if ($mode === $tab) aria-current="page" @endif data-kind-tab="{{ $tab }}">
                                    <i @class(['ph', 'ph-package' => $tab === 'wholesale', 'ph-t-shirt' => $tab === 'retail', 'ph-warning-circle text-warning' => $tab === 'both'])></i>
                                    {{ match ($tab) { 'wholesale' => __('Wholesale'), 'retail' => __('Retail'), default => __('Not sorted') } }}
                                    <span class="rounded-full bg-neutral-100 px-1.5 text-xs font-medium text-body">{{ number_format($kindCounts[$tab] ?? 0) }}</span>
                                </a>
                            @endforeach
                        </nav>
                    @endif
                    <div>
                        <h2 class="font-semibold text-title">{{ match ($mode) { 'wholesale' => __('Wholesale products'), 'retail' => __('Retail products'), default => __('Products not sorted yet') } }}</h2>
                        <p class="text-xs text-body">{{ trans_choice(':count product|:count products', $products->total(), ['count' => $products->total()]) }}</p>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @if (count($kinds) > 1)
                        <form method="POST" action="{{ route('user.commerce.products.bulk-kind') }}" class="flex items-center gap-2" x-show="selectedProducts.length > 0" x-cloak data-bulk-kind>
                            @csrf
                            @method('PUT')
                            <template x-for="id in selectedProducts" :key="id">
                                <input type="hidden" name="ids[]" :value="id">
                            </template>
                            @foreach ($kinds as $kind)
                                @continue($kind === $mode)
                                <button type="submit" name="selling_mode" value="{{ $kind }}" class="btn btn-sm btn-outline">
                                    <i @class(['ph', 'ph-package' => $kind === 'wholesale', 'ph-t-shirt' => $kind === 'retail'])></i>
                                    {{ $kind === 'retail' ? __('Move to Retail') : __('Move to Wholesale') }}
                                </button>
                            @endforeach
                        </form>
                    @endif
                    <form method="POST" action="{{ route('user.commerce.products.bulk-destroy') }}" x-show="selectedProducts.length > 0" x-cloak>
                        @csrf
                        @method('DELETE')
                        <template x-for="id in selectedProducts" :key="id">
                            <input type="hidden" name="ids[]" :value="id">
                        </template>
                        <button type="submit" class="btn btn-sm btn-outline text-error hover:border-error hover:text-error" data-confirm data-confirm-title="{{ __('Delete selected products?') }}" data-confirm-body="{{ __('The selected products, variants, and product media links will be permanently deleted. This cannot be undone.') }}" data-confirm-label="{{ __('Delete') }}" data-confirm-variant="error">
                            <i class="ph ph-trash"></i>
                            <span x-text="'{{ __('Delete selected') }} (' + selectedProducts.length + ')'"></span>
                        </button>
                    </form>
                    <div class="flex items-center gap-1 rounded-md bg-section p-1" role="group" aria-label="{{ __('Product view') }}">
                        <button type="button" class="grid h-9 w-9 place-items-center rounded-sm transition" :class="view === 'table' ? 'bg-neutral-0 text-primary shadow-sm' : 'text-body hover:text-primary'" :aria-pressed="view === 'table'" @click="setView('table')" title="{{ __('Table view') }}">
                            <i class="ph ph-list-bullets text-lg"></i>
                            <span class="sr-only">{{ __('Table view') }}</span>
                        </button>
                        <button type="button" class="grid h-9 w-9 place-items-center rounded-sm transition" :class="view === 'grid' ? 'bg-neutral-0 text-primary shadow-sm' : 'text-body hover:text-primary'" :aria-pressed="view === 'grid'" @click="setView('grid')" title="{{ __('Grid view') }}">
                            <i class="ph ph-squares-four text-lg"></i>
                            <span class="sr-only">{{ __('Grid view') }}</span>
                        </button>
                    </div>
                </div>
            </div>

            @if ($products->isNotEmpty())
                @if ($mode === 'both')
                    <p class="flex items-center gap-2 border-b border-border-soft bg-warning/5 px-5 py-2.5 text-xs text-body" data-unsorted-notice>
                        <i class="ph ph-warning-circle text-sm text-warning"></i>
                        {{ __('These products still sell as both retail and wholesale. Select them and move each one to Retail or Wholesale. Retail products are the ones customers put in Custom Order boxes.') }}
                    </p>
                @endif
                @if (blank(config('commerce.showcase_frontend_url')))
                    <p class="flex items-center gap-2 border-b border-border-soft bg-warning/5 px-5 py-2.5 text-xs text-body" data-showcase-config-notice>
                        <i class="ph ph-info text-sm text-warning"></i>
                        {{ __('Showcase links are off. Set ECOMMARCE_FRONTEND_URL to your store domain to share products.') }}
                    </p>
                @endif
                <div class="overflow-x-auto" x-show="view === 'table'" x-cloak data-product-table>
                    <table class="w-full min-w-[980px] text-left text-sm">
                        <thead>
                            <tr class="border-b border-border-soft bg-section">
                                <th class="w-12 px-5 py-3">
                                    <input type="checkbox" class="app-checkbox" :checked="allProductsSelected()" @change="toggleAllProducts($event)" aria-label="{{ __('Select all products on this page') }}">
                                </th>
                                <th class="px-5 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Product') }}</th>
                                <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Category') }}</th>
                                <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Brand / Audience') }}</th>
                                <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('From') }}</th>
                                <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Stock & MOQ') }}</th>
                                <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Status') }}</th>
                                <th class="w-32 px-5 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border-soft">
                            @foreach ($products as $product)
                                <tr class="transition hover:bg-section/70">
                                    <td class="px-5 py-3.5">
                                        <input type="checkbox" class="app-checkbox" value="{{ $product->id }}" x-model="selectedProducts" aria-label="{{ __('Select :product', ['product' => $product->name]) }}">
                                    </td>
                                    <td class="px-5 py-3.5">
                                        <div class="flex min-w-0 items-center gap-3">
                                            @if ($product->primaryMedia)
                                                <img src="{{ $product->primaryMedia->url }}" alt="{{ $product->name }}" class="h-11 w-11 shrink-0 rounded-md border border-neutral-100 object-cover" loading="lazy">
                                            @else
                                                <span class="grid h-11 w-11 shrink-0 place-items-center rounded-md bg-section text-xl text-neutral-300"><i class="ph ph-t-shirt"></i></span>
                                            @endif
                                            <div class="min-w-0">
                                                <a href="{{ route('user.commerce.products.edit', $product) }}" class="block max-w-64 truncate font-semibold text-title hover:text-primary">{{ $product->name }}</a>
                                                @if ($product->retailSource)
                                                    <a href="{{ route('user.commerce.products.edit', $product->retailSource) }}" class="block max-w-64 truncate text-xs font-medium text-primary hover:underline" data-retail-source>{{ __('Moved from wholesale') }}</a>
                                                @endif
                                                <span class="block text-xs text-body">{{ __('Updated :time', ['time' => $product->updated_at->diffForHumans()]) }}</span>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3.5"><span class="inline-flex rounded-md bg-neutral-100 px-2 py-0.5 text-xs font-medium text-title">{{ $product->category?->name ?? __('Uncategorized') }}</span></td>
                                    <td class="px-4 py-3.5">
                                        <span class="block whitespace-nowrap text-title">{{ $product->brandRecord?->name ?? $product->brand ?? '—' }}</span>
                                        <span class="block text-xs text-body">{{ $product->audienceRecord?->name ?? $product->audience ?? __('All audiences') }}</span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3.5 font-semibold text-title">{{ ($product->starting_price ?? $product->single_piece_price) !== null ? '$'.number_format((float) ($product->starting_price ?? $product->single_piece_price), 2) : '—' }}</td>
                                    <td class="px-4 py-3.5">
                                        <span class="block whitespace-nowrap font-semibold {{ (int) $product->stock_total > 0 ? 'text-title' : 'text-error' }}">{{ number_format((int) $product->stock_total) }} <span class="font-normal text-body">{{ __('in stock') }}</span></span>
                                        <span class="block text-xs text-body">{{ __('MOQ: :count', ['count' => number_format((int) ($product->moq ?? 1))]) }}</span>
                                        @if ($product->out_of_stock_count || $product->low_stock_count)
                                            <a href="{{ route('user.commerce.inventory.index', ['q' => $product->name]) }}" class="mt-1 inline-flex flex-wrap gap-1" data-stock-alert>
                                                @if ($product->out_of_stock_count)
                                                    <span class="rounded-md bg-error/10 px-1.5 py-0.5 text-xs font-medium text-error">{{ __(':count out', ['count' => $product->out_of_stock_count]) }}</span>
                                                @endif
                                                @if ($product->low_stock_count)
                                                    <span class="rounded-md bg-warning/10 px-1.5 py-0.5 text-xs font-medium text-warning">{{ __(':count low', ['count' => $product->low_stock_count]) }}</span>
                                                @endif
                                            </a>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3.5">
                                        <span @class([
                                            'inline-flex items-center gap-1.5 whitespace-nowrap rounded-md px-2 py-0.5 text-xs font-medium',
                                            'bg-success/10 text-success' => $product->status === 'active',
                                            'bg-warning/10 text-warning' => $product->status === 'draft',
                                            'bg-neutral-100 text-body' => ! in_array($product->status, ['active', 'draft'], true),
                                        ])><span class="h-1.5 w-1.5 rounded-full bg-current"></span>{{ str($product->status)->replace('_', ' ')->title() }}</span>
                                    </td>
                                    <td class="px-5 py-3">
                                        @include('commerce::user.partials.product-row-actions')
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="grid gap-4 p-4 sm:grid-cols-2 xl:grid-cols-3" x-show="view === 'grid'" x-cloak data-product-grid>
                    @foreach ($products as $product)
                        <article class="overflow-hidden rounded-md border border-border bg-neutral-0">
                            <div class="aspect-[4/3] bg-section">
                                @if ($product->primaryMedia)
                                    <img src="{{ $product->primaryMedia->url }}" alt="{{ $product->name }}" class="h-full w-full object-cover" loading="lazy">
                                @else
                                    <div class="grid h-full place-items-center text-4xl text-neutral-300"><i class="ph ph-t-shirt"></i></div>
                                @endif
                            </div>
                            <div class="space-y-3 p-4">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="flex min-w-0 items-start gap-3">
                                        <input type="checkbox" class="app-checkbox mt-1" value="{{ $product->id }}" x-model="selectedProducts" aria-label="{{ __('Select :product', ['product' => $product->name]) }}">
                                        <div class="min-w-0">
                                            <h2 class="truncate font-semibold text-title">{{ $product->name }}</h2>
                                            @if ($product->retailSource)
                                                <p class="truncate text-xs font-medium text-primary">{{ __('Moved from wholesale') }}</p>
                                            @endif
                                            <p class="text-xs text-body">{{ $product->category?->name ?? __('Uncategorized') }}</p>
                                        </div>
                                    </div>
                                    <span class="badge badge-soft">{{ str($product->status)->title() }}</span>
                                </div>
                                <div class="flex items-center justify-between gap-3 text-sm">
                                    @php $displayPrice = $product->starting_price ?? $product->single_piece_price; @endphp
                                    <span class="font-semibold text-title">{{ $displayPrice !== null ? __('From $:price', ['price' => number_format((float) $displayPrice, 2)]) : __('No price') }}</span>
                                    <div class="text-right">
                                        <span class="block text-xs font-semibold {{ (int) $product->stock_total > 0 ? 'text-title' : 'text-error' }}">{{ __(':count in stock', ['count' => number_format((int) $product->stock_total)]) }}</span>
                                        <span class="block text-[11px] text-body">{{ __('MOQ: :count', ['count' => number_format((int) ($product->moq ?? 1))]) }}</span>
                                    </div>
                                </div>
                                @include('commerce::user.partials.product-catalog')
                                @if (filled(config('commerce.showcase_frontend_url')))
                                    @include('commerce::user.partials.product-showcase')
                                @endif
                                @can('commerce.products.manage')
                                    <form method="POST" action="{{ route('user.commerce.products.duplicate', $product) }}">
                                        @csrf
                                        <button type="submit" class="btn btn-outline w-full">
                                            <i class="ph ph-copy"></i> {{ __('Duplicate') }}
                                        </button>
                                    </form>
                                @endcan
                                <div class="grid gap-2 sm:grid-cols-2">
                                    <x-ui.button variant="outline" href="{{ route('user.commerce.products.edit', $product) }}" class="w-full">{{ __('Manage') }}</x-ui.button>
                                    <form method="POST" action="{{ route('user.commerce.products.destroy', $product) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-outline w-full text-error hover:border-error hover:text-error" data-confirm data-confirm-title="{{ __('Delete product?') }}" data-confirm-body="{{ __('This product, variants, and product media links will be permanently deleted. This cannot be undone.') }}" data-confirm-label="{{ __('Delete') }}" data-confirm-variant="error">
                                            <i class="ph ph-trash"></i> {{ __('Delete') }}
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>

                <x-tables.pagination :paginator="$products" />
            @else
                <div class="px-6 py-16 text-center">
                    <span class="mx-auto grid h-12 w-12 place-items-center rounded-md bg-primary/10 text-primary"><i class="ph ph-shopping-bag text-2xl"></i></span>
                    <h2 class="mt-4 font-semibold text-title">{{ match ($mode) { 'wholesale' => __('No wholesale products yet'), 'retail' => __('No retail products yet'), default => __('No products yet') } }}</h2>
                    <p class="mt-1 text-sm text-body">{{ $mode === 'retail' ? __('Retail products sell as single pieces and fill Custom Order boxes.') : __('Create your first garment and its size, color, or material variants.') }}</p>
                    <x-ui.button variant="primary" href="{{ route('user.commerce.products.create', ['mode' => in_array($mode, $kinds, true) ? $mode : $kinds[0]]) }}" class="mt-5"><i class="ph ph-plus"></i> {{ __('Add product') }}</x-ui.button>
                </div>
            @endif
        </section>
    </div>
</x-layouts.user>
