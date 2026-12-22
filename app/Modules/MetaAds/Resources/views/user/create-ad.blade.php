<x-layouts.user :title="__('Create ad')">
    @php
        $errors = $errors ?? new \Illuminate\Support\ViewErrorBag;
        $dup = $duplicate ?? null;
        $dupSource = (array) ($dup?->source ?? []);
        $dupTargeting = (array) ($dup?->targeting ?? []);

        $firstAccount = $context['ad_accounts'][0]['id'] ?? '';
        $firstPage = $context['pages'][0]['id'] ?? '';
        $firstInstagram = $context['instagram_accounts'][0]['id'] ?? '';
        $firstProduct = $context['products'][0]['id'] ?? '';

        $initialKind = old('kind', $dup?->kind ?? 'product');
        $initialName = old('name', $dup ? trim($dup->name.' ('.__('copy').')') : '');
        $initialAccount = old('ad_account_id', $dup?->ad_account_id ?? $firstAccount);
        $initialPage = old('page_id', $dup?->page_id ?? $firstPage);
        $initialInstagram = old('instagram_account_id', $dup?->instagram_account_id ?? $firstInstagram);
        $initialProduct = (string) old('product_id', $selectedProductId ?? ($dupSource['product_id'] ?? $firstProduct));
        $initialDestination = old('destination', $dup?->destination ?? 'website');
        $initialPostId = old('post_id', $dupSource['post_id'] ?? '');
        $initialContentId = old('content_id', $dupSource['content_id'] ?? '');
        $initialAdCode = old('ad_code', $dupSource['ad_code'] ?? '');
        $initialPlatform = old('platform', $dupSource['platform'] ?? 'INSTAGRAM');
        $initialMessage = old('message', $dupSource['message'] ?? '');
        $initialBudget = old('daily_budget', $dup ? \App\Modules\Commerce\Services\OrderMoney::decimal((int) $dup->daily_budget_minor) : '5');
        $initialStartsAt = old('starts_at', '');
        $initialEndsAt = old('ends_at', '');
        $initialCountries = old('countries', ! empty($dupTargeting['countries']) ? implode(', ', (array) $dupTargeting['countries']) : 'BD');
        $initialAgeMin = (int) old('age_min', $dupTargeting['age_min'] ?? 18);
        $initialAgeMax = (int) old('age_max', $dupTargeting['age_max'] ?? 65);
        $initialGender = old('gender', $dupTargeting['gender'] ?? 'all');
    @endphp

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2.5">
                <h2 class="heading-2">{{ __('Create ad') }}</h2>
                <span class="badge badge-soft inline-flex items-center gap-1 text-xs">
                    <i class="ph ph-shield-check text-sm"></i> {{ __('Created paused · $0 spent until you press Start') }}
                </span>
            </div>
            <p class="m-text mt-1">{{ __('Configure your campaign step by step and verify every input in the live ad preview before creating it in Meta.') }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('user.meta-ads.index') }}" class="btn-sm btn-outline"><i class="ph ph-chart-line-up text-base"></i> {{ __('Ad results') }}</a>
            <a href="{{ route('user.meta-ads.ads.index') }}" class="btn-sm btn-outline"><i class="ph ph-arrow-left text-base"></i> {{ __('My ads') }}</a>
        </div>
    </div>

    @if ($dup)
        <x-ui.alert type="info" class="mt-4">
            {{ __('Pre-filled from ":name". Adjust any inputs below and submit to create a new paused ad.', ['name' => $dup->name]) }}
        </x-ui.alert>
    @endif

    @include('meta-ads::user.partials.ads-access', ['context' => $context])

    @if ($context['can_manage'] && $context['ad_accounts'] !== [])
        <form
            method="POST"
            action="{{ route('user.meta-ads.ads.store') }}"
            class="mt-6"
            data-meta-ad-form
            x-data="metaAdBuilder(@js([
                'kind' => $initialKind,
                'name' => $initialName,
                'adAccountId' => $initialAccount,
                'pageId' => $initialPage,
                'instagramId' => $initialInstagram,
                'productId' => $initialProduct,
                'destination' => $initialDestination,
                'postId' => $initialPostId,
                'contentId' => $initialContentId,
                'adCode' => $initialAdCode,
                'platform' => $initialPlatform,
                'message' => $initialMessage,
                'dailyBudget' => $initialBudget,
                'startsAt' => $initialStartsAt,
                'endsAt' => $initialEndsAt,
                'countries' => $initialCountries,
                'ageMin' => $initialAgeMin,
                'ageMax' => $initialAgeMax,
                'gender' => $initialGender,
                'adAccounts' => $context['ad_accounts'],
                'pages' => $context['pages'],
                'instagramAccounts' => $context['instagram_accounts'],
                'products' => $context['products'],
                'postsUrl' => route('user.meta-ads.ads.page-posts'),
                'contentUrl' => route('user.meta-ads.ads.partnership-content'),
                'permissionUrl' => route('user.meta-ads.ads.creator-permission'),
                'choosePageLabel' => __('Choose a Facebook Page first.'),
                'creatorLabel' => __('Choose your Instagram account and enter the creator\'s username.'),
                'failedLabel' => __('Meta did not answer. Try again.'),
                'labels' => [
                    'objectiveTraffic' => __('Website Traffic'),
                    'objectiveAwareness' => __('Brand Awareness'),
                    'objectiveEngagement' => __('Post Engagement'),
                    'objectiveChats' => __('Messaging Conversations'),
                    'ctaShopNow' => __('Shop Now'),
                    'ctaMessenger' => __('Send Message'),
                    'ctaWhatsapp' => __('Send WhatsApp Message'),
                    'ctaLearnMore' => __('Learn More'),
                    'runsContinuously' => __('Starts when you press Start · Runs continuously'),
                    'everyone' => __('Everyone'),
                    'women' => __('Women'),
                    'men' => __('Men'),
                    'sponsored' => __('Sponsored'),
                    'paidPartnership' => __('Paid partnership with'),
                    'pickPostPreview' => __('Load and choose a Facebook Page post to preview it here.'),
                    'pickCreatorPreview' => __('Select a creator post or enter a partnership ad code to preview.'),
                    'writeCopyPreview' => __('Your ad copy will appear here as you type.'),
                    'chatMessengerSub' => __('Chat directly on Messenger'),
                    'chatWhatsappSub' => __('Chat directly on WhatsApp'),
                    'storeLinkSub' => __('Shop online'),
                ],
            ]))"
        >
            @csrf

            @if (($errors ?? null)?->any())
                <x-ui.alert type="error" class="mb-5">
                    <p class="font-semibold">{{ __('Please review the highlighted inputs:') }}</p>
                    <ul class="mt-1 list-disc space-y-0.5 ps-5 text-xs">
                        @foreach ($errors->all() as $err)
                            <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                </x-ui.alert>
            @endif

            <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_390px]">
                {{-- Left Column: 4 Numbered Input Cards --}}
                <div class="space-y-5">
                    {{-- Step 1: Campaign Type & Accounts --}}
                    <section class="section-card space-y-5">
                        <div class="meta-ad-step">
                            <div class="meta-ad-step__head">
                                <span class="meta-ad-step__num">1</span>
                                <div>
                                    <h3 class="meta-ad-step__title">{{ __('Campaign Type & Connected Accounts') }}</h3>
                                    <p class="meta-ad-step__sub">{{ __('Choose your ad format and which Meta Business assets run and fund it.') }}</p>
                                </div>
                            </div>
                            <span class="badge badge-info text-xs" x-text="objectiveMeta.label"></span>
                        </div>

                        <div>
                            <p class="form-label">{{ __('What do you want to promote?') }} <span class="text-error">*</span></p>
                            <div class="mt-2 grid gap-3 md:grid-cols-3">
                                <label class="meta-ad-kind-card" :class="kind === 'product' ? 'is-selected' : ''">
                                    <input type="radio" name="kind" value="product" x-model="kind">
                                    <i class="ph-fill ph-check-circle meta-ad-kind-card__check" x-show="kind === 'product'" x-cloak></i>
                                    <span class="meta-ad-kind-card__icon"><i class="ph ph-shopping-bag-open"></i></span>
                                    <div>
                                        <span class="block text-sm font-semibold text-heading">{{ __('A product') }}</span>
                                        <span class="mt-0.5 block text-xs text-body">{{ __('Photo, price and a link to your store, or a button to chat.') }}</span>
                                    </div>
                                    <span class="mt-auto inline-flex w-fit rounded bg-section px-2 py-0.5 text-[11px] font-semibold text-body">{{ __('Store · Messenger · WhatsApp') }}</span>
                                </label>

                                <label class="meta-ad-kind-card" :class="kind === 'boost_post' ? 'is-selected' : ''">
                                    <input type="radio" name="kind" value="boost_post" x-model="kind">
                                    <i class="ph-fill ph-check-circle meta-ad-kind-card__check" x-show="kind === 'boost_post'" x-cloak></i>
                                    <span class="meta-ad-kind-card__icon"><i class="ph ph-rocket-launch"></i></span>
                                    <div>
                                        <span class="block text-sm font-semibold text-heading">{{ __('Boost a Page post') }}</span>
                                        <span class="mt-0.5 block text-xs text-body">{{ __('Show one of your existing Facebook Page posts to more people.') }}</span>
                                    </div>
                                    <span class="mt-auto inline-flex w-fit rounded bg-section px-2 py-0.5 text-[11px] font-semibold text-body">{{ __('Post Engagement') }}</span>
                                </label>

                                <label
                                    class="meta-ad-kind-card {{ ! $context['can_partner'] ? 'is-disabled' : '' }}"
                                    :class="kind === 'partnership' ? 'is-selected' : ''"
                                    @if (! $context['can_partner']) title="{{ __('Reconnect Meta and allow branded content ads to use this.') }}" @endif
                                >
                                    <input type="radio" name="kind" value="partnership" x-model="kind" @disabled(! $context['can_partner'])>
                                    <i class="ph-fill ph-check-circle meta-ad-kind-card__check" x-show="kind === 'partnership'" x-cloak></i>
                                    <span class="meta-ad-kind-card__icon"><i class="ph ph-handshake"></i></span>
                                    <div>
                                        <span class="block text-sm font-semibold text-heading">{{ __('Creator post (partnership ad)') }}</span>
                                        <span class="mt-0.5 block text-xs text-body">{{ __('Run a creator\'s post that tagged your brand as your ad.') }}</span>
                                    </div>
                                    <span class="mt-auto inline-flex w-fit rounded bg-section px-2 py-0.5 text-[11px] font-semibold text-body">
                                        {{ $context['can_partner'] ? __('Branded Content') : __('Reconnect to unlock') }}
                                    </span>
                                </label>
                            </div>
                            @error('kind')<p class="form-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="grid gap-4 md:grid-cols-2">
                            <div>
                                <div class="flex items-center justify-between">
                                    <label for="name" class="form-label mb-1.5">{{ __('Ad name') }} <span class="text-error">*</span></label>
                                    <span class="text-[11px] text-body" x-text="name.length + '/120'"></span>
                                </div>
                                <input
                                    id="name"
                                    name="name"
                                    type="text"
                                    maxlength="120"
                                    class="form-input @error('name') border-error @enderror"
                                    x-model="name"
                                    value="{{ $initialName }}"
                                    placeholder="{{ __('e.g. Eid panjabi sale') }}"
                                    required
                                >
                                <p class="form-hint">{{ __('Internal campaign, ad set & ad label shown in Meta Ads Manager.') }}</p>
                                @error('name')<p class="form-error">{{ $message }}</p>@enderror
                            </div>

                            <div>
                                <label for="ad_account_id" class="form-label mb-1.5">{{ __('Ad account (pays for the ad)') }} <span class="text-error">*</span></label>
                                <select id="ad_account_id" name="ad_account_id" class="form-input @error('ad_account_id') border-error @enderror" x-model="adAccountId" required>
                                    @foreach ($context['ad_accounts'] as $account)
                                        <option value="{{ $account['id'] }}" @selected($initialAccount === $account['id'])>
                                            {{ $account['name'] }} @if ($account['currency']) ({{ $account['currency'] }}) @endif
                                        </option>
                                    @endforeach
                                </select>
                                <p class="form-hint" x-show="selectedAccount" x-text="'ID: ' + (selectedAccount?.id || '') + (currency ? ' · ' + currency : '')"></p>
                                @error('ad_account_id')<p class="form-error">{{ $message }}</p>@enderror
                            </div>

                            <div>
                                <label for="page_id" class="form-label mb-1.5">
                                    <i class="ph ph-facebook-logo text-base text-primary align-middle"></i>
                                    {{ __('Facebook Page') }} <span class="text-error">*</span>
                                </label>
                                <select id="page_id" name="page_id" class="form-input @error('page_id') border-error @enderror" x-model="pageId" required>
                                    @foreach ($context['pages'] as $page)
                                        <option value="{{ $page['id'] }}" @selected($initialPage === $page['id'])>{{ $page['name'] }}</option>
                                    @endforeach
                                </select>
                                <p class="form-hint" x-show="selectedPage" x-text="'Page ID: ' + (selectedPage?.id || '')"></p>
                                @error('page_id')<p class="form-error">{{ $message }}</p>@enderror
                            </div>

                            <div>
                                <label for="instagram_account_id" class="form-label mb-1.5">
                                    <i class="ph ph-instagram-logo text-base text-primary align-middle"></i>
                                    {{ __('Instagram account') }} <span class="text-xs font-normal text-body">({{ __('optional') }})</span>
                                </label>
                                <select id="instagram_account_id" name="instagram_account_id" class="form-input @error('instagram_account_id') border-error @enderror" x-model="instagramId">
                                    <option value="">{{ __('Facebook only') }}</option>
                                    @foreach ($context['instagram_accounts'] as $instagram)
                                        <option value="{{ $instagram['id'] }}" @selected($initialInstagram === $instagram['id'])>{{ $instagram['username'] ? '@'.$instagram['username'] : $instagram['name'] }}</option>
                                    @endforeach
                                </select>
                                <p class="form-hint">{{ __('Include an Instagram account to also deliver ads under your IG handle.') }}</p>
                                @error('instagram_account_id')<p class="form-error">{{ $message }}</p>@enderror
                            </div>
                        </div>
                    </section>

                    {{-- Step 2: Creative & Content Source --}}
                    <section class="section-card space-y-5">
                        <div class="meta-ad-step">
                            <div class="meta-ad-step__head">
                                <span class="meta-ad-step__num">2</span>
                                <div>
                                    <h3 class="meta-ad-step__title">{{ __('Creative & Destination') }}</h3>
                                    <p class="meta-ad-step__sub" x-text="kind === 'product' ? '{{ __('Pick your store product, choose what happens when people tap, and craft your ad copy.') }}' : (kind === 'boost_post' ? '{{ __('Load recent posts from your connected Facebook Page and pick one to boost.') }}' : '{{ __('Select an approved creator post or paste a partnership ad code.') }}')"></p>
                                </div>
                            </div>
                            <span class="badge badge-light text-xs" x-text="ctaLabel"></span>
                        </div>

                        {{-- Product Ad Inputs --}}
                        <div class="space-y-4" x-show="kind === 'product'">
                            <div>
                                <label for="product_id" class="form-label mb-1.5">{{ __('Product to promote') }} <span class="text-error">*</span></label>
                                <select id="product_id" name="product_id" class="form-input @error('product_id') border-error @enderror" x-model="productId" :disabled="kind !== 'product'">
                                    @foreach ($context['products'] as $product)
                                        <option value="{{ $product['id'] }}" @selected((int) $initialProduct === $product['id'])>
                                            {{ $product['name'] }}@if (! empty($product['sku'])) ({{ $product['sku'] }})@endif
                                        </option>
                                    @endforeach
                                </select>
                                @error('product_id')<p class="form-error">{{ $message }}</p>@enderror

                                <template x-if="selectedProduct">
                                    <div class="meta-ad-product-card mt-3">
                                        <template x-if="selectedProduct.image_url">
                                            <img :src="selectedProduct.image_url" :alt="selectedProduct.name" class="meta-ad-product-card__thumb">
                                        </template>
                                        <template x-if="!selectedProduct.image_url">
                                            <span class="meta-ad-product-card__placeholder"><i class="ph ph-package"></i></span>
                                        </template>
                                        <div class="min-w-0 flex-1">
                                            <p class="truncate text-sm font-semibold text-heading" x-text="selectedProduct.name"></p>
                                            <p class="mt-0.5 text-xs text-body" x-show="selectedProduct.price" x-text="selectedProduct.price"></p>
                                            <p class="mt-0.5 text-[11px] text-body/80" x-show="selectedProduct.sku" x-text="'SKU: ' + selectedProduct.sku"></p>
                                        </div>
                                        <span class="badge badge-success shrink-0 text-[11px]">{{ __('Selected') }}</span>
                                    </div>
                                </template>
                            </div>

                            <div>
                                <label class="form-label mb-1.5">{{ __('When people tap the ad') }} <span class="text-error">*</span></label>
                                <div class="grid gap-3 sm:grid-cols-3">
                                    <label class="meta-ad-dest-card" :class="destination === 'website' ? 'is-selected' : ''">
                                        <input type="radio" name="destination" value="website" x-model="destination">
                                        <i class="ph ph-storefront text-xl text-primary mt-0.5 shrink-0"></i>
                                        <span class="min-w-0">
                                            <span class="block text-sm font-semibold text-heading">{{ __('Store product page') }}</span>
                                            <span class="block text-xs text-body">{{ __('Shop Now link to storefront') }}</span>
                                        </span>
                                    </label>
                                    <label class="meta-ad-dest-card" :class="destination === 'messenger' ? 'is-selected' : ''">
                                        <input type="radio" name="destination" value="messenger" x-model="destination">
                                        <i class="ph ph-messenger-logo text-xl text-primary mt-0.5 shrink-0"></i>
                                        <span class="min-w-0">
                                            <span class="block text-sm font-semibold text-heading">{{ __('Messenger chat') }}</span>
                                            <span class="block text-xs text-body">{{ __('Open a Facebook Page DM') }}</span>
                                        </span>
                                    </label>
                                    <label class="meta-ad-dest-card" :class="destination === 'whatsapp' ? 'is-selected' : ''">
                                        <input type="radio" name="destination" value="whatsapp" x-model="destination">
                                        <i class="ph ph-whatsapp-logo text-xl text-primary mt-0.5 shrink-0"></i>
                                        <span class="min-w-0">
                                            <span class="block text-sm font-semibold text-heading">{{ __('WhatsApp chat') }}</span>
                                            <span class="block text-xs text-body">{{ __('Click-to-WhatsApp chat') }}</span>
                                        </span>
                                    </label>
                                </div>
                                @error('destination')<p class="form-error">{{ $message }}</p>@enderror
                            </div>
                        </div>

                        {{-- Boost Page Post Inputs --}}
                        <div class="space-y-4" x-show="kind === 'boost_post'" x-cloak>
                            <div class="meta-ad-field-box flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <p class="text-sm font-semibold text-heading">{{ __('Select a published Facebook Page post') }}</p>
                                    <p class="text-xs text-body" x-text="postId ? ('{{ __('Selected post ID:') }} ' + postId) : '{{ __('Click Load Page posts to pull recent posts from Meta.') }}'"></p>
                                </div>
                                <button type="button" class="btn-sm btn-primary" @click="loadPosts()" :disabled="loading">
                                    <i class="ph text-base" :class="loading ? 'ph-spinner animate-spin' : 'ph-arrows-clockwise'"></i>
                                    <span x-text="loading ? '{{ __('Loading…') }}' : '{{ __('Load Page posts') }}'"></span>
                                </button>
                            </div>

                            <div>
                                <label for="post_id_input" class="form-label mb-1.5">{{ __('Facebook Post ID') }} <span class="text-error">*</span></label>
                                <input
                                    id="post_id_input"
                                    type="text"
                                    name="post_id"
                                    class="form-input @error('post_id') border-error @enderror"
                                    :value="kind === 'boost_post' ? postId : ''"
                                    @input="postId = $event.target.value"
                                    :disabled="kind !== 'boost_post'"
                                    placeholder="{{ __('Pick a post below or paste a Graph post ID (e.g. 522339657636734_123456)') }}"
                                >
                                @error('post_id')<p class="form-error">{{ $message }}</p>@enderror
                            </div>

                            <p class="text-xs text-body" x-show="postsLoaded && posts.length === 0" x-cloak>{{ __('No published posts were returned for this Facebook Page.') }}</p>

                            <div class="grid gap-3 md:grid-cols-2 lg:grid-cols-3" x-show="posts.length > 0" x-cloak>
                                <template x-for="post in posts" :key="post.id">
                                    <button
                                        type="button"
                                        class="relative rounded-md border p-3 text-left text-sm transition-all"
                                        :class="postId === post.id ? 'border-primary bg-primary/5 ring-2 ring-primary/20' : 'border-neutral-200 hover:border-primary/40'"
                                        @click="postId = post.id"
                                    >
                                        <i class="ph-fill ph-check-circle absolute right-2.5 top-2.5 text-lg text-primary" x-show="postId === post.id"></i>
                                        <img x-show="post.picture" :src="post.picture" alt="" class="mb-2 h-28 w-full rounded object-cover">
                                        <span class="line-clamp-3 block text-xs text-heading" x-text="post.message || '{{ __('(no text)') }}'"></span>
                                        <span class="mt-1.5 block truncate font-mono text-[10px] text-body" x-text="post.id"></span>
                                    </button>
                                </template>
                            </div>
                        </div>

                        {{-- Creator Partnership Inputs --}}
                        <div class="space-y-4" x-show="kind === 'partnership'" x-cloak>
                            <div class="meta-ad-field-box space-y-3">
                                <div class="flex flex-wrap items-end gap-2">
                                    <div class="min-w-48 flex-1">
                                        <label for="partnership_search" class="form-label mb-1.5">{{ __('Search creator posts tagging your brand') }}</label>
                                        <input id="partnership_search" type="text" class="form-input" x-model="search" placeholder="{{ __('Caption keyword or creator name') }}">
                                    </div>
                                    <button type="button" class="btn-sm btn-primary" @click="loadContent()" :disabled="loading">
                                        <i class="ph text-base" :class="loading ? 'ph-spinner animate-spin' : 'ph-magnifying-glass'"></i>
                                        <span x-text="loading ? '{{ __('Searching…') }}' : '{{ __('Find creator posts') }}'"></span>
                                    </button>
                                </div>

                                <p class="text-xs text-body" x-show="contentLoaded && content.length === 0" x-cloak>{{ __('No eligible creator posts found for this query. Request permission below or enter a partnership ad code manually.') }}</p>

                                <div class="grid gap-3 md:grid-cols-2" x-show="content.length > 0" x-cloak>
                                    <template x-for="item in content" :key="item.content_id">
                                        <button
                                            type="button"
                                            class="relative rounded-md border p-3 text-left text-sm transition-all"
                                            :class="contentId === item.content_id ? 'border-primary bg-primary/5 ring-2 ring-primary/20' : 'border-neutral-200 hover:border-primary/40'"
                                            @click="pickContent(item)"
                                        >
                                            <div class="flex items-center justify-between gap-2">
                                                <span class="font-semibold text-heading" x-text="item.creator || '{{ __('Creator') }}'"></span>
                                                <span class="badge badge-light text-[10px]" x-text="item.platform"></span>
                                            </div>
                                            <span class="mt-1 line-clamp-2 block text-xs text-body" x-text="item.caption || '{{ __('(no caption)') }}'"></span>
                                            <div class="mt-2 flex flex-wrap gap-1.5 text-[10px]">
                                                <span class="badge badge-soft" x-show="item.eligibility" x-text="item.eligibility"></span>
                                                <span class="badge badge-info" x-show="item.permission" x-text="item.permission"></span>
                                            </div>
                                            <span class="mt-1 block text-xs text-warning" x-show="item.errors && item.errors.length" x-text="item.errors.join(', ')"></span>
                                        </button>
                                    </template>
                                </div>
                            </div>

                            {{-- Explicit Partnership Fields Showcase --}}
                            <div class="grid gap-4 md:grid-cols-3">
                                <div>
                                    <label for="partnership_platform" class="form-label mb-1.5">{{ __('Creator platform') }}</label>
                                    <select id="partnership_platform" name="platform" class="form-input" x-model="platform" :disabled="kind !== 'partnership'">
                                        <option value="INSTAGRAM">Instagram</option>
                                        <option value="FACEBOOK">Facebook</option>
                                    </select>
                                    @error('platform')<p class="form-error">{{ $message }}</p>@enderror
                                </div>
                                <div>
                                    <label for="partnership_content_id" class="form-label mb-1.5">{{ __('Creator Content ID') }} <span class="text-error">*</span></label>
                                    <input
                                        id="partnership_content_id"
                                        type="text"
                                        name="content_id"
                                        class="form-input @error('content_id') border-error @enderror"
                                        x-model="contentId"
                                        :disabled="kind !== 'partnership'"
                                        placeholder="{{ __('Auto-filled when picked above') }}"
                                    >
                                    @error('content_id')<p class="form-error">{{ $message }}</p>@enderror
                                </div>
                                <div>
                                    <label for="partnership_ad_code" class="form-label mb-1.5">
                                        {{ __('Partnership Ad Code') }}
                                        <span class="text-error" x-show="platform === 'FACEBOOK'">*</span>
                                    </label>
                                    <input
                                        id="partnership_ad_code"
                                        type="text"
                                        name="ad_code"
                                        class="form-input @error('ad_code') border-error @enderror"
                                        x-model="adCode"
                                        :disabled="kind !== 'partnership'"
                                        placeholder="{{ __('Required for Facebook posts') }}"
                                    >
                                    @error('ad_code')<p class="form-error">{{ $message }}</p>@enderror
                                </div>
                            </div>

                            <div class="rounded-md border border-dashed border-neutral-300 bg-bg-soft p-3.5">
                                <p class="text-sm font-semibold text-heading"><i class="ph ph-user-plus text-primary"></i> {{ __('No posts yet? Ask a creator for partnership permission') }}</p>
                                <p class="mt-0.5 text-xs text-body">{{ __('Sends an official Meta branded content ad request to the creator\'s Instagram app.') }}</p>
                                <div class="mt-2.5 flex flex-wrap items-end gap-2">
                                    <input type="text" class="form-input min-w-48 flex-1" x-model="creatorUsername" placeholder="{{ __('@creator_username') }}" aria-label="{{ __('Creator Instagram username') }}">
                                    <button type="button" class="btn-sm btn-outline" @click="askCreator()"><i class="ph ph-paper-plane-tilt text-base"></i> {{ __('Send request') }}</button>
                                </div>
                            </div>
                        </div>

                        <p class="rounded-md bg-error/10 px-3 py-2 text-sm text-error" x-show="error" x-text="error" x-cloak></p>
                        <p class="rounded-md bg-success/10 px-3 py-2 text-sm text-success" x-show="notice" x-text="notice" x-cloak></p>

                        {{-- Ad Primary Text --}}
                        <div x-show="kind !== 'boost_post'">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <label for="message" class="form-label mb-1.5">{{ __('Ad primary text') }}</label>
                                <span class="text-[11px]" :class="message.length > 125 ? 'text-warning' : 'text-body'" x-text="message.length + '/2000 · ' + (message.length <= 125 ? '{{ __('Ideal feed length') }}' : '{{ __('Shows "See more" in feed') }}')"></span>
                            </div>
                            <textarea
                                id="message"
                                name="message"
                                rows="4"
                                maxlength="2000"
                                class="form-input @error('message') border-error @enderror"
                                x-model="message"
                                placeholder="{{ __('e.g. New Eid collection — free delivery in Dhaka this week! Tap to order now.') }}"
                            >{{ $initialMessage }}</textarea>
                            <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                <span class="text-[11px] font-medium text-body">{{ __('Quick starters:') }}</span>
                                <button type="button" class="meta-ad-chip" @click="applyCopyPreset('✨ Just dropped: {product}. Limited stock available — tap below to order today!')">{{ __('New arrival') }}</button>
                                <button type="button" class="meta-ad-chip" @click="applyCopyPreset('🔥 Special offer on {product} this week only. Fast shipping — tap below before it sells out!')">{{ __('Limited offer') }}</button>
                                <button type="button" class="meta-ad-chip" @click="applyCopyPreset('👋 Interested in {product}? Send us a message now for wholesale & retail pricing!')">{{ __('Message to order') }}</button>
                            </div>
                            @error('message')<p class="form-error">{{ $message }}</p>@enderror
                        </div>
                    </section>

                    {{-- Step 3: Budget & Schedule --}}
                    <section class="section-card space-y-5">
                        <div class="meta-ad-step">
                            <div class="meta-ad-step__head">
                                <span class="meta-ad-step__num">3</span>
                                <div>
                                    <h3 class="meta-ad-step__title">{{ __('Budget & Schedule') }}</h3>
                                    <p class="meta-ad-step__sub">{{ __('Control daily spending caps and optional start/end dates.') }}</p>
                                </div>
                            </div>
                            <span class="badge badge-soft text-xs" x-text="'≈ ' + weeklyBudgetLabel + ' / ' + '{{ __('week') }}'"></span>
                        </div>

                        <div class="grid gap-4 md:grid-cols-3">
                            <div>
                                <label for="daily_budget" class="form-label mb-1.5">{{ __('Daily budget') }} <span class="text-error">*</span></label>
                                <div class="meta-ad-input-addon @error('daily_budget') border-error @enderror">
                                    <span class="meta-ad-input-addon__prefix" x-text="currency"></span>
                                    <input
                                        id="daily_budget"
                                        name="daily_budget"
                                        type="number"
                                        min="1"
                                        max="100000"
                                        step="0.01"
                                        x-model="dailyBudget"
                                        value="{{ $initialBudget }}"
                                        required
                                    >
                                </div>
                                <div class="mt-2 flex flex-wrap gap-1.5">
                                    <template x-for="preset in budgetPresets" :key="preset">
                                        <button type="button" class="meta-ad-chip" :class="Number(dailyBudget) === preset ? 'is-active' : ''" @click="setBudget(preset)" x-text="currency + ' ' + preset"></button>
                                    </template>
                                </div>
                                @error('daily_budget')<p class="form-error">{{ $message }}</p>@enderror
                            </div>

                            <div>
                                <label for="starts_at" class="form-label mb-1.5">{{ __('Start date') }} <span class="text-xs font-normal text-body">({{ __('optional') }})</span></label>
                                <input id="starts_at" name="starts_at" type="date" class="form-input @error('starts_at') border-error @enderror" x-model="startsAt" value="{{ $initialStartsAt }}">
                                <p class="form-hint">{{ __('Leave blank to start whenever you press Start.') }}</p>
                                @error('starts_at')<p class="form-error">{{ $message }}</p>@enderror
                            </div>

                            <div>
                                <label for="ends_at" class="form-label mb-1.5">{{ __('End date') }} <span class="text-xs font-normal text-body">({{ __('optional') }})</span></label>
                                <input id="ends_at" name="ends_at" type="date" class="form-input @error('ends_at') border-error @enderror" x-model="endsAt" value="{{ $initialEndsAt }}">
                                <p class="form-hint" x-text="scheduleInfo.total ? ('{{ __('Est. total:') }} ' + scheduleInfo.total) : '{{ __('Runs continuously until paused.') }}'"></p>
                                @error('ends_at')<p class="form-error">{{ $message }}</p>@enderror
                            </div>
                        </div>
                    </section>

                    {{-- Step 4: Audience & Targeting --}}
                    <section class="section-card space-y-5">
                        <div class="meta-ad-step">
                            <div class="meta-ad-step__head">
                                <span class="meta-ad-step__num">4</span>
                                <div>
                                    <h3 class="meta-ad-step__title">{{ __('Audience & Targeting') }}</h3>
                                    <p class="meta-ad-step__sub">{{ __('Define who sees your ad by location, age bracket, and gender.') }}</p>
                                </div>
                            </div>
                            <span class="badge badge-light text-xs" x-text="(countryList.length ? countryList.join(', ') : '—') + ' · ' + ageMin + '–' + ageMax + ' · ' + genderLabel"></span>
                        </div>

                        <div class="space-y-4">
                            {{-- Countries Tag Builder --}}
                            <div class="meta-ad-field-box space-y-3">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <label for="countries" class="form-label mb-0">{{ __('Target countries') }} <span class="text-error">*</span></label>
                                    <span class="text-xs text-body" x-text="countryList.length + ' ' + '{{ __('selected') }}'"></span>
                                </div>

                                <div class="flex flex-wrap gap-1.5" x-show="countryList.length > 0">
                                    <template x-for="code in countryList" :key="code">
                                        <span class="meta-ad-country-pill">
                                            <span x-text="code"></span>
                                            <button type="button" @click="removeCountry(code)" :aria-label="'Remove ' + code">
                                                <i class="ph ph-x text-xs"></i>
                                            </button>
                                        </span>
                                    </template>
                                </div>

                                <div class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto]">
                                    <input
                                        id="countries"
                                        name="countries"
                                        type="text"
                                        class="form-input @error('countries') border-error @enderror @error('countries.*') border-error @enderror"
                                        x-model="countriesText"
                                        value="{{ $initialCountries }}"
                                        placeholder="BD, US, GB"
                                        required
                                    >
                                    <div class="flex gap-2">
                                        <input
                                            type="text"
                                            maxlength="12"
                                            class="form-input w-28 uppercase"
                                            x-model="customCountry"
                                            @keydown.enter.prevent="addCustomCountry()"
                                            placeholder="{{ __('Add ISO') }}"
                                            aria-label="{{ __('Add country ISO code') }}"
                                        >
                                        <button type="button" class="btn-sm btn-outline" @click="addCustomCountry()">{{ __('Add') }}</button>
                                    </div>
                                </div>

                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="text-[11px] font-medium text-body">{{ __('Quick toggle:') }}</span>
                                    <template x-for="item in popularCountries" :key="item.code">
                                        <button
                                            type="button"
                                            class="meta-ad-chip"
                                            :class="countryList.includes(item.code) ? 'is-active' : ''"
                                            @click="toggleCountry(item.code)"
                                            x-text="item.code + ' · ' + item.name"
                                        ></button>
                                    </template>
                                </div>
                                @error('countries')<p class="form-error">{{ $message }}</p>@enderror
                                @error('countries.*')<p class="form-error">{{ $message }}</p>@enderror
                            </div>

                            <div class="grid gap-4 md:grid-cols-2">
                                {{-- Age Range --}}
                                <div class="space-y-2">
                                    <label class="form-label mb-1">{{ __('Age range') }}</label>
                                    <div class="grid grid-cols-2 gap-3">
                                        <div>
                                            <label for="age_min" class="mb-1 block text-xs text-body">{{ __('From (min 18)') }}</label>
                                            <input id="age_min" name="age_min" type="number" min="18" max="65" class="form-input @error('age_min') border-error @enderror" x-model.number="ageMin" value="{{ $initialAgeMin }}">
                                        </div>
                                        <div>
                                            <label for="age_max" class="mb-1 block text-xs text-body">{{ __('To (max 65)') }}</label>
                                            <input id="age_max" name="age_max" type="number" min="18" max="65" class="form-input @error('age_max') border-error @enderror" x-model.number="ageMax" value="{{ $initialAgeMax }}">
                                        </div>
                                    </div>
                                    <div class="flex flex-wrap gap-1.5 pt-1">
                                        <button type="button" class="meta-ad-chip" :class="ageMin === 18 && ageMax === 65 ? 'is-active' : ''" @click="setAgeRange(18, 65)">18–65</button>
                                        <button type="button" class="meta-ad-chip" :class="ageMin === 18 && ageMax === 34 ? 'is-active' : ''" @click="setAgeRange(18, 34)">18–34</button>
                                        <button type="button" class="meta-ad-chip" :class="ageMin === 25 && ageMax === 44 ? 'is-active' : ''" @click="setAgeRange(25, 44)">25–44</button>
                                        <button type="button" class="meta-ad-chip" :class="ageMin === 35 && ageMax === 65 ? 'is-active' : ''" @click="setAgeRange(35, 65)">35–65</button>
                                    </div>
                                    @error('age_min')<p class="form-error">{{ $message }}</p>@enderror
                                    @error('age_max')<p class="form-error">{{ $message }}</p>@enderror
                                </div>

                                {{-- Gender --}}
                                <div class="space-y-2">
                                    <label class="form-label mb-1">{{ __('Gender') }}</label>
                                    <div class="grid grid-cols-3 gap-2 pt-4">
                                        <label class="radio-card flex items-center justify-center gap-1.5 py-3 text-center" :class="gender === 'all' ? 'border-primary bg-primary/10 text-primary' : ''">
                                            <input type="radio" name="gender" value="all" x-model="gender">
                                            <span>{{ __('Everyone') }}</span>
                                        </label>
                                        <label class="radio-card flex items-center justify-center gap-1.5 py-3 text-center" :class="gender === 'women' ? 'border-primary bg-primary/10 text-primary' : ''">
                                            <input type="radio" name="gender" value="women" x-model="gender">
                                            <span>{{ __('Women') }}</span>
                                        </label>
                                        <label class="radio-card flex items-center justify-center gap-1.5 py-3 text-center" :class="gender === 'men' ? 'border-primary bg-primary/10 text-primary' : ''">
                                            <input type="radio" name="gender" value="men" x-model="gender">
                                            <span>{{ __('Men') }}</span>
                                        </label>
                                    </div>
                                    @error('gender')<p class="form-error">{{ $message }}</p>@enderror
                                </div>
                            </div>
                        </div>
                    </section>

                    {{-- Mobile Submit Bar --}}
                    <div class="flex justify-end xl:hidden">
                        <button type="submit" class="btn btn-primary w-full sm:w-auto"><i class="ph ph-megaphone text-base"></i> {{ __('Create paused ad') }}</button>
                    </div>
                </div>

                {{-- Right Column: Sticky Live Ad Preview & Input Summary --}}
                <aside class="space-y-4 xl:sticky xl:top-24 xl:self-start">
                    {{-- Live Feed Preview --}}
                    <div class="meta-ad-preview">
                        <div class="meta-ad-preview__topbar">
                            <span class="text-xs font-semibold uppercase tracking-wide text-body">{{ __('Live ad preview') }}</span>
                            <div class="inline-flex rounded-md bg-neutral-0 p-0.5 text-xs border border-border-soft">
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded px-2 py-1 font-medium transition-colors"
                                    :class="previewNetwork === 'facebook' ? 'bg-primary text-white' : 'text-body'"
                                    @click="previewNetwork = 'facebook'"
                                >
                                    <i class="ph ph-facebook-logo"></i> {{ __('Facebook') }}
                                </button>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded px-2 py-1 font-medium transition-colors"
                                    :class="previewNetwork === 'instagram' ? 'bg-primary text-white' : 'text-body'"
                                    @click="previewNetwork = 'instagram'"
                                    x-show="selectedInstagram"
                                    x-cloak
                                >
                                    <i class="ph ph-instagram-logo"></i> {{ __('Instagram') }}
                                </button>
                            </div>
                        </div>

                        <div class="meta-ad-preview__head">
                            <span class="meta-ad-preview__avatar" x-text="(previewBrandName || 'A').replace('@', '').charAt(0)"></span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-semibold text-heading" x-text="previewBrandName"></p>
                                <p class="truncate text-[11px] text-body" x-text="previewSubtitle"></p>
                            </div>
                            <i class="ph ph-dots-three text-lg text-body"></i>
                        </div>

                        <div class="meta-ad-preview__body" x-text="previewText"></div>

                        <div class="meta-ad-preview__media">
                            <template x-if="previewImage">
                                <img :src="previewImage" :alt="previewHeadline">
                            </template>
                            <template x-if="!previewImage">
                                <div class="meta-ad-preview__media-empty">
                                    <i class="ph ph-image text-3xl opacity-60"></i>
                                    <span x-text="kind === 'product' ? '{{ __('Selected product photo appears here') }}' : (kind === 'boost_post' ? '{{ __('Page post photo appears here') }}' : '{{ __('Creator post media preview') }}')"></span>
                                </div>
                            </template>
                        </div>

                        <div class="meta-ad-preview__cta">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-semibold text-heading" x-text="previewHeadline"></p>
                                <p class="truncate text-xs text-body" x-text="previewSubline"></p>
                            </div>
                            <span class="btn-sm btn-primary pointer-events-none shrink-0" x-text="ctaLabel"></span>
                        </div>

                        <div class="meta-ad-preview__actions">
                            <span><i class="ph ph-thumbs-up"></i> {{ __('Like') }}</span>
                            <span><i class="ph ph-chat-circle"></i> {{ __('Comment') }}</span>
                            <span><i class="ph ph-share-fat"></i> {{ __('Share') }}</span>
                        </div>
                    </div>

                    {{-- Input Summary Card --}}
                    <div class="section-card space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="text-sm font-semibold text-heading">{{ __('Campaign summary') }}</h3>
                            <span class="badge badge-warning text-[11px]">{{ __('PAUSED on create') }}</span>
                        </div>
                        <dl>
                            <div class="meta-ad-summary-row">
                                <dt>{{ __('Ad name') }}</dt>
                                <dd x-text="name || '{{ __('Not set yet') }}'"></dd>
                            </div>
                            <div class="meta-ad-summary-row">
                                <dt>{{ __('Objective') }}</dt>
                                <dd x-text="objectiveMeta.label"></dd>
                            </div>
                            <div class="meta-ad-summary-row">
                                <dt>{{ __('Ad account') }}</dt>
                                <dd x-text="selectedAccount ? (selectedAccount.name + ' (' + currency + ')') : '—'"></dd>
                            </div>
                            <div class="meta-ad-summary-row">
                                <dt>{{ __('Daily budget') }}</dt>
                                <dd x-text="currency + ' ' + numericBudget.toFixed(2)"></dd>
                            </div>
                            <div class="meta-ad-summary-row">
                                <dt>{{ __('Est. weekly') }}</dt>
                                <dd x-text="weeklyBudgetLabel"></dd>
                            </div>
                            <div class="meta-ad-summary-row">
                                <dt>{{ __('Schedule') }}</dt>
                                <dd x-text="scheduleInfo.summary"></dd>
                            </div>
                            <div class="meta-ad-summary-row">
                                <dt>{{ __('Audience') }}</dt>
                                <dd x-text="(countryList.length ? countryList.join(', ') : '—') + ' · ' + ageMin + '–' + ageMax + ' · ' + genderLabel"></dd>
                            </div>
                            <div class="meta-ad-summary-row">
                                <dt>{{ __('Placements') }}</dt>
                                <dd x-text="selectedInstagram ? '{{ __('Facebook + Instagram') }}' : '{{ __('Facebook only') }}'"></dd>
                            </div>
                        </dl>

                        <button type="submit" class="btn btn-primary mt-2 w-full justify-center">
                            <i class="ph ph-megaphone text-base"></i> {{ __('Create paused ad') }}
                        </button>
                        <p class="text-center text-[11px] text-body">{{ __('Creates Campaign, Ad Set, Creative & Ad in PAUSED state.') }}</p>
                    </div>
                </aside>
            </div>
        </form>
    @endif
</x-layouts.user>
