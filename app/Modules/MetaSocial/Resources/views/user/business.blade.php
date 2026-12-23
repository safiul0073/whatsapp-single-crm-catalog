<x-layouts.user :title="__('Meta Business')">
    @php
        $overview = $overview ?? [
            'channels' => ['whatsapp' => [], 'messenger' => [], 'instagram' => []],
            'permissions' => ['groups' => [], 'granted_count' => 0, 'tracked_count' => 0, 'all_granted' => []],
            'counts' => [
                'channels_connected' => 0,
                'ads_total' => 0,
                'ads_active' => 0,
                'posts_total' => 0,
                'posts_published' => 0,
                'posts_scheduled' => 0,
                'offer_subscribers' => 0,
                'catalog_products' => 0,
            ],
        ];
        $firstVisit = $connection->selected === null;
        $isChecked = function (string $type, string $id) use ($connection, $activeIds, $firstVisit): bool {
            if (in_array($id, $activeIds[$type] ?? [], true)) {
                return true;
            }

            return $firstVisit ? true : in_array($id, $connection->selectedOfType($type), true);
        };

        $whatsappNumbers = $connection->assetsOfType('whatsapp');
        $messengerPages = $connection->assetsOfType('messenger');
        $instagramAccounts = $connection->assetsOfType('instagram');
        $adAccounts = $connection->assetsOfType('ad_accounts');
        $catalogs = $connection->assetsOfType('catalogs');

        $selectedWhatsApp = collect($whatsappNumbers)->pluck('id')->first(fn (string $id): bool => in_array($id, $activeIds['whatsapp'] ?? [], true))
            ?? $connection->selectedOfType('whatsapp')[0] ?? null;

        $selectedAdAccounts = $firstVisit ? collect($adAccounts)->pluck('id')->all() : $connection->selectedOfType('ad_accounts');
        $selectedCatalogs = $firstVisit ? collect($catalogs)->pluck('id')->all() : $connection->selectedOfType('catalogs');

        $channelsByAsset = $overview['channels'];
        $permissions = $overview['permissions'];
        $counts = $overview['counts'];

        $sections = [
            'messenger' => [
                'title' => __('Facebook Pages (Messenger)'),
                'subtitle' => __('Shared inbox DMs, webhooks, Page publishing, live streams, and Messenger offers.'),
                'icon' => 'ph-messenger-logo',
                'empty' => __('No Pages were shared.'),
            ],
            'instagram' => [
                'title' => __('Instagram accounts'),
                'subtitle' => __('Instagram DMs, comment replies, publishing, and creator partnership ads.'),
                'icon' => 'ph-instagram-logo',
                'empty' => __('No Instagram Business accounts linked to the shared Pages.'),
            ],
            'ad_accounts' => [
                'title' => __('Ad accounts'),
                'subtitle' => __('Enable ad accounts to monitor ROAS, campaign spend, and launch paused ads.'),
                'icon' => 'ph-megaphone',
                'empty' => __('No ad accounts shared. Grant ads permissions to manage Meta Ads later.'),
            ],
            'catalogs' => [
                'title' => __('Product catalogs'),
                'subtitle' => __('Sync your storefront catalog with Meta Commerce for WhatsApp, Facebook & Instagram shopping.'),
                'icon' => 'ph-storefront',
                'empty' => __('No catalogs shared.'),
            ],
        ];

        $loginText = [
            'data-opening-text' => __('Opening Meta… A Facebook window will appear.'),
            'data-waiting-text' => __('Waiting for you in the Meta window. Pick your business and keep every permission checked.'),
            'data-cancelled-text' => __('The Meta window was closed before finishing. Nothing was saved. You can try again any time.'),
            'data-popup-blocked-text' => __('Your browser blocked the Meta window. Allow pop-ups for this site and press the button again.'),
            'data-sdk-error-text' => __('Could not load Meta\'s login. Check your internet connection or turn off ad blockers for this site.'),
        ];

        $inlineChannelActions = [];
    @endphp

    <div
        class="space-y-6"
        data-meta-assets-hub
        x-data="metaAssetsHub({
            whatsappSelected: {{ $selectedWhatsApp ? 1 : 0 }},
            messengerSelected: {{ collect($messengerPages)->filter(fn ($a) => $isChecked('messenger', $a['id']))->count() }},
            instagramSelected: {{ collect($instagramAccounts)->filter(fn ($a) => $isChecked('instagram', $a['id']))->count() }},
            adAccountsSelected: {{ collect($adAccounts)->filter(fn ($a) => $isChecked('ad_accounts', $a['id']))->count() }},
            catalogsSelected: {{ collect($catalogs)->filter(fn ($a) => $isChecked('catalogs', $a['id']))->count() }}
        })"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <a href="{{ route('user.channels.index') }}" class="inline-flex items-center gap-1.5 rounded-md text-sm font-medium text-body transition hover:text-primary">
                <i class="ph ph-arrow-left text-base"></i>
                {{ __('All channels') }}
            </a>
            <span class="text-xs text-body">
                @if ($connection->last_synced_at)
                    <i class="ph ph-clock align-middle"></i>
                    {{ __('Synced :time', ['time' => $connection->last_synced_at->diffForHumans()]) }}
                @endif
            </span>
        </div>

        {{-- Hero Business Identity & Control Bar --}}
        <section class="meta-hub-hero">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="flex min-w-0 items-start gap-4">
                    <span class="meta-hub-brand">
                        <i class="ph-fill ph-meta-logo"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="heading-2">{{ $connection->business_name ?: __('Meta Business') }}</h2>
                            <span class="badge badge-success inline-flex items-center gap-1 text-xs">
                                <i class="ph-fill ph-check-circle"></i> {{ __('Connected') }}
                            </span>
                            @if ($connection->business_id)
                                <span class="badge badge-light font-mono text-[11px]">{{ __('Business ID: :id', ['id' => $connection->business_id]) }}</span>
                            @endif
                        </div>
                        <p class="m-text mt-1">{{ __('Central control center for all Meta assets shared with this workspace — turn assets on, inspect health & webhooks, and manage every Meta feature from one place.') }}</p>
                        @if ($permissions['tracked_count'] > 0)
                            <div class="mt-2.5 flex flex-wrap items-center gap-2 text-xs">
                                <button type="button" class="badge badge-soft inline-flex items-center gap-1 cursor-pointer" @click="tab = 'permissions'">
                                    <i class="ph ph-shield-check text-sm"></i>
                                    {{ __(':granted of :total Meta permissions granted', ['granted' => $permissions['granted_count'], 'total' => $permissions['tracked_count']]) }}
                                </button>
                                <span class="text-body" data-meta-connect-status="business"></span>
                            </div>
                        @endif
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <form method="POST" action="{{ route('user.meta-social.business.refresh') }}">
                        @csrf
                        <button type="submit" class="btn-sm btn-outline">
                            <i class="ph ph-arrows-clockwise text-base"></i>
                            {{ __('Refresh from Meta') }}
                        </button>
                    </form>

                    @if (($signup['enabled'] ?? false))
                        <form id="metaConnectForm-business" method="POST" action="{{ route('user.meta-social.business.connect') }}" class="hidden">
                            @csrf
                            <input type="hidden" name="code" value="">
                        </form>
                        <button
                            type="button"
                            class="btn-sm btn-primary"
                            data-meta-connect="business"
                            data-meta-connect-form="metaConnectForm-business"
                            data-app-id="{{ $signup['app_id'] }}"
                            data-config-id="{{ $signup['config_id'] }}"
                            data-graph-api-version="{{ $signup['graph_api_version'] }}"
                            data-finishing-text="{{ __('Checking what you shared with the app…') }}"
                            @foreach ($loginText as $attribute => $text) {{ $attribute }}="{{ $text }}" @endforeach
                        >
                            <i class="ph-fill ph-facebook-logo text-base"></i>
                            {{ __('Reconnect & update access') }}
                        </button>
                    @endif

                    <form method="POST" action="{{ route('user.meta-social.business.disconnect') }}">
                        @csrf
                        @method('DELETE')
                        <button
                            type="submit"
                            data-confirm
                            data-confirm-title="{{ __('Remove Meta Business login?') }}"
                            data-confirm-message="{{ __('Channels you already connected keep working. You can connect the business again at any time.') }}"
                            data-confirm-button="{{ __('Remove') }}"
                            data-confirm-variant="danger"
                            data-confirm-icon="ph-plugs"
                            class="btn-sm btn-outline text-error hover:border-error hover:text-error"
                        >
                            <i class="ph ph-plugs text-base"></i>
                            {{ __('Remove login') }}
                        </button>
                    </form>
                </div>
            </div>
        </section>

        <x-marketing-channels::status-banner />

        {{-- Asset Inventory KPIs --}}
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
            <x-ui.kpi-card
                :title="__('WhatsApp numbers')"
                :value="count($activeIds['whatsapp'] ?? []).' / '.count($whatsappNumbers)"
                icon="ph-whatsapp-logo"
                color="success"
            />
            <x-ui.kpi-card
                :title="__('Facebook Pages')"
                :value="count($activeIds['messenger'] ?? []).' / '.count($messengerPages)"
                icon="ph-messenger-logo"
            />
            <x-ui.kpi-card
                :title="__('Instagram accounts')"
                :value="count($activeIds['instagram'] ?? []).' / '.count($instagramAccounts)"
                icon="ph-instagram-logo"
            />
            <x-ui.kpi-card
                :title="__('Ad accounts')"
                :value="count($selectedAdAccounts).' / '.count($adAccounts)"
                icon="ph-megaphone"
                color="warning"
            />
            <x-ui.kpi-card
                :title="__('Product catalogs')"
                :value="count($selectedCatalogs).' / '.count($catalogs)"
                icon="ph-storefront"
            />
        </div>

        {{-- Quick-Launch Whole-System Management Dock --}}
        <section class="space-y-2.5" data-meta-system-dock>
            <div class="flex items-center justify-between gap-2">
                <h3 class="text-xs font-semibold uppercase tracking-wide text-body">{{ __('Manage Your Meta System') }}</h3>
                <span class="text-xs text-body">{{ __('Jump straight into any connected Meta workspace feature') }}</span>
            </div>
            <div class="meta-hub-dock">
                <a href="{{ route('user.inbox.index') }}" class="meta-hub-dock__item">
                    <span class="meta-hub-dock__icon"><i class="ph ph-chats-circle"></i></span>
                    <span class="min-w-0">
                        <span class="block truncate text-sm font-semibold text-heading">{{ __('Shared Inbox') }}</span>
                        <span class="block truncate text-xs text-body">{{ __(':count active channels', ['count' => $counts['channels_connected']]) }}</span>
                    </span>
                </a>
                <a href="{{ route('user.meta-social.setup') }}" class="meta-hub-dock__item">
                    <span class="meta-hub-dock__icon"><i class="ph ph-webhooks-logo"></i></span>
                    <span class="min-w-0">
                        <span class="block truncate text-sm font-semibold text-heading">{{ __('Social & Webhooks') }}</span>
                        <span class="block truncate text-xs text-body">{{ __('Messenger & IG setup') }}</span>
                    </span>
                </a>
                @can('meta-ads.view')
                    <a href="{{ route('user.meta-ads.index') }}" class="meta-hub-dock__item">
                        <span class="meta-hub-dock__icon"><i class="ph ph-chart-line-up"></i></span>
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-semibold text-heading">{{ __('Ad Results') }}</span>
                            <span class="block truncate text-xs text-body">{{ __('Spend, ROAS & chats') }}</span>
                        </span>
                    </a>
                @endcan
                @can('meta-ads.manage')
                    <a href="{{ route('user.meta-ads.ads.index') }}" class="meta-hub-dock__item">
                        <span class="meta-hub-dock__icon"><i class="ph ph-megaphone"></i></span>
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-semibold text-heading">{{ __('My Ads') }}</span>
                            <span class="block truncate text-xs text-body">{{ __(':active running · :total total', ['active' => $counts['ads_active'], 'total' => $counts['ads_total']]) }}</span>
                        </span>
                    </a>
                @endcan
                @can('meta-social.publish')
                    <a href="{{ route('user.meta-social.posts.index') }}" class="meta-hub-dock__item">
                        <span class="meta-hub-dock__icon"><i class="ph ph-note-pencil"></i></span>
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-semibold text-heading">{{ __('Page & IG Posts') }}</span>
                            <span class="block truncate text-xs text-body">{{ __(':pub live · :sched scheduled', ['pub' => $counts['posts_published'], 'sched' => $counts['posts_scheduled']]) }}</span>
                        </span>
                    </a>
                @endcan
                <a href="{{ route('user.meta-social.offers.index') }}" class="meta-hub-dock__item">
                    <span class="meta-hub-dock__icon"><i class="ph ph-bell-ringing"></i></span>
                    <span class="min-w-0">
                        <span class="block truncate text-sm font-semibold text-heading">{{ __('Offer Subscribers') }}</span>
                        <span class="block truncate text-xs text-body">{{ __(':count opted in', ['count' => $counts['offer_subscribers']]) }}</span>
                    </span>
                </a>
                @if (Route::has('user.commerce.catalog'))
                    <a href="{{ route('user.commerce.catalog') }}" class="meta-hub-dock__item">
                        <span class="meta-hub-dock__icon"><i class="ph ph-storefront"></i></span>
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-semibold text-heading">{{ __('Product Catalog') }}</span>
                            <span class="block truncate text-xs text-body">{{ __(':count products', ['count' => $counts['catalog_products']]) }}</span>
                        </span>
                    </a>
                @endif
                @if (Route::has('user.commerce.storefront.live'))
                    <a href="{{ route('user.commerce.storefront.live') }}" class="meta-hub-dock__item">
                        <span class="meta-hub-dock__icon"><i class="ph ph-broadcast"></i></span>
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-semibold text-heading">{{ __('Facebook Live') }}</span>
                            <span class="block truncate text-xs text-body">{{ __('Live shopping streams') }}</span>
                        </span>
                    </a>
                @endif
            </div>
        </section>

        {{-- Filter Tabs & Search --}}
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="meta-hub-tabs" role="tablist">
                <button type="button" class="meta-hub-tab" :class="tab === 'all' ? 'is-active' : ''" @click="tab = 'all'">
                    <i class="ph ph-squares-four"></i> {{ __('All assets') }}
                </button>
                <button type="button" class="meta-hub-tab" :class="tab === 'whatsapp' ? 'is-active' : ''" @click="tab = 'whatsapp'">
                    <i class="ph ph-whatsapp-logo"></i> {{ __('WhatsApp') }} ({{ count($whatsappNumbers) }})
                </button>
                <button type="button" class="meta-hub-tab" :class="tab === 'messenger' ? 'is-active' : ''" @click="tab = 'messenger'">
                    <i class="ph ph-messenger-logo"></i> {{ __('Pages') }} ({{ count($messengerPages) }})
                </button>
                <button type="button" class="meta-hub-tab" :class="tab === 'instagram' ? 'is-active' : ''" @click="tab = 'instagram'">
                    <i class="ph ph-instagram-logo"></i> {{ __('Instagram') }} ({{ count($instagramAccounts) }})
                </button>
                <button type="button" class="meta-hub-tab" :class="tab === 'ad_accounts' ? 'is-active' : ''" @click="tab = 'ad_accounts'">
                    <i class="ph ph-megaphone"></i> {{ __('Ad accounts') }} ({{ count($adAccounts) }})
                </button>
                <button type="button" class="meta-hub-tab" :class="tab === 'catalogs' ? 'is-active' : ''" @click="tab = 'catalogs'">
                    <i class="ph ph-storefront"></i> {{ __('Catalogs') }} ({{ count($catalogs) }})
                </button>
                <button type="button" class="meta-hub-tab" :class="tab === 'permissions' ? 'is-active' : ''" @click="tab = 'permissions'">
                    <i class="ph ph-shield-check"></i> {{ __('Permissions') }} ({{ $permissions['granted_count'] }}/{{ $permissions['tracked_count'] }})
                </button>
            </div>

            <div class="relative w-full sm:w-64" x-show="tab !== 'permissions'">
                <i class="ph ph-magnifying-glass pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-body"></i>
                <input
                    type="search"
                    x-model="query"
                    class="form-input form-input-sm ps-9"
                    placeholder="{{ __('Filter assets by name or ID…') }}"
                    aria-label="{{ __('Filter Meta assets') }}"
                >
            </div>
        </div>

        {{-- Asset Selection & Management Form --}}
        <form
            x-ref="assetsForm"
            method="POST"
            action="{{ route('user.meta-social.business.activate') }}"
            class="space-y-6"
            x-show="tab !== 'permissions'"
            @change="recount()"
        >
            @csrf

            {{-- WhatsApp Numbers Section --}}
            <section class="section-card" data-meta-business-section="whatsapp" x-show="showSection('whatsapp')">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-border-soft pb-3.5">
                    <div class="flex items-center gap-3">
                        <span class="grid h-10 w-10 shrink-0 place-items-center rounded-md bg-primary/10 text-primary">
                            <i class="ph ph-whatsapp-logo text-xl"></i>
                        </span>
                        <div>
                            <h3 class="heading-5">{{ __('WhatsApp number') }}</h3>
                            <p class="text-xs text-body">{{ __('A workspace uses one WhatsApp number. Choosing another replaces the current one.') }}</p>
                        </div>
                    </div>
                    <a href="{{ route('user.whatsapp-cloud.channel-setup') }}" class="btn-sm btn-outline">
                        <i class="ph ph-gear-six text-base"></i> {{ __('WhatsApp setup') }}
                    </a>
                </div>

                @if (! $canManageWhatsApp)
                    <p class="mt-4 text-sm text-body">{{ __('Ask a workspace admin with channel access to connect WhatsApp.') }}</p>
                @elseif ($whatsappNumbers === [])
                    <div class="mt-4 rounded-md border border-dashed border-border-default bg-bg-soft p-5 text-sm text-body">
                        {{ __('No WhatsApp Business accounts were shared. To add a new number, use WhatsApp setup.') }}
                    </div>
                @else
                    <div class="mt-4 space-y-3">
                        <label class="meta-asset-card flex-row items-center gap-3 py-3 cursor-pointer" :class="counts.whatsapp === 0 ? 'is-selected' : ''">
                            <input type="radio" name="whatsapp" value="" class="form-radio" @checked($selectedWhatsApp === null)>
                            <span class="text-sm font-medium text-body">{{ __('Keep WhatsApp as it is') }}</span>
                        </label>

                        <div class="grid gap-3 md:grid-cols-2">
                            @foreach ($whatsappNumbers as $number)
                                @php
                                    $isConnected = in_array($number['id'], $activeIds['whatsapp'] ?? [], true);
                                    $channelInfo = $channelsByAsset['whatsapp'][$number['id']] ?? null;
                                    $numberNote = match (true) {
                                        ($number['name_status'] ?? '') === 'PENDING_REVIEW' => __('Display name is waiting for Meta review. You can turn it on now; sending starts after approval.'),
                                        ($number['name_status'] ?? '') === 'DECLINED' => __('Meta declined the display name. Fix it in WhatsApp Manager before sending.'),
                                        filled($number['status'] ?? null) && ($number['status'] ?? '') !== 'CONNECTED' => __('Not registered with the Cloud API yet. Use "Add a WhatsApp number" on the Channels page to finish registration.'),
                                        default => null,
                                    };
                                    $searchable = trim(($number['verified_name'] ?? '').' '.($number['display_phone_number'] ?? '').' '.($number['waba_name'] ?? '').' '.($number['phone_number_id'] ?? ''));
                                @endphp
                                <div
                                    class="meta-asset-card {{ $selectedWhatsApp === $number['id'] ? 'is-selected' : '' }} {{ $numberNote ? 'is-warning' : '' }}"
                                    x-show="matches(@js($searchable))"
                                >
                                    <label class="flex cursor-pointer items-start gap-3">
                                        <input type="radio" name="whatsapp" value="{{ $number['id'] }}" class="form-radio mt-0.5" @checked($selectedWhatsApp === $number['id'])>
                                        <div class="min-w-0 flex-1">
                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <span class="truncate text-sm font-semibold text-heading">{{ $number['verified_name'] ?: $number['display_phone_number'] }} · {{ $number['display_phone_number'] }}</span>
                                                @if ($isConnected)
                                                    <span class="badge badge-success text-[11px]">{{ __('Connected') }}</span>
                                                @else
                                                    <span class="badge badge-light text-[11px]">{{ __('Available') }}</span>
                                                @endif
                                            </div>
                                            <p class="mt-0.5 truncate text-xs text-body">{{ __('WhatsApp account: :name', ['name' => $number['waba_name']]) }}</p>
                                            <div class="mt-1.5 flex flex-wrap items-center gap-1.5 font-mono text-[11px] text-body/80">
                                                <span>WABA: {{ $number['waba_id'] ?? '' }}</span>
                                                <span>·</span>
                                                <span>Phone ID: {{ $number['phone_number_id'] ?? '' }}</span>
                                            </div>
                                            @if ($numberNote)
                                                <p class="mt-2 rounded bg-warning/10 px-2.5 py-1.5 text-xs font-medium text-warning" data-asset-note>{{ $numberNote }}</p>
                                            @endif
                                        </div>
                                    </label>

                                    @if ($isConnected && $channelInfo)
                                        <div class="meta-asset-card__footer">
                                            <span class="inline-flex items-center gap-1 text-xs {{ $channelInfo['readiness_status'] === 'ready' ? 'text-success' : 'text-warning' }}">
                                                <i class="ph {{ $channelInfo['readiness_status'] === 'ready' ? 'ph-check-circle' : 'ph-warning-circle' }}"></i>
                                                {{ $channelInfo['readiness_status'] === 'ready' ? __('Ready') : ($channelInfo['readiness_summary'] ?: __('Action needed')) }}
                                            </span>
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <a href="{{ route('user.inbox.index') }}" class="btn-sm btn-outline">{{ __('Inbox') }}</a>
                                                <a href="{{ route('user.whatsapp-cloud.channel-setup') }}" class="btn-sm btn-outline">{{ __('Manage') }}</a>
                                            </div>
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </section>

            {{-- Messenger, Instagram, Ad Accounts & Product Catalogs --}}
            @foreach ($sections as $type => $section)
                @php
                    $assets = $connection->assetsOfType($type);
                    $hasSelectable = collect($assets)->contains(fn ($a) => ! ($type === 'messenger' && ($a['can_message'] ?? '1') === '0'));
                @endphp
                <section class="section-card" data-meta-business-section="{{ $type }}" x-show="showSection('{{ $type }}')">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-border-soft pb-3.5">
                        <div class="flex items-center gap-3">
                            <span class="grid h-10 w-10 shrink-0 place-items-center rounded-md bg-primary/10 text-primary">
                                <i class="ph {{ $section['icon'] }} text-xl"></i>
                            </span>
                            <div>
                                <h3 class="heading-5">{{ $section['title'] }}</h3>
                                <p class="text-xs text-body">{{ $section['subtitle'] }}</p>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            @if ($hasSelectable && count($assets) > 1)
                                <button type="button" class="btn-sm btn-outline" @click="toggleAll('{{ $type }}', true)">{{ __('Select all') }}</button>
                                <button type="button" class="btn-sm btn-outline" @click="toggleAll('{{ $type }}', false)">{{ __('Clear') }}</button>
                            @endif
                            @if ($type === 'messenger' || $type === 'instagram')
                                <a href="{{ route('user.meta-social.setup') }}#{{ $type }}" class="btn-sm btn-outline">
                                    <i class="ph ph-gear-six text-base"></i> {{ __('Channel setup') }}
                                </a>
                            @elseif ($type === 'ad_accounts' && auth()->user()?->can('meta-ads.manage'))
                                <a href="{{ route('user.meta-ads.ads.create') }}" class="btn-sm btn-outline">
                                    <i class="ph ph-plus text-base"></i> {{ __('Create ad') }}
                                </a>
                            @elseif ($type === 'catalogs' && Route::has('user.commerce.catalog'))
                                <a href="{{ route('user.commerce.catalog') }}" class="btn-sm btn-outline">
                                    <i class="ph ph-storefront text-base"></i> {{ __('Catalog manager') }}
                                </a>
                            @endif
                        </div>
                    </div>

                    @if ($assets === [])
                        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-md border border-dashed border-border-default bg-bg-soft p-5">
                            <p class="text-sm text-body">{{ $section['empty'] }}</p>
                            @if (($signup['enabled'] ?? false))
                                <span class="text-xs text-body">{{ __('Use "Reconnect & update access" above to share more assets from Meta.') }}</span>
                            @endif
                        </div>
                    @else
                        <div class="mt-4 grid gap-3 md:grid-cols-2">
                            @foreach ($assets as $asset)
                                @php
                                    $cannotMessage = $type === 'messenger' && ($asset['can_message'] ?? '1') === '0';
                                    $checked = $isChecked($type, $asset['id']);
                                    $isConnected = in_array($asset['id'], $activeIds[$type] ?? [], true);
                                    $isSelectedConfig = in_array($type, ['ad_accounts', 'catalogs'], true) && $checked;
                                    $channelInfo = in_array($type, ['messenger', 'instagram'], true) ? ($channelsByAsset[$type][$asset['id']] ?? null) : null;
                                    $displayName = $type === 'instagram' && filled($asset['username'] ?? null) ? '@'.$asset['username'] : $asset['name'];
                                    $searchable = trim($displayName.' '.($asset['id'] ?? '').' '.($asset['page_name'] ?? '').' '.($asset['currency'] ?? ''));

                                    if ($channelInfo) {
                                        $inlineChannelActions[$channelInfo['id']] = $channelInfo;
                                    }

                                    $adStatusLabel = null;
                                    if ($type === 'ad_accounts' && isset($asset['account_status'])) {
                                        $adStatusLabel = match ((int) $asset['account_status']) {
                                            1 => __('Active'),
                                            2 => __('Disabled'),
                                            3 => __('Unsettled'),
                                            7 => __('Pending review'),
                                            default => null,
                                        };
                                    }
                                @endphp
                                <div
                                    class="meta-asset-card {{ $checked ? 'is-selected' : '' }} {{ $cannotMessage || ($channelInfo && $channelInfo['readiness_status'] !== 'ready') ? 'is-warning' : '' }} {{ $cannotMessage ? 'is-disabled' : '' }}"
                                    x-show="matches(@js($searchable))"
                                >
                                    <label class="flex cursor-pointer items-start gap-3">
                                        <input
                                            type="checkbox"
                                            name="{{ $type }}[]"
                                            value="{{ $asset['id'] }}"
                                            class="form-checkbox mt-0.5"
                                            @checked($checked)
                                            @disabled($cannotMessage)
                                        >
                                        <div class="min-w-0 flex-1">
                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <span class="truncate text-sm font-semibold text-heading">{{ $displayName }}</span>
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    @if ($isConnected)
                                                        <span class="badge badge-success text-[11px]">{{ __('Connected') }}</span>
                                                    @elseif ($isSelectedConfig)
                                                        <span class="badge badge-soft text-[11px]">{{ __('Enabled') }}</span>
                                                    @else
                                                        <span class="badge badge-light text-[11px]">{{ __('Available') }}</span>
                                                    @endif
                                                    @if ($adStatusLabel)
                                                        <span class="badge {{ (int) $asset['account_status'] === 1 ? 'badge-light' : 'badge-warning' }} text-[10px]">{{ $adStatusLabel }}</span>
                                                    @endif
                                                </div>
                                            </div>

                                            <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-body">
                                                <span class="font-mono text-[11px]">ID: {{ $asset['id'] }}</span>
                                                @if ($type === 'instagram' && filled($asset['page_name'] ?? null))
                                                    <span>· {{ __('Linked Page: :page', ['page' => $asset['page_name']]) }}</span>
                                                @elseif ($type === 'ad_accounts' && filled($asset['currency'] ?? null))
                                                    <span>· {{ $asset['currency'] }}</span>
                                                @endif
                                            </div>

                                            @if ($cannotMessage)
                                                <p class="mt-2 rounded bg-warning/10 px-2.5 py-1.5 text-xs font-medium text-warning" data-asset-note>
                                                    {{ __('You do not have Messages access on this Page. Ask a Page admin to give you full control or Messages access in Page settings, then press Refresh.') }}
                                                </p>
                                            @elseif ($channelInfo && $channelInfo['readiness_status'] !== 'ready' && filled($channelInfo['readiness_summary'] ?: $channelInfo['last_error']))
                                                <p class="mt-2 rounded bg-warning/10 px-2.5 py-1.5 text-xs font-medium text-warning">
                                                    {{ $channelInfo['readiness_summary'] ?: $channelInfo['last_error'] }}
                                                </p>
                                            @endif
                                        </div>
                                    </label>

                                    {{-- Asset-specific Management Actions --}}
                                    <div class="meta-asset-card__footer">
                                        @if ($type === 'messenger' || $type === 'instagram')
                                            @if ($channelInfo)
                                                <div class="flex flex-wrap items-center gap-2 text-xs">
                                                    <span class="inline-flex items-center gap-1 {{ $channelInfo['readiness_status'] === 'ready' ? 'text-success' : 'text-warning' }}">
                                                        <i class="ph {{ $channelInfo['readiness_status'] === 'ready' ? 'ph-check-circle' : 'ph-warning-circle' }}"></i>
                                                        {{ $channelInfo['readiness_status'] === 'ready' ? __('Ready') : __('Needs attention') }}
                                                    </span>
                                                    @if ($channelInfo['webhook_subscribed'])
                                                        <span class="badge badge-soft text-[10px]">
                                                            <i class="ph ph-webhooks-logo"></i> {{ __('Webhooks on') }}
                                                        </span>
                                                    @endif
                                                </div>
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <button type="submit" form="meta-sync-{{ $channelInfo['id'] }}" class="btn-sm btn-outline" title="{{ __('Re-subscribe Meta webhooks') }}">
                                                        <i class="ph ph-arrows-clockwise text-sm"></i> {{ __('Sync webhooks') }}
                                                    </button>
                                                    @if ($type === 'messenger')
                                                        <a href="{{ route('user.meta-social.posts.index', ['recent' => 1, 'page_id' => $asset['id']]) }}" class="btn-sm btn-outline">{{ __('Posts') }}</a>
                                                        <a href="{{ route('user.meta-social.offers.index') }}" class="btn-sm btn-outline">{{ __('Offers') }}</a>
                                                    @else
                                                        <a href="{{ route('user.meta-social.posts.index', ['recent' => 1, 'instagram_account_id' => $asset['id']]) }}" class="btn-sm btn-outline">{{ __('Posts') }}</a>
                                                    @endif
                                                    <button
                                                        type="submit"
                                                        form="meta-disconnect-{{ $channelInfo['id'] }}"
                                                        class="btn-sm btn-outline text-error hover:border-error hover:text-error"
                                                        data-confirm
                                                        data-confirm-title="{{ __('Disconnect :name?', ['name' => $displayName]) }}"
                                                        data-confirm-message="{{ __('New messages from this channel will stop arriving until you turn it back on.') }}"
                                                        data-confirm-button="{{ __('Disconnect') }}"
                                                        data-confirm-variant="danger"
                                                        data-confirm-icon="ph-plugs"
                                                    >{{ __('Disconnect') }}</button>
                                                </div>
                                            @else
                                                <span class="text-xs text-body">{{ __('Tick above and save to connect this channel.') }}</span>
                                                <a href="{{ route('user.meta-social.setup') }}#{{ $type }}" class="btn-sm btn-outline">{{ __('Setup') }}</a>
                                            @endif
                                        @elseif ($type === 'ad_accounts')
                                            <span class="text-xs text-body">{{ $checked ? __('Included in Ad results & Create ad') : __('Tick to use in Meta Ads') }}</span>
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                @can('meta-ads.view')
                                                    <a href="{{ route('user.meta-ads.index') }}" class="btn-sm btn-outline">{{ __('Results') }}</a>
                                                @endcan
                                                @can('meta-ads.manage')
                                                    <a href="{{ route('user.meta-ads.ads.create') }}" class="btn-sm btn-outline">{{ __('Create ad') }}</a>
                                                @endcan
                                            </div>
                                        @elseif ($type === 'catalogs')
                                            <span class="text-xs text-body">{{ $checked ? __('Available for Commerce sync') : __('Tick to link catalog') }}</span>
                                            @if (Route::has('user.commerce.catalog'))
                                                <a href="{{ route('user.commerce.catalog') }}" class="btn-sm btn-outline">{{ __('Manage catalog') }}</a>
                                            @endif
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            @endforeach

            {{-- Sticky Save & Activation Bar --}}
            <div class="meta-hub-savebar">
                <div class="min-w-0 text-xs text-body">
                    <p class="font-semibold text-heading">{{ __('Selected Meta assets') }}</p>
                    <p class="mt-0.5">
                        <span x-text="counts.whatsapp"></span> {{ __('WhatsApp') }} ·
                        <span x-text="counts.messenger"></span> {{ __('Pages') }} ·
                        <span x-text="counts.instagram"></span> {{ __('Instagram') }} ·
                        <span x-text="counts.ad_accounts"></span> {{ __('Ad accounts') }} ·
                        <span x-text="counts.catalogs"></span> {{ __('Catalogs') }}
                    </p>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i class="ph ph-plugs-connected text-base"></i>
                    {{ __('Turn on selected') }}
                </button>
            </div>
        </form>

        {{-- Granted Permissions Matrix Tab --}}
        <section class="section-card space-y-4" x-show="tab === 'permissions'" x-cloak data-meta-permissions-matrix>
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-border-soft pb-3.5">
                <div>
                    <h3 class="heading-5">{{ __('Granted Meta Permissions') }}</h3>
                    <p class="mt-0.5 text-xs text-body">{{ __('Permissions currently authorized on your Meta Business connection token. If any required feature is missing a permission, click Reconnect & update access above.') }}</p>
                </div>
                <span class="badge badge-soft text-xs">
                    {{ __(':granted / :total granted', ['granted' => $permissions['granted_count'], 'total' => $permissions['tracked_count']]) }}
                </span>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                @foreach ($permissions['groups'] as $group)
                    <div class="meta-perm-card">
                        <div class="flex items-center justify-between gap-2">
                            <span class="inline-flex items-center gap-2 text-sm font-semibold text-heading">
                                <i class="ph {{ $group['icon'] }} text-lg text-primary"></i>
                                {{ $group['label'] }}
                            </span>
                            <span class="badge {{ $group['granted_count'] === $group['total_count'] ? 'badge-success' : 'badge-light' }} text-[11px]">
                                {{ $group['granted_count'] }}/{{ $group['total_count'] }}
                            </span>
                        </div>
                        <div class="space-y-1.5">
                            @foreach ($group['items'] as $item)
                                <div class="meta-perm-pill {{ $item['granted'] ? 'is-granted' : '' }}">
                                    <code class="truncate text-heading">{{ $item['name'] }}</code>
                                    @if ($item['granted'])
                                        <span class="inline-flex shrink-0 items-center gap-1 font-semibold text-success">
                                            <i class="ph-fill ph-check-circle"></i> {{ __('Granted') }}
                                        </span>
                                    @else
                                        <span class="inline-flex shrink-0 items-center gap-1 text-body/70">
                                            <i class="ph ph-circle"></i> {{ __('Not granted') }}
                                        </span>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- Standalone Hidden Action Forms (HTML5 form="" targets to avoid nested forms) --}}
        @foreach ($inlineChannelActions as $channelId => $info)
            <form id="meta-sync-{{ $channelId }}" method="POST" action="{{ route('user.meta-social.setup.webhooks.subscribe', $channelId) }}" class="hidden">
                @csrf
            </form>
            <form id="meta-disconnect-{{ $channelId }}" method="POST" action="{{ route('user.meta-social.setup.disconnect', $channelId) }}" class="hidden">
                @csrf
                @method('DELETE')
            </form>
        @endforeach
    </div>
</x-layouts.user>
