@php
    $input = 'w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:border-emerald-500 focus:ring-emerald-500 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100';
    $label = 'block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1';
    $card = 'rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-xs';
    $primary = 'inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-500 transition';
    $ghost = 'inline-flex items-center gap-1.5 rounded-xl bg-slate-100 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-200 transition';
    $canManage = auth()->user()->can('commerce.products.manage');
    $signed = fn (mixed $percent): string => ((float) $percent > 0 ? '+' : '').(float) $percent;
    $used = $countries->pluck('country_code')->all();
@endphp
<x-layouts.user :title="__('Country Prices')">
    <div class="space-y-6">
        <header class="flex items-center gap-3">
            <span class="grid size-11 place-items-center rounded-2xl bg-emerald-600 text-white shadow-md shadow-emerald-600/20"><i class="ph ph-globe text-2xl"></i></span>
            <div>
                <h1 class="text-xl font-bold text-slate-900 dark:text-white">{{ __('Country Prices') }}</h1>
                <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">{{ __('Charge different prices by delivery country. Countries that are not listed pay your normal prices.') }}</p>
            </div>
        </header>

        @include('commerce::user.country-prices.alerts')

        @if($canManage)
            <form method="POST" action="{{ route('user.commerce.country-prices.store') }}" class="{{ $card }} grid gap-3 sm:grid-cols-[1fr_10rem_10rem_auto] sm:items-end">
                @csrf
                <div>
                    <label class="{{ $label }}" for="price-country">{{ __('Country') }}</label>
                    <select id="price-country" name="country_code" required class="{{ $input }}">
                        <option value="">{{ __('Select a country') }}</option>
                        @foreach($names as $code => $name)
                            @unless(in_array($code, $used, true))<option value="{{ $code }}" @selected(old('country_code') === $code)>{{ $name }}</option>@endunless
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="{{ $label }}" for="price-retail-percent">{{ __('Retail change (%)') }}</label>
                    <input id="price-retail-percent" type="number" name="retail_percent" step="0.01" min="-90" max="1000" required value="{{ old('retail_percent', 0) }}" class="{{ $input }}">
                </div>
                <div>
                    <label class="{{ $label }}" for="price-wholesale-percent">{{ __('Wholesale change (%)') }}</label>
                    <input id="price-wholesale-percent" type="number" name="wholesale_percent" step="0.01" min="-90" max="1000" required value="{{ old('wholesale_percent', 0) }}" class="{{ $input }}">
                </div>
                <button class="{{ $primary }} h-10"><i class="ph ph-plus"></i>{{ __('Add country') }}</button>
                <p class="text-xs text-slate-500 sm:col-span-4">{{ __('Example: 25 makes prices 25% higher in that country, -10 makes them 10% lower, 0 keeps normal prices. Retail orders also pay your shipping rates at checkout; wholesale and pack prices include shipping, so add its cost to the wholesale change.') }}</p>
            </form>
        @endif

        <section class="space-y-3">
            @forelse($countries as $country)
                <div class="{{ $card }} flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-sm font-bold text-slate-900 dark:text-white">{{ $names[$country->country_code] ?? $country->country_code }} <span class="ms-1 text-xs font-medium text-slate-400">{{ $country->country_code }}</span></p>
                        <p class="mt-1 text-xs text-slate-600 dark:text-slate-300">
                            {{ __('Retail :retail% · Wholesale :wholesale%', ['retail' => $signed($country->retail_percent), 'wholesale' => $signed($country->wholesale_percent)]) }}
                            · {{ trans_choice(':count product with exact prices|:count products with exact prices', $country->product_prices_count) }}
                        </p>
                        @if($shippable && ! $shippable->contains($country->country_code))
                            <p class="mt-1 text-xs font-semibold text-amber-700 dark:text-amber-400"><i class="ph ph-warning"></i> {{ __('No shipping rates: retail orders to this country stop at checkout.') }}</p>
                        @endif
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <a href="{{ route('user.commerce.country-prices.show', $country->id) }}" class="{{ $ghost }}"><i class="ph ph-pencil-simple"></i>{{ $canManage ? __('Edit prices') : __('View prices') }}</a>
                        @if($canManage)
                            <form method="POST" action="{{ route('user.commerce.country-prices.destroy', $country->id) }}" data-confirm="{{ __('Remove this country and its exact prices? Its customers will pay your normal prices.') }}">@csrf @method('DELETE')<button class="inline-flex rounded-xl bg-rose-500/10 px-3 py-1.5 text-xs font-semibold text-rose-700" aria-label="{{ __('Remove') }}"><i class="ph ph-trash"></i></button></form>
                        @endif
                    </div>
                </div>
            @empty
                <div class="{{ $card }} text-center text-xs text-slate-400">{{ __('No country has its own prices yet.') }}</div>
            @endforelse
        </section>
    </div>
</x-layouts.user>
