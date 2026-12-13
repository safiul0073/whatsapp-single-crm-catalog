@php
    $lines = fn (array $items): string => implode("\n", $items);
    $highlightLines = implode("\n", array_map(fn (array $row): string => trim($row['title'].($row['text'] !== '' ? ' | '.$row['text'] : '')), $profile['highlights']));
@endphp
<x-layouts.user :title="__('Factory profile & gallery')">
    <div class="space-y-6">
        <header>
            <a href="{{ route('user.manufacturing.dashboard') }}" class="text-sm text-primary hover:underline">← {{ __('Dashboard') }}</a>
            <h1 class="heading-3 text-title font-bold">{{ __('Factory profile & gallery') }}</h1>
            <p class="mt-1 text-sm text-body">{{ __('Shown to customers at :factory and :gallery, linked from your custom manufacturing page.', ['factory' => '/custom-manufacturing/factory', 'gallery' => '/custom-manufacturing/gallery']) }}</p>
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

        @unless ($settings->enabled)
            <div class="card border-warning p-4 text-sm text-body">{{ __('Custom manufacturing is turned off, so these pages are hidden from customers until you turn it on in Settings.') }}</div>
        @endunless

        <form method="POST" action="{{ route('user.manufacturing.factory.profile.update') }}" class="card p-4 sm:p-5 space-y-5">
            @csrf
            @method('PUT')
            <div>
                <h2 class="heading-5">{{ __('Factory profile') }}</h2>
                <p class="text-sm text-body">{{ __('Tell customers who you are, what you make and what your factory can do.') }}</p>
            </div>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Factory name') }}</span>
                    <input type="text" name="name" maxlength="120" value="{{ old('name', $profile['name']) }}" class="form-input w-full">
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Tagline') }}</span>
                    <input type="text" name="tagline" maxlength="200" value="{{ old('tagline', $profile['tagline']) }}" class="form-input w-full" placeholder="{{ __('e.g. Knitwear made with care since 2005') }}">
                </label>
                <label class="text-sm sm:col-span-2">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('About the factory') }}</span>
                    <textarea name="about" rows="6" maxlength="5000" class="form-textarea w-full">{{ old('about', $profile['about']) }}</textarea>
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Location') }}</span>
                    <input type="text" name="location" maxlength="200" value="{{ old('location', $profile['location']) }}" class="form-input w-full">
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Established (year)') }}</span>
                    <input type="number" name="established_year" min="1800" max="{{ date('Y') }}" value="{{ old('established_year', $profile['established_year']) }}" class="form-input w-full">
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Workers') }}</span>
                    <input type="text" name="workers" maxlength="40" value="{{ old('workers', $profile['workers']) }}" class="form-input w-full" placeholder="{{ __('e.g. 250+') }}">
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Monthly capacity') }}</span>
                    <input type="text" name="monthly_capacity" maxlength="60" value="{{ old('monthly_capacity', $profile['monthly_capacity']) }}" class="form-input w-full" placeholder="{{ __('e.g. 120,000 pcs') }}">
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Factory area') }}</span>
                    <input type="text" name="area_sqft" maxlength="40" value="{{ old('area_sqft', $profile['area_sqft']) }}" class="form-input w-full" placeholder="{{ __('e.g. 40,000 sq ft') }}">
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Typical lead time') }}</span>
                    <input type="text" name="lead_time" maxlength="60" value="{{ old('lead_time', $profile['lead_time']) }}" class="form-input w-full" placeholder="{{ __('e.g. 30–45 days') }}">
                </label>
                <div class="sm:col-span-2">
                    <x-media.picker name="cover_media_id" :value="$profile['cover_media_id']" :label="__('Cover photo')" :hint="__('A wide photo of your factory floor works best.')" />
                </div>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Capabilities (one per line)') }}</span>
                    <textarea name="capabilities" rows="5" class="form-textarea w-full" placeholder="{{ __("Knitting\nDyeing\nCutting & sewing") }}">{{ old('capabilities', $lines($profile['capabilities'])) }}</textarea>
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Machinery (one per line)') }}</span>
                    <textarea name="machines" rows="5" class="form-textarea w-full" placeholder="{{ __("120 × Juki single needle\n8 × Auto cutting tables") }}">{{ old('machines', $lines($profile['machines'])) }}</textarea>
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Certifications (one per line)') }}</span>
                    <textarea name="certifications" rows="4" class="form-textarea w-full" placeholder="{{ __("OEKO-TEX Standard 100\nBSCI") }}">{{ old('certifications', $lines($profile['certifications'])) }}</textarea>
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Brands we have made for (one per line)') }}</span>
                    <textarea name="clients" rows="4" class="form-textarea w-full">{{ old('clients', $lines($profile['clients'])) }}</textarea>
                </label>
                <label class="text-sm sm:col-span-2">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('Highlights (one per line, "Title | description")') }}</span>
                    <textarea name="highlights" rows="4" class="form-textarea w-full" placeholder="{{ __('In-house QC | Every piece checked before packing') }}">{{ old('highlights', $highlightLines) }}</textarea>
                </label>
            </div>
            <p class="text-xs text-body">{{ __('Products you build come from your product types in Settings.') }}</p>
            <x-ui.button type="submit" size="sm">{{ __('Save profile') }}</x-ui.button>
        </form>

        <section class="card p-4 sm:p-5 space-y-4">
            <div>
                <h2 class="heading-5">{{ __('Gallery') }}</h2>
                <p class="text-sm text-body">{{ __('Photos and short videos of your factory, production and finished products.') }}</p>
            </div>
            <ul class="divide-y divide-border-soft">
                @forelse ($gallery as $item)
                    <li class="py-3">
                        <details>
                            <summary class="flex cursor-pointer items-center gap-3">
                                @if ($item->media?->isImage())
                                    <img src="{{ $item->media->thumbnail_url }}" alt="" class="size-12 rounded-lg object-cover">
                                @else
                                    <span class="grid size-12 place-items-center rounded-lg bg-neutral-100"><i class="ph ph-video-camera text-lg"></i></span>
                                @endif
                                <span class="min-w-0 flex-1 text-sm">
                                    <span class="block truncate font-semibold text-title">{{ $item->caption ?: __('Untitled') }}</span>
                                    <span class="block text-xs text-body">{{ __(ucfirst($item->category)) }}@if ($item->productType) · {{ $item->productType->name }}@endif</span>
                                </span>
                                @unless ($item->active)
                                    <x-ui.badge variant="neutral">{{ __('Hidden') }}</x-ui.badge>
                                @endunless
                            </summary>
                            <form method="POST" action="{{ route('user.manufacturing.factory.gallery.update', $item) }}" class="mt-3">
                                @csrf
                                @method('PUT')
                                @include('manufacturing::user.gallery-item-fields', ['item' => $item])
                                <x-ui.button type="submit" size="sm" class="mt-3">{{ __('Save') }}</x-ui.button>
                            </form>
                            <form method="POST" action="{{ route('user.manufacturing.factory.gallery.destroy', $item) }}" class="mt-2">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-sm text-error hover:underline">{{ __('Remove from gallery') }}</button>
                            </form>
                        </details>
                    </li>
                @empty
                    <li class="py-3 text-sm text-body">{{ __('No gallery items yet.') }}</li>
                @endforelse
            </ul>
            <form method="POST" action="{{ route('user.manufacturing.factory.gallery.store') }}" class="rounded-xl border border-dashed border-border-soft p-4">
                @csrf
                <h3 class="mb-3 text-sm font-semibold text-title">{{ __('Add to gallery') }}</h3>
                @include('manufacturing::user.gallery-item-fields', ['item' => null])
                <x-ui.button type="submit" size="sm" class="mt-3">{{ __('Add') }}</x-ui.button>
            </form>
        </section>
    </div>
</x-layouts.user>
