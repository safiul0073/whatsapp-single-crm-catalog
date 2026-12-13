<x-layouts.user>
    <x-slot:title>
        {{ __('Upload Shipping Rate Sheet') }}
    </x-slot:title>

    <div class="px-4 sm:px-6 lg:px-8 py-8 w-full max-w-5xl mx-auto">
        <a href="{{ route('user.shipping.index') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-neutral-500 hover:text-neutral-900 transition-colors">
            <i class="ph ph-arrow-left"></i>
            {{ __('Back to Shipping Zones') }}
        </a>
        <h1 class="text-2xl md:text-3xl text-neutral-800 font-bold mt-2">{{ __('Upload Shipping Rate Sheet') }}</h1>
        <p class="text-sm text-neutral-500 mt-1">{{ __('Load a carrier price list (for example DHL) from Excel or CSV. Each row is matched to a zone by country code or zone name, and replaces that method\'s rates in the zones it covers.') }}</p>

        @if (session('success'))
            <div class="mt-6 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('success') }}</div>
        @endif

        <div class="mt-6 grid grid-cols-1 lg:grid-cols-3 gap-6">
            <form action="{{ route('user.shipping.rate-sheets.store') }}" method="POST" enctype="multipart/form-data" class="lg:col-span-2 bg-white shadow-xs rounded-md border border-neutral-200 p-6 space-y-5">
                @csrf
                <div>
                    <label class="form-label font-semibold text-neutral-700" for="shipping_method_id">{{ __('Shipping method') }} <span class="text-error">*</span></label>
                    <select id="shipping_method_id" name="shipping_method_id" class="form-input w-full mt-1" required>
                        @foreach ($methods as $method)
                            <option value="{{ $method->id }}" @selected((string) old('shipping_method_id') === (string) $method->id)>{{ $method->name }}</option>
                        @endforeach
                    </select>
                    @if ($methods->isEmpty())
                        <p class="mt-1 text-xs text-error">{{ __('Create a shipping method first.') }}</p>
                    @endif
                    @error('shipping_method_id') <p class="mt-1 text-xs text-error">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="form-label font-semibold text-neutral-700" for="currency">{{ __('Currency') }} <span class="text-error">*</span></label>
                    <input id="currency" name="currency" maxlength="3" class="form-input w-full mt-1 uppercase" value="{{ old('currency', $currency) }}" required>
                    <p class="mt-1 text-xs text-neutral-500">{{ __('Checkout only uses rates in the store currency (:currency).', ['currency' => $currency]) }}</p>
                    @error('currency') <p class="mt-1 text-xs text-error">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="form-label font-semibold text-neutral-700" for="file">{{ __('Rate sheet (.xlsx, .xls or .csv)') }} <span class="text-error">*</span></label>
                    <input id="file" type="file" name="file" accept=".xlsx,.xls,.csv" class="form-input w-full mt-1" required>
                    @error('file') <p class="mt-1 text-xs text-error">{{ $message }}</p> @enderror
                </div>

                <label class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 p-3">
                    <input type="checkbox" name="is_sample" value="1" class="form-checkbox mt-0.5" @checked(old('is_sample', $realRates === 0))>
                    <span class="text-sm text-amber-900">
                        <span class="font-semibold">{{ __('These are sample rates') }}</span><br>
                        {{ __('Sample rates power Open Deals estimates only and never price a live checkout. Untick this when you upload the official price list.') }}
                    </span>
                </label>

                <div class="flex justify-end pt-2 border-t border-neutral-200">
                    <x-ui.button type="submit" variant="primary">
                        <i class="ph ph-upload-simple"></i>
                        <span>{{ __('Import rates') }}</span>
                    </x-ui.button>
                </div>
            </form>

            <div class="space-y-6">
                <div class="bg-white shadow-xs rounded-md border border-neutral-200 p-6 text-sm text-neutral-600">
                    <h2 class="font-semibold text-neutral-800">{{ __('Sheet columns') }}</h2>
                    <p class="mt-2">{{ __('country (2-letter code) or zone, min weight, max weight, price, price per kg.') }}</p>
                    <p class="mt-2">{{ __('Sheets that only list the upper weight of each slab are fine: each row starts just above the previous one.') }}</p>
                    <a href="{{ route('user.shipping.rate-sheets.template') }}" class="mt-3 inline-flex items-center gap-1.5 font-medium text-primary hover:underline">
                        <i class="ph ph-download-simple"></i>
                        {{ __('Download template CSV') }}
                    </a>
                </div>

                <div class="bg-white shadow-xs rounded-md border border-neutral-200 p-6 text-sm text-neutral-600">
                    <h2 class="font-semibold text-neutral-800">{{ __('Rates now') }}</h2>
                    <p class="mt-2">{{ __(':real official rate(s), :sample sample rate(s).', ['real' => $realRates, 'sample' => $sampleRates]) }}</p>
                    @if ($sampleRates > 0)
                        <form action="{{ route('user.shipping.rate-sheets.samples.destroy') }}" method="POST" class="mt-3"
                            data-confirm
                            data-confirm-title="{{ __('Remove sample rates?') }}"
                            data-confirm-message="{{ __('All sample rates are deleted. Official rates stay.') }}"
                            data-confirm-button="{{ __('Remove') }}"
                            data-confirm-variant="danger"
                            data-confirm-icon="ph-trash">
                            @csrf
                            @method('DELETE')
                            <x-ui.button type="submit" variant="outline" size="sm">
                                <i class="ph ph-trash"></i>
                                <span>{{ __('Remove sample rates') }}</span>
                            </x-ui.button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-layouts.user>
