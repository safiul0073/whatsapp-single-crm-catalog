<x-layouts.user :title="__('Custom manufacturing')">
    <div class="space-y-6">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="text-xs font-semibold tracking-wider uppercase text-primary">{{ __('Custom manufacturing') }}</p>
                <h1 class="heading-3 text-title font-bold">{{ $seesAll ? __('Manufacturing dashboard') : __('My inquiries') }}</h1>
                <p class="mt-1 text-sm text-body">{{ __('B2B custom garment inquiries, costing and quotations. Separate from ready-made orders.') }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.inquiries.index') }}">
                    <i class="ph ph-list-bullets text-base"></i>
                    <span>{{ __('All inquiries') }}</span>
                </x-ui.button>
                @can('manufacturing.reports.view')
                    <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.reports.index') }}">
                        <i class="ph ph-chart-bar text-base"></i>
                        <span>{{ __('Reports') }}</span>
                    </x-ui.button>
                @endcan
                @can('manufacturing.settings.manage')
                    <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.factory.edit') }}">
                        <i class="ph ph-images text-base"></i>
                        <span>{{ __('Factory & gallery') }}</span>
                    </x-ui.button>
                    <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.settings.edit') }}">
                        <i class="ph ph-gear text-base"></i>
                        <span>{{ __('Settings') }}</span>
                    </x-ui.button>
                @endcan
            </div>
        </header>

        @if (! $enabled)
            <div class="card p-4 sm:p-5 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex items-start gap-3">
                    <i class="ph ph-info text-xl text-warning"></i>
                    <p class="text-sm text-body">{{ __('Custom manufacturing is turned off, so customers cannot send inquiries from your storefront yet.') }}</p>
                </div>
                @can('manufacturing.settings.manage')
                    <x-ui.button size="sm" href="{{ route('user.manufacturing.settings.edit') }}">{{ __('Turn on') }}</x-ui.button>
                @endcan
            </div>
        @endif

        <section class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
            @foreach ([
                ['label' => __('New'), 'value' => $kpis['new'], 'icon' => 'ph-tray', 'status' => 'submitted'],
                ['label' => __('Unassigned'), 'value' => $kpis['unassigned'], 'icon' => 'ph-user-circle-dashed', 'assigned' => 'none'],
                ['label' => __('In progress'), 'value' => $kpis['in_progress'], 'icon' => 'ph-calculator', 'status' => 'costing'],
                ['label' => __('Quoted'), 'value' => $kpis['quoted'], 'icon' => 'ph-paper-plane-tilt', 'status' => 'quoted'],
                ['label' => __('Accepted'), 'value' => $kpis['accepted'], 'icon' => 'ph-handshake', 'status' => 'accepted'],
                ['label' => __('Win rate'), 'value' => $kpis['win_rate'] === null ? '—' : $kpis['win_rate'].'%', 'icon' => 'ph-trophy'],
            ] as $kpi)
                @continue($kpi['value'] === null)
                <a href="{{ route('user.manufacturing.inquiries.index', array_filter(['status' => $kpi['status'] ?? null, 'assigned' => $kpi['assigned'] ?? null])) }}" class="card p-4 hover:border-primary transition-colors">
                    <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-neutral-500">
                        <i class="ph {{ $kpi['icon'] }} text-base text-primary"></i>
                        <span>{{ $kpi['label'] }}</span>
                    </div>
                    <p class="mt-2 text-2xl font-bold text-title">{{ $kpi['value'] }}</p>
                </a>
            @endforeach
        </section>

        <div class="grid gap-6 lg:grid-cols-2">
            <section class="card p-4 sm:p-5 space-y-3">
                <h2 class="heading-5">{{ __('Assigned to me') }}</h2>
                <ul class="divide-y divide-border-soft">
                    @forelse ($mine as $inquiry)
                        <li class="py-3">
                            <a href="{{ route('user.manufacturing.inquiries.show', $inquiry) }}" class="flex items-start justify-between gap-3">
                                <span class="min-w-0">
                                    <span class="block text-sm font-semibold text-title">{{ $inquiry->number }} · {{ $inquiry->product_name }}</span>
                                    <span class="block text-xs text-body">{{ $inquiry->contact?->name }} · {{ number_format($inquiry->total_qty) }} {{ __('pcs') }}@if ($inquiry->required_by) · {{ __('due :date', ['date' => $inquiry->required_by->format('d M Y')]) }}@endif</span>
                                </span>
                                @include('manufacturing::user.partials-status-badge', ['status' => $inquiry->status, 'label' => $statusLabels[$inquiry->status]])
                            </a>
                        </li>
                    @empty
                        <li class="py-6 text-center text-sm text-body">{{ __('Nothing assigned to you right now.') }}</li>
                    @endforelse
                </ul>
            </section>

            <section class="card p-4 sm:p-5 space-y-3">
                <h2 class="heading-5">{{ __('Latest inquiries') }}</h2>
                <ul class="divide-y divide-border-soft">
                    @forelse ($recent as $inquiry)
                        <li class="py-3">
                            <a href="{{ route('user.manufacturing.inquiries.show', $inquiry) }}" class="flex items-start justify-between gap-3">
                                <span class="min-w-0">
                                    <span class="block text-sm font-semibold text-title">{{ $inquiry->number }} · {{ $inquiry->product_name }}</span>
                                    <span class="block text-xs text-body">{{ $inquiry->contact?->name }} · {{ $inquiry->assignee?->name ?? __('Unassigned') }} · {{ $inquiry->created_at->diffForHumans() }}</span>
                                </span>
                                @include('manufacturing::user.partials-status-badge', ['status' => $inquiry->status, 'label' => $statusLabels[$inquiry->status]])
                            </a>
                        </li>
                    @empty
                        <li class="py-6 text-center text-sm text-body">{{ __('No inquiries yet.') }}</li>
                    @endforelse
                </ul>
            </section>
        </div>

        @if ($seesAll)
            <section class="card p-4 sm:p-5 space-y-3">
                <h2 class="heading-5">{{ __('Merchandiser workload') }}</h2>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[480px] text-left text-sm border-collapse">
                        <thead>
                            <tr class="border-b border-border-soft text-xs font-semibold uppercase tracking-wider text-neutral-600">
                                <th class="py-2 px-3">{{ __('Merchandiser') }}</th>
                                <th class="py-2 px-3 text-right">{{ __('Open') }}</th>
                                <th class="py-2 px-3 text-right">{{ __('Quoted') }}</th>
                                <th class="py-2 px-3 text-right">{{ __('Accepted') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border-soft">
                            @forelse ($workload as $row)
                                <tr>
                                    <td class="py-2 px-3"><a class="text-primary hover:underline" href="{{ route('user.manufacturing.inquiries.index', ['assigned' => $row['id']]) }}">{{ $row['name'] }}</a></td>
                                    <td class="py-2 px-3 text-right">{{ $row['open'] }}</td>
                                    <td class="py-2 px-3 text-right">{{ $row['quoted'] }}</td>
                                    <td class="py-2 px-3 text-right">{{ $row['accepted'] }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="py-6 text-center text-body">{{ __('Give team members the Merchandiser role to assign inquiries to them.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>
</x-layouts.user>
