@php
    $input = 'w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:border-emerald-500 focus:ring-emerald-500 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100';
    $label = 'block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1';
    $card = 'rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-xs';
    $primary = 'inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-500 transition';
    $canManage = auth()->user()->can('commerce.products.manage');
    $amount = fn (mixed $v): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
@endphp
<x-layouts.user :title="__('Prices for :country', ['country' => $countryName])">
    <div class="space-y-6">
        <header>
            <a href="{{ route('user.commerce.country-prices.index') }}" class="text-xs font-semibold text-slate-500 hover:underline">← {{ __('Country Prices') }}</a>
            <h1 class="mt-2 text-xl font-bold text-slate-900 dark:text-white">{{ __('Prices for :country', ['country' => $countryName]) }}</h1>
            <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">{{ __('Prices are in :currency, your store currency. Retail orders also pay your shipping rates at checkout. Wholesale and pack prices include shipping, so set them for delivery to this country.', ['currency' => $currency]) }}</p>
        </header>

        @include('commerce::user.country-prices.alerts')

        @if($noShippingRates)
            <div role="status" class="rounded-2xl bg-amber-500/10 p-4 text-xs font-medium text-amber-800 dark:text-amber-300">
                <i class="ph ph-warning"></i> {{ __('You have no active shipping rates for :country, so retail orders there stop at checkout. Wholesale orders are not affected.', ['country' => $countryName]) }}
                @can('shipping.manage')<a href="{{ route('user.shipping.index') }}" class="font-semibold underline">{{ __('Set up shipping rates') }}</a>@endcan
            </div>
        @endif

        <form method="POST" action="{{ route('user.commerce.country-prices.update', $country->id) }}" class="{{ $card }} flex flex-wrap items-end gap-3">
            @csrf @method('PUT')
            <div class="w-48">
                <label class="{{ $label }}" for="country-retail-percent">{{ __('Retail change (%)') }}</label>
                <input id="country-retail-percent" type="number" name="retail_percent" step="0.01" min="-90" max="1000" required value="{{ old('retail_percent', (float) $country->retail_percent) }}" @disabled(! $canManage) class="{{ $input }}">
            </div>
            <div class="w-48">
                <label class="{{ $label }}" for="country-wholesale-percent">{{ __('Wholesale and pack change (%)') }}</label>
                <input id="country-wholesale-percent" type="number" name="wholesale_percent" step="0.01" min="-90" max="1000" required value="{{ old('wholesale_percent', (float) $country->wholesale_percent) }}" @disabled(! $canManage) class="{{ $input }}">
            </div>
            @if($canManage)<button class="{{ $primary }} h-10">{{ __('Save percentages') }}</button>@endif
        </form>

        <form method="GET" class="flex gap-2">
            <input type="search" name="search" value="{{ $search }}" placeholder="{{ __('Search products') }}" aria-label="{{ __('Search products') }}" class="{{ $input }} max-w-sm">
            <button class="{{ $primary }}">{{ __('Search') }}</button>
        </form>

        <form method="POST" action="{{ route('user.commerce.country-prices.products', $country->id) }}" class="{{ $card }} space-y-4">
            @csrf @method('PUT')
            <p class="text-xs text-slate-500">{{ __('Leave a price empty to use the percentages above; the grey number shows that price. An exact wholesale price also moves the quantity discounts and pack prices by the same proportion.') }}</p>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[900px] text-left text-sm">
                    <thead class="text-xs uppercase text-slate-500"><tr><th class="min-w-64 py-2 pe-4">{{ __('Product') }}</th><th class="w-40 px-2 py-2">{{ __('Retail price') }}</th><th class="w-40 px-2 py-2">{{ __('Wholesale price') }}</th><th class="w-56 px-2 py-2">{{ __('Pack prices') }}</th></tr></thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        @forelse($products as $product)
                            @php
                                $row = $saved->get($product->id);
                                $retail = $product->single_piece_price ?? $product->variants_min_price;
                                $sellsRetail = in_array($product->selling_mode, ['retail', 'both'], true);
                                $sellsWholesale = in_array($product->selling_mode, ['wholesale', 'both'], true);
                                $wholesaleFactor = $row?->wholesale_price && (float) $product->wholesale_price > 0 ? (float) $row->wholesale_price / (float) $product->wholesale_price : null;
                            @endphp
                            <tr class="align-top">
                                <td class="py-3 pe-4">
                                    <div class="flex items-center gap-3">
                                        @if($product->primaryMedia?->isImage())<img src="{{ $product->primaryMedia->url }}" alt="" class="size-10 rounded-lg object-cover">@endif
                                        <div><p class="font-semibold text-slate-900 dark:text-white">{{ $product->name }}</p><p class="text-xs text-slate-400">{{ $product->sku }}</p></div>
                                    </div>
                                </td>
                                <td class="px-2 py-3">
                                    @if($sellsRetail && $retail !== null)
                                        <input type="number" step="0.01" min="0.01" name="products[{{ $product->id }}][single_piece_price]" value="{{ old('products.'.$product->id.'.single_piece_price', $amount($row?->single_piece_price)) }}" placeholder="{{ $pricing->retailPercentPrice($country, $retail) }}" aria-label="{{ __('Retail price of :product', ['product' => $product->name]) }}" @disabled(! $canManage) class="{{ $input }}">
                                        <p class="mt-1 text-[11px] text-slate-400">{{ __('Normal: :price', ['price' => $amount($retail)]) }}</p>
                                    @else
                                        <input type="hidden" name="products[{{ $product->id }}][single_piece_price]" value="{{ $amount($row?->single_piece_price) }}"><span class="text-xs text-slate-400">—</span>
                                    @endif
                                </td>
                                <td class="px-2 py-3">
                                    @if($sellsWholesale && $product->wholesale_price !== null)
                                        <input type="number" step="0.01" min="0.01" name="products[{{ $product->id }}][wholesale_price]" value="{{ old('products.'.$product->id.'.wholesale_price', $amount($row?->wholesale_price)) }}" placeholder="{{ $pricing->wholesalePercentPrice($country, $product->wholesale_price) }}" aria-label="{{ __('Wholesale price of :product', ['product' => $product->name]) }}" @disabled(! $canManage) class="{{ $input }}">
                                        <p class="mt-1 text-[11px] text-slate-400">{{ __('Normal: :price', ['price' => $amount($product->wholesale_price)]) }}</p>
                                    @else
                                        <input type="hidden" name="products[{{ $product->id }}][wholesale_price]" value="{{ $amount($row?->wholesale_price) }}"><span class="text-xs text-slate-400">—</span>
                                    @endif
                                </td>
                                <td class="space-y-2 px-2 py-3">
                                    @forelse($sellsWholesale && $product->usesPackPricing() ? $product->packPrices() : [] as $pack)
                                        <div class="flex items-center gap-2">
                                            <span class="w-16 shrink-0 text-xs text-slate-500">{{ trans_choice(':count pack|:count packs', $pack['packs']) }}</span>
                                            <input type="number" step="0.01" min="0.01" name="products[{{ $product->id }}][pack_prices][{{ $pack['packs'] }}]" value="{{ old('products.'.$product->id.'.pack_prices.'.$pack['packs'], $amount($row?->pack_prices[$pack['packs']] ?? null)) }}" placeholder="{{ $wholesaleFactor ? number_format((float) $pack['price'] * $wholesaleFactor, 2, '.', '') : $pricing->wholesalePercentPrice($country, $pack['price']) }}" aria-label="{{ trans_choice('Price of :count pack of :product|Price of :count packs of :product', $pack['packs'], ['product' => $product->name]) }}" @disabled(! $canManage) class="{{ $input }}">
                                        </div>
                                    @empty
                                        <span class="text-xs text-slate-400">—</span>
                                    @endforelse
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="py-8 text-center text-xs text-slate-400">{{ __('No products found.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($canManage && $products->isNotEmpty())<button class="{{ $primary }}"><i class="ph ph-floppy-disk"></i>{{ __('Save prices on this page') }}</button>@endif
        </form>
        {{ $products->links() }}
    </div>
</x-layouts.user>
