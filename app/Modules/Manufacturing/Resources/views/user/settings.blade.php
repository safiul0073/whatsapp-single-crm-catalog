@php
    $customizationLabels = ['screen_print' => __('Screen print'), 'dtf_print' => __('DTF print'), 'sublimation' => __('Sublimation'), 'embroidery' => __('Embroidery'), 'woven_label' => __('Woven label'), 'hang_tag' => __('Hang tag'), 'custom_packaging' => __('Custom packaging')];
@endphp
<x-layouts.user :title="__('Manufacturing settings')">
    <div class="space-y-6">
        <header>
            <a href="{{ route('user.manufacturing.dashboard') }}" class="text-sm text-primary hover:underline">← {{ __('Dashboard') }}</a>
            <h1 class="heading-3 text-title font-bold">{{ __('Manufacturing settings') }}</h1>
            <p class="mt-1 text-sm text-body">{{ __('What customers can choose in the inquiry builder, numbering and quotation defaults.') }}</p>
        </header>

        @if ($errors->any())
            <div class="card border-error p-4 text-sm text-error">
                <ul class="list-disc pl-5 space-y-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('user.manufacturing.settings.update') }}" class="card p-4 sm:p-5 space-y-5">
            @csrf
            @method('PUT')
            <label class="flex items-start gap-3">
                <input type="hidden" name="enabled" value="0">
                <input type="checkbox" name="enabled" value="1" class="form-checkbox mt-1" @checked(old('enabled', $settings->enabled))>
                <span>
                    <span class="block text-sm font-semibold text-title">{{ __('Accept custom manufacturing inquiries') }}</span>
                    <span class="block text-xs text-body">{{ __('Shows the inquiry builder on your storefront and app. Turning it on also adds Merchandiser and Manufacturing Manager roles to your team.') }}</span>
                </span>
            </label>

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Inquiry number prefix') }}</span>
                    <input type="text" name="inquiry_prefix" maxlength="12" value="{{ old('inquiry_prefix', $settings->inquiry_prefix) }}" class="form-input w-full" required>
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Quotation number prefix') }}</span>
                    <input type="text" name="quotation_prefix" maxlength="12" value="{{ old('quotation_prefix', $settings->quotation_prefix) }}" class="form-input w-full" required>
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Default margin %') }}</span>
                    <input type="number" step="0.01" min="0" max="500" name="default_margin_percent" value="{{ old('default_margin_percent', $settings->default_margin_percent) }}" class="form-input w-full" required>
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Default minimum order (pcs)') }}</span>
                    <input type="number" min="1" name="default_min_qty" value="{{ old('default_min_qty', $settings->default_min_qty) }}" class="form-input w-full" required>
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Quotation valid for (days)') }}</span>
                    <input type="number" min="1" max="365" name="quotation_valid_days" value="{{ old('quotation_valid_days', $settings->quotation_valid_days) }}" class="form-input w-full" required>
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Advance before production (%)') }}</span>
                    <input type="number" min="0" max="100" name="advance_percent" value="{{ old('advance_percent', $settings->options['advance_percent'] ?? 50) }}" class="form-input w-full" required>
                </label>
            </div>

            <label class="flex items-start gap-3">
                <input type="hidden" name="whatsapp_notifications" value="0">
                <input type="checkbox" name="whatsapp_notifications" value="1" class="form-checkbox mt-1" @checked(old('whatsapp_notifications', $settings->options['whatsapp_notifications'] ?? true))>
                <span>
                    <span class="block text-sm font-semibold text-title">{{ __('Send customer updates on WhatsApp') }}</span>
                    <span class="block text-xs text-body">{{ __('Quotations, samples, payments, production and shipping updates go to the customer\'s WhatsApp through the channel selected in order settings. When the 24-hour window is closed, the approved order update template is used.') }}</span>
                </span>
            </label>

            <div class="grid gap-4 lg:grid-cols-3">
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Fabrics (comma separated)') }}</span>
                    <textarea name="fabrics" rows="3" class="form-input w-full">{{ old('fabrics', implode(', ', $options['fabrics'])) }}</textarea>
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('GSM options (comma separated)') }}</span>
                    <textarea name="gsm_options" rows="3" class="form-input w-full">{{ old('gsm_options', implode(', ', $options['gsm'])) }}</textarea>
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Sizes (comma separated, in order)') }}</span>
                    <textarea name="sizes" rows="3" class="form-input w-full">{{ old('sizes', implode(', ', $options['sizes'])) }}</textarea>
                </label>
            </div>

            <fieldset>
                <legend class="text-xs font-semibold text-neutral-600">{{ __('Customisation offered') }}</legend>
                <div class="mt-2 flex flex-wrap gap-4">
                    @foreach ($customizationTypes as $type)
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" name="customizations[]" value="{{ $type }}" class="form-checkbox" @checked(in_array($type, old('customizations', $options['customizations']), true))>
                            <span>{{ $customizationLabels[$type] ?? $type }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>

            <x-ui.button type="submit" size="sm">{{ __('Save settings') }}</x-ui.button>
        </form>

        <section class="card p-4 sm:p-5 space-y-4">
            <div>
                <h2 class="heading-5">{{ __('Storefront') }}</h2>
                <p class="text-sm text-body">{{ __('Customers reach the inquiry builder at :path. Add a "Start Your Own Clothing Brand" banner and a menu link; you can edit both later in the storefront page builder and menu editor.', ['path' => '/custom-manufacturing']) }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <form method="POST" action="{{ route('user.manufacturing.settings.storefront.banner') }}">
                    @csrf
                    <x-ui.button type="submit" size="sm" variant="outline" :disabled="$hasBanner || ! $hasHomePage">
                        <i class="ph ph-flag-banner text-base"></i>
                        <span>{{ $hasBanner ? __('Home page banner added') : __('Add home page banner') }}</span>
                    </x-ui.button>
                </form>
                <form method="POST" action="{{ route('user.manufacturing.settings.storefront.menu') }}">
                    @csrf
                    <x-ui.button type="submit" size="sm" variant="outline" :disabled="$hasMenuLink">
                        <i class="ph ph-list text-base"></i>
                        <span>{{ $hasMenuLink ? __('Menu link added') : __('Add menu link') }}</span>
                    </x-ui.button>
                </form>
            </div>
        </section>

        <section class="card p-4 sm:p-5 space-y-4">
            <div>
                <h2 class="heading-5">{{ __('Product types') }}</h2>
                <p class="text-sm text-body">{{ __('The garments customers pick first. Each can narrow the fabrics and GSM on offer and set its own minimum.') }}</p>
            </div>
            <ul class="divide-y divide-border-soft">
                @foreach ($productTypes as $type)
                    <li class="py-3">
                        <details>
                            <summary class="flex cursor-pointer items-center justify-between gap-3">
                                <span class="text-sm font-semibold text-title">{{ $type->name }} <span class="font-normal text-body">· {{ __('min :qty pcs', ['qty' => $type->min_qty]) }}</span></span>
                                @unless ($type->active)
                                    <x-ui.badge variant="neutral">{{ __('Hidden') }}</x-ui.badge>
                                @endunless
                            </summary>
                            <form method="POST" action="{{ route('user.manufacturing.settings.product-types.update', $type) }}" class="mt-3">
                                @csrf
                                @method('PUT')
                                @include('manufacturing::user.product-type-fields', ['type' => $type])
                                <div class="mt-3 flex gap-2">
                                    <x-ui.button type="submit" size="sm">{{ __('Save') }}</x-ui.button>
                                </div>
                            </form>
                            <form method="POST" action="{{ route('user.manufacturing.settings.product-types.destroy', $type) }}" class="mt-2">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-sm text-error hover:underline">{{ __('Remove product type') }}</button>
                            </form>
                        </details>
                    </li>
                @endforeach
            </ul>
            <form method="POST" action="{{ route('user.manufacturing.settings.product-types.store') }}" class="rounded-xl border border-dashed border-border-soft p-4">
                @csrf
                <h3 class="mb-3 text-sm font-semibold text-title">{{ __('Add product type') }}</h3>
                @include('manufacturing::user.product-type-fields', ['type' => null])
                <x-ui.button type="submit" size="sm" class="mt-3">{{ __('Add') }}</x-ui.button>
            </form>
        </section>
    </div>
</x-layouts.user>
