@php
    $lines = fn (array $items): string => implode("\n", $items);
    $pairLines = fn (array $rows): string => implode("\n", array_map(fn (array $row): string => $row['title'].($row['text'] !== '' ? ' | '.$row['text'] : ''), $rows));
@endphp
<x-layouts.user :title="__('Factory profile & gallery')">
    <div class="space-y-4">
        <header class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <a href="{{ route('user.manufacturing.dashboard') }}" class="text-sm text-primary hover:underline">← {{ __('Dashboard') }}</a>
                <h1 class="heading-5 text-title font-bold">{{ __('Factory profile & gallery') }}</h1>
                <p class="text-sm text-body">{{ __('Shown to customers on your custom manufacturing pages.') }}</p>
            </div>
            <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.settings.edit') }}">
                <i class="ph ph-gear text-base"></i>
                <span>{{ __('Product types & settings') }}</span>
            </x-ui.button>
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
            <div class="card border-warning px-4 py-3 text-sm text-body">{{ __('Custom manufacturing is turned off, so these pages are hidden from customers until you turn it on in Settings.') }}</div>
        @endunless

        <form method="POST" action="{{ route('user.manufacturing.factory.profile.update') }}" class="dashboard-card">
            @csrf
            @method('PUT')
            <div class="flex items-center justify-between gap-3 border-b border-border-soft px-4 py-3">
                <h2 class="text-base font-semibold text-title">{{ __('Factory profile') }}</h2>
                <x-ui.button type="submit" size="sm">{{ __('Save profile') }}</x-ui.button>
            </div>
            <div class="grid gap-4 p-4 lg:grid-cols-[minmax(0,1fr)_15rem]">
                <div class="grid content-start gap-3 sm:grid-cols-6">
                    <label class="block text-sm sm:col-span-3">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Factory name') }}</span>
                        <input type="text" name="name" maxlength="120" value="{{ old('name', $profile['name']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm sm:col-span-3">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Tagline') }}</span>
                        <input type="text" name="tagline" maxlength="200" placeholder="{{ __('e.g. Knitwear made with care since 2005') }}" value="{{ old('tagline', $profile['tagline']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm sm:col-span-6">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('About the factory') }}</span>
                        <textarea name="about" rows="3" maxlength="5000" class="form-input form-input-sm">{{ old('about', $profile['about']) }}</textarea>
                    </label>
                    <label class="block text-sm sm:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Location') }}</span>
                        <input type="text" name="location" maxlength="200" value="{{ old('location', $profile['location']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm sm:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Established (year)') }}</span>
                        <input type="number" name="established_year" min="1800" max="{{ date('Y') }}" value="{{ old('established_year', $profile['established_year']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm sm:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Workers') }}</span>
                        <input type="text" name="workers" maxlength="40" placeholder="{{ __('e.g. 250+') }}" value="{{ old('workers', $profile['workers']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm sm:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Monthly capacity') }}</span>
                        <input type="text" name="monthly_capacity" maxlength="60" placeholder="{{ __('e.g. 120,000 pcs') }}" value="{{ old('monthly_capacity', $profile['monthly_capacity']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm sm:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Factory area') }}</span>
                        <input type="text" name="area_sqft" maxlength="40" placeholder="{{ __('e.g. 40,000 sq ft') }}" value="{{ old('area_sqft', $profile['area_sqft']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm sm:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Typical lead time') }}</span>
                        <input type="text" name="lead_time" maxlength="60" placeholder="{{ __('e.g. 30–45 days') }}" value="{{ old('lead_time', $profile['lead_time']) }}" class="form-input form-input-sm">
                    </label>
                </div>
                <div class="media-picker-wide">
                    <x-media.picker name="cover_media_id" :value="$profile['cover_media_id']" :label="__('Cover photo')" :hint="__('A wide photo of your factory floor works best.')" />
                </div>
            </div>
            <div class="border-t border-border-soft p-4">
                <h3 class="text-sm font-semibold text-title">{{ __('Leadership') }}</h3>
                <p class="mb-3 text-xs text-body">{{ __('Introduce the owner, CEO or managing director with a photo and a message to customers. The first person is shown largest.') }}</p>
                <div class="grid gap-x-6 gap-y-5 lg:grid-cols-3">
                    @for ($slot = 0; $slot < \App\Modules\Manufacturing\Models\ManufacturingSetting::MAX_LEADERS; $slot++)
                        @php($leader = $profile['leaders'][$slot] ?? [])
                        <fieldset class="min-w-0 space-y-3">
                            <legend class="mb-2 text-xs font-semibold text-neutral-600">{{ __('Person :number', ['number' => $slot + 1]) }}</legend>
                            <x-media.picker name="leaders[{{ $slot }}][media_id]" :value="old('leaders.'.$slot.'.media_id', $leader['media_id'] ?? null)" :hint="__('An upright portrait photo works best.')" />
                            <label class="block text-sm">
                                <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Name') }}</span>
                                <input type="text" name="leaders[{{ $slot }}][name]" maxlength="120" value="{{ old('leaders.'.$slot.'.name', $leader['name'] ?? '') }}" class="form-input form-input-sm">
                            </label>
                            <label class="block text-sm">
                                <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Position') }}</span>
                                <input type="text" name="leaders[{{ $slot }}][role]" maxlength="120" placeholder="{{ __('e.g. Managing Director') }}" value="{{ old('leaders.'.$slot.'.role', $leader['role'] ?? '') }}" class="form-input form-input-sm">
                            </label>
                            <label class="block text-sm">
                                <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Message') }}</span>
                                <textarea name="leaders[{{ $slot }}][message]" rows="5" maxlength="3000" placeholder="{{ __('What they want to tell customers') }}" class="form-input form-input-sm">{{ old('leaders.'.$slot.'.message', $leader['message'] ?? '') }}</textarea>
                            </label>
                        </fieldset>
                    @endfor
                </div>
            </div>
            <div class="border-t border-border-soft p-4">
                <h3 class="text-sm font-semibold text-title">{{ __('Trade details') }}</h3>
                <p class="mb-3 text-xs text-body">{{ __('Answers the first questions buyers ask. The minimum order comes from Settings.') }}</p>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
                    <label class="block text-sm lg:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Business type') }}</span>
                        <input type="text" name="business_type" maxlength="120" placeholder="{{ __('e.g. Manufacturer and exporter') }}" value="{{ old('business_type', $profile['business_type']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm lg:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Production lines') }}</span>
                        <input type="text" name="production_lines" maxlength="60" placeholder="{{ __('e.g. 12 sewing lines') }}" value="{{ old('production_lines', $profile['production_lines']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm lg:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Sample time') }}</span>
                        <input type="text" name="sample_time" maxlength="60" placeholder="{{ __('e.g. 7–10 days') }}" value="{{ old('sample_time', $profile['sample_time']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm lg:col-span-3">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Payment terms') }}</span>
                        <input type="text" name="payment_terms" maxlength="200" placeholder="{{ __('e.g. 50% advance, 50% before shipping') }}" value="{{ old('payment_terms', $profile['payment_terms']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm lg:col-span-3">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Shipping terms') }}</span>
                        <input type="text" name="shipping_terms" maxlength="200" placeholder="{{ __('e.g. FOB Chattogram, EXW, DDP') }}" value="{{ old('shipping_terms', $profile['shipping_terms']) }}" class="form-input form-input-sm">
                    </label>
                </div>
            </div>
            <div class="border-t border-border-soft p-4">
                <h3 class="text-sm font-semibold text-title">{{ __('Public contact') }}</h3>
                <p class="mb-3 text-xs text-body">{{ __('Shown to everyone on the factory page. Leave a field empty to hide it.') }}</p>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
                    <label class="block text-sm lg:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Contact person') }}</span>
                        <input type="text" name="contact_person" maxlength="120" placeholder="{{ __('e.g. Name, Export manager') }}" value="{{ old('contact_person', $profile['contact_person']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm lg:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Phone') }}</span>
                        <input type="tel" name="phone" maxlength="40" placeholder="{{ __('e.g. +880 1700 000000') }}" value="{{ old('phone', $profile['phone']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm lg:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Email') }}</span>
                        <input type="email" name="email" maxlength="160" value="{{ old('email', $profile['email']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm lg:col-span-4">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Full address') }}</span>
                        <input type="text" name="address" maxlength="300" value="{{ old('address', $profile['address']) }}" class="form-input form-input-sm">
                    </label>
                    <label class="block text-sm lg:col-span-2">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Working hours') }}</span>
                        <input type="text" name="working_hours" maxlength="120" placeholder="{{ __('e.g. Sat–Thu, 9:00–18:00') }}" value="{{ old('working_hours', $profile['working_hours']) }}" class="form-input form-input-sm">
                    </label>
                </div>
            </div>
            <div class="border-t border-border-soft p-4">
                <h3 class="text-sm font-semibold text-title">{{ __('What you offer') }}</h3>
                <p class="mb-3 text-xs text-body">{{ __('Write one entry per line in each box.') }}</p>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <label class="block text-sm">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Capabilities') }}</span>
                        <textarea name="capabilities" rows="4" class="form-input form-input-sm" placeholder="{{ __("Knitting\nDyeing\nCutting & sewing") }}">{{ old('capabilities', $lines($profile['capabilities'])) }}</textarea>
                    </label>
                    <label class="block text-sm">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Machinery') }}</span>
                        <textarea name="machines" rows="4" class="form-input form-input-sm" placeholder="{{ __("120 × Juki single needle\n8 × Auto cutting tables") }}">{{ old('machines', $lines($profile['machines'])) }}</textarea>
                    </label>
                    <label class="block text-sm">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Certifications') }}</span>
                        <textarea name="certifications" rows="4" class="form-input form-input-sm" placeholder="{{ __("OEKO-TEX Standard 100\nBSCI") }}">{{ old('certifications', $lines($profile['certifications'])) }}</textarea>
                    </label>
                    <label class="block text-sm">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Brands we have made for') }}</span>
                        <textarea name="clients" rows="4" class="form-input form-input-sm">{{ old('clients', $lines($profile['clients'])) }}</textarea>
                    </label>
                    <label class="block text-sm">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Export markets') }}</span>
                        <textarea name="export_markets" rows="4" class="form-input form-input-sm" placeholder="{{ __("Germany\nUnited Kingdom") }}">{{ old('export_markets', $lines($profile['export_markets'])) }}</textarea>
                    </label>
                    <label class="block text-sm">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Sustainability and worker care') }}</span>
                        <textarea name="sustainability" rows="4" class="form-input form-input-sm" placeholder="{{ __("Solar-powered sewing floor\nOn-site medical room") }}">{{ old('sustainability', $lines($profile['sustainability'])) }}</textarea>
                    </label>
                </div>
            </div>
            <div class="border-t border-border-soft p-4">
                <h3 class="text-sm font-semibold text-title">{{ __('Process, history and questions') }}</h3>
                <p class="mb-3 text-xs text-body">{{ __('One entry per line. Put a | between the title and the description.') }}</p>
                <div class="grid gap-3 lg:grid-cols-2">
                    <label class="block text-sm">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Highlights (title | description)') }}</span>
                        <textarea name="highlights" rows="4" class="form-input form-input-sm" placeholder="{{ __("In-house QC | Every piece checked before packing") }}">{{ old('highlights', $pairLines($profile['highlights'])) }}</textarea>
                    </label>
                    <label class="block text-sm">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Quality process, in order (step | description)') }}</span>
                        <textarea name="quality_steps" rows="4" class="form-input form-input-sm" placeholder="{{ __("Fabric inspection | Every roll checked before cutting\nFinal inspection | Finished goods checked before packing") }}">{{ old('quality_steps', $pairLines($profile['quality_steps'])) }}</textarea>
                    </label>
                    <label class="block text-sm">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Company timeline (year | what happened)') }}</span>
                        <textarea name="milestones" rows="4" class="form-input form-input-sm" placeholder="{{ __("2012 | Factory founded\n2018 | Second sewing floor opened") }}">{{ old('milestones', $pairLines($profile['milestones'])) }}</textarea>
                    </label>
                    <label class="block text-sm">
                        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Questions and answers (question | answer)') }}</span>
                        <textarea name="faqs" rows="4" class="form-input form-input-sm" placeholder="{{ __("Can I visit the factory? | Yes, contact us to book a visit.") }}">{{ old('faqs', $pairLines($profile['faqs'])) }}</textarea>
                    </label>
                </div>
            </div>
            <div class="flex justify-end border-t border-border-soft px-4 py-3">
                <x-ui.button type="submit" size="sm">{{ __('Save profile') }}</x-ui.button>
            </div>
        </form>

        <section class="dashboard-card">
            <div class="flex items-center justify-between gap-3 border-b border-border-soft px-4 py-3">
                <h2 class="text-base font-semibold text-title">{{ __('Gallery') }} <span class="text-sm font-normal text-body">({{ $gallery->count() }})</span></h2>
                <x-ui.button size="sm" variant="outline" data-modal-open="gallery-item-new">
                    <i class="ph ph-plus text-base"></i>
                    <span>{{ __('Add to gallery') }}</span>
                </x-ui.button>
            </div>
            @if ($gallery->isEmpty())
                <p class="px-4 py-8 text-center text-sm text-body">{{ __('No gallery items yet. Add photos and short videos of your factory, production and finished products.') }}</p>
            @else
                <ul class="grid grid-cols-2 gap-3 p-4 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-6">
                    @foreach ($gallery as $item)
                        <li>
                            <button type="button" data-modal-open="gallery-item-{{ $item->id }}" class="group block w-full cursor-pointer overflow-hidden rounded-md border border-border-soft text-left transition hover:border-primary focus-visible:border-primary">
                                <span class="relative block aspect-[4/3] bg-neutral-100">
                                    @if ($item->media?->isImage())
                                        <img src="{{ $item->media->thumbnail_url }}" alt="" loading="lazy" class="size-full object-cover">
                                    @else
                                        <span class="grid size-full place-items-center text-neutral-400"><i class="ph ph-video-camera text-2xl"></i></span>
                                    @endif
                                    @unless ($item->active)
                                        <x-ui.badge variant="dark" class="absolute left-2 top-2">{{ __('Hidden') }}</x-ui.badge>
                                    @endunless
                                </span>
                                <span class="flex items-center gap-2 px-2.5 py-2">
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-semibold text-title">{{ $item->caption ?: __('Untitled') }}</span>
                                        <span class="block truncate text-xs text-body">{{ __(ucfirst($item->category)) }}@if ($item->productType) · {{ $item->productType->name }}@endif</span>
                                    </span>
                                    <i class="ph ph-pencil-simple text-base text-neutral-400 group-hover:text-primary" aria-hidden="true"></i>
                                    <span class="sr-only">{{ __('Edit') }}</span>
                                </span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    <x-ui.modal id="gallery-item-new" :title="__('Add to gallery')">
        <form method="POST" action="{{ route('user.manufacturing.factory.gallery.store') }}">
            @csrf
            @include('manufacturing::user.gallery-item-fields', ['item' => null])
            <div class="mt-4 flex justify-end">
                <x-ui.button type="submit" size="sm">{{ __('Add') }}</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
    @foreach ($gallery as $item)
        <x-ui.modal id="gallery-item-{{ $item->id }}" :title="__('Edit gallery item')">
            <form id="gallery-item-form-{{ $item->id }}" method="POST" action="{{ route('user.manufacturing.factory.gallery.update', $item) }}">
                @csrf
                @method('PUT')
                @include('manufacturing::user.gallery-item-fields', ['item' => $item])
            </form>
            <div class="mt-4 flex items-center justify-between gap-3">
                <form method="POST" action="{{ route('user.manufacturing.factory.gallery.destroy', $item) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="cursor-pointer text-sm text-error hover:underline" data-confirm data-confirm-title="{{ __('Remove from gallery?') }}" data-confirm-message="{{ __('Customers will no longer see it. The file stays in your Media Library.') }}" data-confirm-button="{{ __('Remove') }}">{{ __('Remove from gallery') }}</button>
                </form>
                <x-ui.button type="submit" size="sm" form="gallery-item-form-{{ $item->id }}">{{ __('Save') }}</x-ui.button>
            </div>
        </x-ui.modal>
    @endforeach
</x-layouts.user>
