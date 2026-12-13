@php
    $input = 'mt-1.5 block w-full rounded-xl border border-slate-200/80 bg-slate-50 px-3.5 py-2.5 text-xs text-slate-900 placeholder-slate-400 transition focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:border-slate-700/60 dark:bg-slate-800/60 dark:text-white dark:focus:bg-slate-800';
    $published = (string) old('published', $template ? (int) $template->published : 1);
@endphp
<x-layouts.user :title="$template ? __('Edit box') : __('Create box')">
    <div class="max-w-3xl space-y-6">
        <div>
            <a href="{{ route('user.commerce.pack-templates.index') }}" class="mb-3 inline-flex items-center gap-1.5 text-xs font-semibold text-slate-500 transition hover:text-emerald-600 dark:text-slate-400 dark:hover:text-emerald-400">
                <i class="ph ph-arrow-left text-sm"></i>
                <span>{{ __('Back to custom order boxes') }}</span>
            </a>
            <div class="flex items-center gap-3">
                <span class="grid size-11 place-items-center rounded-2xl bg-emerald-600 text-white shadow-md shadow-emerald-600/20">
                    <i class="ph {{ $template ? 'ph-pencil-simple' : 'ph-package' }} text-2xl"></i>
                </span>
                <div>
                    <h1 class="text-xl font-bold text-slate-900 dark:text-white">{{ $template ? __('Edit box') : __('Create box') }}</h1>
                    <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">{{ __('Customers fill this box with any retail products until it reaches its weight capacity. Shipping is quoted from the box weight.') }}</p>
                </div>
            </div>
        </div>

        @if ($errors->any())
            <div role="alert" class="rounded-2xl bg-rose-500/10 p-4 text-xs font-medium text-rose-800 dark:text-rose-300">
                <div class="mb-1.5 flex items-center gap-2">
                    <i class="ph ph-warning-circle shrink-0 text-lg text-rose-600"></i>
                    <strong class="font-bold">{{ __('Please correct the following errors:') }}</strong>
                </div>
                <ul class="list-disc space-y-0.5 pl-5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ $template ? route('user.commerce.pack-templates.update', $template->id) : route('user.commerce.pack-templates.store') }}" class="space-y-6 rounded-2xl bg-white p-6 shadow-sm sm:p-8 dark:bg-slate-900">
            @csrf
            @if ($template)
                @method('PUT')
            @endif

            <div class="grid gap-4 sm:grid-cols-2">
                <label class="block text-xs font-medium text-slate-700 sm:col-span-2 dark:text-slate-300">
                    {{ __('Box name') }} *
                    <input class="{{ $input }}" name="name" value="{{ old('name', $template->name ?? '') }}" required maxlength="150" placeholder="{{ __('e.g. Small box') }}">
                </label>

                <label class="block text-xs font-medium text-slate-700 dark:text-slate-300">
                    {{ __('Box capacity (kg)') }} *
                    <input class="{{ $input }}" type="number" step="0.001" min="0.001" max="99999" name="max_weight_kg" value="{{ old('max_weight_kg', $template->max_weight_kg ?? '') }}" required placeholder="{{ __('e.g. 10') }}">
                    <span class="mt-1 block text-[11px] text-slate-400">{{ __('The most the box contents may weigh.') }}</span>
                </label>

                <label class="block text-xs font-medium text-slate-700 dark:text-slate-300">
                    {{ __('Minimum fill (kg, optional)') }}
                    <input class="{{ $input }}" type="number" step="0.001" min="0" max="99999" name="min_weight_kg" value="{{ old('min_weight_kg', $template->min_weight_kg ?? '') }}" placeholder="{{ __('No minimum') }}">
                    <span class="mt-1 block text-[11px] text-slate-400">{{ __('Customers must reach this weight before adding the box to the cart.') }}</span>
                </label>

                <label class="block text-xs font-medium text-slate-700 dark:text-slate-300">
                    {{ __('Packaging weight (kg, optional)') }}
                    <input class="{{ $input }}" type="number" step="0.001" min="0" max="99999" name="packaging_weight_kg" value="{{ old('packaging_weight_kg', $template->packaging_weight_kg ?? '') }}" placeholder="{{ __('Use the shipping settings default') }}">
                    <span class="mt-1 block text-[11px] text-slate-400">{{ __('Weight of the empty box and filler. It is added to the shipping weight; it does not use up the box capacity.') }}</span>
                </label>

                <label class="block text-xs font-medium text-slate-700 dark:text-slate-300">
                    {{ __('Status') }} *
                    <select class="{{ $input }}" name="published">
                        <option value="1" @selected($published === '1')>{{ __('Published (visible on storefront)') }}</option>
                        <option value="0" @selected($published === '0')>{{ __('Draft (hidden)') }}</option>
                    </select>
                </label>

                <label class="block text-xs font-medium text-slate-700 dark:text-slate-300">
                    {{ __('Display order') }} *
                    <input class="{{ $input }}" type="number" min="0" max="10000" name="position" value="{{ old('position', $template->position ?? 0) }}" required>
                    <span class="mt-1 block text-[11px] text-slate-400">{{ __('Boxes are listed lightest first; this breaks ties.') }}</span>
                </label>

                <label class="block text-xs font-medium text-slate-700 sm:col-span-2 dark:text-slate-300">
                    {{ __('Customer note (optional)') }}
                    <textarea class="{{ $input }}" name="description" rows="2" maxlength="2000" placeholder="{{ __('e.g. Fits about 30 t-shirts') }}">{{ old('description', $template->description ?? '') }}</textarea>
                </label>
            </div>

            <div class="flex items-center justify-between border-t border-slate-100 pt-4 dark:border-slate-800">
                <a href="{{ route('user.commerce.pack-templates.index') }}" class="text-xs font-semibold text-slate-500 transition hover:text-slate-800 dark:hover:text-white">{{ __('Cancel') }}</a>
                <button type="submit" class="inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-6 py-3 text-xs font-semibold text-white shadow-md shadow-emerald-600/20 transition hover:bg-emerald-500">
                    <i class="ph ph-floppy-disk text-base"></i>
                    <span>{{ $template ? __('Update box') : __('Create box') }}</span>
                </button>
            </div>
        </form>
    </div>
</x-layouts.user>
