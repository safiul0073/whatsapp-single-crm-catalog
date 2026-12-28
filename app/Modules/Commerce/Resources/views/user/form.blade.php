@php
    $isEdit = (bool) $product;
    $galleryState = $product ? $product->gallery->map(fn ($item) => [
        'id' => $item->media_id,
        'name' => $item->media?->name,
        'url' => $item->media?->url,
        'type' => $item->media_type,
        'alt_text' => $item->alt_text,
        'color_id' => $item->color_id,
        'is_primary' => $item->is_primary,
    ])->values()->all() : [];

    $colorState = $product ? $product->colors->map(fn ($color) => [
        'id' => $color->id,
        'name' => $color->name ?? '',
        'hex_code' => $color->hex_code ?: '#2563EB',
        'color_family' => $color->color_family ?? '',
        'swatch_media_id' => $color->swatch_media_id,
        'swatch_image_url' => $color->swatchMedia?->url,
        'display_name' => $color->display_name,
    ])->values()->all() : [];

    $tierPricesState = $product ? $product->tierPrices->map(fn ($tp) => [
        'min_quantity' => $tp->min_quantity,
        'max_quantity' => $tp->max_quantity,
        'unit_price' => $tp->unit_price,
        'discount_percentage' => $tp->discount_percentage,
    ])->values()->all() : [];

    $sizeOption = $product?->options->first(fn ($o) => strtolower($o->code) === 'size' || strtolower($o->name) === 'size');
    $sizeState = $sizeOption ? $sizeOption->values->map(function ($v) {
        return [
            'value' => $v->value,
            'weight' => $v->weight,
            'weight_unit' => $v->weight_unit ?? 'kg',
        ];
    })->all() : ($product ? $product->variants->pluck('size')->filter()->unique()->map(fn($s) => ['value' => $s, 'weight' => null, 'weight_unit' => 'kg'])->values()->all() : [
        ['value' => '1YRS', 'weight' => null, 'weight_unit' => 'kg'],
        ['value' => '2YRS', 'weight' => null, 'weight_unit' => 'kg'],
        ['value' => '4YRS', 'weight' => null, 'weight_unit' => 'kg'],
        ['value' => '6YRS', 'weight' => null, 'weight_unit' => 'kg'],
        ['value' => '8YRS', 'weight' => null, 'weight_unit' => 'kg'],
        ['value' => '10YRS', 'weight' => null, 'weight_unit' => 'kg'],
        ['value' => '12YRS', 'weight' => null, 'weight_unit' => 'kg'],
        ['value' => '14YRS', 'weight' => null, 'weight_unit' => 'kg'],
    ]);

    $featureHighlightsState = is_array($product?->feature_highlights)
        ? $product->feature_highlights
        : [
            ['label' => 'Premium Tech Fleece', 'icon' => 'ph-t-shirt'],
        ];

    $shippingCountriesState = is_array($product?->shipping_countries)
        ? $product->shipping_countries
        : ['USA', 'Canada'];

    $productLayout = $typeMap[$product?->category_id ?? $categories->first()?->id]['layout'] ?? 'apparel';
    $specificationsState = is_array($product?->specifications)
        ? $product->specifications
        : ($productLayout !== 'apparel' ? [
            ['attribute' => 'Material', 'value' => $product?->material ?: ''],
            ['attribute' => 'Shipping', 'value' => $product?->shipping_info ?: ''],
        ] : [
            ['attribute' => 'Material', 'value' => $product?->material ?: 'Tech Fleece (Premium Quality)'],
            ['attribute' => 'Fit', 'value' => $product?->fit ?: 'USA True-to-Size'],
            ['attribute' => 'Set Includes', 'value' => $product?->set_includes ?: 'Hoodie + Jogger Pants'],
            ['attribute' => 'Gender', 'value' => $product?->gender ?: 'Unisex (Boys & Girls)'],
            ['attribute' => 'Season', 'value' => $product?->season ?: 'All Season'],
            ['attribute' => 'MOQ', 'value' => ($product?->moq ?: '40').' Set'],
            ['attribute' => 'Shipping', 'value' => $product?->shipping_info ?: 'USA & Canada (6-10 Working Days)'],
        ]);

    $currentStep = (int) ($step ?? 1);
    $wholesaleEnabled = $wholesaleEnabled ?? true;
    $colorState = old('colors', $colorState) ?: [];
    $tierPricesState = old('tier_prices', $tierPricesState) ?: [];
    $featureHighlightsState = old('feature_highlights', $featureHighlightsState) ?: [];
    $shippingCountriesState = old('shipping_countries', $shippingCountriesState) ?: [];
    $specificationsState = old('specifications', $specificationsState) ?: [];
    $sizeState = old('options.0.values', $sizeState) ?: [];
@endphp

<x-layouts.user :title="$isEdit ? __('Edit product — :name', ['name' => $product->name]) : __('Add Product')" :hide-help="true">
    <div
        class="mx-auto max-w-7xl space-y-6"
        x-data="commerceProductWizard(@js([
            'gallery' => $galleryState,
            'colors' => $colorState,
            'sizes' => $sizeState,
            'tierPrices' => $tierPricesState,
            'featureHighlights' => $featureHighlightsState,
            'featureIconPresets' => array_column($featureIcons ?? [], 'icon'),
            'shippingCountries' => $shippingCountriesState,
            'specifications' => $specificationsState,
            'sizeChart' => old('size_chart', $product?->size_chart),
            'variants' => $variantPreview ?? [],
            'variantPresets' => $variantPresets ?? [],
            'presetStoreUrl' => route('user.commerce.variants.store'),
            'basePrice' => (float) ($product?->single_piece_price ?? 9.00),
            'productSlug' => $product?->slug ?? 'PROD',
            'previewUrl' => $isEdit ? route('user.commerce.products.variants.preview', $product) : null
        ]))"
        @change="dirty = true"
    >
        {{-- Hidden Media Picker Bridge: connects Alpine actions to DOM-based media picker --}}
        <div id="commerceMediaPickerBridge" class="hidden" data-media-picker data-media-accept="all" data-media-multiple="true">
            <button type="button" data-media-picker-trigger></button>
        </div>
        {{-- Header Bar --}}
        <header class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between pb-2">
            <div>
                <nav class="flex items-center gap-1.5 text-xs font-medium text-neutral-500 mb-1" aria-label="Breadcrumb">
                    <a href="{{ route('user.commerce.products.index') }}" class="hover:text-neutral-900 transition-colors">{{ __('Products') }}</a>
                    <span class="text-neutral-400">/</span>
                    <span class="text-neutral-800 font-semibold">{{ $isEdit ? __('Edit Product') : __('Add Product') }}</span>
                </nav>
                <h1 class="text-2xl font-black tracking-tight text-neutral-900">{{ $isEdit ? $product->name : __('Add Product') }}</h1>
            </div>
            @if($isEdit)
                <div class="flex flex-wrap items-center gap-2 lg:flex-nowrap lg:justify-end">
                    @can('commerce.products.manage')
                        <x-ui.button variant="primary" size="sm" href="{{ route('user.commerce.products.create', in_array($productKind ?? null, ['wholesale', 'retail'], true) ? ['mode' => $productKind] : []) }}" class="whitespace-nowrap" data-create-another-product><i class="ph ph-plus"></i> {{ __('Add product') }}</x-ui.button>
                        <form method="POST" action="{{ route('user.commerce.products.duplicate', $product) }}">
                            @csrf
                            <button type="submit" class="btn btn-outline btn-sm whitespace-nowrap">
                                <i class="ph ph-copy"></i> {{ __('Duplicate') }}
                            </button>
                        </form>
                        <form method="POST" action="{{ route('user.commerce.products.duplicate', $product) }}">
                            @csrf
                            <input type="hidden" name="as_new_color" value="1">
                            <button type="submit" class="btn btn-outline btn-sm whitespace-nowrap" data-duplicate-new-color>
                                <i class="ph ph-palette"></i> {{ __('Duplicate as new color') }}
                            </button>
                        </form>
                    @endcan
                    @include('commerce::user.partials.product-catalog')
                    @include('commerce::user.partials.product-showcase')
                </div>
            @endif
        </header>

        @foreach($readinessWarnings ?? [] as $warning)
            <div class="mt-3 flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800" data-readiness-warning="{{ $warning['code'] }}">
                <i class="ph ph-scales text-base"></i>
                <span>{{ $warning['message'] }}</span>
            </div>
        @endforeach

        {{-- Screenshot-Matched Tab Navigation --}}
        <div class="overflow-x-auto no-scrollbar -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 pt-4 border-b border-neutral-200 bg-white mb-8">
            <nav class="flex items-end justify-between min-w-[800px] w-full" aria-label="Progress">
                @php
                    $steps = [
                        1 => ['label' => __('Basic Info')],
                        2 => ['label' => __('Images')],
                        3 => ['label' => __('Sizes')],
                        4 => ['label' => __('Colors')],
                        5 => ['label' => __('Pricing & MOQ')],
                        6 => ['label' => __('Wholesale')],
                        7 => ['label' => __('Features')],
                        8 => ['label' => __('Description')],
                        9 => ['label' => __('Specifications')],
                    ];
                    if (! $wholesaleEnabled) {
                        unset($steps[6]);
                    }
                @endphp

                @foreach($steps as $stepNum => $sData)
                    @php
                        $isActive = $currentStep === $stepNum;
                        $isAccessible = $isEdit || $stepNum === 1;
                        $isCompleted = $isEdit && $product->wizard_step > $stepNum;
                        $prevCompleted = $isEdit && $product->wizard_step > ($stepNum - 1);
                        $url = $isEdit ? route('user.commerce.products.edit', ['product' => $product, 'step' => $stepNum]) : '#';
                    @endphp
                    
                    <a href="{{ $isAccessible ? $url : '#' }}" class="relative flex flex-col items-center gap-2.5 px-6 pt-5 pb-4 transition-colors flex-1 {{ $isActive ? 'bg-primary/5' : ($isAccessible ? 'hover:bg-neutral-50' : 'opacity-60 cursor-not-allowed') }}">
                        
                        {{-- Active Bottom Border --}}
                        @if($isActive)
                            <div class="absolute bottom-0 left-0 w-full h-[3px] bg-primary z-20"></div>
                        @endif

                        {{-- Left Half Line --}}
                        @if(!$loop->first)
                            <div class="absolute left-0 w-[50%] top-[36px] h-[2px] -translate-y-1/2 z-0 {{ $prevCompleted ? 'bg-primary' : 'bg-neutral-200' }}"></div>
                        @endif

                        {{-- Right Half Line --}}
                        @if(!$loop->last)
                            <div class="absolute right-0 w-[50%] top-[36px] h-[2px] -translate-y-1/2 z-0 {{ $isCompleted ? 'bg-primary' : 'bg-neutral-200' }}"></div>
                        @endif

                        {{-- Circle --}}
                        <span class="relative z-10 flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-xs transition-colors {{ $isActive || $isCompleted ? 'bg-primary text-white shadow-sm shadow-primary/20' : ($isAccessible ? 'bg-white border border-neutral-300 text-neutral-500' : 'bg-white border border-neutral-200 text-neutral-400') }}">
                            @if($isCompleted)
                                <i class="ph-bold ph-check text-sm"></i>
                            @else
                                <span class="font-bold">{{ $stepNum }}</span>
                            @endif
                        </span>
                        
                        {{-- Label --}}
                        <span class="relative z-10 text-[11px] font-bold tracking-wide whitespace-nowrap {{ $isActive ? 'text-neutral-900' : ($isCompleted ? 'text-neutral-700' : 'text-neutral-500') }}">
                            {{ $sData['label'] }}
                        </span>
                    </a>
                @endforeach
            </nav>
        </div>

        {{-- Validation Error Alert --}}
        @if ($errors->any())
            <div class="rounded-md border border-red-200 bg-red-50 p-4 text-red-800 shadow-xs">
                <div class="flex items-center gap-2 font-bold text-sm mb-1.5">
                    <i class="ph ph-warning-circle text-lg text-red-600"></i>
                    <span>{{ __('Please correct the following errors before proceeding:') }}</span>
                </div>
                <ul class="list-disc list-inside text-xs text-red-700 space-y-1 ml-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($product?->retailSource)
            <div class="mb-4 flex flex-wrap items-center gap-2 rounded-md border border-primary/20 bg-primary/5 px-4 py-2.5 text-sm text-body" data-retail-copy-notice>
                <i class="ph ph-storefront text-primary"></i>
                <span>{{ __('Retail copy for custom orders. Its pieces were moved from the wholesale product.') }}</span>
                <a href="{{ route('user.commerce.products.edit', ['product' => $product->retailSource, 'step' => 5]) }}" class="font-semibold text-primary hover:underline">{{ __('Open :product (wholesale)', ['product' => $product->retailSource->name]) }}</a>
            </div>
        @endif

        {{-- STEP 1: Basic Information --}}
        @if($currentStep === 1)
            @php
                $kinds = $kinds ?? ['wholesale', 'retail'];
                $selectedKind = old('selling_mode', in_array($productKind ?? null, $kinds, true) ? $productKind : (count($kinds) === 1 ? $kinds[0] : ''));
            @endphp
            <form method="POST" action="{{ $isEdit ? route('user.commerce.products.details.update', $product) : route('user.commerce.products.store') }}" class="space-y-6" @submit="markSaved()" x-data="{ kind: @js($selectedKind) }">
                @csrf @if($isEdit) @method('PUT') @endif
                <input type="hidden" name="next_step" value="2">

                <section class="bg-white -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 py-6 sm:py-8 border-b border-neutral-200">
                    <h2 class="text-lg font-bold text-neutral-900">{{ __('Basic Information') }}</h2>
                    <p class="text-xs text-neutral-500 mt-0.5">{{ __('Enter the core title, SKU, short excerpt description, and prices for this product.') }}</p>

                    <div class="mt-6 grid gap-5 md:grid-cols-2">
                        {{-- Product kind: each product is retail or wholesale, never both --}}
                        @if(count($kinds) > 1)
                        <fieldset class="md:col-span-2" data-product-kind>
                            <legend class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700">{{ __('Product kind *') }}</legend>
                            @if(($productKind ?? null) === 'both' && ! old('selling_mode'))
                                <p class="mb-2 flex items-center gap-1.5 rounded-md bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800"><i class="ph ph-warning-circle"></i>{{ __('This product sells as both retail and wholesale today. Pick one kind to save it.') }}</p>
                            @endif
                            <div class="grid gap-3 sm:grid-cols-2">
                                @foreach($kinds as $kind)
                                    <label class="flex cursor-pointer items-start gap-3 rounded-md border p-4 transition" :class="kind === @js($kind) ? 'border-primary bg-primary/5 ring-1 ring-primary' : 'border-neutral-200 hover:border-neutral-300'">
                                        <input type="radio" name="selling_mode" value="{{ $kind }}" class="mt-1" x-model="kind" required>
                                        <span>
                                            <span class="flex items-center gap-1.5 text-sm font-bold text-neutral-900"><i @class(['ph', 'ph-package' => $kind === 'wholesale', 'ph-t-shirt' => $kind === 'retail'])></i>{{ $kind === 'retail' ? __('Retail') : __('Wholesale') }}</span>
                                            <span class="mt-0.5 block text-xs text-neutral-500">{{ $kind === 'retail' ? __('Sold as single pieces. Customers also put these in Custom Order boxes.') : __('Sold in bulk with MOQ, size ratios and wholesale prices.') }}</span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            @error('selling_mode')
                                <p class="text-xs font-semibold text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                        </fieldset>
                        @else
                            <input type="hidden" name="selling_mode" value="{{ $kinds[0] }}">
                        @endif

                        {{-- Product Name --}}
                        <div>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="product_name">{{ __('Product Name *') }}</label>
                            <input id="product_name" class="form-input text-sm @error('name') border-red-500 ring-1 ring-red-500 @enderror" name="name" required maxlength="255" value="{{ old('name', $product?->name) }}" placeholder="{{ __('Nike Sportswear Tech Fleece Kids Full-Zip Tracksuit') }}">
                            @error('name')
                                <p class="text-xs font-semibold text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- SKU --}}
                        <div>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="product_sku">{{ __('SKU *') }}</label>
                            <input id="product_sku" class="form-input text-sm font-mono uppercase @error('sku') border-red-500 ring-1 ring-red-500 @enderror" name="sku" maxlength="120" value="{{ old('sku', $product?->sku ?? ('NTFKIDS-'.str_pad((string)($product?->id ?? 1), 3, '0', STR_PAD_LEFT))) }}" placeholder="{{ __('NTFKIDS-001') }}">
                            @error('sku')
                                <p class="text-xs font-semibold text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Short Description --}}
                        <div class="md:col-span-2">
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="short_description">{{ __('Short Description *') }}</label>
                            <textarea id="short_description" class="form-input text-sm min-h-20 @error('short_description') border-red-500 ring-1 ring-red-500 @enderror" name="short_description" maxlength="1000" placeholder="{{ __('Premium Tech Fleece 2-Piece Set – Hoodie & Jogger. Designed for all-day comfort and a sporty look.') }}">{{ old('short_description', $product?->short_description) }}</textarea>
                            @error('short_description')
                                <p class="text-xs font-semibold text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Wholesale Price --}}
                        @if(in_array('wholesale', $kinds, true))
                        <div class="rounded-md border border-emerald-500/30 bg-emerald-50/30 p-4" x-show="kind === 'wholesale'" x-cloak>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-emerald-800" for="wholesale_price">{{ __('Wholesale Price *') }}</label>
                            <div class="flex items-center gap-2 mt-1">
                                <input id="wholesale_price" type="number" step="0.01" min="0.01" class="form-input font-bold text-emerald-700 flex-1 @error('wholesale_price') border-red-500 ring-1 ring-red-500 @enderror" name="wholesale_price" :required="kind === 'wholesale'" :disabled="kind !== 'wholesale'" value="{{ old('wholesale_price', $product?->wholesale_price ?? "") }}" placeholder="800">
                                <span class="rounded-md bg-emerald-100 px-3 py-2 text-xs font-bold text-emerald-800">USD</span>
                            </div>
                            @error('wholesale_price')
                                <p class="text-xs font-semibold text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                        </div>
                        @endif

                        {{-- Referral Commission --}}
                        @if($referralCommissionEnabled ?? false)
                        @php
                            $commissionType = old('referral_commission_type', $product?->referral_commission_type ?? '');
                        @endphp
                        <div class="rounded-md border border-amber-500/30 bg-amber-50/40 p-4" data-referral-commission>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-amber-800" for="referral_commission_type">{{ __('Referral Commission') }}</label>
                            <p class="text-[11px] text-neutral-500">{{ __('What a referrer earns per item when a referred customer buys this product. Leave on store default to use the referral program rule.') }}</p>
                            <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                <select id="referral_commission_type" name="referral_commission_type" class="form-input text-sm cursor-pointer @error('referral_commission_type') border-red-500 ring-1 ring-red-500 @enderror">
                                    <option value="" @selected($commissionType === '')>{{ __('Use store default') }}</option>
                                    <option value="fixed" @selected($commissionType === 'fixed')>{{ __('Fixed amount per item') }}</option>
                                    <option value="percent" @selected($commissionType === 'percent')>{{ __('% of item price') }}</option>
                                </select>
                                <input id="referral_commission_value" type="number" step="0.01" min="0" class="form-input @error('referral_commission_value') border-red-500 ring-1 ring-red-500 @enderror" name="referral_commission_value" value="{{ old('referral_commission_value', $product?->referral_commission_value !== null ? (float) $product->referral_commission_value : '') }}" placeholder="{{ __('Amount or %') }}" aria-label="{{ __('Commission value') }}">
                            </div>
                            @error('referral_commission_type')
                                <p class="text-xs font-semibold text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                            @error('referral_commission_value')
                                <p class="text-xs font-semibold text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                        </div>
                        @endif

                        {{-- Retail Price --}}
                        <div class="rounded-md border border-border/80 bg-neutral-50/50 p-4" x-show="kind !== 'wholesale'" x-cloak>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="single_piece_price">{{ __('Retail Price') }}</label>
                            <div class="flex items-center gap-2 mt-1">
                                <input id="single_piece_price" type="number" step="0.01" min="0.01" class="form-input font-bold flex-1 @error('single_piece_price') border-red-500 ring-1 ring-red-500 @enderror" name="single_piece_price" value="{{ old('single_piece_price', $product?->single_piece_price ?? "") }}" placeholder="1200">
                                <span class="rounded-md bg-neutral-200 px-3 py-2 text-xs font-bold text-neutral-700">USD</span>
                            </div>
                            @error('single_piece_price')
                                <p class="text-xs font-semibold text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Suggested resale price (Open Deals profit calculator) --}}
                        <div class="rounded-md border border-border/80 bg-neutral-50/50 p-4" x-show="kind !== 'wholesale'" x-cloak>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="suggested_resale_price">{{ __('Suggested resale price (optional)') }}</label>
                            <div class="flex items-center gap-2 mt-1">
                                <input id="suggested_resale_price" type="number" step="0.01" min="0.01" class="form-input flex-1 @error('suggested_resale_price') border-red-500 ring-1 ring-red-500 @enderror" name="suggested_resale_price" value="{{ old('suggested_resale_price', $product?->suggested_resale_price ?? "") }}" placeholder="{{ __('e.g. 24.99') }}">
                                <span class="rounded-md bg-neutral-200 px-3 py-2 text-xs font-bold text-neutral-700">USD</span>
                            </div>
                            <p class="text-[11px] text-neutral-500 mt-1">{{ __('Prefills the resale profit calculator on Open Deals. Shoppers can change it.') }}</p>
                            @error('suggested_resale_price')
                                <p class="text-xs font-semibold text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Category --}}
                        <div>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="category_id">{{ __('Category') }}</label>
                            @php
                                $selectedCategoryId = old('category_id', $product?->category_id ?? request('category_id') ?? $categories->first()?->id);
                            @endphp
                            <select id="category_id" class="form-input text-sm cursor-pointer" name="category_id">
                                <option value="">{{ __('Select category') }}</option>
                                @foreach($categories as $category)
                                    <option value="{{ $category->id }}" @selected((string)$selectedCategoryId === (string)$category->id)>
                                        {{ $category->path }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        {{-- Category type attributes --}}
                        <div
                            class="col-span-full"
                            x-data="{
                                map: @js($typeMap),
                                values: @js(old('attribute_values', $product?->attribute_values ?? [])),
                                categoryId: @js((string) $selectedCategoryId),
                                get type() { return this.map[this.categoryId] ?? null },
                            }"
                            x-init="document.getElementById('category_id').addEventListener('change', (event) => { categoryId = event.target.value })"
                            x-show="type && type.attributes.length > 0"
                            x-cloak
                        >
                            <p class="mb-2 text-xs font-bold uppercase tracking-wider text-neutral-700" x-text="type ? type.name + ' {{ __('details') }}' : ''"></p>
                            <div class="grid gap-4 sm:grid-cols-2">
                                <template x-for="attr in (type ? type.attributes : [])" :key="categoryId + attr.key">
                                    <div>
                                        <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" :for="'attr_' + attr.key" x-text="attr.label + (attr.required ? ' *' : '')"></label>
                                        <template x-if="attr.type === 'select'">
                                            <select class="form-input text-sm" :id="'attr_' + attr.key" :name="`attribute_values[${attr.key}]`" x-model="values[attr.key]">
                                                <option value="">{{ __('Select') }}</option>
                                                <template x-for="option in attr.options" :key="option"><option :value="option" x-text="option"></option></template>
                                            </select>
                                        </template>
                                        <template x-if="attr.type === 'boolean'">
                                            <select class="form-input text-sm" :id="'attr_' + attr.key" :name="`attribute_values[${attr.key}]`" x-model="values[attr.key]">
                                                <option value="">{{ __('Select') }}</option>
                                                <option value="1">{{ __('Yes') }}</option>
                                                <option value="0">{{ __('No') }}</option>
                                            </select>
                                        </template>
                                        <template x-if="attr.type === 'text' || attr.type === 'number'">
                                            <input class="form-input text-sm" :id="'attr_' + attr.key" :type="attr.type === 'number' ? 'number' : 'text'" step="any" maxlength="500" :name="`attribute_values[${attr.key}]`" x-model="values[attr.key]">
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </div>

                        {{-- Brand --}}
                        <div>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="brand_id">{{ __('Brand') }}</label>
                            @php
                                $selectedBrandId = old('brand_id', $product?->brand_id ?? request('brand_id') ?? $brands->first()?->id);
                            @endphp
                            <select id="brand_id" class="form-input text-sm cursor-pointer" name="brand_id">
                                <option value="">{{ __('Select brand') }}</option>
                                @foreach($brands as $brand)
                                    <option value="{{ $brand->id }}" @selected((string)$selectedBrandId === (string)$brand->id)>{{ $brand->name }}</option>
                                @endforeach
                            </select>
                        </div>

                        {{-- Audience --}}
                        <div>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="audience_id">{{ __('Audience / Target') }}</label>
                            @php
                                $selectedAudienceId = old('audience_id', $product?->audience_id ?? request('audience_id') ?? $audiences->first()?->id);
                            @endphp
                            <select id="audience_id" class="form-input text-sm cursor-pointer" name="audience_id">
                                <option value="">{{ __('Select audience') }}</option>
                                @foreach($audiences as $audience)
                                    <option value="{{ $audience->id }}" @selected((string)$selectedAudienceId === (string)$audience->id)>{{ $audience->name }}</option>
                                @endforeach
                            </select>
                        </div>

                        {{-- Status --}}
                        <div>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="status">{{ __('Status') }}</label>
                            <select id="status" class="form-input text-sm cursor-pointer" name="status">
                                @if($isEdit)
                                    <option value="active" @selected(old('status', $product?->status) === 'active')>{{ __('Active') }}</option>
                                @endif
                                <option value="draft" @selected(old('status', $product?->status ?? 'draft') === 'draft')>{{ __('Draft') }}</option>
                                <option value="archived" @selected(old('status', $product?->status) === 'archived')>{{ __('Archived') }}</option>
                            </select>
                        </div>

                        {{-- Visibility --}}
                        <div>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="visibility">{{ __('Visibility') }}</label>
                            <select id="visibility" class="form-input text-sm" name="visibility">
                                <option value="published" @selected(old('visibility', $product?->visibility ?? 'published') === 'published')>{{ __('Published') }}</option>
                                <option value="hidden" @selected(old('visibility', $product?->visibility) === 'hidden')>{{ __('Hidden') }}</option>
                            </select>
                        </div>
                    </div>
                </section>

                <div class="flex items-center justify-end gap-3 pt-2">
                    <button type="submit" class="btn btn-primary px-6 py-2.5 font-bold shadow-sm">
                        {{ $isEdit ? __('Save & Next: Images Gallery →') : __('Create & Next: Images Gallery →') }}
                    </button>
                </div>
            </form>

        {{-- STEP 2: Images Gallery --}}
        @elseif($currentStep === 2)
            <form method="POST" action="{{ route('user.commerce.products.gallery.update', $product) }}" class="space-y-6" @submit="markSaved()">
                @csrf @method('PUT')
                <input type="hidden" name="next_step" value="3">
                <input type="hidden" name="media" value="">

                <section class="bg-white -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 py-6 sm:py-8 border-b border-neutral-200">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-neutral-200 pb-4">
                        <div>
                            <h2 class="text-lg font-bold text-neutral-900">{{ __('Product Images') }}</h2>
                            <p class="text-xs text-neutral-500 mt-0.5">{{ __('Upload product photography. Select a photo to set it as primary, view it full size or delete it. Recommended size 800x1000px.') }}</p>
                        </div>
                        <div class="flex items-center gap-2.5">
                            {{-- Enable Color Picker Toggle Button --}}
                            <button
                                type="button"
                                class="btn btn-sm rounded-sm! text-xs font-bold flex items-center gap-1.5 transition shadow-2xs border"
                                :class="galleryColorPickerEnabled ? 'bg-primary text-white border-primary shadow-xs' : 'bg-white text-neutral-700 border-neutral-300 hover:bg-neutral-50'"
                                @click="toggleGalleryColorPicker()"
                                title="{{ __('When enabled, hover over any chosen photo and click to copy color code.') }}"
                            >
                                <i class="ph-bold ph-eyedropper text-sm"></i>
                                <span>{{ __('Color Picker:') }}</span>
                                <span class="font-extrabold uppercase px-1 py-0.2 rounded text-[10px]" :class="galleryColorPickerEnabled ? 'bg-white/25 text-white' : 'bg-neutral-100 text-neutral-600'" x-text="galleryColorPickerEnabled ? '{{ __('Enabled') }}' : '{{ __('Disabled') }}'"></span>
                            </button>

                            <button type="button" class="btn btn-sm btn-primary rounded-sm! text-xs shadow-2xs" @click="openMediaPicker()">
                                <i class="ph ph-upload-simple"></i> {{ __('Upload Image') }}
                            </button>
                        </div>
                    </div>

                    <div class="mt-6 grid gap-6 lg:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)]">
                        {{-- Selected photo + actions --}}
                        <div class="flex flex-col overflow-hidden rounded-md border border-neutral-200 bg-white">
                            <div
                                tabindex="0"
                                class="relative flex min-h-[340px] flex-1 items-center justify-center bg-neutral-50 p-4 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary/40 lg:min-h-[420px]"
                                @keydown.arrow-left.prevent="selectGalleryOffset(-1)"
                                @keydown.arrow-right.prevent="selectGalleryOffset(1)"
                            >
                                <template x-if="getSelectedGalleryImage()?.type === 'video'">
                                    <video :src="getSelectedGalleryImage().url" controls preload="metadata" class="max-h-[400px] w-auto rounded-md"></video>
                                </template>
                                <template x-if="getSelectedGalleryImage() && getSelectedGalleryImage().type !== 'video'">
                                    <div class="relative flex max-h-[400px] items-center justify-center">
                                        <img
                                            :src="getSelectedGalleryImage().url"
                                            :alt="getSelectedGalleryImage().alt_text || '{{ __('Product image preview') }}'"
                                            crossorigin="anonymous"
                                            class="max-h-[400px] w-auto select-none rounded-md object-contain transition"
                                            :class="galleryColorPickerEnabled ? 'cursor-crosshair inspecting-color-target' : 'cursor-zoom-in'"
                                            @click="if (!galleryColorPickerEnabled) { galleryViewerOpen = true; }"
                                            x-init="
                                                $nextTick(() => {
                                                    if (window.ImageColorPicker?.attachColorPickerToImage) {
                                                        window.ImageColorPicker.attachColorPickerToImage($el, {
                                                            enabled: () => galleryColorPickerEnabled,
                                                            autoCopy: () => false,
                                                            onPick: (hex, name) => {
                                                                galleryColorPickerEnabled = false;
                                                                if (window.ImageColorPicker?.loupe) window.ImageColorPicker.loupe.hide();
                                                            }
                                                        });
                                                    }
                                                });
                                            "
                                        >
                                        <div x-show="galleryColorPickerEnabled" class="pointer-events-none absolute bottom-2 flex items-center gap-1.5 rounded-md bg-neutral-900/85 px-3 py-1 text-[11px] font-medium text-white shadow-lg backdrop-blur-md">
                                            <i class="ph ph-hand-pointing text-emerald-400"></i>
                                            <span>{{ __('Hover to inspect • Click to copy color code') }}</span>
                                        </div>
                                    </div>
                                </template>

                                <span x-show="getSelectedGalleryImage()?.is_primary" class="absolute left-3 top-3 inline-flex items-center gap-1 rounded-md bg-primary px-2 py-1 text-[11px] font-semibold text-white shadow-xs">
                                    <i class="ph-fill ph-star"></i> {{ __('Primary image') }}
                                </span>
                                <span x-show="gallery.length > 1" class="absolute right-3 top-3 rounded-md bg-neutral-900/75 px-2 py-1 text-[11px] font-semibold tabular-nums text-white" x-text="`${selectedGalleryIndex() + 1} / ${gallery.length}`"></span>

                                <button type="button" x-show="gallery.length > 1" class="absolute left-3 top-1/2 grid h-9 w-9 -translate-y-1/2 place-items-center rounded-full bg-white text-neutral-700 shadow-sm ring-1 ring-neutral-200 transition hover:text-primary" @click="selectGalleryOffset(-1)" title="{{ __('Previous photo') }}" aria-label="{{ __('Previous photo') }}">
                                    <i class="ph-bold ph-caret-left"></i>
                                </button>
                                <button type="button" x-show="gallery.length > 1" class="absolute right-3 top-1/2 grid h-9 w-9 -translate-y-1/2 place-items-center rounded-full bg-white text-neutral-700 shadow-sm ring-1 ring-neutral-200 transition hover:text-primary" @click="selectGalleryOffset(1)" title="{{ __('Next photo') }}" aria-label="{{ __('Next photo') }}">
                                    <i class="ph-bold ph-caret-right"></i>
                                </button>

                                <button type="button" x-show="gallery.length === 0" class="flex flex-col items-center text-center text-neutral-400 transition hover:text-primary" @click="openMediaPicker()">
                                    <i class="ph ph-image text-5xl text-neutral-300"></i>
                                    <span class="mt-3 text-sm font-semibold text-neutral-700">{{ __('No images yet') }}</span>
                                    <span class="mt-1 text-xs">{{ __('Click to upload the first product photo') }}</span>
                                </button>
                            </div>

                            {{-- Action bar for the selected photo --}}
                            <div x-show="gallery.length > 0" class="flex flex-wrap items-center gap-2 border-t border-neutral-200 px-3 py-3">
                                <button
                                    type="button"
                                    class="btn btn-sm rounded-sm! text-xs font-semibold"
                                    :class="getSelectedGalleryImage()?.is_primary ? 'btn-primary pointer-events-none' : 'btn-outline-primary'"
                                    :disabled="getSelectedGalleryImage()?.is_primary"
                                    @click="setSelectedGalleryImageAsPrimary()"
                                >
                                    <i :class="getSelectedGalleryImage()?.is_primary ? 'ph-fill ph-check-circle' : 'ph ph-star'"></i>
                                    <span x-text="getSelectedGalleryImage()?.is_primary ? '{{ __('Primary image') }}' : '{{ __('Set as primary') }}'"></span>
                                </button>
                                <button type="button" class="btn btn-sm btn-outline rounded-sm! text-xs font-semibold" @click="galleryViewerOpen = true">
                                    <i class="ph ph-arrows-out"></i> {{ __('View full size') }}
                                </button>
                                <div class="flex items-center gap-1">
                                    <button type="button" class="btn btn-sm btn-outline rounded-sm! px-2! text-xs" :disabled="selectedGalleryIndex() <= 0" @click="moveSelectedGalleryImage(-1)" title="{{ __('Move earlier') }}" aria-label="{{ __('Move earlier') }}">
                                        <i class="ph ph-arrow-left"></i>
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline rounded-sm! px-2! text-xs" :disabled="selectedGalleryIndex() >= gallery.length - 1" @click="moveSelectedGalleryImage(1)" title="{{ __('Move later') }}" aria-label="{{ __('Move later') }}">
                                        <i class="ph ph-arrow-right"></i>
                                    </button>
                                </div>
                                <button type="button" class="btn btn-sm rounded-sm! ml-auto border border-red-200 bg-white text-xs font-semibold text-red-600 hover:bg-red-50" @click="removeSelectedGalleryImage()">
                                    <i class="ph ph-trash"></i> {{ __('Delete') }}
                                </button>
                            </div>
                        </div>

                        {{-- Thumbnails --}}
                        <div class="flex flex-col">
                            <div class="flex items-center justify-between">
                                <p class="text-xs font-semibold uppercase tracking-wider text-neutral-500">{{ __('Photos') }} <span class="text-neutral-400" x-text="`(${gallery.length})`"></span></p>
                                <p class="text-[11px] text-neutral-400">{{ __('Select a photo to edit it') }}</p>
                            </div>
                            <div class="mt-3 max-h-[480px] overflow-y-auto overflow-x-hidden p-1 pr-2 -mr-2">
                                <div class="grid grid-cols-3 content-start auto-rows-max gap-3 sm:grid-cols-4 lg:grid-cols-3 xl:grid-cols-4">
                                    <template x-for="(item, index) in gallery" :key="`thumb_${item.id}_${index}`">
                                        <div
                                            tabindex="0"
                                            role="button"
                                            :aria-label="`{{ __('Select photo') }} ${index + 1}`"
                                            :aria-pressed="isGalleryImageSelected(item)"
                                            class="group relative aspect-[4/5] w-full cursor-pointer overflow-hidden rounded-md border-2 bg-neutral-50 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                                            :class="isGalleryImageSelected(item) ? 'border-primary shadow-md' : 'border-transparent ring-1 ring-neutral-200 hover:ring-neutral-400'"
                                            x-effect="if (isGalleryImageSelected(item)) { const list = $el.closest('.overflow-y-auto'); if (list) { const box = list.getBoundingClientRect(); const tile = $el.getBoundingClientRect(); if (tile.top < box.top) { list.scrollTop -= box.top - tile.top + 8; } else if (tile.bottom > box.bottom) { list.scrollTop += tile.bottom - box.bottom + 8; } } }"
                                            @click="selectedGalleryPreviewId = item.id"
                                            @dblclick="selectedGalleryPreviewId = item.id; galleryViewerOpen = true"
                                            @keydown.enter.prevent="selectedGalleryPreviewId = item.id"
                                        >
                                            <template x-if="item.type === 'video'"><video :src="item.url" preload="metadata" muted class="absolute inset-0 h-full w-full object-cover"></video></template>
                                            <template x-if="item.type !== 'video'"><img :src="item.url" :alt="item.alt_text || `Photo ${index + 1}`" loading="lazy" class="absolute inset-0 h-full w-full object-cover"></template>
                                            <span class="absolute bottom-1 left-1 rounded bg-neutral-900/70 px-1.5 text-[10px] font-semibold tabular-nums text-white" x-text="index + 1"></span>
                                            <span x-show="item.is_primary" class="absolute left-1 top-1 inline-flex items-center gap-0.5 rounded bg-primary px-1.5 py-0.5 text-[10px] font-semibold text-white shadow-xs">
                                                <i class="ph-fill ph-star text-[9px]"></i> {{ __('Primary') }}
                                            </span>
                                            <span x-show="isGalleryImageSelected(item)" class="absolute right-1 top-1 grid h-5 w-5 place-items-center rounded-full bg-primary text-white shadow-xs">
                                                <i class="ph-bold ph-check text-[10px]"></i>
                                            </span>
                                        </div>
                                    </template>
                                    <button type="button" class="flex aspect-[4/5] flex-col items-center justify-center rounded-md border-2 border-dashed border-neutral-300 bg-neutral-50 text-center transition hover:border-primary hover:bg-primary/5" @click="openMediaPicker()">
                                        <i class="ph ph-plus text-xl text-primary"></i>
                                        <span class="mt-1 text-xs font-semibold text-neutral-800">{{ __('Add photo') }}</span>
                                        <span class="mt-0.5 text-[10px] text-neutral-400">800×1000px</span>
                                    </button>
                                </div>
                            </div>
                            <p class="mt-4 rounded-md bg-neutral-50 px-3 py-2 text-[11px] leading-relaxed text-neutral-500">
                                <i class="ph ph-info mr-1 text-neutral-400"></i>{{ __('Select a photo, then use the buttons under the preview to set it as primary, view it full size, reorder or delete it. The primary image is shown first in the store. Changes are saved when you click Save.') }}
                            </p>
                        </div>
                    </div>

                    {{-- Full-size viewer --}}
                    <div
                        x-show="galleryViewerOpen && gallery.length > 0"
                        x-cloak
                        x-transition.opacity
                        class="fixed inset-0 z-[90] flex flex-col bg-neutral-950/95"
                        role="dialog"
                        aria-modal="true"
                        @keydown.escape.window="galleryViewerOpen = false"
                        @keydown.arrow-left.window="if (galleryViewerOpen) { selectGalleryOffset(-1); }"
                        @keydown.arrow-right.window="if (galleryViewerOpen) { selectGalleryOffset(1); }"
                    >
                        <div class="flex items-center justify-between gap-3 px-4 py-3 text-white">
                            <span class="text-sm font-semibold tabular-nums" x-text="`${selectedGalleryIndex() + 1} / ${gallery.length}`"></span>
                            <div class="flex items-center gap-2">
                                <button type="button" class="inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold transition" :class="getSelectedGalleryImage()?.is_primary ? 'bg-primary text-white' : 'bg-white/10 text-white hover:bg-white/20'" @click="setSelectedGalleryImageAsPrimary()">
                                    <i :class="getSelectedGalleryImage()?.is_primary ? 'ph-fill ph-star' : 'ph ph-star'"></i>
                                    <span x-text="getSelectedGalleryImage()?.is_primary ? '{{ __('Primary image') }}' : '{{ __('Set as primary') }}'"></span>
                                </button>
                                <button type="button" class="inline-flex items-center gap-1.5 rounded-md bg-white/10 px-3 py-1.5 text-xs font-semibold text-red-300 transition hover:bg-red-500/20" @click="removeSelectedGalleryImage()">
                                    <i class="ph ph-trash"></i> {{ __('Delete') }}
                                </button>
                                <button type="button" class="grid h-9 w-9 place-items-center rounded-full text-white transition hover:bg-white/10" @click="galleryViewerOpen = false" aria-label="{{ __('Close') }}">
                                    <i class="ph ph-x text-xl"></i>
                                </button>
                            </div>
                        </div>
                        <div class="relative flex min-h-0 flex-1 items-center justify-center px-14 pb-4" @click.self="galleryViewerOpen = false">
                            <img :src="getSelectedGalleryImage()?.url" :alt="getSelectedGalleryImage()?.alt_text || ''" class="max-h-full max-w-full select-none object-contain">
                            <button type="button" x-show="gallery.length > 1" class="absolute left-3 top-1/2 grid h-11 w-11 -translate-y-1/2 place-items-center rounded-full bg-white/10 text-white transition hover:bg-white/25" @click="selectGalleryOffset(-1)" aria-label="{{ __('Previous photo') }}">
                                <i class="ph-bold ph-caret-left text-lg"></i>
                            </button>
                            <button type="button" x-show="gallery.length > 1" class="absolute right-3 top-1/2 grid h-11 w-11 -translate-y-1/2 place-items-center rounded-full bg-white/10 text-white transition hover:bg-white/25" @click="selectGalleryOffset(1)" aria-label="{{ __('Next photo') }}">
                                <i class="ph-bold ph-caret-right text-lg"></i>
                            </button>
                        </div>
                    </div>

                    {{-- Hidden Inputs to submit gallery --}}
                    <template x-for="(item, index) in gallery" :key="`${item.id}_${item.color_id || 'gen'}_${index}`">
                        <div>
                            <input type="hidden" :name="`media[${index}][id]`" :value="item.id">
                            <input type="hidden" :name="`media[${index}][is_primary]`" :value="item.is_primary ? '1' : '0'">
                            <input type="hidden" :name="`media[${index}][alt_text]`" :value="item.alt_text || ''">
                            <input type="hidden" :name="`media[${index}][color_id]`" :value="item.color_id || ''">
                        </div>
                    </template>
                </section>

                <div class="flex items-center justify-between gap-3 pt-2">
                    <x-ui.button variant="outline" size="sm" class="rounded-sm!" href="{{ route('user.commerce.products.edit', ['product' => $product, 'step' => 1]) }}"><i class="ph ph-arrow-left"></i> {{ __('Back') }}</x-ui.button>
                    <button type="submit" class="btn btn-primary rounded-sm! px-6 font-semibold shadow-none!">{{ __('Save & Next: Sizes') }} <i class="ph ph-arrow-right"></i></button>
                </div>
            </form>

        {{-- STEP 3: Sizes (Manage) --}}
        @elseif($currentStep === 3)
            <form method="POST" action="{{ route('user.commerce.products.options.update', $product) }}" class="space-y-6" @submit="markSaved()">
                @csrf @method('PUT')
                <input type="hidden" name="next_step" value="4">
                <input type="hidden" name="options[0][code]" value="size">
                <input type="hidden" name="options[0][name]" value="Size">

                <section class="bg-white -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 py-6 sm:py-8 border-b border-neutral-200">
                    <div class="flex items-center justify-between border-b border-neutral-200 pb-4">
                        <div>
                            <h2 class="text-lg font-bold text-neutral-900">{{ __('Sizes') }}</h2>
                            <p class="text-xs text-neutral-500 mt-0.5">{{ __('Manage available garment sizes. Admin can add, edit, remove, and reorder sizes.') }}</p>
                        </div>
                        <button type="button" class="btn btn-sm btn-primary text-xs shadow-2xs" @click="openSizeModal()">
                            <i class="ph ph-plus"></i> {{ __('Add Size') }}
                        </button>
                    </div>

                    {{-- Sizes Interactive Table --}}
                    <div class="mt-5 rounded-md border border-neutral-200 overflow-hidden shadow-2xs">
                        <div class="divide-y divide-neutral-200">
                            <template x-for="(sz, sIdx) in sizes" :key="sIdx">
                                <div class="flex items-center gap-4 p-3 bg-white hover:bg-neutral-50/50 transition">
                                    <i class="ph ph-dots-six-vertical text-neutral-400 text-base cursor-grab shrink-0"></i>
                                    <div class="grid grid-cols-[2fr_1fr_1fr] gap-3 flex-1 items-center">
                                        <input
                                            type="text"
                                            class="form-input text-xs font-bold h-9 w-full !py-1.5 !px-3"
                                            x-model="sz.value"
                                            required
                                            placeholder="Size Name"
                                        >
                                        <input
                                            type="number"
                                            step="0.001"
                                            class="form-input text-xs font-medium h-9 w-full !py-1.5 !px-3"
                                            x-model="sz.weight"
                                            placeholder="Weight"
                                        >
                                        <select class="form-input text-xs h-9 w-full !py-1 !pl-2.5 !pr-7 cursor-pointer" x-model="sz.weight_unit">
                                            <option value="kg">kg</option>
                                            <option value="g">g</option>
                                            <option value="lb">lb</option>
                                            <option value="oz">oz</option>
                                        </select>
                                    </div>
                                    <button type="button" class="text-neutral-400 hover:text-red-600 p-1.5 transition shrink-0" @click="removeSize(sIdx)" aria-label="{{ __('Delete size') }}">
                                        <i class="ph ph-trash text-base"></i>
                                    </button>
                                </div>
                            </template>
                        </div>
                        <div x-show="sizes.length === 0" class="p-8 text-center text-xs text-red-600 font-medium">
                            {{ __('Please add at least one size.') }}
                        </div>
                    </div>

                    {{-- Hidden Inputs for Sizes --}}
                    <template x-for="(sz, sIdx) in sizes" :key="sIdx">
                        <div>
                            <input type="hidden" :name="`options[0][values][${sIdx}][value]`" :value="sz.value">
                            <input type="hidden" :name="`options[0][values][${sIdx}][weight]`" :value="sz.weight">
                            <input type="hidden" :name="`options[0][values][${sIdx}][weight_unit]`" :value="sz.weight_unit">
                        </div>
                    </template>
                </section>

                {{-- Size chart: measurements customers see on the product page --}}
                <section class="bg-white -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 py-6 sm:py-8 border-b border-neutral-200">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-neutral-200 pb-4">
                        <div>
                            <h2 class="text-lg font-bold text-neutral-900">{{ __('Size Chart') }}</h2>
                            <p class="text-xs text-neutral-500 mt-0.5">{{ __('Add measurements for each size (chest, length, shoulder...). Customers see this as a "Size guide" on the product page.') }}</p>
                        </div>
                        <div class="inline-flex rounded-sm border border-neutral-200 overflow-hidden text-xs font-semibold">
                            <button type="button" class="px-3 py-1.5" :class="sizeChart.unit === 'cm' ? 'bg-neutral-900 text-white' : 'bg-white text-neutral-600'" @click="sizeChart.unit = 'cm'; dirty = true">cm</button>
                            <button type="button" class="px-3 py-1.5" :class="sizeChart.unit === 'inch' ? 'bg-neutral-900 text-white' : 'bg-white text-neutral-600'" @click="sizeChart.unit = 'inch'; dirty = true">inch</button>
                        </div>
                    </div>

                    <div class="mt-4 flex flex-wrap items-center gap-2">
                        <template x-for="preset in sizeChartPresets" :key="preset">
                            <button type="button" class="rounded-full border border-dashed border-neutral-300 px-3 py-1 text-xs font-medium text-neutral-600 hover:border-neutral-900 hover:text-neutral-900" x-show="!sizeChart.columns.includes(preset)" @click="addSizeChartColumn(preset)">
                                <i class="ph ph-plus"></i> <span x-text="preset"></span>
                            </button>
                        </template>
                        <div class="flex items-center gap-1">
                            <input type="text" maxlength="30" class="form-input text-xs h-8 w-36 !py-1 !px-2.5" x-model="sizeChartCustom" placeholder="{{ __('Custom (e.g. Neck)') }}" @keydown.enter.prevent="addSizeChartColumn(sizeChartCustom)">
                            <button type="button" class="btn btn-sm btn-outline h-8 px-2.5 text-xs" @click="addSizeChartColumn(sizeChartCustom)">{{ __('Add') }}</button>
                        </div>
                    </div>

                    <div class="mt-4 overflow-x-auto rounded-md border border-neutral-200" x-show="sizeChart.columns.length > 0 && sizes.length > 0">
                        <table class="min-w-full text-xs">
                            <thead class="bg-neutral-50 text-neutral-600">
                                <tr>
                                    <th class="px-3 py-2 text-left font-bold">{{ __('Size') }}</th>
                                    <template x-for="(col, cIdx) in sizeChart.columns" :key="col">
                                        <th class="px-3 py-2 text-left font-bold whitespace-nowrap">
                                            <span x-text="`${col} (${sizeChart.unit})`"></span>
                                            <button type="button" class="ml-1 text-neutral-400 hover:text-red-600" @click="removeSizeChartColumn(cIdx)" aria-label="{{ __('Remove column') }}"><i class="ph ph-x"></i></button>
                                        </th>
                                    </template>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-neutral-100">
                                <template x-for="(sz, sIdx) in sizes" :key="sIdx">
                                    <tr>
                                        <td class="px-3 py-2 font-bold text-neutral-900" x-text="sz.value || '—'"></td>
                                        <template x-for="(col, cIdx) in sizeChart.columns" :key="col">
                                            <td class="px-2 py-1.5">
                                                <input type="text" inputmode="decimal" maxlength="10" class="form-input text-xs h-8 w-20 !py-1 !px-2" x-model="sizeChartRow(sz.value)[cIdx]" :class="sizeChartProblem(sIdx, cIdx) && '!border-amber-500 ring-1 ring-amber-500'" placeholder="—">
                                            </td>
                                        </template>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                    <p class="mt-4 text-xs text-neutral-400" x-show="sizeChart.columns.length === 0">{{ __('Pick a measurement above to start the chart. Leave it empty if this product needs no chart.') }}</p>

                    <div class="mt-4" x-show="sizeChart.columns.length > 0">
                        <label class="text-xs font-semibold text-neutral-700">{{ __('Note for customers (optional)') }}</label>
                        <input type="text" maxlength="300" class="form-input text-xs h-9 w-full mt-1" x-model="sizeChart.note" placeholder="{{ __('e.g. Garment measured flat. Allow 1-2 cm tolerance.') }}">
                    </div>

                    @include('commerce::user.partials.smart-fit-fields')

                    {{-- Hidden inputs for the size chart --}}
                    <input type="hidden" name="size_chart[unit]" :value="sizeChart.unit">
                    <input type="hidden" name="size_chart[note]" :value="sizeChart.note">
                    <template x-for="(col, cIdx) in sizeChart.columns" :key="col">
                        <input type="hidden" :name="`size_chart[columns][${cIdx}]`" :value="col">
                    </template>
                    <template x-for="(sz, sIdx) in sizes.filter((s) => s.value)" :key="sIdx">
                        <div>
                            <input type="hidden" :name="`size_chart[rows][${sIdx}][size]`" :value="sz.value">
                            <template x-for="(col, cIdx) in sizeChart.columns" :key="col">
                                <input type="hidden" :name="`size_chart[rows][${sIdx}][values][${cIdx}]`" :value="sizeChartRow(sz.value)[cIdx] || ''">
                            </template>
                        </div>
                    </template>
                </section>

                {{-- Select / Create Size Modal --}}
                <div x-show="showSizeModal" style="display: none;" class="fixed inset-0 z-50 overflow-y-auto" aria-labelledby="modal-title" role="dialog" aria-modal="true">
                    <div class="flex items-end justify-center min-h-screen pt-4 px-4 pb-20 text-center sm:block sm:p-0">
                        <div x-show="showSizeModal" x-transition:enter="ease-out duration-300" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100" x-transition:leave="ease-in duration-200" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0" class="fixed inset-0 bg-neutral-900/50 transition-opacity" aria-hidden="true" @click="showSizeModal = false"></div>
                        <span class="hidden sm:inline-block sm:align-middle sm:h-screen" aria-hidden="true">&#8203;</span>
                        
                        <div x-show="showSizeModal" x-transition:enter="ease-out duration-300" x-transition:enter-start="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95" x-transition:enter-end="opacity-100 translate-y-0 sm:scale-100" x-transition:leave="ease-in duration-200" x-transition:leave-start="opacity-100 translate-y-0 sm:scale-100" x-transition:leave-end="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95" class="relative z-10 inline-block align-bottom bg-white rounded-md text-left overflow-hidden shadow-2xl transform transition-all sm:my-8 sm:align-middle sm:max-w-lg w-full">
                            <div class="bg-white px-4 pt-5 pb-4 sm:p-6 sm:pb-4 border-b border-neutral-100">
                                <div class="flex items-center justify-between">
                                    <h3 class="text-lg leading-6 font-bold text-neutral-900" id="modal-title">{{ __('Select or Create Size') }}</h3>
                                    <button type="button" @click="showSizeModal = false" class="text-neutral-400 hover:text-neutral-500">
                                        <i class="ph ph-x text-xl"></i>
                                    </button>
                                </div>
                            </div>

                            <div class="px-4 py-4 sm:p-6 space-y-5 bg-neutral-50/50">
                                {{-- Quick Add Form --}}
                                <div class="bg-white border border-neutral-200 rounded-md p-4 shadow-xs">
                                    <h4 class="text-xs font-bold uppercase tracking-wider text-neutral-600 mb-3">{{ __('Quick Create New Size Preset') }}</h4>
                                    <div class="grid grid-cols-[2fr_1fr_1fr_auto] gap-2 items-center">
                                        <input type="text" class="form-input text-xs h-9 !py-1.5 !px-3" x-model="modalNewSize.name" placeholder="Size Name (e.g. XL)" @keydown.enter.prevent="createPresetFromModal()">
                                        <input type="number" step="0.001" class="form-input text-xs h-9 !py-1.5 !px-3" x-model="modalNewSize.weight" placeholder="Weight" @keydown.enter.prevent="createPresetFromModal()">
                                        <select class="form-input text-xs h-9 !py-1 !pl-2.5 !pr-7 cursor-pointer" x-model="modalNewSize.weight_unit">
                                            <option value="kg">kg</option>
                                            <option value="g">g</option>
                                            <option value="lb">lb</option>
                                            <option value="oz">oz</option>
                                        </select>
                                        <button type="button" class="btn btn-sm btn-primary h-9 px-3" @click="createPresetFromModal()" :disabled="modalSaving">
                                            <i class="ph ph-check" x-show="!modalSaving"></i>
                                            <i class="ph ph-spinner animate-spin" x-show="modalSaving" style="display:none"></i>
                                        </button>
                                    </div>
                                    <p class="text-[10px] text-red-500 mt-1" x-show="modalError" x-text="modalError" style="display:none;"></p>
                                </div>

                                {{-- Preset List --}}
                                <div>
                                    <h4 class="text-xs font-bold uppercase tracking-wider text-neutral-600 mb-3">{{ __('Select Reusable Presets') }}</h4>
                                    <div class="max-h-60 overflow-y-auto border border-neutral-200 rounded-md bg-white shadow-xs divide-y divide-neutral-100">
                                        <template x-for="(vp, idx) in variantPresets" :key="vp.id || idx">
                                            <label class="flex items-center gap-3 p-3 hover:bg-neutral-50 cursor-pointer transition">
                                                <input type="checkbox" class="form-checkbox text-primary rounded shadow-xs" :checked="isPresetSelected(vp)" @change="togglePresetSelection(vp)">
                                                <div class="flex-1 flex justify-between items-center">
                                                    <span class="text-sm font-semibold text-neutral-900" x-text="vp.name"></span>
                                                    <span class="text-xs text-neutral-500 font-medium" x-text="vp.weight ? `${vp.weight} ${vp.weight_unit || 'kg'}` : ''"></span>
                                                </div>
                                            </label>
                                        </template>
                                        <div x-show="variantPresets.length === 0" class="p-4 text-center text-xs text-neutral-400">
                                            {{ __('No presets available. Create one above.') }}
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="bg-white px-4 py-3 sm:px-6 sm:flex sm:flex-row-reverse border-t border-neutral-100">
                                <button type="button" class="w-full inline-flex justify-center rounded-sm border border-transparent shadow-xs px-4 py-2 bg-primary text-base font-medium text-white hover:bg-primary-600 sm:ml-3 sm:w-auto sm:text-sm" @click="applyModalSelection()">
                                    {{ __('Add Selected') }}
                                </button>
                                <button type="button" class="mt-3 w-full inline-flex justify-center rounded-sm border border-neutral-300 shadow-xs px-4 py-2 bg-white text-base font-medium text-neutral-700 hover:bg-neutral-50 sm:mt-0 sm:ml-3 sm:w-auto sm:text-sm" @click="showSizeModal = false">
                                    {{ __('Cancel') }}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="flex items-center justify-between gap-3 pt-2">
                    <x-ui.button variant="outline" size="sm" href="{{ route('user.commerce.products.edit', ['product' => $product, 'step' => 2]) }}">{{ __('Back') }}</x-ui.button>
                    <button type="submit" class="btn btn-primary px-6 py-2.5 font-bold shadow-sm">{{ __('Save & Next: Colors →') }}</button>
                </div>
            </form>

        {{-- STEP 4: Colors (Manage + Images) --}}
        @elseif($currentStep === 4)
            <form method="POST" action="{{ route('user.commerce.products.gallery.update', $product) }}" class="space-y-6" @submit="markSaved()">
                @csrf @method('PUT')
                <input type="hidden" name="next_step" value="5">
                <input type="hidden" name="media" value="">
                <input type="hidden" name="colors" value="">

                <section class="bg-white -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 py-6 sm:py-8 border-b border-neutral-200">
                    <div class="flex items-center justify-between border-b border-neutral-200 pb-4">
                        <div>
                            <h2 class="text-lg font-bold text-neutral-900">{{ __('Colors') }}</h2>
                            <p class="text-xs text-neutral-500 mt-0.5">{{ __('Add unlimited colors with hex codes and assign dedicated photos for each color variation.') }}</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <button type="button" class="btn btn-sm btn-outline text-xs flex items-center gap-1.5" @click="bulkColorsOpen = !bulkColorsOpen" data-bulk-colors-toggle>
                                <i class="ph-bold ph-stack"></i> {{ __('Add many colors') }}
                            </button>
                            <button type="button" class="btn btn-sm btn-primary text-xs shadow-2xs flex items-center gap-1.5" @click="addColor()">
                                <i class="ph-bold ph-plus"></i> {{ __('Add Color') }}
                            </button>
                        </div>
                    </div>
                    <div x-show="bulkColorsOpen" x-cloak class="mt-4 rounded-md border border-neutral-200 bg-neutral-50 p-4">
                        <label for="bulk-colors" class="text-xs font-semibold text-neutral-700">{{ __('One color per line. Add a hex code after the name if you like, for example: Navy Blue #1A2033') }}</label>
                        <textarea id="bulk-colors" rows="6" class="form-input text-sm min-h-40 mt-2" x-model="bulkColorsText" placeholder="Black&#10;Navy Blue #1A2033&#10;Olive #556B2F"></textarea>
                        <div class="mt-2 flex justify-end gap-2">
                            <button type="button" class="btn btn-sm btn-outline text-xs" @click="bulkColorsOpen = false">{{ __('Cancel') }}</button>
                            <button type="button" class="btn btn-sm btn-primary text-xs" @click="addManyColors(bulkColorsText)">{{ __('Add colors') }}</button>
                        </div>
                    </div>

                    {{-- Colors Table matching Step 4 --}}
                    <div class="mt-5 overflow-x-auto rounded-md border border-neutral-200 shadow-2xs">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-neutral-50/80 uppercase font-bold text-neutral-600 border-b border-neutral-200">
                                <tr>
                                    <th class="px-4 py-3">{{ __('Color Name') }}</th>
                                    <th class="px-4 py-3 w-40">{{ __('Color Code (Hex)') }}</th>
                                    <th class="px-4 py-3 w-32 text-center">{{ __('Images') }}</th>
                                    <th class="px-4 py-3 w-20 text-right">{{ __('Action') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-neutral-200 bg-white">
                                <template x-if="colors.length === 0">
                                    <tr>
                                        <td colspan="4" class="px-4 py-8 text-center text-neutral-400">
                                            <i class="ph ph-palette text-2xl mb-1 block"></i>
                                            <p class="text-xs font-medium">{{ __('No colors added yet.') }}</p>
                                            <button type="button" class="mt-2 text-xs font-semibold text-primary hover:underline" @click="addColor()">
                                                {{ __('+ Add your first color') }}
                                            </button>
                                        </td>
                                    </tr>
                                </template>
                                <template x-for="(col, cIdx) in colors" :key="col._uid || col.id || cIdx">
                                    <tr class="hover:bg-neutral-50/50">
                                        {{-- Color Name --}}
                                        <td class="px-4 py-3">
                                            <div class="flex items-center gap-2.5">
                                                <label class="relative h-6 w-6 rounded-full border border-neutral-300 shadow-2xs shrink-0 cursor-pointer overflow-hidden block transition hover:scale-105" :style="`background-color: ${col.hex_code || '#2563EB'}`" title="{{ __('Click to choose color') }}">
                                                    <input type="color" class="absolute inset-0 opacity-0 cursor-pointer w-full h-full p-0 border-0" :value="col.hex_code && col.hex_code.startsWith('#') && col.hex_code.length === 7 ? col.hex_code : '#2563EB'" @input="setColorHex(col, $event.target.value)">
                                                </label>
                                                <input type="text" class="form-input text-xs font-semibold h-9" x-model="col.name" placeholder="{{ __('Light Blue') }}">
                                            </div>
                                        </td>

                                        {{-- Color Code --}}
                                        <td class="px-4 py-3">
                                            <input
                                                type="text"
                                                class="form-input text-xs font-mono uppercase h-9"
                                                x-model="col.hex_code"
                                                placeholder="#87CEEB"
                                                @blur="setColorHex(col, col.hex_code)"
                                            >
                                        </td>

                                        {{-- Color Images Thumbnail --}}
                                        <td class="px-4 py-3 min-w-[120px] text-center">
                                            <button type="button" class="btn btn-sm btn-outline text-xs px-2 !py-0 flex items-center justify-center gap-1.5 mx-auto hover:bg-primary hover:text-white hover:border-primary transition" @click="editingColorIndex = cIdx">
                                                <i class="ph ph-image-square text-sm"></i>
                                                <span x-text="getColorMediaList(cIdx).length > 0 ? getColorMediaList(cIdx).length + ' Images' : '{{ __('Add Images') }}'"></span>
                                            </button>
                                        </td>

                                        {{-- Delete Action --}}
                                        <td class="px-4 py-3 text-right">
                                            <button type="button" class="text-neutral-400 hover:text-red-600 p-1.5 transition" @click="removeColor(cIdx)" aria-label="{{ __('Delete color') }}">
                                                <i class="ph ph-trash text-base"></i>
                                            </button>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>

                    {{-- Hidden inputs for Colors --}}
                    <template x-for="(col, cIdx) in colors" :key="col._uid || col.id || cIdx">
                        <div>
                            <input type="hidden" :name="`colors[${cIdx}][id]`" :value="col.id || ''">
                            <input type="hidden" :name="`colors[${cIdx}][name]`" :value="col.name || ''">
                            <input type="hidden" :name="`colors[${cIdx}][hex_code]`" :value="col.hex_code || '#2563EB'">
                            <input type="hidden" :name="`colors[${cIdx}][swatch_media_id]`" :value="col.swatch_media_id || ''">
                        </div>
                    </template>

                    {{-- Hidden inputs for Media --}}
                    <template x-for="(item, index) in gallery" :key="`${item.id}_${item.color_id || 'gen'}_${index}`">
                        <div>
                            <input type="hidden" :name="`media[${index}][id]`" :value="item.id">
                            <input type="hidden" :name="`media[${index}][is_primary]`" :value="item.is_primary ? '1' : '0'">
                            <input type="hidden" :name="`media[${index}][alt_text]`" :value="item.alt_text || ''">
                            <input type="hidden" :name="`media[${index}][color_id]`" :value="getMediaColorSubmissionId(item)">
                        </div>
                    </template>
                </section>

                <div class="flex items-center justify-between gap-3 pt-2">
                    <x-ui.button variant="outline" size="sm" href="{{ route('user.commerce.products.edit', ['product' => $product, 'step' => 3]) }}">{{ __('Back') }}</x-ui.button>
                    <button type="submit" class="btn btn-primary px-6 py-2.5 font-bold shadow-sm">{{ __('Save & Next: Pricing & MOQ →') }}</button>
                </div>
            </form>

        {{-- STEP 5: Pricing, MOQ & Inventory --}}
        @elseif($currentStep === 5)
            <form method="POST" action="{{ route('user.commerce.products.details.update', $product) }}" class="space-y-6" @submit="markSaved()">
                @csrf @method('PUT')
                <input type="hidden" name="next_step" value="{{ $wholesaleEnabled ? 6 : 7 }}">
                <input type="hidden" name="tier_prices" value="">
                <input type="hidden" name="name" value="{{ $product->name }}">

                @php
                    $matrixColorOption = $product->options->first(fn ($o) => strtolower($o->code) === 'color');
                    $matrixSizeOption = $product->options->first(fn ($o) => strtolower($o->code) === 'size');
                    $matrixColors = $matrixColorOption?->values->pluck('value')->values()->all() ?? [];
                    $matrixSizes = $matrixSizeOption?->values->pluck('value')->values()->all() ?? [];
                    $matrixHasGrid = count($matrixColors) > 0 && count($matrixSizes) > 0;
                    $matrixStock = [];
                    $matrixReserved = [];
                    $matrixDisabled = [];
                    $matrixHeld = $product->variants->isNotEmpty() ? \App\Modules\Commerce\Models\ProductVariant::reservedQuantities($product->variants->pluck('id')) : [];
                    // Live variants first: an archived duplicate (kept for old orders) must not hide the stock being edited.
                    $matrixVariants = $product->variants->sortBy(fn ($v) => $v->status === 'archived' ? 1 : 0)->values();
                    if ($matrixHasGrid) {
                        foreach ($matrixColors as $ci => $mColor) {
                            $colorVariantStatuses = [];
                            foreach ($matrixSizes as $si => $mSize) {
                                $mColorKey = \Illuminate\Support\Str::lower(\Illuminate\Support\Str::squish((string) $mColor));
                                $mSizeKey = \Illuminate\Support\Str::lower(\Illuminate\Support\Str::squish((string) $mSize));
                                $mColorModel = $product->colors->first(fn ($c) => \Illuminate\Support\Str::lower(\Illuminate\Support\Str::squish((string) $c->hex_code)) === $mColorKey || \Illuminate\Support\Str::lower(\Illuminate\Support\Str::squish((string) $c->name)) === $mColorKey);
                                $existingVariant = $matrixVariants->first(fn ($v) => (($mColorModel && $v->color_id === $mColorModel->id) || \Illuminate\Support\Str::lower(\Illuminate\Support\Str::squish((string) ($v->attributes['color'] ?? ''))) === $mColorKey) && \Illuminate\Support\Str::lower(\Illuminate\Support\Str::squish((string) ($v->attributes['size'] ?? $v->size))) === $mSizeKey);
                                $matrixStock[$ci][$si] = (int) old("stock_matrix.{$ci}.{$si}", $existingVariant?->stock_quantity ?? 0);
                                $matrixReserved[$ci][$si] = $existingVariant ? ($matrixHeld[$existingVariant->id] ?? 0) : 0;
                                if ($existingVariant) {
                                    $colorVariantStatuses[] = $existingVariant->status;
                                }
                            }
                            $matrixDisabled[$ci] = (bool) old("stock_matrix_disabled.{$ci}", $colorVariantStatuses !== [] && ! in_array('active', $colorVariantStatuses, true));
                        }
                    }
                    $matrixColorHex = $product->colors->mapWithKeys(fn ($c) => [strtolower((string) ($c->name ?: $c->hex_code)) => $c->hex_code])->all();
                @endphp
                <section class="bg-white -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 py-6 sm:py-8 border-b border-neutral-200"
                    x-data="commerceProductStock(@js(['stockGrid' => $matrixStock, 'disabledColors' => $matrixDisabled, 'colors' => array_values($matrixColors), 'sizes' => array_values($matrixSizes), 'retailMove' => $retailMove, 'labels' => ['moveRetailDirty' => __('Save your stock changes before moving sizes to retail.'), 'moveRetailError' => __('Could not move these sizes to retail')]]))"
                    data-product-stock>
                    <h2 class="text-lg font-bold text-neutral-900">{{ __('Pricing & Inventory') }}</h2>
                    <p class="text-xs text-neutral-500 mt-0.5">{{ __('Configure minimum order quantities, stock numbers, and optional bulk price breaks.') }}</p>

                    <div class="mt-6 grid gap-5 md:grid-cols-2">
                        {{-- Minimum Order Quantity (MOQ) --}}
                        <div>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="moq">{{ __('Minimum Order Quantity (MOQ) *') }}</label>
                            <div class="flex items-center gap-2 mt-1">
                                <input id="moq" type="number" min="1" class="form-input text-sm font-bold flex-1" name="moq" required value="{{ old('moq', $product->moq ?? 40) }}" placeholder="40">
                                <span class="rounded-md bg-neutral-100 px-3 py-2 text-xs font-bold text-neutral-700">Sets</span>
                            </div>
                        </div>

                        {{-- Total Stock / Inventory --}}
                        <div>
                            <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="default_stock">{{ __('Stock / Inventory *') }}</label>
                            <div class="flex items-center gap-2 mt-1">
                                @if($matrixHasGrid)
                                    <input id="default_stock" type="number" class="form-input text-sm font-bold flex-1 bg-neutral-50" :value="grandTotal" readonly>
                                @else
                                    <input id="default_stock" type="number" min="0" class="form-input text-sm font-bold flex-1" name="default_stock" value="{{ old('default_stock', $product->variants->isNotEmpty() ? $product->variants->first()->stock_quantity : "") }}" placeholder="500">
                                @endif
                                <span class="rounded-md bg-neutral-100 px-3 py-2 text-xs font-bold text-neutral-700">{{ $matrixHasGrid ? __('Pcs') : 'Sets' }}</span>
                            </div>
                            @if($matrixHasGrid)
                                <p class="text-[11px] text-neutral-500 mt-1">{{ __('Auto-calculated from the color × size inventory below.') }}</p>
                            @endif
                        </div>
                    </div>

                    @if($matrixHasGrid)
                        {{-- Color × Size Inventory Matrix --}}
                        <div class="mt-8 border-t border-neutral-200 pt-5">
                            <h3 class="text-xs font-bold uppercase tracking-wider text-neutral-800">{{ __('Inventory by Color & Size') }}</h3>
                            <p class="text-[11px] text-neutral-500 mb-3">{{ __('Enter the piece count for each color and size. Totals update automatically. Use the eye icon to hide a color from the store; hidden colors are not counted in totals.') }}</p>
                            @if ($retailMove)
                                <p class="text-[11px] text-neutral-500 mb-3" data-move-to-retail-hint>{{ __('When a color has a size lower than the others, hover that size and use “Move extra to retail”. Every size drops to that count and the extra pieces go to the Custom Order page.') }}</p>
                                <div class="mb-3 flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-800" x-show="retailEditUrl" x-cloak>
                                    <i class="ph ph-check-circle"></i>
                                    <span>{{ __('Moved to the retail copy of this product.') }}</span>
                                    <a class="font-semibold underline" :href="retailEditUrl">{{ __('Open retail product') }}</a>
                                </div>
                            @endif
                            @if (collect($matrixReserved)->flatten()->sum() > 0)
                                <p class="text-[11px] text-amber-700 mb-3">{{ __('Some pieces are reserved by unpaid orders. The storefront only sells on-hand stock minus reserved pieces, so a color can show as sold out while it still has stock here.') }}</p>
                            @endif

                            <div class="overflow-x-auto rounded-md border border-neutral-200">
                                <table class="w-full text-sm">
                                    <thead class="bg-neutral-50 text-[11px] font-bold uppercase tracking-wider text-neutral-600">
                                        <tr>
                                            <th class="px-3 py-2 text-left">{{ __('Color') }}</th>
                                            @foreach($matrixSizes as $si => $mSize)
                                                <th class="px-2 py-2 text-center">
                                                    <input type="hidden" name="stock_matrix_sizes[{{ $si }}]" value="{{ $mSize }}">
                                                    {{ $mSize }}
                                                </th>
                                            @endforeach
                                            <th class="px-3 py-2 text-right">{{ __('Total') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-neutral-100">
                                        @foreach($matrixColors as $ci => $mColor)
                                            <tr :class="isColorDisabled({{ $ci }}) && 'bg-neutral-50 opacity-50'" data-color-row="{{ $mColor }}">
                                                <td class="px-3 py-2 font-semibold text-neutral-800 whitespace-nowrap">
                                                    <span class="inline-flex items-center gap-2">
                                                        <button type="button" class="inline-flex h-6 w-6 items-center justify-center rounded text-neutral-500 hover:bg-neutral-100 hover:text-neutral-900"
                                                                @click="toggleColor({{ $ci }})" data-toggle-color="{{ $mColor }}"
                                                                :title="isColorDisabled({{ $ci }}) ? @js(__('Show this color in the store')) : @js(__('Hide this color from the store'))"
                                                                :aria-pressed="isColorDisabled({{ $ci }}) ? 'true' : 'false'" aria-label="{{ __('Show or hide color') }} · {{ $mColor }}">
                                                            <i class="ph" :class="isColorDisabled({{ $ci }}) ? 'ph-eye-slash' : 'ph-eye'"></i>
                                                        </button>
                                                        <span class="h-3.5 w-3.5 rounded-full border border-neutral-300" style="background-color: {{ $matrixColorHex[strtolower($mColor)] ?? $mColor }}"></span>
                                                        {{ $mColor }}
                                                    </span>
                                                    <input type="hidden" name="stock_matrix_colors[{{ $ci }}]" value="{{ $mColor }}">
                                                    <input type="hidden" name="stock_matrix_disabled[{{ $ci }}]" :value="isColorDisabled({{ $ci }}) ? 1 : 0" value="{{ $matrixDisabled[$ci] ? 1 : 0 }}">
                                                </td>
                                                @foreach($matrixSizes as $si => $mSize)
                                                    <td class="group relative px-1.5 py-1.5">
                                                        <input type="number" min="0" class="form-input h-9 w-full min-w-16 text-center text-sm font-bold" name="stock_matrix[{{ $ci }}][{{ $si }}]" x-model.number="stockGrid[{{ $ci }}][{{ $si }}]" placeholder="0">
                                                        @if ($retailMove)
                                                            <button type="button" class="absolute inset-x-1.5 -bottom-1 z-10 flex items-center justify-center gap-1 rounded bg-primary px-1 py-0.5 text-[10px] font-semibold text-white opacity-0 shadow transition group-hover:opacity-100 focus:opacity-100 group-focus-within:opacity-100 disabled:cursor-not-allowed"
                                                                    x-show="!isColorDisabled({{ $ci }}) && canLevel({{ $ci }}, {{ $si }})" x-cloak @click="openLevel({{ $ci }})" :disabled="retail.saving"
                                                                    data-level-cell="{{ $mColor }}|{{ $mSize }}" aria-label="{{ __('Move extra to retail') }} · {{ $mColor }}">
                                                                <i class="ph ph-storefront"></i> {{ __('Move extra to retail') }}
                                                            </button>
                                                        @endif
                                                        @if ($matrixReserved[$ci][$si] > 0)
                                                            <p class="mt-0.5 text-center text-[10px] font-semibold text-amber-700" title="{{ __('Held by unpaid orders; shoppers cannot buy these pieces until the orders are paid, cancelled or expire.') }}">{{ __(':count reserved', ['count' => $matrixReserved[$ci][$si]]) }}</p>
                                                        @endif
                                                    </td>
                                                @endforeach
                                                <td class="px-3 py-2 text-right font-black text-neutral-900" x-text="rowTotal({{ $ci }})"></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                    <tfoot class="bg-emerald-50 text-sm font-bold text-emerald-800">
                                        <tr>
                                            <td class="px-3 py-2.5 uppercase text-[11px] tracking-wider">{{ __('Total') }}</td>
                                            @foreach($matrixSizes as $si => $mSize)
                                                <td class="px-2 py-2.5 text-center" x-text="colTotal({{ $si }})"></td>
                                            @endforeach
                                            <td class="px-3 py-2.5 text-right text-lg font-black" x-text="grandTotal"></td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                        @if ($retailMove)
                            @include('commerce::user.inventory.move-to-retail-modal')
                        @endif
                    @endif

                    {{-- Price Break Rules (Optional) --}}
                    <div class="mt-8 border-t border-neutral-200 pt-5">
                        <div class="flex items-center justify-between mb-3">
                            <div>
                                <h3 class="text-xs font-bold uppercase tracking-wider text-neutral-800">{{ __('Price Break Rules (Optional)') }}</h3>
                                <p class="text-[11px] text-neutral-500">{{ __('Set volume discounts based on order quantity ranges.') }}</p>
                            </div>
                            <button type="button" class="btn btn-xs btn-outline text-xs shadow-2xs" @click="addTierPrice()">
                                <i class="ph ph-plus"></i> {{ __('Add Price Break') }}
                            </button>
                        </div>

                        <div class="space-y-3">
                            <template x-for="(tier, tIdx) in tierPrices" :key="tIdx">
                                <div class="grid gap-3 sm:grid-cols-[1fr_1fr_1fr_1fr_auto] items-center p-3 rounded-md border border-neutral-200 bg-neutral-50/50">
                                    <div>
                                        <label class="text-[10px] font-bold text-neutral-600 uppercase">{{ __('Min Qty') }}</label>
                                        <input type="number" min="1" class="form-input text-xs h-9" :name="`tier_prices[${tIdx}][min_quantity]`" x-model="tier.min_quantity" placeholder="40">
                                    </div>
                                    <div>
                                        <label class="text-[10px] font-bold text-neutral-600 uppercase">{{ __('Max Qty') }}</label>
                                        <input type="number" min="1" class="form-input text-xs h-9" :name="`tier_prices[${tIdx}][max_quantity]`" x-model="tier.max_quantity" placeholder="99">
                                    </div>
                                    <div>
                                        <label class="text-[10px] font-bold text-neutral-600 uppercase">{{ __('Unit Price ($)') }}</label>
                                        <input type="number" step="0.01" min="0.01" class="form-input text-xs h-9 font-bold" :name="`tier_prices[${tIdx}][unit_price]`" x-model="tier.unit_price" placeholder="750.00">
                                    </div>
                                    <div>
                                        <label class="text-[10px] font-bold text-neutral-600 uppercase">{{ __('Discount (%)') }}</label>
                                        <input type="number" step="0.1" min="0" max="100" class="form-input text-xs h-9" :name="`tier_prices[${tIdx}][discount_percentage]`" x-model="tier.discount_percentage" placeholder="5">
                                    </div>
                                    <button type="button" class="text-neutral-400 hover:text-red-600 p-1 self-end mb-1" @click="removeTierPrice(tIdx)" aria-label="{{ __('Delete price break') }}">
                                        <i class="ph ph-trash text-base"></i>
                                    </button>
                                </div>
                            </template>
                        </div>
                    </div>
                </section>

                <div class="flex items-center justify-between gap-3 pt-2">
                    <x-ui.button variant="outline" size="sm" href="{{ route('user.commerce.products.edit', ['product' => $product, 'step' => 4]) }}">{{ __('Back') }}</x-ui.button>
                    <button type="submit" class="btn btn-primary px-6 py-2.5 font-bold shadow-sm">{{ $wholesaleEnabled ? __('Save & Next: Wholesale Settings →') : __('Save & Next: Features →') }}</button>
                </div>
            </form>

        {{-- STEP 6: Wholesale Settings --}}
        @elseif($currentStep === 6)
            @php
                // Country prices are objects in the browser: an empty PHP array would become a JavaScript list.
                $packRows = collect(old('ws_pack_prices', $packCountries['rows']) ?: [])
                    ->map(fn (array $row): array => [...$row, 'countries' => (object) ($row['countries'] ?? [])])->values();
                $packCountryList = collect($packCountries['countries']);
                $packRows->flatMap(fn (array $row): array => array_keys((array) $row['countries']))->unique()->diff($packCountryList->pluck('code'))
                    ->each(fn (string $code) => $packCountryList->push(['code' => $code, 'factor' => 1]));
            @endphp
            <form method="POST" action="{{ route('user.commerce.products.details.update', $product) }}" class="space-y-6" @submit="markSaved()">
                @csrf @method('PUT')
                <input type="hidden" name="next_step" value="7">
                <input type="hidden" name="name" value="{{ $product->name }}">

                <section class="bg-white -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 py-6 sm:py-8 border-b border-neutral-200"
                    x-data="{
                        wsEnabled: @js($productLayout === 'apparel' && old('ws_enabled', $product->ws_enabled ?? false)),
                        wsMinSizes: @js(old('ws_min_sizes', $product->ws_min_sizes ?? '')),
                        wsColorMoq: @js(old('ws_color_moq', $product->ws_color_moq ?? 1)),
                        wsMainMoq: @js(old('ws_main_moq', $product->ws_main_moq ?? 40)),
                        wsRatioMultiplier: @js(old('ws_ratio_multiplier', $product->ws_ratio_multiplier ?? 1)),
                        wsMoqUnit: @js(old('ws_moq_unit', $product->ws_moq_unit ?? 'pcs')),
                        wsPackPrices: @js($packRows),
                        packCountries: @js($packCountryList->values()),
                        countryNames: @js($packCountries['names']),
                        newPackCountry: '',
                        productSizes: @js(
                            ($product->options->first(fn ($o) => strtolower($o->code) === 'size' || strtolower($o->name) === 'size')?->values?->pluck('value')?->all()) ?? $product->variants->pluck('size')->filter()->unique()->values()->all()
                        ),
                        wsRatios: @js(old('ws_size_ratios', $product->ws_size_ratios ?? [])),
                        editingColorKey: null,
                        editingSettings: false,

                        setMoqUnit(unit) {
                            this.wsMoqUnit = unit;
                            if (unit === 'packs' && ! this.wsPackPrices.length) {
                                this.addPackPrice();
                            }
                        },

                        addPackPrice() {
                            const last = this.wsPackPrices[this.wsPackPrices.length - 1];
                            this.wsPackPrices.push({ packs: last ? parseInt(last.packs || 0) + 1 : (parseInt(this.wsMainMoq) || 1), price: '', countries: {} });
                        },

                        addPackCountry() {
                            const code = this.newPackCountry;
                            if (code && ! this.packCountries.some(country => country.code === code)) {
                                this.packCountries.push({ code, factor: 1 });
                            }
                            this.newPackCountry = '';
                        },

                        autoCountryPrice(row, country) {
                            const price = parseFloat(row.price);
                            return price > 0 ? (price * country.factor).toFixed(2) : '';
                        },

                        perPackPrice(row) {
                            const packs = parseInt(row.packs);
                            const price = parseFloat(row.price);
                            return packs > 0 && price > 0 ? (price / packs).toFixed(2) : '';
                        },

                        colorTotalPcs(key) {
                            if (!this.wsRatios[key] || !this.productSizes.length) return 0;
                            let sum = 0;
                            for (const sz of this.productSizes) {
                                sum += parseInt(this.wsRatios[key][sz] || 0);
                            }
                            return sum * (parseInt(this.wsRatioMultiplier) || 1);
                        },

                        colorRatioSummary(key) {
                            if (!this.wsRatios[key]) return '';
                            let parts = [];
                            for (const sz of this.productSizes) {
                                const val = parseInt(this.wsRatios[key][sz] || 0);
                                if (val > 0) parts.push(sz + ':' + val);
                            }
                            return parts.join('  ');
                        },

                        get totalPerColor() {
                            if (!this.productSizes.length || !this.colors.length) return 0;
                            let firstKey = this.colors[0]?.id || 0;
                            return this.colorTotalPcs(firstKey);
                        },

                        get colorsNeeded() {
                            if (this.totalPerColor <= 0 || !this.wsMainMoq) return 0;
                            return Math.ceil(parseInt(this.wsMainMoq) / this.totalPerColor);
                        },

                        initRatios() {
                            if (!this.colors || !this.colors.length) return;
                            for (let i = 0; i < this.colors.length; i++) {
                                const color = this.colors[i];
                                const key = color.id || i;
                                if (!this.wsRatios[key]) {
                                    this.wsRatios[key] = {};
                                }
                                for (const sz of this.productSizes) {
                                    if (this.wsRatios[key][sz] === undefined) {
                                        this.wsRatios[key][sz] = parseInt(this.wsColorMoq) || 1;
                                    }
                                }
                            }
                        },

                        init() {
                            this.initRatios();
                        }
                    }"
                >
                    <div class="flex items-center justify-between mb-6">
                        <div>
                            <h2 class="text-lg font-bold text-neutral-900">{{ __('Wholesale Settings') }}</h2>
                            <p class="text-xs text-neutral-500 mt-0.5">{{ __('Configure size ratios, minimum size selection, and order MOQ for wholesale buyers.') }}</p>
                        </div>
                    </div>

                    {{-- Enable Toggle --}}
                    @if ($productLayout !== 'apparel')
                        <p class="rounded-md border border-neutral-200 bg-neutral-50 p-4 text-sm text-neutral-600">{{ __('Size-ratio wholesale packs are only available for apparel products. This product sells at its normal price and quantity.') }}</p>
                    @endif
                    <div @class(['flex items-center justify-between rounded-md border border-emerald-200/80 bg-emerald-50/30 p-4', 'hidden' => $productLayout !== 'apparel'])>
                        <div>
                            <label class="text-sm font-bold text-emerald-900">{{ __('Enable Wholesale Rules') }}</label>
                            <p class="text-[11px] text-emerald-700/80 mt-0.5">{{ __('Enforce size ratios, minimum sizes, and MOQ for wholesale buyers.') }}</p>
                        </div>
                        <div>
                            <x-forms.switch name="ws_enabled" uncheckedValue="0" x-model="wsEnabled" />
                        </div>
                    </div>

                    <div x-show="wsEnabled" x-transition class="mt-6 space-y-5">

                        {{-- ══════ MOQ unit ══════ --}}
                        <div class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-neutral-200 p-4">
                            <div>
                                <p class="text-sm font-bold text-neutral-900">{{ __('Count MOQ in') }}</p>
                                <p class="text-[11px] text-neutral-500 mt-0.5">{{ __('Packs: 1 pack = 1 color box. Price comes from your pack price list. Wholesale prices include shipping.') }}</p>
                            </div>
                            <div class="inline-flex rounded-md border border-neutral-200 bg-neutral-50 p-1" role="radiogroup" aria-label="{{ __('MOQ unit') }}">
                                <button type="button" role="radio" :aria-checked="wsMoqUnit === 'pcs'" class="rounded px-4 py-1.5 text-xs font-bold transition" :class="wsMoqUnit === 'pcs' ? 'bg-white text-neutral-900 shadow-sm' : 'text-neutral-500'" @click="setMoqUnit('pcs')">{{ __('Pieces') }}</button>
                                <button type="button" role="radio" :aria-checked="wsMoqUnit === 'packs'" class="rounded px-4 py-1.5 text-xs font-bold transition" :class="wsMoqUnit === 'packs' ? 'bg-white text-neutral-900 shadow-sm' : 'text-neutral-500'" @click="setMoqUnit('packs')">{{ __('Packs') }}</button>
                            </div>
                        </div>

                        {{-- ══════ Settings Summary Cards ══════ --}}
                        <div class="grid grid-cols-3 gap-3">
                            {{-- Main MOQ Card --}}
                            <div class="rounded-md border border-neutral-200 bg-neutral-50/50 p-4 flex items-center justify-between cursor-pointer hover:border-neutral-300 transition" @click="editingSettings = true">
                                <div>
                                    <p class="text-[10px] font-bold uppercase tracking-wider text-neutral-500">{{ __('Main MOQ') }}</p>
                                    <p class="text-xl font-black text-neutral-900 mt-0.5"><span x-text="wsMainMoq || 0"></span> <span class="text-xs font-semibold text-neutral-400" x-text="wsMoqUnit === 'packs' ? '{{ __('packs') }}' : '{{ __('pcs') }}'"></span></p>
                                </div>
                                <i class="ph ph-pencil-simple text-neutral-400 text-sm"></i>
                            </div>

                            {{-- Min Sizes Card --}}
                            <div class="rounded-md border border-neutral-200 bg-neutral-50/50 p-4 flex items-center justify-between cursor-pointer hover:border-neutral-300 transition" @click="editingSettings = true">
                                <div>
                                    <p class="text-[10px] font-bold uppercase tracking-wider text-neutral-500">{{ __('Min Sizes') }}</p>
                                    <p class="text-xl font-black text-neutral-900 mt-0.5">
                                        <span x-show="wsMinSizes" x-text="wsMinSizes"></span>
                                        <span x-show="!wsMinSizes">{{ __('Any') }}</span>
                                        <span class="text-xs font-semibold text-neutral-400" x-text="'of ' + productSizes.length"></span>
                                    </p>
                                </div>
                                <i class="ph ph-pencil-simple text-neutral-400 text-sm"></i>
                            </div>

                            {{-- Per-Color MOQ Card --}}
                            <div class="rounded-md border border-neutral-200 bg-neutral-50/50 p-4 flex items-center justify-between cursor-pointer hover:border-neutral-300 transition" @click="editingSettings = true">
                                <div>
                                    <p class="text-[10px] font-bold uppercase tracking-wider text-neutral-500">{{ __('Per-Color MOQ') }}</p>
                                    <p class="text-xl font-black text-neutral-900 mt-0.5"><span x-text="wsColorMoq || 1"></span> <span class="text-xs font-semibold text-neutral-400">{{ __('pcs/size') }}</span></p>
                                </div>
                                <i class="ph ph-pencil-simple text-neutral-400 text-sm"></i>
                            </div>
                        </div>

                        {{-- Always rendered: the modal below is removed from the DOM when closed, so its inputs would never be submitted. --}}
                        <input type="hidden" name="ws_main_moq" :value="wsMainMoq">
                        <input type="hidden" name="ws_min_sizes" :value="wsMinSizes">
                        <input type="hidden" name="ws_color_moq" :value="wsColorMoq">
                        <input type="hidden" name="ws_ratio_multiplier" :value="wsRatioMultiplier">
                        <input type="hidden" name="ws_moq_unit" :value="wsMoqUnit">
                        <input type="hidden" name="ws_pack_prices" value="" :disabled="wsPackPrices.length > 0">

                        {{-- ══════ Pack price list (packs mode) ══════ --}}
                        <div x-show="wsMoqUnit === 'packs'" x-cloak class="rounded-md border border-emerald-200 bg-emerald-50/30 p-4">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div>
                                    <h3 class="text-xs font-bold uppercase tracking-wider text-neutral-800">{{ __('Pack price list') }}</h3>
                                    <p class="text-[11px] text-neutral-500 mt-0.5">
                                        {{ __('Total price for a number of packs, shipping included.') }}
                                        <span x-show="totalPerColor > 0" x-text="'{{ __('1 pack') }} = ' + totalPerColor + ' {{ __('pcs') }}'"></span>
                                    </p>
                                </div>
                                <button type="button" class="btn btn-outline btn-sm rounded-sm!" @click="addPackPrice()"><i class="ph ph-plus"></i> {{ __('Add row') }}</button>
                            </div>
                            <p x-show="! wsPackPrices.length" class="mt-3 text-xs text-amber-700">{{ __('Add at least one row, otherwise wholesale is priced per piece.') }}</p>
                            <div class="mt-3 space-y-2">
                                <template x-for="(row, idx) in wsPackPrices" :key="idx">
                                    <div class="rounded-md border border-neutral-200 bg-white p-3">
                                    <div class="grid grid-cols-[5.5rem_minmax(0,1fr)] items-center gap-2 sm:grid-cols-[5.5rem_8rem_auto_10rem_minmax(0,1fr)_auto]">
                                        <input type="number" min="1" max="500" class="form-input h-9 text-sm font-bold" :name="`ws_pack_prices[${idx}][packs]`" x-model="row.packs" aria-label="{{ __('Packs') }}">
                                        <span class="text-xs text-neutral-600" x-text="'{{ __('packs') }}' + (totalPerColor > 0 && row.packs ? ' (' + (row.packs * totalPerColor) + ' {{ __('pcs') }})' : '')"></span>
                                        <span class="hidden text-neutral-400 sm:inline">→</span>
                                        <input type="number" min="0.01" step="0.01" class="form-input h-9 text-sm font-bold text-emerald-700" :name="`ws_pack_prices[${idx}][price]`" x-model="row.price" placeholder="500" aria-label="{{ __('Total price') }}">
                                        <span class="text-[11px] text-neutral-500" x-show="perPackPrice(row)" x-text="perPackPrice(row) + ' / {{ __('pack') }}'"></span>
                                        <button type="button" class="justify-self-end grid h-8 w-8 place-items-center rounded-sm text-neutral-400 transition hover:bg-error/10 hover:text-error" @click="wsPackPrices.splice(idx, 1)" aria-label="{{ __('Remove row') }}"><i class="ph ph-trash"></i></button>
                                    </div>
                                    <div x-show="packCountries.length" class="mt-3 grid gap-2 border-t border-neutral-100 pt-3 sm:grid-cols-2 lg:grid-cols-3">
                                        <template x-for="country in packCountries" :key="country.code">
                                            <label class="block text-xs text-neutral-600">
                                                <span class="mb-1 block" x-text="countryNames[country.code] || country.code"></span>
                                                <input type="number" min="0.01" step="0.01" class="form-input h-9 text-sm font-bold text-emerald-700" :name="`ws_pack_prices[${idx}][countries][${country.code}]`" x-model="row.countries[country.code]" :placeholder="autoCountryPrice(row, country)">
                                            </label>
                                        </template>
                                    </div>
                                    </div>
                                </template>
                            </div>
                            <div x-show="wsPackPrices.length" class="mt-4 border-t border-neutral-200 pt-3">
                                <div class="flex flex-wrap items-center gap-2">
                                    <select x-model="newPackCountry" class="form-input h-9 w-56! py-0! text-sm" aria-label="{{ __('Country') }}">
                                        <option value="">{{ __('Select a country') }}</option>
                                        <template x-for="[code, name] in Object.entries(countryNames).filter(([code]) => ! packCountries.some(country => country.code === code))" :key="code">
                                            <option :value="code" x-text="name"></option>
                                        </template>
                                    </select>
                                    <button type="button" class="btn btn-outline btn-sm rounded-sm!" @click="addPackCountry()" :disabled="! newPackCountry"><i class="ph ph-globe"></i> {{ __('Add country price') }}</button>
                                </div>
                                <p class="mt-2 text-[11px] text-neutral-500">
                                    {{ __('Set the total for customers in each country. Leave a box empty to use the grey price. Countries not listed pay the normal price.') }}
                                    <a href="{{ route('user.commerce.country-prices.index') }}" class="font-semibold underline">{{ __('All country prices') }}</a>
                                </p>
                            </div>
                        </div>

                        {{-- ══════ Settings Edit Modal ══════ --}}
                        <template x-if="editingSettings">
                            <div class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-neutral-900/50 p-4 backdrop-blur-sm" @keydown.escape.window="editingSettings = false" @click.self="editingSettings = false">
                                <div class="relative w-full max-w-lg rounded-md bg-white shadow-xl">
                                    <div class="flex items-center justify-between border-b border-neutral-100 px-6 py-4">
                                        <h3 class="text-base font-bold text-neutral-900 flex items-center gap-2">
                                            <i class="ph ph-gear text-lg text-neutral-500"></i>
                                            {{ __('Wholesale Rules') }}
                                        </h3>
                                        <button type="button" class="text-neutral-400 hover:text-neutral-600 transition" @click="editingSettings = false">
                                            <i class="ph ph-x text-xl"></i>
                                        </button>
                                    </div>
                                    <div class="px-6 py-5 space-y-4">
                                        <div>
                                            <label class="form-label text-xs font-bold text-neutral-700">{{ __('Main Order MOQ') }}</label>
                                            <p class="text-[10px] text-neutral-500 mb-1.5" x-text="wsMoqUnit === 'packs' ? '{{ __('Minimum packs buyer must order (1 pack = 1 color box).') }}' : '{{ __('Total pieces buyer must reach before ordering.') }}'"></p>
                                            <div class="flex items-center gap-2">
                                                <input type="number" min="1" class="form-input text-sm font-bold flex-1" x-model="wsMainMoq" placeholder="40">
                                                <span class="rounded-md bg-emerald-100 px-3 py-2 text-xs font-bold text-emerald-800" x-text="wsMoqUnit === 'packs' ? '{{ __('packs') }}' : '{{ __('pcs total') }}'"></span>
                                            </div>
                                        </div>
                                        <div>
                                            <label class="form-label text-xs font-bold text-neutral-700">{{ __('Minimum Size Selection') }}</label>
                                            <p class="text-[10px] text-neutral-500 mb-1.5">{{ __('Store setup rule: how many sizes each pack must contain (shown for your own planning). Buyers never pick sizes — they order whole packs, so this does not limit their order.') }}</p>
                                            <div class="flex items-center gap-2">
                                                <input type="number" min="1" :max="productSizes.length || 20" class="form-input text-sm font-bold flex-1" x-model="wsMinSizes" :placeholder="productSizes.length || '5'">
                                                <span class="rounded-md bg-neutral-200 px-3 py-2 text-xs font-bold text-neutral-700" x-text="'of ' + productSizes.length + ' sizes'"></span>
                                            </div>
                                        </div>
                                        <div>
                                            <label class="form-label text-xs font-bold text-neutral-700">{{ __('Per-Color MOQ') }}</label>
                                            <p class="text-[10px] text-neutral-500 mb-1.5">{{ __('Default pieces per size when a color is selected.') }}</p>
                                            <div class="flex items-center gap-2">
                                                <input type="number" min="1" class="form-input text-sm font-bold flex-1" x-model="wsColorMoq" placeholder="1">
                                                <span class="rounded-md bg-neutral-200 px-3 py-2 text-xs font-bold text-neutral-700">{{ __('pcs/size') }}</span>
                                            </div>
                                        </div>
                                        <div>
                                            <label class="form-label text-xs font-bold text-neutral-700">{{ __('Ratio Multiplier') }}</label>
                                            <p class="text-[10px] text-neutral-500 mb-1.5">{{ __('Scale factor applied to all ratios (e.g. ×2 doubles everything).') }}</p>
                                            <div class="flex items-center gap-2">
                                                <input type="number" min="1" class="form-input text-sm font-bold flex-1" x-model="wsRatioMultiplier" placeholder="1">
                                                <span class="rounded-md bg-neutral-200 px-3 py-2 text-xs font-bold text-neutral-700">× {{ __('multiplier') }}</span>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="border-t border-neutral-100 px-6 py-4 flex justify-end">
                                        <button type="button" class="btn btn-primary px-6 py-2" @click="editingSettings = false">{{ __('Done') }}</button>
                                    </div>
                                </div>
                            </div>
                        </template>

                        {{-- ══════ Color Size Ratios — Compact List ══════ --}}
                        <div class="border-t border-neutral-200 pt-5">
                            <h3 class="text-xs font-bold uppercase tracking-wider text-neutral-800 mb-1">{{ __('Color Size Ratios') }}</h3>
                            <p class="text-[11px] text-neutral-500 mb-3">{{ __('Click "Edit" to set how many pieces of each size per color. Auto-populated from your sizes.') }}</p>

                            <template x-if="productSizes.length === 0">
                                <div class="rounded-md border border-amber-200 bg-amber-50 p-4 text-center">
                                    <i class="ph ph-warning text-xl text-amber-600"></i>
                                    <p class="text-xs text-amber-800 font-semibold mt-1">{{ __('No sizes defined yet. Add sizes in Step 3 first.') }}</p>
                                </div>
                            </template>

                            <template x-if="!colors.length">
                                <div class="rounded-md border border-amber-200 bg-amber-50 p-4 text-center">
                                    <i class="ph ph-warning text-xl text-amber-600"></i>
                                    <p class="text-xs text-amber-800 font-semibold mt-1">{{ __('No colors defined yet. Add colors in Step 4 first.') }}</p>
                                </div>
                            </template>

                            <template x-if="productSizes.length > 0 && colors.length > 0">
                                <div class="rounded-md border border-neutral-200 overflow-hidden divide-y divide-neutral-200">
                                    <template x-for="(color, cIdx) in colors" :key="color._uid || color.id || cIdx">
                                        <div class="flex items-center gap-3 px-4 py-3 bg-white hover:bg-neutral-50/50 transition-colors">
                                            {{-- Color Swatch --}}
                                            <span class="h-5 w-5 rounded-full border border-neutral-300 shadow-2xs shrink-0" :style="`background-color: ${color.hex_code}`"></span>

                                            {{-- Color Name --}}
                                            <span class="text-xs font-bold text-neutral-800 w-24 shrink-0 truncate" x-text="color.name || 'Color ' + (cIdx + 1)"></span>

                                            {{-- Ratio Summary --}}
                                            <span class="text-[11px] text-neutral-500 font-mono flex-1 truncate" x-text="colorRatioSummary(color.id || cIdx)"></span>

                                            {{-- Total Badge --}}
                                            <span class="rounded-sm text-[10px] font-bold px-2.5 py-0.5 shrink-0" :class="colorTotalPcs(color.id || cIdx) === 0 ? 'bg-red-100 text-red-700' : 'bg-blue-100 text-blue-700'" x-text="'= ' + colorTotalPcs(color.id || cIdx) + ' pcs'"></span>

                                            {{-- Edit Button --}}
                                            <button type="button" class="btn btn-sm btn-outline text-[10px] px-3 py-1 shrink-0" @click="editingColorKey = color.id || cIdx">
                                                <i class="ph ph-pencil-simple text-xs"></i> {{ __('Edit') }}
                                            </button>
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </div>

                        {{-- ══════ Edit Color Ratios Modal ══════ --}}
                        <template x-if="editingColorKey !== null">
                            <div class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-neutral-900/50 p-4 backdrop-blur-sm" @keydown.escape.window="editingColorKey = null" @click.self="editingColorKey = null">
                                <div class="relative w-full max-w-2xl rounded-md bg-white shadow-xl">
                                    {{-- Modal Header --}}
                                    <div class="flex items-center justify-between border-b border-neutral-100 px-6 py-4">
                                        <h3 class="text-base font-bold text-neutral-900 flex items-center gap-2">
                                            <template x-for="(color, cIdx) in colors" :key="color._uid || color.id || cIdx">
                                                <template x-if="(color.id || cIdx) == editingColorKey">
                                                    <span class="flex items-center gap-2">
                                                        <span class="h-4 w-4 rounded-full border shadow-2xs" :style="`background-color: ${color.hex_code}`"></span>
                                                        <span x-text="'{{ __('Edit Ratios') }} — ' + (color.name || 'Color ' + (cIdx + 1))"></span>
                                                    </span>
                                                </template>
                                            </template>
                                        </h3>
                                        <button type="button" class="text-neutral-400 hover:text-neutral-600 transition" @click="editingColorKey = null">
                                            <i class="ph ph-x text-xl"></i>
                                        </button>
                                    </div>

                                    {{-- Modal Body — Size Ratio Grid --}}
                                    <div class="px-6 py-5">
                                        <p class="text-[11px] text-neutral-500 mb-4">{{ __('Set the number of pieces for each size. These values define how many units per size the buyer gets when selecting this color.') }}</p>
                                        <p class="text-[11px] text-neutral-500 -mt-2 mb-4">{{ __('Set 0 for a size that is not in this pack (e.g. out of stock), and raise the other sizes, e.g. M: 2, L: 0.') }}</p>
                                        <div class="grid gap-px bg-neutral-200 rounded-md overflow-hidden" :style="`grid-template-columns: repeat(${Math.min(productSizes.length, 8)}, 1fr)`">
                                            <template x-for="sz in productSizes" :key="sz">
                                                <div class="bg-white p-3 flex flex-col items-center gap-2">
                                                    <span class="text-[10px] font-black uppercase tracking-wider text-neutral-600" x-text="sz"></span>
                                                    <input
                                                        type="number"
                                                        min="0"
                                                        class="form-input text-center text-sm font-bold h-10 w-full"
                                                        :name="`ws_size_ratios[${editingColorKey}][${sz}]`"
                                                        x-model="wsRatios[editingColorKey][sz]"
                                                        placeholder="0"
                                                    >
                                                    <span class="text-[9px] text-neutral-500" x-text="'×' + (parseInt(wsRatioMultiplier) || 1) + ' = ' + ((parseInt(wsRatios[editingColorKey]?.[sz]) || 0) * (parseInt(wsRatioMultiplier) || 1))"></span>
                                                </div>
                                            </template>
                                        </div>

                                        {{-- Per-Color Total --}}
                                        <div class="mt-4 rounded-md bg-neutral-50 border border-neutral-200 p-3 flex items-center justify-between">
                                            <span class="text-xs text-neutral-600">{{ __('Total for this color:') }}</span>
                                            <span class="text-sm font-black text-neutral-900" x-text="colorTotalPcs(editingColorKey) + ' pcs'"></span>
                                        </div>
                                        <p x-show="colorTotalPcs(editingColorKey) === 0" class="mt-2 text-xs font-semibold text-red-600">{{ __('At least one size needs a quantity above 0.') }}</p>
                                    </div>

                                    {{-- Modal Footer --}}
                                    <div class="border-t border-neutral-100 px-6 py-4 flex justify-end">
                                        <button type="button" class="btn btn-primary px-6 py-2" @click="editingColorKey = null">{{ __('Done') }}</button>
                                    </div>
                                </div>
                            </div>
                        </template>

                        {{-- Hidden inputs for ratios not currently being edited --}}
                        <template x-for="(color, cIdx) in colors" :key="color._uid || color.id || cIdx">
                            <template x-if="(color.id || cIdx) != editingColorKey">
                                <div>
                                    <template x-for="sz in productSizes" :key="sz">
                                        <input type="hidden" :name="`ws_size_ratios[${color.id || cIdx}][${sz}]`" :value="wsRatios[color.id || cIdx]?.[sz] ?? 0">
                                    </template>
                                </div>
                            </template>
                        </template>

                        {{-- ══════ Order Preview ══════ --}}
                        <div class="rounded-md border border-blue-200 bg-blue-50/50 p-4">
                            <h4 class="text-xs font-bold uppercase tracking-wider text-blue-800 mb-2"><i class="ph ph-calculator"></i> {{ __('Order Preview') }}</h4>
                            <div class="grid gap-3 sm:grid-cols-3 text-center">
                                <div class="rounded-md bg-white border border-blue-100 p-3 shadow-2xs">
                                    <p class="text-2xl font-black text-blue-700" x-text="totalPerColor"></p>
                                    <p class="text-[10px] font-bold text-blue-600 uppercase">{{ __('pcs / color') }}</p>
                                </div>
                                <div class="rounded-md bg-white border border-blue-100 p-3 shadow-2xs">
                                    <p class="text-2xl font-black text-blue-700" x-text="colorsNeeded"></p>
                                    <p class="text-[10px] font-bold text-blue-600 uppercase">{{ __('colors needed') }}</p>
                                    <p class="text-[9px] text-blue-500">{{ __('to reach main MOQ') }}</p>
                                </div>
                                <div class="rounded-md bg-white border border-emerald-100 p-3 shadow-2xs">
                                    <p class="text-2xl font-black text-emerald-700" x-text="wsMainMoq"></p>
                                    <p class="text-[10px] font-bold text-emerald-600 uppercase">{{ __('main MOQ') }}</p>
                                    <p class="text-[9px] text-emerald-500">{{ __('minimum total order') }}</p>
                                </div>
                            </div>
                        </div>

                    </div>
                </section>

                <div class="flex items-center justify-between gap-3 pt-2">
                    <x-ui.button variant="outline" size="sm" href="{{ route('user.commerce.products.edit', ['product' => $product, 'step' => 5]) }}">{{ __('Back') }}</x-ui.button>
                    <button type="submit" class="btn btn-primary px-6 py-2.5 font-bold shadow-sm">{{ __('Save & Next: Features →') }}</button>
                </div>
            </form>

        {{-- STEP 7: Feature Highlights (Icons) --}}
        @elseif($currentStep === 7)
            <form method="POST" action="{{ route('user.commerce.products.details.update', $product) }}" class="space-y-6" @submit="markSaved()">
                @csrf @method('PUT')
                <input type="hidden" name="next_step" value="8">
                <input type="hidden" name="feature_highlights" value="">
                <input type="hidden" name="name" value="{{ $product->name }}">

                <section class="bg-white -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 py-6 sm:py-8 border-b border-neutral-200">
                    <div class="flex items-center justify-between border-b border-neutral-200 pb-4">
                        <div>
                            <h2 class="text-lg font-bold text-neutral-900">{{ __('Features / Highlights') }}</h2>
                            <p class="text-xs text-neutral-500 mt-0.5">{{ __('Configure the 4–5 icon badges that display directly below the main product photo.') }}</p>
                        </div>
                        <button type="button" class="btn btn-sm btn-primary text-xs shadow-2xs" @click="addFeatureHighlight()">
                            <i class="ph ph-plus"></i> {{ __('Add Feature') }}
                        </button>
                    </div>

                    {{-- Feature Highlights List --}}
                    <div class="mt-5 space-y-3">
                        <template x-for="(feat, fIdx) in featureHighlights" :key="fIdx">
                            <div class="flex flex-wrap items-center gap-3 p-3 rounded-md border border-neutral-200 bg-white shadow-2xs">
                                <div class="h-10 w-10 rounded-full bg-neutral-100 flex items-center justify-center text-neutral-800 shrink-0">
                                    <i class="ph text-xl" :class="feat.icon || 'ph-check-circle'"></i>
                                </div>
                                <div class="w-44">
                                    <select
                                        class="form-input text-xs py-2.5"
                                        x-effect="const icon = feat.icon; $nextTick(() => { $el.value = icon })"
                                        @change="onFeatureIconChange(fIdx, $event)"
                                        aria-label="{{ __('Feature icon') }}"
                                    >
                                        @foreach($featureIcons ?? [] as $preset)
                                            <option value="{{ $preset['icon'] }}">{{ $preset['label'] }}</option>
                                        @endforeach
                                        <template x-if="!featureIconPresets.includes(feat.icon)">
                                            <option :value="feat.icon" x-text="feat.icon.replace('ph-', '')"></option>
                                        </template>
                                        <option value="__more__">{{ __('More icons…') }}</option>
                                    </select>
                                </div>
                                <input
                                    type="text"
                                    class="form-input text-xs font-bold py-2.5 flex-1 min-w-48"
                                    x-model="feat.label"
                                    placeholder="{{ __('Feature name shown to shoppers, e.g. Premium Tech Fleece') }}"
                                    aria-label="{{ __('Feature name') }}"
                                    required
                                >
                                <button type="button" class="text-neutral-400 hover:text-red-600 p-1.5 transition" @click="removeFeatureHighlight(fIdx)" aria-label="{{ __('Delete feature') }}">
                                    <i class="ph ph-trash text-base"></i>
                                </button>
                            </div>
                        </template>
                    </div>

                    <p class="mt-3 text-xs text-neutral-500">
                        {{ __('Manage this icon list in') }}
                        <a href="{{ route('user.commerce.storefront.index', ['tab' => 'settings']) }}#feature-icons" class="font-semibold text-primary hover:underline">{{ __('Storefront → Settings → Product feature icons') }}</a>
                    </p>

                    @include('commerce::user.partials.feature-icon-picker')

                    {{-- Hidden inputs --}}
                    <template x-for="(feat, fIdx) in featureHighlights" :key="fIdx">
                        <div>
                            <input type="hidden" :name="`feature_highlights[${fIdx}][icon]`" :value="feat.icon">
                            <input type="hidden" :name="`feature_highlights[${fIdx}][label]`" :value="feat.label">
                        </div>
                    </template>
                </section>

                <div class="flex items-center justify-between gap-3 pt-2">
                    <x-ui.button variant="outline" size="sm" href="{{ route('user.commerce.products.edit', ['product' => $product, 'step' => $wholesaleEnabled ? 6 : 5]) }}">{{ __('Back') }}</x-ui.button>
                    <button type="submit" class="btn btn-primary px-6 py-2.5 font-bold shadow-sm">{{ __('Save & Next: Description →') }}</button>
                </div>
            </form>

        {{-- STEP 8: Description & Details --}}
        @elseif($currentStep === 8)
            <form method="POST" action="{{ route('user.commerce.products.details.update', $product) }}" class="space-y-6" @submit="markSaved()">
                @csrf @method('PUT')
                <input type="hidden" name="next_step" value="9">
                <input type="hidden" name="name" value="{{ $product->name }}">

                <section class="bg-white -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 py-6 sm:py-8 border-b border-neutral-200">
                    <h2 class="text-lg font-bold text-neutral-900">{{ __('Product Description') }}</h2>
                    <p class="text-xs text-neutral-500 mt-0.5">{{ __('Provide the full marketing description, fabric details, and bullet-point feature checklist.') }}</p>

                    <div class="mt-6 space-y-5">
                        {{-- Full Description --}}
                        <div class="col-span-full">
                            <x-forms.editor name="description" label="{{ __('Full Description') }}" :value="old('description', $product->description)" placeholder="{{ __('Premium Kids Nike Tech Fleece Full-Zip Tracksuit designed for everyday comfort and a stylish sporty look.') }}" />
                        </div>
                    </div>
                </section>

                <section class="bg-white -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 py-6 sm:py-8 border-b border-neutral-200" x-data="{ tab: 'es' }">
                    <h2 class="text-lg font-bold text-neutral-900">{{ __('Translations') }}</h2>
                    <p class="text-xs text-neutral-500 mt-0.5">{{ __('Shown on the storefront when a customer switches language. Empty fields fall back to the original text.') }}</p>

                    <div class="mt-4 flex gap-2">
                        @foreach(['es' => __('Spanish'), 'pt' => __('Portuguese'), 'ar' => __('Arabic')] as $code => $label)
                            <button type="button" class="btn btn-sm" :class="tab === '{{ $code }}' ? 'btn-primary' : 'btn-outline'" x-on:click="tab = '{{ $code }}'">{{ $label }}</button>
                        @endforeach
                    </div>

                    @foreach(['es', 'pt', 'ar'] as $code)
                        <div class="mt-5 space-y-4" x-show="tab === '{{ $code }}'" x-cloak data-translation-locale="{{ $code }}" dir="{{ $code === 'ar' ? 'rtl' : 'ltr' }}">
                            <div class="flex justify-end">
                                <button type="button" class="btn btn-outline btn-sm" x-on:click="autoTranslate('{{ $code }}', '{{ route('user.commerce.products.translate', $product) }}', $el.closest('form'))" :disabled="translating">
                                    <span x-show="!translating">{{ __('Auto-translate with AI') }}</span>
                                    <span x-show="translating">{{ __('Translating…') }}</span>
                                </button>
                            </div>
                            <p class="text-xs font-semibold text-red-600" x-show="translateError" x-text="translateError"></p>
                            <div>
                                <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="tr_{{ $code }}_name">{{ __('Product Name') }}</label>
                                <input id="tr_{{ $code }}_name" class="form-input text-sm" name="translations[{{ $code }}][name]" maxlength="255" value="{{ old('translations.'.$code.'.name', $product->translations[$code]['name'] ?? '') }}">
                            </div>
                            <div>
                                <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="tr_{{ $code }}_short_description">{{ __('Short Description') }}</label>
                                <textarea id="tr_{{ $code }}_short_description" class="form-input text-sm min-h-20" name="translations[{{ $code }}][short_description]" maxlength="1000">{{ old('translations.'.$code.'.short_description', $product->translations[$code]['short_description'] ?? '') }}</textarea>
                            </div>
                            <div>
                                <label class="form-label text-xs font-bold uppercase tracking-wider text-neutral-700" for="tr_{{ $code }}_description">{{ __('Full Description') }}</label>
                                <textarea id="tr_{{ $code }}_description" class="form-input text-sm min-h-40" name="translations[{{ $code }}][description]">{{ old('translations.'.$code.'.description', $product->translations[$code]['description'] ?? '') }}</textarea>
                            </div>
                            @error('translations.'.$code.'.*')
                                <p class="text-xs font-semibold text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                        </div>
                    @endforeach
                </section>

                <div class="flex items-center justify-between gap-3 pt-2">
                    <x-ui.button variant="outline" size="sm" href="{{ route('user.commerce.products.edit', ['product' => $product, 'step' => 7]) }}">{{ __('Back') }}</x-ui.button>
                    <button type="submit" class="btn btn-primary px-6 py-2.5 font-bold shadow-sm">{{ __('Save & Next: Specifications →') }}</button>
                </div>
            </form>

        {{-- STEP 9: Specifications & Save --}}
        @elseif($currentStep === 9)
            <form method="POST" action="{{ route('user.commerce.products.details.update', $product) }}" class="space-y-6" @submit="markSaved()">
                @csrf @method('PUT')
                <input type="hidden" name="next_step" value="9">
                <input type="hidden" name="name" value="{{ $product->name }}">
                <input type="hidden" name="specifications" value="">

                <section class="bg-white -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 py-6 sm:py-8 border-b border-neutral-200">
                    <div class="flex items-center justify-between border-b border-neutral-200 pb-4">
                        <div>
                            <h2 class="text-lg font-bold text-neutral-900">{{ __('Specifications') }}</h2>
                            <p class="text-xs text-neutral-500 mt-0.5">{{ __('Review and edit the technical specifications table for the storefront.') }}</p>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline text-xs shadow-2xs" @click="addSpecification()">
                            <i class="ph ph-plus"></i> {{ __('Add Specification') }}
                        </button>
                    </div>

                    {{-- Specifications Table matching Step 9 --}}
                    <div class="mt-5 rounded-none border border-neutral-200 overflow-hidden shadow-2xs">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-neutral-50/80 uppercase font-bold text-neutral-600 border-b border-neutral-200">
                                <tr>
                                    <th class="px-4 py-3 w-1/3">{{ __('Attribute') }}</th>
                                    <th class="px-4 py-3">{{ __('Value') }}</th>
                                    <th class="px-4 py-3 w-12"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-neutral-200 bg-white">
                                <template x-for="(spec, sIdx) in specifications" :key="sIdx">
                                    <tr class="hover:bg-neutral-50/50">
                                        <td class="px-4 py-2.5">
                                            <input type="text" class="form-input rounded-sm text-xs font-bold h-9" x-model="spec.attribute" placeholder="{{ __('Material') }}" required>
                                        </td>
                                        <td class="px-4 py-2.5">
                                            <input type="text" class="form-input rounded-sm text-xs h-9" x-model="spec.value" placeholder="{{ __('Tech Fleece (Premium Quality)') }}" required>
                                        </td>
                                        <td class="px-4 py-2.5 text-right">
                                            <button type="button" class="text-neutral-400 hover:text-red-600 p-1" @click="removeSpecification(sIdx)">
                                                <i class="ph ph-trash text-sm"></i>
                                            </button>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>

                    {{-- Hidden inputs for specs --}}
                    <template x-for="(spec, sIdx) in specifications" :key="sIdx">
                        <div>
                            <input type="hidden" :name="`specifications[${sIdx}][attribute]`" :value="spec.attribute">
                            <input type="hidden" :name="`specifications[${sIdx}][value]`" :value="spec.value">
                        </div>
                    </template>

                    {{-- Hidden inputs for Material, Fit, Gender, Season fields sync --}}
                    <input type="hidden" name="material" :value="(specifications.find(s => s.attribute.toLowerCase() === 'material') || {}).value || ''">
                    <input type="hidden" name="fit" :value="(specifications.find(s => s.attribute.toLowerCase() === 'fit') || {}).value || ''">
                    <input type="hidden" name="set_includes" :value="(specifications.find(s => s.attribute.toLowerCase().includes('include')) || {}).value || ''">
                    <input type="hidden" name="gender" :value="(specifications.find(s => s.attribute.toLowerCase() === 'gender') || {}).value || ''">
                    <input type="hidden" name="season" :value="(specifications.find(s => s.attribute.toLowerCase() === 'season') || {}).value || ''">
                </section>

                <div class="flex items-center justify-end gap-3 pt-2">
                    <x-ui.button variant="outline" size="sm" href="{{ route('user.commerce.products.edit', ['product' => $product, 'step' => 8]) }}">{{ __('Back') }}</x-ui.button>
                    <x-ui.button variant="outline" size="sm" href="{{ route('user.commerce.products.index') }}">{{ __('Cancel') }}</x-ui.button>
                    <button
                        type="submit"
                        name="status"
                        value="draft"
                        class="btn btn-outline btn-sm"
                    >
                        {{ __('Save as Draft') }}
                    </button>
                    <button
                        type="submit"
                        name="status"
                        value="active"
                        class="btn btn-primary btn-sm flex items-center gap-1.5 font-bold"
                    >
                        <i class="ph {{ $product->status === 'active' ? 'ph-floppy-disk' : 'ph-globe' }} text-base"></i>
                        <span>{{ $product->status === 'active' ? __('Save Product') : __('Publish Product') }}</span>
                    </button>
                </div>
            </form>
        @endif

        {{-- Color Images Management Modal --}}
        <template x-if="editingColorIndex !== null">
            <div class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto overflow-x-hidden bg-neutral-900/50 p-4 backdrop-blur-sm" @keydown.escape.window="editingColorIndex = null" @click.self="editingColorIndex = null">
                <div class="relative flex max-h-[90dvh] w-full max-w-[1280px] flex-col rounded-md bg-white shadow-xl">
                    {{-- Modal Header --}}
                    <div class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b border-neutral-100 px-4 py-4 sm:px-6">
                        <h3 class="text-lg font-bold text-neutral-900 flex items-center gap-2">
                            <span class="h-4 w-4 rounded-full border shadow-2xs" :style="`background-color: ${colors[editingColorIndex].hex_code || '#2563EB'}`"></span>
                            <span>{{ __('Manage Images for ') }}<span x-text="colors[editingColorIndex].name || 'Color'"></span></span>
                        </h3>
                        <div class="flex items-center gap-3">
                            {{-- Color Picker Enable/Disable Button --}}
                            <button
                                type="button"
                                class="btn btn-xs rounded-sm px-2.5 py-1.5 flex items-center gap-1.5 font-bold transition shadow-2xs border"
                                :class="colorModalEyedropperEnabled ? 'bg-primary text-white border-primary shadow-xs' : 'bg-white text-neutral-700 border-neutral-300 hover:bg-neutral-50'"
                                @click="colorModalEyedropperEnabled = !colorModalEyedropperEnabled; if (!colorModalEyedropperEnabled && window.ImageColorPicker?.loupe) window.ImageColorPicker.loupe.hide();"
                                title="{{ __('When enabled, hover over any image to see color code, and click to copy color code.') }}"
                            >
                                <i class="ph-bold ph-eyedropper text-sm"></i>
                                <span>{{ __('Color Picker:') }}</span>
                                <span class="uppercase text-[10px] font-extrabold px-1.5 py-0.5 rounded" :class="colorModalEyedropperEnabled ? 'bg-white/25 text-white' : 'bg-neutral-100 text-neutral-600'" x-text="colorModalEyedropperEnabled ? '{{ __('Enabled') }}' : '{{ __('Disabled') }}'"></span>
                            </button>

                            <button type="button" class="text-neutral-400 hover:text-neutral-600 transition" @click="editingColorIndex = null; colorModalEyedropperEnabled = false; if (window.ImageColorPicker?.loupe) window.ImageColorPicker.loupe.hide();">
                                <i class="ph ph-x text-xl"></i>
                            </button>
                        </div>
                    </div>

                    {{-- Modal Body --}}
                    <div class="min-h-0 flex-1 overflow-y-auto px-4 py-6 sm:px-6">
                        <p class="text-xs text-neutral-500 mb-4">{{ __('Upload and select images specifically for this color variant. Click an image to set it as the primary swatch for this color.') }}</p>
                        
                        <div class="grid grid-cols-1 items-start gap-6 sm:grid-cols-2 lg:grid-cols-3">
                            {{-- Add New Image Button --}}
                            <button type="button" class="min-h-48 w-full rounded-sm border-2 border-dashed border-neutral-300 hover:border-primary bg-neutral-50 flex flex-col items-center justify-center text-neutral-500 hover:text-primary transition shadow-2xs cursor-pointer" @click="openMediaPickerForColor(editingColorIndex)">
                                <i class="ph ph-plus text-2xl mb-1"></i>
                                <span class="text-[10px] font-semibold uppercase tracking-wider">{{ __('Add') }}</span>
                            </button>

                            {{-- Gallery Grid --}}
                            <template x-for="(cMedia, cmIdx) in getColorMediaList(editingColorIndex)" :key="cMedia.id">
                                <div class="relative group min-w-0">
                                    <img 
                                        :src="cMedia.url" 
                                        crossorigin="anonymous"
                                        class="block h-auto w-full rounded-md border-2 shadow-2xs cursor-pointer transition select-none"
                                        :class="[
                                            colors[editingColorIndex].swatch_media_id == cMedia.id ? 'border-primary ring-2 ring-primary ring-offset-2' : 'border-neutral-200 hover:border-neutral-400',
                                            colorModalEyedropperEnabled ? 'cursor-crosshair inspecting-color-target' : ''
                                        ]" 
                                        @click="
                                            if (colorModalEyedropperEnabled) {
                                                // Color picker handles click
                                            } else {
                                                setColorPrimary(editingColorIndex, cMedia.id);
                                            }
                                        " 
                                        :title="colorModalEyedropperEnabled ? '{{ __('Click to copy color code') }}' : (colors[editingColorIndex].swatch_media_id == cMedia.id ? '{{ __('Primary Swatch') }}' : '{{ __('Click to Set as Swatch') }}')"
                                        x-init="
                                            $nextTick(() => {
                                                if (window.ImageColorPicker?.attachColorPickerToImage) {
                                                    window.ImageColorPicker.attachColorPickerToImage($el, {
                                                        enabled: () => colorModalEyedropperEnabled,
                                                        autoCopy: () => false,
                                                        onPick: (hex, name) => {
                                                            colors[editingColorIndex].hex_code = hex;
                                                            colorModalEyedropperEnabled = false;
                                                            editingColorIndex = null;
                                                            if (window.ImageColorPicker?.loupe) window.ImageColorPicker.loupe.hide();
                                                            if (typeof window.closeAllModals === 'function') window.closeAllModals();
                                                        }
                                                    });
                                                }
                                            });
                                        "
                                    >
                                    
                                    {{-- Primary Badge --}}
                                    <template x-if="colors[editingColorIndex].swatch_media_id == cMedia.id">
                                        <div class="absolute -bottom-2 -left-2 bg-primary text-white text-[10px] font-bold px-2 py-0.5 rounded-full shadow-sm z-10 border border-white pointer-events-none">
                                            {{ __('PRIMARY') }}
                                        </div>
                                    </template>

                                    {{-- Remove Action --}}
                                    <button type="button" class="absolute -top-2 -right-2 bg-white text-red-600 hover:bg-red-600 hover:text-white rounded-sm p-1 opacity-0 group-hover:opacity-100 transition shadow-md z-10 border border-neutral-200" @click.stop="removeMediaFromColor(cMedia.id, editingColorIndex)" title="{{ __('Remove Image') }}">
                                        <i class="ph ph-trash text-xs"></i>
                                    </button>
                                </div>
                            </template>
                        </div>
                    </div>

                    {{-- Modal Footer --}}
                    <div class="flex shrink-0 justify-end border-t border-neutral-100 px-4 py-4 sm:px-6">
                        <button type="button" class="btn btn-primary" @click="editingColorIndex = null">{{ __('Done') }}</button>
                    </div>
                </div>
            </div>
        </template>
    </div>
</x-layouts.user>
