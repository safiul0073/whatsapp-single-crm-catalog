<section class="card space-y-3 p-4 sm:p-5">
    <h2 class="heading-5">{{ __('Order :number', ['number' => $inquiry->order->number]) }}</h2>
    <p class="text-sm text-body">{{ $inquiry->order->statusLabel() }} · {{ __('Paid :paid of :total', ['paid' => $money((int) $inquiry->order->paid_minor), 'total' => $money((int) $inquiry->order->total_minor)]) }}</p>
    <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.orders.show', $inquiry->order) }}" class="w-full">{{ __('Open order & production') }}</x-ui.button>
</section>
