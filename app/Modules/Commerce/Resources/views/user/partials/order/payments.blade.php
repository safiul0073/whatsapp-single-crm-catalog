<section id="payments" class="scroll-mt-24 space-y-6">
    @if($order->source === 'pos')
        @include('commerce::user.partials.pos-order')
    @endif
    @if($canViewPayments && $order->source !== 'pos')
    <section class="section-card space-y-3 text-sm">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="heading-5 text-title">{{ __('Payment') }}</h2>
            <span @class([
                'badge inline-flex items-center gap-1.5',
                match ($order->payment_state) {
                    'unpaid' => 'badge-danger',
                    'partially_paid' => 'badge-warning',
                    'paid' => 'badge-success',
                    'declined' => 'badge-danger',
                    default => 'badge-soft',
                },
            ])>
                @if($order->payment_state === 'unpaid')
                    <span class="relative flex size-2"><span class="absolute inline-flex size-full animate-ping rounded-full bg-red-500 opacity-75"></span><span class="relative inline-flex size-2 rounded-full bg-red-500"></span></span>
                @endif
                {{ str($order->payment_state)->replace('_', ' ')->title() }}
            </span>
        </div>
        <dl class="grid gap-3 sm:grid-cols-3">
            <div><dt class="text-body">{{ __('Total') }}</dt><dd class="font-semibold text-title">{{ $order->total === null ? __('Awaiting quote') : $money($order->total) }}</dd></div>
            <div><dt class="text-body">{{ __('Paid') }}</dt><dd class="font-semibold text-title">{{ $money($order->paidAmount()) }}</dd></div>
            <div><dt class="text-body">{{ __('Balance due') }}</dt><dd class="font-semibold text-title">{{ $order->balanceDue() === null ? __('Awaiting quote') : $money($order->balanceDue()) }}</dd></div>
        </dl>
        @if($order->payment_evidence)
            <div class="space-y-1 border-t border-border-soft pt-3">
                <p class="text-title">{{ $order->payment_evidence['method']['name'] ?? '' }}</p>
                <p class="text-body">{{ __('Transaction ID') }}: {{ $order->payment_evidence['transaction_id'] ?? '—' }}</p>
                @foreach($order->payment_evidence['fields'] ?? [] as $name => $value)<p class="text-body">{{ str($name)->replace('_', ' ')->title() }}: {{ $value }}</p>@endforeach
                @if(filled($order->payment_evidence['note'] ?? null))<p class="text-body">{{ __('Note') }}: {{ $order->payment_evidence['note'] }}</p>@endif
                @include('commerce::user.partials.payment-gallery')
            </div>
        @else
            <p @class([
                'border-t border-border-soft pt-3',
                'font-medium text-red-600 dark:text-red-400' => $order->payment_state !== 'paid',
                'text-body' => $order->payment_state === 'paid',
            ])>{{ __('No payment proof submitted yet.') }}</p>
        @endif
        @if($receiverEntries->isNotEmpty())
            <div class="space-y-3 border-t border-border-soft pt-3">
                <p class="text-title font-medium">{{ __('Payment receiver') }}</p>
                @foreach($receiverEntries as $entry)
                    <div class="space-y-1.5">
                        <div class="flex flex-wrap items-center gap-2">
                            @if($entry->receiver)
                                <span class="font-semibold text-title">{{ $entry->receiver->name }}</span>
                            @else
                                <span class="badge badge-warning">{{ __('Unassigned') }}</span>
                            @endif
                            <span class="text-body">{{ $entry->payment_method_name }} · {{ $entry->currency }} {{ \App\Modules\Commerce\Services\OrderMoney::decimal($entry->amount_minor, $precision) }}</span>
                        </div>
                        @if($entry->receiver_name)<p class="text-body">{{ __('Customer typed: :name', ['name' => $entry->receiver_name]) }}</p>@endif
                        @if($canManageReceivers && $entry->status === 'pending' && $paymentReceivers->isNotEmpty())
                            <form method="POST" action="{{ route('user.commerce.receivers.entries.assign', $entry) }}" class="flex flex-wrap gap-2">
                                @csrf @method('PUT')
                                <input type="hidden" name="redirect_to" value="order">
                                <select name="receiver_id" class="form-input min-w-40" required>
                                    <option value="">{{ $entry->receiver ? __('Move to…') : __('Choose…') }}</option>
                                    @foreach($paymentReceivers as $receiver)
                                        @continue($receiver->id === $entry->receiver_id)
                                        <option value="{{ $receiver->id }}">{{ $receiver->name }}</option>
                                    @endforeach
                                </select>
                                <button class="btn btn-outline btn-sm">{{ __('Assign') }}</button>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </section>
    @endif
</section>
