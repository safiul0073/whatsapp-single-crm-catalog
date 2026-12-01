@php
    $money = fn (int $minor) => \App\Modules\Commerce\Services\OrderMoney::decimal($minor, $precision).' '.$order->currency;
    $paymentVariant = ['submitted' => 'warning', 'confirmed' => 'success', 'rejected' => 'error'];
    $stageVariant = ['pending' => 'neutral', 'in_progress' => 'info', 'done' => 'success', 'skipped' => 'neutral'];
    $allPayments = $order->payments->concat($samplePayments)->sortByDesc('id');
    $nextStatuses = match ($order->status) {
        'awaiting_advance' => ['in_production' => __('Start production without the advance'), 'cancelled' => __('Cancel order')],
        'in_production' => ['ready_to_ship' => __('Mark ready to ship'), 'cancelled' => __('Cancel order')],
        'ready_to_ship' => ['in_production' => __('Back to production')],
        'shipped' => ['delivered' => __('Mark delivered')],
        default => [],
    };
@endphp
<x-layouts.user :title="$order->number">
    <div class="space-y-6">
        <header class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
            <div class="min-w-0">
                <a href="{{ route('user.manufacturing.orders.index') }}" class="text-sm text-primary hover:underline">← {{ __('Orders & production') }}</a>
                <div class="mt-1 flex flex-wrap items-center gap-3">
                    <h1 class="heading-3 text-title font-bold">{{ $order->number }}</h1>
                    @include('manufacturing::user.orders.partials-order-badge', ['order' => $order])
                </div>
                <p class="mt-1 text-sm text-body">
                    <a class="text-primary hover:underline" href="{{ route('user.manufacturing.inquiries.show', $inquiry) }}">{{ $inquiry->number }}</a>
                    · {{ $inquiry->product_name }} · {{ number_format($inquiry->total_qty) }} {{ __('pcs') }} · {{ $inquiry->contact?->name }}
                    · {{ __(':percent% complete', ['percent' => $percent]) }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.orders.proforma', $order) }}" target="_blank">
                    <i class="ph ph-file-pdf text-base"></i><span>{{ __('Proforma :number', ['number' => $order->proforma_number]) }}</span>
                </x-ui.button>
                <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.orders.purchase-order', $order) }}" target="_blank">
                    <i class="ph ph-file-pdf text-base"></i><span>{{ __('PO :number', ['number' => $order->po_number]) }}</span>
                </x-ui.button>
                @can('manufacturing.production.manage')
                    @if ($nextStatuses !== [])
                        <form method="POST" action="{{ route('user.manufacturing.orders.status', $order) }}" class="flex gap-2">
                            @csrf
                            @method('PUT')
                            <select name="status" class="form-input h-9 text-sm" aria-label="{{ __('Order status') }}">
                                @foreach ($nextStatuses as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <x-ui.button type="submit" size="sm" variant="outline">{{ __('Apply') }}</x-ui.button>
                        </form>
                    @endif
                @endcan
            </div>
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

        <section class="grid grid-cols-2 gap-3 lg:grid-cols-5">
            @foreach ([
                ['label' => __('Order total'), 'value' => $money((int) $order->total_minor)],
                ['label' => __('Advance (:percent%)', ['percent' => $order->advance_percent]), 'value' => $money((int) $order->advance_minor)],
                ['label' => __('Paid'), 'value' => $money((int) $order->paid_minor)],
                ['label' => __('Balance due'), 'value' => $money($order->balanceMinor())],
                ['label' => __('Ship by'), 'value' => $order->expected_ship_date?->format('d M Y') ?? '—'],
            ] as $kpi)
                <div class="card p-4">
                    <p class="text-xs font-semibold uppercase tracking-wider text-neutral-500">{{ $kpi['label'] }}</p>
                    <p class="mt-1 text-lg font-bold text-title">{{ $kpi['value'] }}</p>
                </div>
            @endforeach
        </section>

        <div class="grid gap-6 xl:grid-cols-3">
            <div class="space-y-6 xl:col-span-2">
                <section class="card p-4 sm:p-5 space-y-4" id="production">
                    <h2 class="heading-5">{{ __('Production') }}</h2>
                    @foreach ($order->stages as $stage)
                        <details class="rounded-xl border border-border-soft p-3" id="stage-{{ $stage->key }}" @if ($stage->status === 'in_progress') open @endif>
                            <summary class="flex cursor-pointer flex-wrap items-center justify-between gap-2">
                                <span class="flex items-center gap-2">
                                    <span class="text-sm font-semibold text-title">{{ $loop->iteration }}. {{ __($stage->label) }}</span>
                                    <x-ui.badge :variant="$stageVariant[$stage->status] ?? 'neutral'">{{ __(ucfirst(str_replace('_', ' ', $stage->status))) }}</x-ui.badge>
                                    @if ($stage->isOverdue())
                                        <x-ui.badge variant="error">{{ __('Overdue') }}</x-ui.badge>
                                    @endif
                                    @unless ($stage->customer_visible)
                                        <i class="ph ph-eye-slash text-neutral-400" title="{{ __('Hidden from customer') }}"></i>
                                    @endunless
                                </span>
                                <span class="text-xs text-body">
                                    {{ $stage->progress }}%
                                    @if ($stage->planned_end) · {{ __('due :date', ['date' => $stage->planned_end->format('d M')]) }} @endif
                                    @if ($stage->media->isNotEmpty()) · {{ trans_choice(':count file|:count files', $stage->media->count(), ['count' => $stage->media->count()]) }} @endif
                                </span>
                            </summary>

                            @if ($stage->media->isNotEmpty())
                                <ul class="mt-3 flex flex-wrap gap-2 text-xs">
                                    @foreach ($stage->media as $media)
                                        <li>
                                            <a href="{{ route('user.manufacturing.inquiries.media.show', [$inquiry, $media->id]) }}" class="inline-flex items-center gap-1 rounded-lg border border-border-soft px-2 py-1 text-primary hover:underline">
                                                <i class="ph {{ $media->isVideo() ? 'ph-video' : ($media->isImage() ? 'ph-image' : 'ph-file') }}"></i>{{ \Illuminate\Support\Str::limit($media->original_name, 28) }}
                                                @unless ($media->customer_visible)<i class="ph ph-eye-slash text-neutral-400"></i>@endunless
                                            </a>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            @if ($stage->notes)
                                <p class="mt-2 text-sm text-body whitespace-pre-line">{{ $stage->notes }}</p>
                            @endif

                            @can('manufacturing.production.manage')
                                @if ($stage->key !== 'shipment' && ! in_array($order->status, ['shipped', 'delivered', 'cancelled'], true))
                                    <form method="POST" action="{{ route('user.manufacturing.orders.stages.update', [$order, $stage]) }}" enctype="multipart/form-data" class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                        @csrf
                                        @method('PUT')
                                        <label class="text-xs">
                                            <span class="block font-semibold text-neutral-600">{{ __('Status') }}</span>
                                            <select name="status" class="form-input w-full text-sm">
                                                @foreach (\App\Modules\Manufacturing\Models\ProductionStage::STATUSES as $value)
                                                    <option value="{{ $value }}" @selected($stage->status === $value)>{{ __(ucfirst(str_replace('_', ' ', $value))) }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <label class="text-xs">
                                            <span class="block font-semibold text-neutral-600">{{ __('Progress %') }}</span>
                                            <input type="number" min="0" max="100" name="progress" value="{{ $stage->progress }}" class="form-input w-full text-sm">
                                        </label>
                                        <label class="text-xs">
                                            <span class="block font-semibold text-neutral-600">{{ __('Planned start') }}</span>
                                            <input type="date" name="planned_start" value="{{ $stage->planned_start?->toDateString() }}" class="form-input w-full text-sm">
                                        </label>
                                        <label class="text-xs">
                                            <span class="block font-semibold text-neutral-600">{{ __('Planned end') }}</span>
                                            <input type="date" name="planned_end" value="{{ $stage->planned_end?->toDateString() }}" class="form-input w-full text-sm">
                                        </label>
                                        <textarea name="notes" rows="2" maxlength="2000" class="form-input w-full text-sm sm:col-span-2 lg:col-span-4" placeholder="{{ __('Notes for this stage') }}">{{ $stage->notes }}</textarea>
                                        <label class="text-xs sm:col-span-2">
                                            <span class="block font-semibold text-neutral-600">{{ __('Photos / videos') }}</span>
                                            <input type="file" name="media[]" multiple accept="image/*,video/*,.pdf" class="form-input w-full text-sm">
                                        </label>
                                        <div class="flex flex-col justify-end gap-1 text-xs sm:col-span-2">
                                            <label class="flex items-center gap-2">
                                                <input type="hidden" name="customer_visible" value="0">
                                                <input type="checkbox" name="customer_visible" value="1" class="form-checkbox" @checked($stage->customer_visible)>
                                                <span>{{ __('Show this stage to the customer') }}</span>
                                            </label>
                                            <label class="flex items-center gap-2">
                                                <input type="hidden" name="media_visible" value="0">
                                                <input type="checkbox" name="media_visible" value="1" class="form-checkbox" checked>
                                                <span>{{ __('Share new photos/videos with the customer') }}</span>
                                            </label>
                                        </div>
                                        <div class="sm:col-span-2 lg:col-span-4">
                                            <x-ui.button type="submit" size="sm">{{ __('Save :stage', ['stage' => __($stage->label)]) }}</x-ui.button>
                                        </div>
                                    </form>
                                @endif
                            @endcan
                        </details>
                    @endforeach
                </section>

                <section class="card p-4 sm:p-5 space-y-4" id="shipment">
                    <h2 class="heading-5">{{ __('Shipment') }}</h2>
                    @foreach ($order->shipments as $shipment)
                        <div class="rounded-xl border border-border-soft p-3 text-sm">
                            <p class="font-semibold text-title">{{ $shipment->carrier }} @if ($shipment->tracking_number) · {{ $shipment->tracking_number }} @endif</p>
                            <p class="text-body">{{ __('Shipped :date', ['date' => $shipment->shipped_at->format('d M Y')]) }}@if ($shipment->cartons) · {{ trans_choice(':count carton|:count cartons', $shipment->cartons, ['count' => $shipment->cartons]) }}@endif @if ($shipment->delivered_at) · {{ __('Delivered :date', ['date' => $shipment->delivered_at->format('d M Y')]) }} @endif</p>
                            @if ($shipment->tracking_url)
                                <a href="{{ $shipment->tracking_url }}" target="_blank" rel="noopener noreferrer" class="text-primary hover:underline">{{ __('Track shipment') }}</a>
                            @endif
                            @foreach ($shipment->media as $media)
                                <a href="{{ route('user.manufacturing.inquiries.media.show', [$inquiry, $media->id]) }}" class="block text-xs text-primary hover:underline">{{ $media->original_name }}</a>
                            @endforeach
                        </div>
                    @endforeach
                    @can('manufacturing.production.manage')
                        @if ($order->status === 'ready_to_ship')
                            @if (! $order->fullyPaid())
                                <p class="text-sm text-warning">{{ __('The balance of :amount must be paid before shipping.', ['amount' => $money($order->balanceMinor())]) }}</p>
                            @else
                                <form method="POST" action="{{ route('user.manufacturing.orders.shipments.store', $order) }}" enctype="multipart/form-data" class="grid gap-3 sm:grid-cols-2">
                                    @csrf
                                    <input type="text" name="carrier" maxlength="120" class="form-input w-full" placeholder="{{ __('Carrier, e.g. DHL Express') }}" required aria-label="{{ __('Carrier') }}">
                                    <input type="text" name="tracking_number" maxlength="120" class="form-input w-full" placeholder="{{ __('Tracking number') }}" aria-label="{{ __('Tracking number') }}">
                                    <input type="url" name="tracking_url" maxlength="500" class="form-input w-full" placeholder="https://…" aria-label="{{ __('Tracking link') }}">
                                    <input type="number" name="cartons" min="1" class="form-input w-full" placeholder="{{ __('Cartons') }}" aria-label="{{ __('Cartons') }}">
                                    <textarea name="notes" rows="2" maxlength="2000" class="form-input w-full sm:col-span-2" placeholder="{{ __('Notes for the customer') }}"></textarea>
                                    <input type="file" name="documents[]" multiple class="form-input w-full sm:col-span-2" aria-label="{{ __('Shipping documents') }}">
                                    <div class="sm:col-span-2"><x-ui.button type="submit" size="sm">{{ __('Record shipment') }}</x-ui.button></div>
                                </form>
                            @endif
                        @elseif ($order->shipments->isEmpty())
                            <p class="text-sm text-body">{{ __('Shipping opens once every production stage is done or skipped.') }}</p>
                        @endif
                    @endcan
                </section>
            </div>

            <aside class="space-y-6">
                <section class="card p-4 sm:p-5 space-y-3" id="payments">
                    <h2 class="heading-5">{{ __('Payments') }}</h2>
                    <ul class="space-y-3 text-sm">
                        @forelse ($allPayments as $payment)
                            <li class="rounded-xl border border-border-soft p-3">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-semibold text-title">{{ $money((int) $payment->amount_minor) }}</span>
                                    <x-ui.badge :variant="$paymentVariant[$payment->status] ?? 'neutral'">{{ __(ucfirst($payment->status)) }}</x-ui.badge>
                                </div>
                                <p class="text-xs text-body">
                                    {{ __(ucfirst($payment->purpose)) }}@if ($payment->sample) · {{ $payment->sample->number }}@endif
                                    @if ($payment->method) · {{ $payment->method }}@endif
                                    @if ($payment->reference) · {{ $payment->reference }}@endif
                                    · {{ $payment->created_at->format('d M, H:i') }}
                                </p>
                                @if ($payment->customer_note)<p class="mt-1 text-xs text-title">“{{ $payment->customer_note }}”</p>@endif
                                @if ($payment->staff_note)<p class="mt-1 text-xs text-body">{{ __('Staff: :note', ['note' => $payment->staff_note]) }}</p>@endif
                                @foreach ($payment->media as $media)
                                    <a href="{{ route('user.manufacturing.inquiries.media.show', [$inquiry, $media->id]) }}" class="mt-1 inline-flex items-center gap-1 text-xs text-primary hover:underline"><i class="ph ph-receipt"></i>{{ __('Proof') }}</a>
                                @endforeach
                                @if ($payment->status === 'submitted')
                                    @can('manufacturing.payments.manage')
                                        <div class="mt-2 flex flex-wrap gap-2">
                                            <form method="POST" action="{{ route('user.manufacturing.payments.confirm', [$inquiry, $payment]) }}">
                                                @csrf
                                                <x-ui.button type="submit" size="sm">{{ __('Confirm') }}</x-ui.button>
                                            </form>
                                            <form method="POST" action="{{ route('user.manufacturing.payments.reject', [$inquiry, $payment]) }}" class="flex gap-2">
                                                @csrf
                                                <input type="text" name="reason" maxlength="1000" class="form-input h-9 text-sm" placeholder="{{ __('Reason') }}" required aria-label="{{ __('Reason for rejecting') }}">
                                                <x-ui.button type="submit" size="sm" variant="outline">{{ __('Reject') }}</x-ui.button>
                                            </form>
                                        </div>
                                    @endcan
                                @elseif ($payment->reviewer)
                                    <p class="mt-1 text-xs text-neutral-500">{{ __('Reviewed by :name', ['name' => $payment->reviewer->name]) }}</p>
                                @endif
                            </li>
                        @empty
                            <li class="text-body">{{ __('No payments yet.') }}</li>
                        @endforelse
                    </ul>
                    @can('manufacturing.payments.manage')
                        @if ($dues !== [])
                            <form method="POST" action="{{ route('user.manufacturing.payments.store', $inquiry) }}" enctype="multipart/form-data" class="space-y-2 rounded-xl border border-dashed border-border-soft p-3">
                                @csrf
                                <h3 class="text-sm font-semibold text-title">{{ __('Record a payment received') }}</h3>
                                <select name="purpose" class="form-input w-full text-sm" aria-label="{{ __('Purpose') }}">
                                    @foreach ($dues as $purpose => $due)
                                        <option value="{{ $purpose }}">{{ __(ucfirst($purpose)) }} · {{ __('due :amount', ['amount' => $money($due['amount_minor'])]) }}</option>
                                    @endforeach
                                </select>
                                <input type="number" step="0.01" min="0.01" name="amount" class="form-input w-full text-sm" placeholder="{{ __('Amount') }}" required aria-label="{{ __('Amount') }}">
                                <input type="text" name="method" maxlength="80" class="form-input w-full text-sm" placeholder="{{ __('Method, e.g. Bank transfer') }}" aria-label="{{ __('Method') }}">
                                <input type="text" name="reference" maxlength="120" class="form-input w-full text-sm" placeholder="{{ __('Reference') }}" aria-label="{{ __('Reference') }}">
                                <input type="file" name="proof" class="form-input w-full text-sm" aria-label="{{ __('Proof') }}">
                                <x-ui.button type="submit" size="sm" variant="outline">{{ __('Record and confirm') }}</x-ui.button>
                            </form>
                        @endif
                    @endcan
                </section>

                <section class="card p-4 sm:p-5 space-y-2">
                    <h2 class="heading-5">{{ __('Customer purchase order') }}</h2>
                    <p class="text-sm text-body">{{ $order->customer_po_number ? __('PO number: :po', ['po' => $order->customer_po_number]) : __('No PO number from the customer yet.') }}</p>
                    @foreach ($customerPo as $media)
                        <a href="{{ route('user.manufacturing.inquiries.media.show', [$inquiry, $media->id]) }}" class="block text-sm text-primary hover:underline">{{ $media->original_name }}</a>
                    @endforeach
                </section>
            </aside>
        </div>
    </div>
</x-layouts.user>
