<x-layouts.user :title="__('Messenger offer subscribers')">
    @php
        $pagesCollection = collect($pages);
        $totalSubscribed = $pagesCollection->sum('subscribers');
        $totalOptins = $pagesCollection->sum(fn ($p) => $p['optins']->count());
        $totalPending = $pagesCollection->sum(fn ($p) => $p['optins']->where('status', 'pending')->count());
    @endphp

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <h2 class="heading-2">{{ __('Messenger offer subscribers') }}</h2>
            <p class="m-text mt-1">{{ __('Customers who tapped "Get messages" in a Messenger chat with your Page. Only they receive your offer broadcasts, and they can stop at any time.') }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('user.meta-social.business.show') }}" class="btn-sm btn-outline"><i class="ph ph-sliders-horizontal text-base"></i> {{ __('Meta assets') }}</a>
            <a href="{{ route('user.inbox.index') }}" class="btn-sm btn-outline"><i class="ph ph-chats-circle text-base"></i> {{ __('Inbox') }}</a>
        </div>
    </div>

    @if (session('status'))
        <x-ui.alert type="success" class="mt-4">{{ session('status') }}</x-ui.alert>
    @endif
    @if (($errors ?? null)?->any())
        <x-ui.alert type="error" class="mt-4">{{ $errors->first() }}</x-ui.alert>
    @endif

    @if ($pagesCollection->isNotEmpty())
        <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <x-ui.kpi-card :title="__('Messenger Pages')" :value="number_format($pagesCollection->count())" icon="ph-messenger-logo" />
            <x-ui.kpi-card :title="__('Active subscribers')" :value="number_format($totalSubscribed)" icon="ph-bell-ringing" color="success" />
            <x-ui.kpi-card :title="__('Pending invitations')" :value="number_format($totalPending)" icon="ph-hourglass" color="warning" />
            <x-ui.kpi-card :title="__('Total opt-in records')" :value="number_format($totalOptins)" icon="ph-users-three" />
        </div>
    @endif

    @forelse ($pages as $page)
        @php
            $account = $page['account'];
            $pageDisplayName = $account->provider_display_id ?: $account->name;
        @endphp
        <section
            class="section-card mt-6 space-y-5"
            data-messenger-offers="{{ $account->id }}"
            x-data="metaOfferManager({
                title: @js($page['settings']['title']),
                autoRequest: {{ $page['settings']['auto_request'] ? 'true' : 'false' }}
            })"
        >
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-border-soft pb-3.5">
                <div class="flex items-center gap-3">
                    <span class="grid h-10 w-10 place-items-center rounded-md bg-primary/10 text-primary">
                        <i class="ph ph-messenger-logo text-xl"></i>
                    </span>
                    <div>
                        <h3 class="heading-5">{{ $pageDisplayName }}</h3>
                        <p class="text-xs text-body">
                            {{ trans_choice(':count subscribed customer|:count subscribed customers', $page['subscribers'], ['count' => $page['subscribers']]) }}
                            @if ($account->provider_account_id)
                                · <span class="font-mono">Page ID: {{ $account->provider_account_id }}</span>
                            @endif
                        </p>
                    </div>
                </div>
                @can('campaigns.view')
                    <a href="{{ route('user.campaigns.create', ['channel_account_id' => $account->id]) }}" class="btn-sm btn-primary">
                        <i class="ph ph-paper-plane-tilt text-base"></i> {{ __('Send an offer') }}
                    </a>
                @endcan
            </div>

            {{-- Opt-in Prompt Settings + Live Messenger Card Preview --}}
            <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_320px]">
                <form method="POST" action="{{ route('user.meta-social.setup.offers', $account) }}" class="rounded-md border border-border-default bg-bg-soft p-4 space-y-4">
                    @csrf
                    @method('PUT')

                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <label for="offers_title_{{ $account->id }}" class="form-label mb-1.5">{{ __('"Get messages" button title') }}</label>
                            <span class="text-[11px] text-body" x-text="title.length + '/65'"></span>
                        </div>
                        <input
                            id="offers_title_{{ $account->id }}"
                            name="title"
                            type="text"
                            maxlength="65"
                            class="form-input"
                            x-model="title"
                            value="{{ $page['settings']['title'] }}"
                            required
                        >
                        <p class="form-hint">{{ __('Shown on the opt-in card customers tap inside Messenger to subscribe to your updates.') }}</p>
                    </div>

                    <div class="flex items-start gap-2.5 rounded-md border border-border-soft bg-bg-elevated p-3">
                        <input type="hidden" name="auto_request" value="0">
                        <input id="offers_auto_{{ $account->id }}" name="auto_request" type="checkbox" value="1" class="app-checkbox mt-0.5" x-model="autoRequest" @checked($page['settings']['auto_request'])>
                        <label for="offers_auto_{{ $account->id }}" class="text-sm text-heading">
                            <span class="block font-medium">{{ __('Ask new customers automatically after their first message') }}</span>
                            <span class="mt-0.5 block text-xs text-body">{{ __('You can also ask any customer from their Messenger chat in the Inbox ("Ask to get offers"). Meta only allows asking within 24 hours of their last message.') }}</span>
                        </label>
                    </div>

                    <div class="flex justify-end">
                        <button type="submit" class="btn-sm btn-primary"><i class="ph ph-floppy-disk text-base"></i> {{ __('Save') }}</button>
                    </div>
                </form>

                <div class="meta-offer-preview flex flex-col justify-between gap-3">
                    <span class="text-[11px] font-semibold uppercase tracking-wide text-body">{{ __('Live Messenger opt-in preview') }}</span>
                    <div class="meta-offer-bubble space-y-2.5">
                        <div class="flex items-center gap-2">
                            <span class="grid h-7 w-7 place-items-center rounded-full bg-primary text-xs font-bold text-white uppercase">{{ mb_substr($pageDisplayName, 0, 1) }}</span>
                            <div class="min-w-0">
                                <p class="truncate text-xs font-semibold text-heading">{{ $pageDisplayName }}</p>
                                <p class="text-[10px] text-body">{{ __('Recurring notification request') }}</p>
                            </div>
                        </div>
                        <p class="text-sm font-medium text-heading" x-text="title || '{{ __('Get weekly offers & new arrivals') }}'"></p>
                        <div class="rounded-md bg-primary py-2 text-center text-xs font-semibold text-white">{{ __('Get messages') }}</div>
                    </div>
                    <span class="text-[11px] text-body" x-text="autoRequest ? '{{ __('Auto-sent after first customer message') }}' : '{{ __('Manual send from Inbox only') }}'"></span>
                </div>
            </div>

            @if ($page['optins']->isEmpty())
                <div class="rounded-md border border-dashed border-border-default bg-bg-soft px-5 py-8 text-center">
                    <i class="ph ph-bell-slash text-2xl text-body/60"></i>
                    <p class="mt-2 text-sm text-body">{{ __('No subscribers yet.') }}</p>
                </div>
            @else
                <div class="space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap gap-1.5">
                            @foreach (['all' => __('All'), 'active' => __('Subscribed'), 'pending' => __('Pending'), 'stopped' => __('Stopped')] as $statusKey => $statusLabel)
                                <button
                                    type="button"
                                    class="meta-ad-chip"
                                    :class="statusFilter === '{{ $statusKey }}' ? 'is-active' : ''"
                                    @click="statusFilter = '{{ $statusKey }}'"
                                >{{ $statusLabel }}</button>
                            @endforeach
                        </div>
                        <div class="relative w-full sm:w-56">
                            <i class="ph ph-magnifying-glass pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-body"></i>
                            <input type="search" x-model="query" class="form-input form-input-sm ps-9" placeholder="{{ __('Search subscriber…') }}" aria-label="{{ __('Search subscriber') }}">
                        </div>
                    </div>

                    <div class="overflow-x-auto rounded-md border border-border-soft">
                        <table class="w-full min-w-[640px] border-collapse text-left text-sm">
                            <thead>
                                <tr class="border-b border-border-soft bg-section">
                                    <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Customer') }}</th>
                                    <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Status') }}</th>
                                    <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Subscribed') }}</th>
                                    <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('How often') }}</th>
                                    <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Expires') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($page['optins'] as $optin)
                                    @php
                                        $rowStatus = $optin->isUsable() ? 'active' : ($optin->status === 'pending' ? 'pending' : 'stopped');
                                        $customerName = $optin->contact?->name ?? $optin->psid;
                                    @endphp
                                    <tr class="border-b border-border-soft last:border-0 hover:bg-bg-soft/60" x-show="matches('{{ $rowStatus }}', @js($customerName.' '.$optin->psid))">
                                        <td class="px-4 py-3">
                                            <span class="block font-medium text-heading">{{ $customerName }}</span>
                                            <span class="font-mono text-[11px] text-body">PSID: {{ $optin->psid }}</span>
                                        </td>
                                        <td class="px-4 py-3">
                                            @if ($optin->isUsable())
                                                <span class="badge badge-success">{{ __('Subscribed') }}</span>
                                            @elseif ($optin->status === 'pending')
                                                <span class="badge badge-warning">{{ __('Asked, not answered') }}</span>
                                            @elseif ($optin->status === 'stopped')
                                                <span class="badge badge-light">{{ __('Stopped') }}</span>
                                            @else
                                                <span class="badge badge-light">{{ __('Expired') }}</span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-body">{{ $optin->opted_in_at?->local()->toFormattedDateString() ?? '—' }}</td>
                                        <td class="px-4 py-3 text-body">{{ $optin->frequency ? ucfirst(strtolower($optin->frequency)) : '—' }}</td>
                                        <td class="px-4 py-3 text-body">{{ $optin->expires_at?->local()->toFormattedDateString() ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </section>
    @empty
        <section class="section-card mt-6 flex flex-wrap items-center justify-between gap-4" data-messenger-offers-empty>
            <div class="flex items-start gap-3.5">
                <span class="grid h-11 w-11 shrink-0 place-items-center rounded-md bg-primary/10 text-primary">
                    <i class="ph ph-messenger-logo text-xl"></i>
                </span>
                <div>
                    <h3 class="heading-5">{{ __('Connect a Messenger Page first') }}</h3>
                    <p class="mt-1 text-sm text-body">{{ __('Offer broadcasts are sent from your Facebook Page on Messenger.') }}</p>
                </div>
            </div>
            <a href="{{ route('user.meta-social.setup') }}" class="btn btn-primary">{{ __('Connect Messenger') }}</a>
        </section>
    @endforelse
</x-layouts.user>
