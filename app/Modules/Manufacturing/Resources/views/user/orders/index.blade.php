@php
    $stageClass = fn (string $status, bool $overdue) => match (true) {
        $overdue => 'bg-error/15 text-error',
        $status === 'done' => 'bg-success/15 text-success',
        $status === 'in_progress' => 'bg-info/15 text-info',
        $status === 'skipped' => 'bg-neutral-100 text-neutral-400 line-through',
        default => 'bg-neutral-50 text-neutral-500',
    };
@endphp
<x-layouts.user :title="__('Orders & production')">
    <div class="space-y-6">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <a href="{{ route('user.manufacturing.dashboard') }}" class="text-sm text-primary hover:underline">← {{ __('Dashboard') }}</a>
                <h1 class="heading-3 text-title font-bold">{{ __('Orders & production') }}</h1>
                <p class="mt-1 text-sm text-body">{{ __('Every confirmed custom order and where it is on the production line. Red cells are past their planned end date.') }}</p>
            </div>
            <form method="GET" action="{{ route('user.manufacturing.orders.index') }}" class="flex gap-2">
                <select name="status" class="form-input sm:w-56" aria-label="{{ __('Status') }}">
                    <option value="">{{ __('Open orders') }}</option>
                    @foreach (\App\Modules\Manufacturing\Models\ManufacturingOrder::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ __(ucfirst(str_replace('_', ' ', $option))) }}</option>
                    @endforeach
                </select>
                <x-ui.button type="submit" size="sm" variant="outline">{{ __('Filter') }}</x-ui.button>
            </form>
        </header>

        <div class="card p-4 sm:p-5">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[1100px] text-left text-sm border-collapse">
                    <thead>
                        <tr class="border-b border-border-soft bg-neutral-50/75 text-xs font-semibold uppercase tracking-wider text-neutral-600">
                            <th class="py-3 px-3">{{ __('Order') }}</th>
                            <th class="py-3 px-3">{{ __('Status') }}</th>
                            <th class="py-3 px-3 text-right">{{ __('Done') }}</th>
                            @foreach ($stageLabels as $label)
                                <th class="py-3 px-1 text-center normal-case">{{ __($label) }}</th>
                            @endforeach
                            <th class="py-3 px-3">{{ __('Ship by') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border-soft">
                        @forelse ($orders as $order)
                            <tr class="hover:bg-neutral-50/70">
                                <td class="py-3 px-3">
                                    <a href="{{ route('user.manufacturing.orders.show', $order) }}" class="font-semibold text-primary hover:underline">{{ $order->number }}</a>
                                    <span class="block text-xs text-body">{{ $order->inquiry->product_name }} · {{ number_format($order->inquiry->total_qty) }} {{ __('pcs') }}</span>
                                    <span class="block text-xs text-body">{{ $order->inquiry->contact?->name }} · {{ $order->inquiry->assignee?->name ?? __('Unassigned') }}</span>
                                </td>
                                <td class="py-3 px-3">
                                    @include('manufacturing::user.orders.partials-order-badge', ['order' => $order])
                                    @if ($order->pending_payments_count > 0)
                                        <span class="mt-1 block text-xs font-semibold text-warning">{{ trans_choice(':count payment to review|:count payments to review', $order->pending_payments_count, ['count' => $order->pending_payments_count]) }}</span>
                                    @endif
                                </td>
                                <td class="py-3 px-3 text-right font-semibold">{{ $production->percentComplete($order) }}%</td>
                                @foreach ($stageLabels as $key => $label)
                                    @php($stage = $order->stages->firstWhere('key', $key))
                                    <td class="py-3 px-1 text-center">
                                        @if ($stage)
                                            <span class="inline-block min-w-12 rounded-md px-1.5 py-1 text-xs font-semibold {{ $stageClass($stage->status, $stage->isOverdue()) }}" title="{{ __($label) }}: {{ str_replace('_', ' ', $stage->status) }}">
                                                {{ $stage->status === 'done' ? '✓' : ($stage->status === 'skipped' ? '—' : $stage->progress.'%') }}
                                            </span>
                                        @endif
                                    </td>
                                @endforeach
                                <td class="py-3 px-3 text-body">{{ $order->expected_ship_date?->format('d M Y') ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ count($stageLabels) + 4 }}" class="py-10 text-center text-body">{{ __('No orders here yet. Orders appear when a customer accepts a quotation.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-4">{{ $orders->links() }}</div>
        </div>
    </div>
</x-layouts.user>
