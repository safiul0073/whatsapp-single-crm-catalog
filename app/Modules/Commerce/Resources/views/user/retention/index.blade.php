<x-layouts.user :title="__('Keep customers')">
    @php
        $channelIcons = ['email' => ['ph-envelope-simple', __('Email')], 'whatsapp' => ['ph-whatsapp-logo', __('WhatsApp')], 'app' => ['ph-device-mobile', __('App')]];
        $canManage = auth()->user()?->can('commerce.customers.manage');
        $canChat = auth()->user()?->can('commerce.live-sales.view');
        $canTask = auth()->user()?->can('crm.manage');
        $saved = session('retention_category');
    @endphp
    <div class="space-y-5">
        @include('commerce::user.retention.partials.header', ['tab' => 'retention', 'title' => __('Keep customers'), 'intro' => __('See who has gone quiet, what they like and when you last talked.')])

        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            @foreach($lists as $key => $item)
                <a href="{{ route('user.commerce.customers.retention', ['list' => $key]) }}" class="visitor-stat retention-list {{ $list === $key ? 'retention-list-active' : '' }}" @if($list === $key) aria-current="true" @endif>
                    <span class="text-sm font-semibold text-title">{{ $item['label'] }}</span>
                    <span class="visitor-stat-value block">{{ number_format($summary['lists'][$key]) }}</span>
                    <span class="mt-1 block text-xs text-body">{{ $item['hint'] }}</span>
                </a>
            @endforeach
            <div class="visitor-stat">
                <p class="text-sm font-semibold text-title">{{ __('Customers who bought') }}</p>
                <p class="visitor-stat-value">{{ number_format($summary['customers']) }}</p>
            </div>
            <div class="visitor-stat">
                <p class="text-sm font-semibold text-title">{{ __('Ordered again') }}</p>
                <p class="visitor-stat-value">{{ $summary['repeat_rate'] }}%</p>
                <p class="mt-1 text-xs text-body">{{ __('Share with 2 or more orders') }}</p>
            </div>
        </div>

        <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
            <form method="GET" action="{{ route('user.commerce.customers.retention') }}" class="flex gap-2">
                <input type="hidden" name="list" value="{{ $list }}">
                <input type="search" name="search" value="{{ $search }}" maxlength="100" class="form-input" placeholder="{{ __('Name, phone or email') }}" aria-label="{{ __('Search this list') }}">
                <button type="submit" class="btn btn-soft-primary">{{ __('Search') }}</button>
            </form>
            <div class="flex flex-wrap items-center gap-2">
                @if($saved)
                    @can('campaigns.create')
                        <a href="{{ route('user.campaigns.create', ['audience_type' => 'tags', 'audience_ids' => [$saved['tag_id']]]) }}" class="btn btn-primary"><i class="ph ph-megaphone"></i> {{ __('Send a campaign') }}</a>
                    @endcan
                @endif
                @if($canManage && $summary['lists'][$list] > 0)
                    <form method="POST" action="{{ route('user.commerce.customers.retention.category') }}">
                        @csrf
                        <input type="hidden" name="list" value="{{ $list }}">
                        <button type="submit" class="btn btn-soft-primary" title="{{ __('Campaigns and Live Chat can then use this list') }}"><i class="ph ph-tag"></i> {{ __('Save list as a category') }}</button>
                    </form>
                @endif
            </div>
        </div>

        <section class="card overflow-hidden p-0" aria-label="{{ $lists[$list]['label'] }}">
            <ul class="divide-y divide-border-soft">
                @forelse($customers as $row)
                    <li class="retention-row">
                        <div class="min-w-0">
                            <h2 class="truncate text-sm font-semibold text-title">
                                @if($row['customer_id'])
                                    <a href="{{ route('user.commerce.customers.show', $row['customer_id']) }}" class="hover:underline">{{ $row['name'] }}</a>
                                @else
                                    {{ $row['name'] }}
                                @endif
                            </h2>
                            <p class="text-xs text-body">{{ $row['phone'] }}</p>
                            <p class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
                                @if($row['refused'])
                                    <span class="font-medium text-error">{{ __('Asked not to be contacted') }}</span>
                                @elseif($row['agreed'] === [])
                                    <span class="text-body">{{ __('Has not agreed to offers') }}</span>
                                @else
                                    <span class="text-body">{{ __('Offers by') }}</span>
                                    @foreach($row['agreed'] as $channel)
                                        <span class="inline-flex items-center gap-1 text-title"><i class="ph {{ $channelIcons[$channel][0] }}"></i> {{ $channelIcons[$channel][1] }}</span>
                                    @endforeach
                                @endif
                            </p>
                        </div>
                        <dl class="retention-facts">
                            <div>
                                <dt>{{ __('Last order') }}</dt>
                                <dd title="{{ $row['last_order']->local()->format('M j, Y') }}">{{ $row['last_order']->diffForHumans() }}</dd>
                            </div>
                            <div>
                                <dt>{{ trans_choice(':count order|:count orders', $row['orders'], ['count' => number_format($row['orders'])]) }}</dt>
                                <dd>{{ $row['spent'] }}</dd>
                            </div>
                            <div>
                                <dt>{{ __('Buys most') }}</dt>
                                <dd>{{ $row['favorites']['product'] ?? '–' }}</dd>
                            </div>
                            <div>
                                <dt>{{ __('Color and style') }}</dt>
                                <dd>{{ implode(', ', array_filter([$row['favorites']['color'], $row['favorites']['type']])) ?: '–' }}</dd>
                            </div>
                            <div>
                                <dt>{{ __('Last talked') }}</dt>
                                <dd>{{ $row['last_contact']?->diffForHumans() ?? __('Never') }}</dd>
                            </div>
                            <div>
                                <dt>{{ __('Next follow-up') }}</dt>
                                <dd>{{ $row['task']?->due_at?->local()->format('M j') ?? '–' }}</dd>
                            </div>
                        </dl>
                        <div class="flex flex-wrap items-start gap-2">
                            @if($row['visitor_id'] && $canChat)
                                <a href="{{ route('user.commerce.live-chat.index', ['visitor' => $row['visitor_id']]) }}" class="btn btn-sm btn-soft-primary"><i class="ph ph-chat-circle"></i> {{ __('Chat') }}</a>
                            @endif
                            @if($canTask)
                                <details class="retention-task">
                                    <summary class="btn btn-sm btn-soft-primary"><i class="ph ph-bell"></i> {{ __('Remind me') }}</summary>
                                    <form method="POST" action="{{ route('user.crm.tasks.store') }}" class="mt-2 space-y-2">
                                        @csrf
                                        <input type="hidden" name="contact_id" value="{{ $row['contact_id'] }}">
                                        <input type="hidden" name="priority" value="normal">
                                        <input type="text" name="title" required maxlength="255" value="{{ __('Contact :name', ['name' => $row['name']]) }}" class="form-input" aria-label="{{ __('What to do') }}">
                                        <input type="datetime-local" name="due_at" required value="{{ now()->local()->addDay()->setTime(10, 0)->format('Y-m-d\TH:i') }}" class="form-input" aria-label="{{ __('When') }}">
                                        <button type="submit" class="btn btn-sm btn-primary">{{ __('Save reminder') }}</button>
                                    </form>
                                </details>
                            @endif
                        </div>
                    </li>
                @empty
                    <li class="px-4 py-8 text-center text-sm text-body">{{ $search !== '' ? __('Nobody in this list matches your search.') : __('Nobody is in this list right now.') }}</li>
                @endforelse
            </ul>
        </section>
        {{ $customers->links() }}
    </div>
</x-layouts.user>
