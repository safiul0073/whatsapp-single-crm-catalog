<x-layouts.user :title="__('Live Settings')">
    @php
        $liveCfg = (array) ($liveSettings ?? []);
        $fbCfg = (array) ($liveCfg['facebook'] ?? []);
        $fbReadiness = (array) ($fbCfg['readiness'] ?? ['ready' => false, 'status' => 'unconfigured', 'message' => 'Not configured']);
        $fbReady = (bool) ($fbReadiness['ready'] ?? false);
        $defaultPlatforms = (array) old('default_platforms', $liveCfg['default_platforms'] ?? ['storefront', 'facebook']);
        $fbPages = (array) ($fbCfg['pages'] ?? []);
        $fbSignup = (array) ($facebookSignup ?? []);
        $canConnectFacebook = ($fbSignup['enabled'] ?? false) && (auth()->user()?->can('meta-social.manage') ?? false);
        $fbLoginText = [
            'data-opening-text' => __('Opening Facebook… A login window will appear.'),
            'data-waiting-text' => __('Waiting for you in the Facebook window. Select your Page and keep every permission checked.'),
            'data-cancelled-text' => __('The Facebook window was closed before finishing. Nothing was saved.'),
            'data-popup-blocked-text' => __('Your browser blocked the Facebook window. Allow pop-ups for this site and try again.'),
            'data-sdk-error-text' => __('Could not load Facebook login. Check your connection or turn off ad blockers for this site.'),
            'data-finishing-text' => __('Saving your Facebook connection…'),
        ];

        $statusTiles = [
            [
                'icon' => 'ph-broadcast',
                'label' => __('Live shopping'),
                'value' => ($liveCfg['enabled'] ?? true) ? __('On') : __('Off'),
                'on' => (bool) ($liveCfg['enabled'] ?? true),
            ],
            [
                'icon' => 'ph-facebook-logo',
                'label' => __('Facebook Live'),
                'value' => $fbReady ? __('Ready') : __('Needs setup'),
                'on' => $fbReady,
            ],
            [
                'icon' => 'ph-slideshow',
                'label' => __('Auto-add to Hero Slider'),
                'value' => ($liveCfg['auto_publish_to_slider'] ?? false) ? __('On') : __('Off'),
                'on' => (bool) ($liveCfg['auto_publish_to_slider'] ?? false),
            ],
        ];

        $generalToggles = [
            ['id' => 'live_enabled', 'name' => 'enabled', 'checked' => $liveCfg['enabled'] ?? true, 'title' => __('Enable live shopping'), 'help' => __('Shows the Live page on your storefront and in the customer app.')],
            ['id' => 'live_header_badge', 'name' => 'show_header_live_badge', 'checked' => $liveCfg['show_header_live_badge'] ?? true, 'title' => __('Show "LIVE NOW" badge'), 'help' => __('Adds a pulsing badge to your store menu while you are live.')],
            ['id' => 'live_guest_chat', 'name' => 'allow_guest_chat', 'checked' => $liveCfg['allow_guest_chat'] ?? true, 'title' => __('Let guests comment'), 'help' => __('Viewers who are not logged in can still chat during a live.')],
        ];

        $recordingToggles = [
            ['id' => 'live_auto_save', 'name' => 'auto_save_recording', 'checked' => $liveCfg['auto_save_recording'] ?? true, 'title' => __('Save recordings'), 'help' => __('Finished lives are saved so customers can watch them later.')],
            ['id' => 'live_auto_slider', 'name' => 'auto_publish_to_slider', 'checked' => $liveCfg['auto_publish_to_slider'] ?? false, 'title' => __('Auto-add to Hero Slider'), 'help' => __('Puts each saved recording into your storefront Hero Slider.')],
        ];

        $facebookToggles = [
            ['id' => 'fb_enabled', 'name' => 'facebook[enabled]', 'checked' => $fbCfg['enabled'] ?? false, 'title' => __('Enable Facebook Live'), 'help' => __('Stream to your Facebook Page at the same time as your store.')],
            ['id' => 'fb_sync_comments', 'name' => 'facebook[sync_facebook_comments]', 'checked' => $fbCfg['sync_facebook_comments'] ?? true, 'title' => __('Show Facebook comments in store chat'), 'help' => __('Comments from Facebook appear in the same live chat as your store viewers.')],
        ];

        $platformOptions = [
            ['value' => 'storefront', 'icon' => 'ph-storefront', 'title' => __('Storefront & customer app'), 'help' => __('Your own store and mobile app')],
            ['value' => 'facebook', 'icon' => 'ph-facebook-logo', 'title' => __('Facebook Live'), 'help' => __('Your connected Facebook Page')],
        ];
    @endphp

    <div class="mx-auto w-full max-w-5xl space-y-6 pb-12">
        @include('commerce::user.live.partials.header', [
            'active' => 'settings',
            'title' => __('Live Settings'),
            'subtitle' => __('Choose how live shopping works on your store and app.'),
            'liveSettings' => $liveCfg,
            'storeUrl' => $storeUrl ?? null,
        ])

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            @foreach ($statusTiles as $tile)
                <div class="flex items-center gap-3 rounded-2xl border border-neutral-200 bg-neutral-0 p-4 shadow-2xs">
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl {{ $tile['on'] ? 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400' : 'bg-neutral-100 text-neutral-500' }}">
                        <i class="ph {{ $tile['icon'] }} text-xl"></i>
                    </span>
                    <div class="min-w-0">
                        <p class="truncate text-xs text-body">{{ $tile['label'] }}</p>
                        <p class="text-sm font-semibold {{ $tile['on'] ? 'text-emerald-700 dark:text-emerald-300' : 'text-title' }}">{{ $tile['value'] }}</p>
                    </div>
                </div>
            @endforeach
        </div>

        <form method="POST" action="{{ route('user.commerce.storefront.live.settings') }}" class="space-y-6">
            @csrf
            @method('PUT')
            <input type="hidden" name="_return" value="live-settings">

            {{-- General --}}
            <section class="grid grid-cols-1 gap-4 rounded-2xl border border-neutral-200 bg-neutral-0 p-6 shadow-2xs lg:grid-cols-3 lg:gap-8">
                <div>
                    <h2 class="text-base font-semibold text-title">{{ __('General') }}</h2>
                    <p class="mt-1 text-sm text-body">{{ __('Turn live shopping on and decide who can join the chat.') }}</p>
                </div>
                <div class="divide-y divide-neutral-100 lg:col-span-2">
                    @foreach ($generalToggles as $toggle)
                        <div class="flex items-center justify-between gap-4 py-3.5 first:pt-0 last:pb-0">
                            <label for="{{ $toggle['id'] }}" class="min-w-0 cursor-pointer">
                                <span class="block text-sm font-medium text-title">{{ $toggle['title'] }}</span>
                                <span class="mt-0.5 block text-xs text-body">{{ $toggle['help'] }}</span>
                            </label>
                            <x-forms.switch :id="$toggle['id']" :name="$toggle['name']" :checked="(bool) $toggle['checked']" unchecked-value="0" />
                        </div>
                    @endforeach
                </div>
            </section>

            {{-- Broadcasting --}}
            <section class="grid grid-cols-1 gap-4 rounded-2xl border border-neutral-200 bg-neutral-0 p-6 shadow-2xs lg:grid-cols-3 lg:gap-8">
                <div>
                    <h2 class="text-base font-semibold text-title">{{ __('Broadcasting') }}</h2>
                    <p class="mt-1 text-sm text-body">{{ __('Where a new live goes by default when you start it from the owner app. You can still change it before each live.') }}</p>
                </div>
                <fieldset class="lg:col-span-2">
                    <legend class="form-label text-sm font-medium">{{ __('Default destinations') }}</legend>
                    <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        @foreach ($platformOptions as $option)
                            <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-neutral-200 p-4 transition hover:border-primary/50 has-checked:border-primary has-checked:bg-primary/5">
                                <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-neutral-100 text-neutral-600">
                                    <i class="ph {{ $option['icon'] }} text-lg"></i>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-medium text-title">{{ $option['title'] }}</span>
                                    <span class="block text-xs text-body">{{ $option['help'] }}</span>
                                </span>
                                <input type="checkbox" name="default_platforms[]" value="{{ $option['value'] }}" class="form-checkbox rounded text-primary" @checked(in_array($option['value'], $defaultPlatforms, true))>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            </section>

            {{-- Recordings & Hero Slider --}}
            <section class="grid grid-cols-1 gap-4 rounded-2xl border border-neutral-200 bg-neutral-0 p-6 shadow-2xs lg:grid-cols-3 lg:gap-8">
                <div>
                    <h2 class="text-base font-semibold text-title">{{ __('Recordings & Hero Slider') }}</h2>
                    <p class="mt-1 text-sm text-body">{{ __('Keep your lives after they end and reuse them on your home page.') }}</p>
                </div>
                <div class="lg:col-span-2">
                    <div class="divide-y divide-neutral-100">
                        @foreach ($recordingToggles as $toggle)
                            <div class="flex items-center justify-between gap-4 py-3.5 first:pt-0">
                                <label for="{{ $toggle['id'] }}" class="min-w-0 cursor-pointer">
                                    <span class="block text-sm font-medium text-title">{{ $toggle['title'] }}</span>
                                    <span class="mt-0.5 block text-xs text-body">{{ $toggle['help'] }}</span>
                                </label>
                                <x-forms.switch :id="$toggle['id']" :name="$toggle['name']" :checked="(bool) $toggle['checked']" unchecked-value="0" />
                            </div>
                        @endforeach
                    </div>
                    <div class="border-t border-neutral-100 pt-4">
                        <label for="live_default_slider_id" class="form-label text-sm font-medium">{{ __('Hero Slider to use') }}</label>
                        <select id="live_default_slider_id" name="default_slider_id" class="form-input mt-1.5 w-full rounded-xl text-sm">
                            <option value="">{{ __('First available Hero Slider') }}</option>
                            @foreach ($sliders as $sl)
                                <option value="{{ $sl->id }}" @selected(old('default_slider_id', $liveCfg['default_slider_id'] ?? null) == $sl->id)>{{ $sl->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </section>

            {{-- Facebook Live --}}
            <section class="grid grid-cols-1 gap-4 rounded-2xl border border-neutral-200 bg-neutral-0 p-6 shadow-2xs lg:grid-cols-3 lg:gap-8">
                <div>
                    <div class="flex items-center gap-2">
                        <i class="ph-fill ph-facebook-logo text-xl text-blue-600 dark:text-blue-400"></i>
                        <h2 class="text-base font-semibold text-title">{{ __('Facebook Live') }}</h2>
                    </div>
                    <p class="mt-1 text-sm text-body">{{ __('Go live on your store and your Facebook Page at the same time, from one phone camera.') }}</p>
                    <span class="mt-3 inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold {{ $fbReady ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300' }}">
                        <span class="size-1.5 rounded-full {{ $fbReady ? 'bg-emerald-500' : 'bg-amber-500' }}"></span>
                        {{ $fbReady ? __('Ready: ') . ($fbReadiness['page_name'] ?? __('Connected')) : ($fbReadiness['message'] ?? __('Needs setup')) }}
                    </span>
                </div>
                <div class="space-y-4 lg:col-span-2">
                    <div class="rounded-xl border border-neutral-200 bg-neutral-50 p-4" data-facebook-live-connect>
                        @if ($fbPages === [])
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="text-sm font-medium text-title">{{ __('Connect your Facebook Page') }}</p>
                                    <p class="mt-0.5 text-xs text-body" data-meta-connect-status="business">{{ __('Log in with Facebook, pick your Page and allow Live Video. No Page ID or token to copy.') }}</p>
                                </div>
                                @if ($canConnectFacebook)
                                    <button type="button" class="btn btn-primary btn-sm flex shrink-0 items-center gap-1.5 rounded-lg text-sm" data-meta-connect="business" data-meta-connect-form="facebookLiveConnectForm" data-app-id="{{ $fbSignup['app_id'] ?? '' }}" data-config-id="{{ $fbSignup['config_id'] ?? '' }}" data-graph-api-version="{{ $fbSignup['graph_api_version'] ?? '' }}" @foreach ($fbLoginText as $attribute => $text) {{ $attribute }}="{{ $text }}" @endforeach>
                                        <i class="ph-fill ph-facebook-logo text-base"></i>
                                        <span>{{ __('Connect with Facebook') }}</span>
                                    </button>
                                @endif
                            </div>
                        @else
                            <div class="flex flex-wrap items-end justify-between gap-3">
                                <div class="min-w-0 flex-1">
                                    <label for="fb_page_id" class="form-label text-sm font-medium">{{ __('Facebook Page to stream to') }}</label>
                                    <select id="fb_page_id" name="facebook[page_id]" class="form-input mt-1.5 w-full rounded-xl text-sm">
                                        <option value="">{{ __('Select a Page') }}</option>
                                        @foreach ($fbPages as $fbPage)
                                            <option value="{{ $fbPage['id'] }}" @selected(($fbCfg['page_id'] ?? '') === $fbPage['id'])>{{ $fbPage['name'] }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                @if ($canConnectFacebook)
                                    <button type="button" class="btn btn-outline btn-sm flex shrink-0 items-center gap-1.5 rounded-lg text-sm" data-meta-connect="business" data-meta-connect-form="facebookLiveConnectForm" data-app-id="{{ $fbSignup['app_id'] ?? '' }}" data-config-id="{{ $fbSignup['config_id'] ?? '' }}" data-graph-api-version="{{ $fbSignup['graph_api_version'] ?? '' }}" @foreach ($fbLoginText as $attribute => $text) {{ $attribute }}="{{ $text }}" @endforeach>
                                        <i class="ph-fill ph-facebook-logo text-base"></i>
                                        <span>{{ __('Reconnect') }}</span>
                                    </button>
                                @endif
                            </div>
                            <p class="mt-2 text-xs text-body" data-meta-connect-status="business">{{ __('Page missing? Click Reconnect and select it in the Facebook window.') }}</p>
                        @endif
                        @if (! ($fbSignup['enabled'] ?? false))
                            <p class="mt-3 flex items-start gap-1.5 text-xs text-amber-700 dark:text-amber-300"><i class="ph ph-info mt-px text-sm"></i><span>{{ __('Connecting with Facebook is not available yet. The platform administrator still has to finish the Meta app setup.') }}</span></p>
                        @elseif (! $canConnectFacebook)
                            <p class="mt-3 flex items-start gap-1.5 text-xs text-amber-700 dark:text-amber-300"><i class="ph ph-info mt-px text-sm"></i><span>{{ __('Ask an account owner with Meta channel access to connect Facebook.') }}</span></p>
                        @endif
                    </div>

                    <div class="divide-y divide-neutral-100">
                        @foreach ($facebookToggles as $toggle)
                            <div class="flex items-center justify-between gap-4 py-3.5 first:pt-0">
                                <label for="{{ $toggle['id'] }}" class="min-w-0 cursor-pointer">
                                    <span class="block text-sm font-medium text-title">{{ $toggle['title'] }}</span>
                                    <span class="mt-0.5 block text-xs text-body">{{ $toggle['help'] }}</span>
                                </label>
                                <x-forms.switch :id="$toggle['id']" :name="$toggle['name']" :checked="(bool) $toggle['checked']" unchecked-value="0" />
                            </div>
                        @endforeach
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-neutral-100 pt-4">
                        <p class="text-xs text-body">{{ __('Check that your Page can be reached before you go live.') }}</p>
                        <button type="submit" form="facebookLiveVerifyForm" class="btn btn-outline btn-sm flex shrink-0 items-center gap-1.5 rounded-lg text-sm">
                            <i class="ph ph-check-circle text-base"></i>
                            <span>{{ __('Verify connection') }}</span>
                        </button>
                    </div>
                </div>
            </section>

            {{-- Advanced --}}
            <details class="group rounded-2xl border border-neutral-200 bg-neutral-0 shadow-2xs">
                <summary class="flex cursor-pointer list-none items-center justify-between gap-4 p-6 [&::-webkit-details-marker]:hidden">
                    <div>
                        <h2 class="text-base font-semibold text-title">{{ __('Advanced: streaming servers') }}</h2>
                        <p class="mt-1 text-sm text-body">{{ __('Only change these if your developer asked you to.') }}</p>
                    </div>
                    <i class="ph ph-caret-down text-lg text-body transition group-open:rotate-180"></i>
                </summary>
                <div class="grid grid-cols-1 gap-4 border-t border-neutral-100 p-6 sm:grid-cols-2">
                    <div>
                        <label for="live_stun_url" class="form-label text-sm font-medium">{{ __('STUN server URL') }}</label>
                        <input id="live_stun_url" type="text" name="stun_url" value="{{ old('stun_url', $liveCfg['stun_url'] ?? 'stun:stun.l.google.com:19302') }}" class="form-input mt-1.5 w-full rounded-xl font-mono text-sm" placeholder="stun:stun.l.google.com:19302">
                    </div>
                    <div>
                        <label for="live_turn_url" class="form-label text-sm font-medium">{{ __('TURN relay URL') }} <span class="font-normal text-body">({{ __('optional') }})</span></label>
                        <input id="live_turn_url" type="text" name="turn_url" value="{{ old('turn_url', $liveCfg['turn_url'] ?? '') }}" class="form-input mt-1.5 w-full rounded-xl font-mono text-sm" placeholder="turn:turn.example.com:3478, turns:turn.example.com:5349">
                        <p class="mt-1 text-xs text-body">{{ __('Separate several relay URLs with commas, e.g. a turns: URL for networks that block UDP.') }}</p>
                    </div>
                    <div>
                        <label for="live_turn_username" class="form-label text-sm font-medium">{{ __('TURN username') }}</label>
                        <input id="live_turn_username" type="text" name="turn_username" value="{{ old('turn_username', $liveCfg['turn_username'] ?? '') }}" class="form-input mt-1.5 w-full rounded-xl text-sm" autocomplete="off">
                    </div>
                    <div>
                        <label for="live_turn_credential" class="form-label text-sm font-medium">{{ __('TURN password') }}</label>
                        <input id="live_turn_credential" type="password" name="turn_credential" value="{{ $liveCfg['turn_credential'] ?? '' }}" class="form-input mt-1.5 w-full rounded-xl text-sm" autocomplete="new-password">
                    </div>
                    <p class="text-xs text-body sm:col-span-2">
                        {{ __('Real-time chat key:') }} <code class="rounded bg-neutral-100 px-1.5 py-0.5 font-mono text-xs">{{ $liveCfg['reverb']['app_key'] ?? 'fashionfiest-live-key' }}</code>
                    </p>
                </div>
            </details>

            <div class="sticky bottom-4 z-10 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-neutral-200 bg-neutral-0 px-5 py-3.5 shadow-md">
                <p class="text-xs text-body">{{ __('Changes apply to your storefront, customer app and owner app.') }}</p>
                <button type="submit" class="btn btn-primary btn-sm flex items-center gap-2 rounded-xl px-5 py-2.5 text-sm font-semibold">
                    <i class="ph ph-floppy-disk text-base"></i>
                    <span>{{ __('Save changes') }}</span>
                </button>
            </div>
        </form>

        @if ($canConnectFacebook)
            <form id="facebookLiveConnectForm" method="POST" action="{{ route('user.commerce.storefront.live.facebook.connect') }}" class="hidden">
                @csrf
                <input type="hidden" name="_return" value="live-settings">
                <input type="hidden" name="code" value="">
            </form>
        @endif

        <form id="facebookLiveVerifyForm" method="POST" action="{{ route('user.commerce.storefront.live.verify-facebook') }}" class="hidden">
            @csrf
            <input type="hidden" name="_return" value="live-settings">
        </form>
    </div>
</x-layouts.user>
