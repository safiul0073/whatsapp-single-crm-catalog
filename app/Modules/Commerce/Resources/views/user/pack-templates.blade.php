@php
    $kg = fn ($value): string => rtrim(rtrim(number_format((float) $value, 3), '0'), '.');
@endphp
<x-layouts.user :title="__('Custom order boxes')">
    <div class="space-y-6">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-3">
                <span class="grid size-11 place-items-center rounded-xl bg-primary/10 text-primary dark:bg-primary/20"><i class="ph ph-package text-2xl"></i></span>
                <div>
                    <h1 class="text-xl font-bold text-slate-900 dark:text-white">{{ __('Custom order boxes') }}</h1>
                    <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">{{ __('Customers pick a box and fill it with any retail products up to its weight capacity.') }}</p>
                </div>
            </div>
            <div class="flex items-center gap-2.5">
                <a href="{{ route('user.commerce.inventory.index') }}" class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-xs font-semibold text-slate-700 shadow-xs transition hover:bg-slate-50 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300 dark:hover:bg-slate-800/60">
                    <i class="ph ph-storefront text-base"></i>
                    <span>{{ __('Move leftovers to retail') }}</span>
                </a>
                <a href="{{ route('user.commerce.pack-templates.create') }}" class="inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-4 py-2.5 text-xs font-semibold text-white shadow-md shadow-emerald-600/20 transition hover:bg-emerald-500">
                    <i class="ph ph-plus-circle text-base"></i>
                    <span>{{ __('Create box') }}</span>
                </a>
            </div>
        </header>

        @php
            $stats = [
                [__('Boxes'), $templates->count(), 'ph-stack', 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300'],
                [__('Published'), $templates->where('published', true)->count(), 'ph-check-circle', 'bg-emerald-50 text-emerald-600 dark:bg-emerald-950/50 dark:text-emerald-400'],
                [__('Retail products'), $retailProducts, 'ph-t-shirt', 'bg-sky-50 text-sky-600 dark:bg-sky-950/40 dark:text-sky-400'],
                [__('Moved from wholesale'), $retailCopies, 'ph-arrows-left-right', 'bg-amber-50 text-amber-600 dark:bg-amber-950/40 dark:text-amber-400'],
            ];
        @endphp
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            @foreach ($stats as [$label, $value, $icon, $tone])
                <div class="flex items-center gap-3 rounded-2xl border border-black/5 bg-white p-4 shadow-2xs dark:border-slate-800 dark:bg-slate-900">
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl {{ $tone }}"><i class="ph {{ $icon }} text-xl"></i></span>
                    <div class="min-w-0">
                        <span class="block truncate text-xs font-medium text-slate-500 dark:text-slate-400">{{ $label }}</span>
                        <span class="block text-xl font-bold text-slate-900 dark:text-white">{{ $value }}</span>
                    </div>
                </div>
            @endforeach
        </div>

        @if (session('success'))
            <div class="flex items-center gap-2.5 rounded-2xl bg-emerald-500/10 p-4 text-xs font-medium text-emerald-800 dark:text-emerald-300">
                <i class="ph ph-check-circle shrink-0 text-lg text-emerald-600"></i>
                <span>{{ session('success') }}</span>
            </div>
        @endif

        @if ($templates->where('published', true)->where('max_weight_kg', '>', 0)->isNotEmpty() && ($shippingGaps !== [] || ! $shippingZones))
            <div class="flex items-start gap-2.5 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-300" data-shipping-gaps>
                <i class="ph ph-warning shrink-0 text-lg"></i>
                <div class="min-w-0 space-y-1.5">
                    <p class="font-semibold">{{ __('Some boxes have no real shipping rate') }}</p>
                    @if ($shippingZones)
                        <p>{{ __('Customers in these countries cannot get a shipping price at checkout for part of these boxes\' weight range. This counts packaging and the package size of your bulkiest product. Sample rates are not counted.') }}</p>
                        <ul class="space-y-1">
                            @foreach ($shippingGaps as $gap)
                                <li><strong>{{ $gap['zone'] }}</strong> ({{ implode(', ', $gap['countries']) }}): {{ implode(', ', $gap['boxes']) }}</li>
                            @endforeach
                        </ul>
                    @else
                        <p>{{ __('No active shipping zone has a country yet, so checkout cannot price shipping for any box.') }}</p>
                    @endif
                    @if (Route::has('user.shipping.index'))
                        <a href="{{ route('user.shipping.index') }}" class="inline-block font-semibold underline">{{ __('Open shipping rates') }}</a>
                    @endif
                </div>
            </div>
        @endif

        <section class="space-y-3">
            @forelse ($templates as $template)
                <article class="flex flex-col gap-4 rounded-2xl border border-black/5 bg-white p-5 shadow-2xs sm:flex-row sm:items-center sm:justify-between dark:border-slate-800 dark:bg-slate-900">
                    <div class="flex items-start gap-3">
                        <span class="grid size-12 shrink-0 place-items-center rounded-2xl bg-emerald-50 text-emerald-600 dark:bg-emerald-950/70 dark:text-emerald-400"><i class="ph ph-package text-2xl"></i></span>
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="text-base font-bold text-slate-900 dark:text-white">{{ $template->name }}</h3>
                                @if ($template->published)
                                    <span class="inline-flex items-center gap-1 rounded-full bg-emerald-500/10 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:text-emerald-300"><i class="ph ph-check-circle"></i> {{ __('Published') }}</span>
                                @else
                                    <span class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-600 dark:bg-slate-800 dark:text-slate-400"><i class="ph ph-eye-slash"></i> {{ __('Draft') }}</span>
                                @endif
                            </div>
                            <p class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600 dark:text-slate-300">
                                @if ($template->max_weight_kg !== null)
                                    <span class="inline-flex items-center gap-1"><i class="ph ph-scales text-emerald-600"></i> {{ __('Up to :kg kg', ['kg' => $kg($template->max_weight_kg)]) }}</span>
                                @else
                                    <span class="inline-flex items-center gap-1 text-amber-600"><i class="ph ph-warning"></i> {{ __('Set a capacity to show this box') }}</span>
                                @endif
                                @if ($template->min_weight_kg)
                                    <span class="inline-flex items-center gap-1"><i class="ph ph-arrow-line-up"></i> {{ __('Min :kg kg', ['kg' => $kg($template->min_weight_kg)]) }}</span>
                                @endif
                            </p>
                            @if ($template->description)
                                <p class="mt-1 max-w-2xl text-xs text-slate-500 dark:text-slate-400">{{ $template->description }}</p>
                            @endif
                        </div>
                    </div>
                    <div class="flex shrink-0 items-center gap-2 self-end sm:self-center">
                        <a href="{{ route('user.commerce.pack-templates.edit', $template->id) }}" class="inline-flex items-center gap-1.5 rounded-xl bg-slate-100 px-3.5 py-2 text-xs font-semibold text-slate-700 transition hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700">
                            <i class="ph ph-pencil-simple text-sm"></i>
                            <span>{{ __('Edit') }}</span>
                        </a>
                        <form method="POST" action="{{ route('user.commerce.pack-templates.destroy', $template->id) }}">
                            @csrf
                            @method('DELETE')
                            <button type="button" class="inline-flex items-center gap-1.5 rounded-xl bg-rose-500/10 px-3.5 py-2 text-xs font-semibold text-rose-700 transition hover:bg-rose-500/20 dark:text-rose-400"
                                    data-confirm data-confirm-title="{{ __('Delete :name?', ['name' => $template->name]) }}" data-confirm-body="{{ __('Existing orders keep their box details, but customers can no longer fill this box.') }}" data-confirm-label="{{ __('Delete') }}" data-confirm-variant="error">
                                <i class="ph ph-trash text-sm"></i>
                                <span>{{ __('Delete') }}</span>
                            </button>
                        </form>
                    </div>
                </article>
            @empty
                <div class="space-y-4 rounded-2xl bg-white p-10 text-center shadow-xs dark:bg-slate-900">
                    <span class="mx-auto grid size-16 place-items-center rounded-2xl bg-emerald-50 text-emerald-600 dark:bg-emerald-950 dark:text-emerald-400"><i class="ph ph-package text-3xl"></i></span>
                    <div class="mx-auto max-w-md space-y-1.5">
                        <h3 class="text-base font-bold text-slate-900 dark:text-white">{{ __('No boxes yet') }}</h3>
                        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Create a few box sizes, for example 5 kg, 10 kg and 20 kg. Customers then fill one with retail products on the Custom Order page.') }}</p>
                    </div>
                    <a href="{{ route('user.commerce.pack-templates.create') }}" class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2.5 text-xs font-semibold text-white shadow-md shadow-emerald-600/20 transition hover:bg-emerald-500">
                        <i class="ph ph-plus-circle text-base"></i>
                        <span>{{ __('Create your first box') }}</span>
                    </a>
                </div>
            @endforelse
        </section>

        <section class="rounded-2xl border border-black/5 bg-white p-5 shadow-2xs dark:border-slate-800 dark:bg-slate-900">
            <div class="flex items-center gap-3">
                <span class="grid size-10 place-items-center rounded-xl bg-sky-50 text-sky-600 dark:bg-sky-950/40 dark:text-sky-400"><i class="ph ph-airplane-tilt text-xl"></i></span>
                <div>
                    <h2 class="text-sm font-bold text-slate-900 dark:text-white">{{ __('SmartBox Profit Journey') }}</h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('The floating bar on Open Deals that shows cost per item, savings in bigger boxes and resale profit.') }}</p>
                </div>
            </div>
            <form action="{{ route('user.commerce.pack-templates.smartbox') }}" method="POST" class="mt-4 grid gap-4 sm:grid-cols-2">
                @csrf
                @method('PUT')
                <label class="block text-xs font-medium text-slate-700 dark:text-slate-300">
                    {{ __('Headline') }}
                    <input class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-950" name="headline" maxlength="120" value="{{ old('headline', $smartbox['headline']) }}">
                </label>
                <label class="block text-xs font-medium text-slate-700 dark:text-slate-300">
                    {{ __('Subline') }}
                    <input class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-950" name="subline" maxlength="160" value="{{ old('subline', $smartbox['subline']) }}">
                </label>
                <label class="block text-xs font-medium text-slate-700 sm:col-span-2 dark:text-slate-300">
                    {{ __('Promotional messages (one per line, optional)') }}
                    <textarea class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-950" name="messages" rows="3" maxlength="2000" placeholder="{{ __('Free packing on 20 kg boxes this week') }}">{{ old('messages', implode("\n", $smartbox['messages'])) }}</textarea>
                    @error('messages') <span class="mt-1 block text-[11px] text-red-600">{{ $message }}</span> @enderror
                </label>
                <label class="block text-xs font-medium text-slate-700 sm:col-span-2 dark:text-slate-300">
                    {{ __('"Watch How It Works" video (YouTube or Vimeo link, optional)') }}
                    <input type="url" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-950" name="video_url" maxlength="500" placeholder="https://www.youtube.com/watch?v=..." value="{{ old('video_url', $smartbox['video_url']) }}">
                    <span class="mt-1 block text-[11px] font-normal text-slate-500 dark:text-slate-400">{{ __('Adds a button to the Open Deals banner. Leave empty to hide it.') }}</span>
                    @error('video_url') <span class="mt-1 block text-[11px] text-red-600">{{ $message }}</span> @enderror
                </label>
                <div class="flex items-center justify-between gap-3 sm:col-span-2">
                    <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-700 dark:text-slate-300">
                        <input type="hidden" name="enabled" value="0">
                        <input type="checkbox" name="enabled" value="1" class="rounded border-slate-300" @checked(old('enabled', $smartbox['enabled']))>
                        {{ __('Show the SmartBox bar on Open Deals') }}
                    </label>
                    <button type="submit" class="rounded-xl bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-500">{{ __('Save') }}</button>
                </div>
            </form>
        </section>
    </div>
</x-layouts.user>
