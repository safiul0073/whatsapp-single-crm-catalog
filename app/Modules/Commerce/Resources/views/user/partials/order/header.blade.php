<header class="section-card relative z-10 space-y-2 !overflow-visible">
    <a href="{{ route('user.commerce.orders.index') }}" class="inline-flex items-center gap-1 text-sm text-body hover:text-title"><i class="ph ph-arrow-left"></i> {{ __('Orders') }}</a>
    <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
        <div class="min-w-0 space-y-1">
            <p class="text-sm font-semibold text-primary">{{ $order->number }}</p>
            <h1 class="heading-3 text-title">{{ $canViewCustomer ? ($order->contact?->name ?? ($order->customer_snapshot['name'] ?? $address['name'] ?? __('Customer'))) : __('Order') }}</h1>
            <p class="text-sm text-body">{{ __('Placed') }} {{ $order->created_at?->local()->format('M j, Y · g:i A') }} · {{ __('Source') }}: {{ str($order->source ?? 'manual')->replace('_', ' ')->title() }}@if($order->fulfillment_type) · {{ str($order->fulfillment_type)->title() }}@endif</p>
            <div class="flex flex-wrap items-center gap-2 pt-1">
                <span class="badge badge-soft">{{ str($order->status)->replace('_', ' ')->title() }}</span>
                @if($canViewPayments)<span class="badge badge-soft">{{ __('Payment') }}: {{ str($order->payment_state)->replace('_', ' ')->title() }}</span>@endif
            </div>
        </div>
        <div class="flex flex-wrap items-stretch gap-2">
            @if($primaryAction)
                <a href="{{ $primaryAction['href'] }}" class="btn btn-primary btn-sm"><i class="ph {{ $primaryAction['icon'] }}"></i> {{ $primaryAction['label'] }}</a>
            @endif
            @if(($canMessageCustomers ?? false) && !empty($orderMessagePayload))
                <button
                    type="button"
                    class="btn btn-outline btn-sm"
                    data-order-message-trigger="{{ $order->id }}"
                    data-has-channels="{{ !empty($orderMessagePayload['channels']) ? '1' : '0' }}"
                    x-on:click="$dispatch('open-order-message', {{ Js::from($orderMessagePayload) }})"
                >
                    <i class="ph ph-chat-circle-text"></i> {{ __('Message') }}
                </button>
            @endif
            @if($canUpdate && $order->isEditable())
                <a href="{{ route('user.commerce.orders.edit', $order) }}" class="btn btn-outline btn-sm" data-edit-order><i class="ph ph-pencil-simple"></i> {{ __('Edit order') }}</a>
            @endif
            <div class="relative flex" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false">
                <button type="button" class="btn btn-outline btn-sm h-full" @click="open = !open" :aria-expanded="open" aria-haspopup="menu"><i class="ph ph-files"></i> {{ __('Documents') }} <i class="ph ph-caret-down text-xs"></i></button>
                <div x-show="open" x-cloak class="order-menu" role="menu">
                    <a class="order-menu-item" role="menuitem" href="{{ route('user.commerce.orders.invoice.print', $order) }}" target="_blank" rel="noopener"><i class="ph ph-printer"></i> {{ __('Print invoice') }}</a>
                    <a class="order-menu-item" role="menuitem" href="{{ route('user.commerce.orders.invoice.print', ['order' => $order, 'format' => 'receipt']) }}" target="_blank" rel="noopener"><i class="ph ph-receipt"></i> {{ __('Print receipt (80mm)') }}</a>
                    <a class="order-menu-item" role="menuitem" href="{{ route('user.commerce.orders.packing-slip', $order) }}" target="_blank" rel="noopener"><i class="ph ph-package"></i> {{ __('Print packing slip') }}</a>
                    <a class="order-menu-item" role="menuitem" href="{{ route('user.commerce.orders.invoice', ['order' => $order, 'download' => 1]) }}"><i class="ph ph-download-simple"></i> {{ __('Download invoice (PDF)') }}</a>
                    <button type="button" class="order-menu-item" role="menuitem" data-copy-invoice-link="{{ $order->invoiceUrl() }}" data-copied-label="{{ __('Link copied') }}"><i class="ph ph-link"></i><span>{{ __('Copy invoice link') }}</span></button>
                    @can('commerce.orders.update')
                        <form method="POST" action="{{ route('user.commerce.orders.invoice.send', $order) }}">
                            @csrf
                            <button type="submit" class="order-menu-item" role="menuitem"><i class="ph ph-whatsapp-logo"></i> {{ $order->invoice_sent_at ? __('Resend invoice on WhatsApp') : __('Send invoice on WhatsApp') }}</button>
                        </form>
                    @endcan
                    @can('commerce.orders.update')
                        <button type="button" class="order-menu-item" role="menuitem" @click="open = false; $dispatch('open-packing-slip-share', {{ Js::from(['action' => route('user.commerce.orders.packing-slip.share', $order), 'label' => $order->number]) }})"><i class="ph ph-share-network"></i> {{ __('Share packing slip on WhatsApp') }}</button>
                    @endcan
                    @if($order->invoice_sent_at)<p class="px-3 py-2 text-xs text-body">{{ __('Invoice sent on WhatsApp') }} {{ $order->invoice_sent_at->local()->format('M j, Y · g:i A') }}</p>@endif
                </div>
            </div>
            @if($canCancel || $canDeleteOrders)
                <div class="relative flex" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false">
                    <button type="button" class="btn btn-outline btn-sm h-full" @click="open = !open" :aria-expanded="open" aria-haspopup="menu" aria-label="{{ __('More actions') }}"><i class="ph ph-dots-three-vertical text-base"></i></button>
                    <div x-show="open" x-cloak class="order-menu" role="menu">
                        @if($canCancel && $order->payment_state === 'paid')
                            <button type="button" class="order-menu-item text-error" role="menuitem" data-cancel-unpaid @click="open = false; $dispatch('open-cancel-unpaid', {{ Js::from(['action' => route('user.commerce.orders.transition', $order), 'label' => $order->number]) }})"><i class="ph ph-prohibit"></i> {{ __('Cancel – payment not received') }}</button>
                        @endif
                        @if($canCancel)
                        <form method="POST" action="{{ route('user.commerce.orders.transition', $order) }}">
                            @csrf @method('PUT')
                            <input type="hidden" name="status" value="cancelled">
                            <button type="submit" class="order-menu-item text-error" role="menuitem" data-confirm data-confirm-title="{{ __('Cancel this order?') }}" data-confirm-message="{{ __('Stock is released and the customer is not charged. This cannot be undone.') }}" data-confirm-button="{{ __('Cancel order') }}" data-confirm-variant="danger"><i class="ph ph-x-circle"></i> {{ __('Cancel order') }}</button>
                        </form>
                        @endif
                        @if($canDeleteOrders)
                            <form method="POST" action="{{ route('user.commerce.orders.destroy', $order) }}">
                                @csrf @method('DELETE')
                                <button type="submit" class="order-menu-item text-error" role="menuitem" data-confirm data-confirm-title="{{ __('Delete this order?') }}" data-confirm-message="{{ $order->payments->isNotEmpty() || in_array($order->status, ['shipped', 'completed', 'delivered'], true) ? __('This order has payments or has already shipped. It disappears from your lists and reports. Stock it holds is released.') : __('The order disappears from your lists and reports. Stock it holds is released.') }}" data-confirm-button="{{ __('Delete order') }}" data-confirm-variant="danger"><i class="ph ph-trash"></i> {{ __('Delete order') }}</button>
                            </form>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    </div>
    @if($canUpdate && $order->status === 'awaiting_payment' && $order->payment_state === 'submitted')
        <div class="flex flex-col gap-3 rounded-md border border-primary/30 bg-primary/10 p-3 text-sm text-title sm:flex-row sm:items-center sm:justify-between">
            <p role="status"><i class="ph ph-receipt"></i> {{ __('The customer submitted payment proof. Check it and confirm the payment.') }}@if($holdExpiresAt) {{ __('Stock is held until :time.', ['time' => $holdExpiresAt->local()->format('M j, Y · g:i A')]) }}@endif</p>
            <div class="flex flex-wrap gap-2">
                <a href="#payments" class="btn btn-outline btn-sm"><i class="ph ph-eye"></i> {{ __('Review proof') }}</a>
                <form method="POST" action="{{ route('user.commerce.orders.transition', $order) }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="status" value="paid">
                    <button type="submit" class="btn btn-primary btn-sm" data-confirm data-confirm-title="{{ __('Confirm this payment?') }}" data-confirm-message="{{ __('The order is marked paid and the held stock is taken out of inventory.') }}" data-confirm-button="{{ __('Confirm') }}" data-confirm-variant="primary" data-confirm-icon="ph-check-circle"><i class="ph ph-check-circle"></i> {{ __('Confirm payment') }}</button>
                </form>
                <form method="POST" action="{{ route('user.commerce.orders.transition', $order) }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="status" value="payment_declined">
                    <button type="submit" class="btn btn-outline btn-sm text-error" data-confirm data-confirm-title="{{ __('Mark payment as declined?') }}" data-confirm-message="{{ __('Use this when the bank rejected the payment. Stock stays held until you cancel the order or the customer pays again.') }}" data-confirm-button="{{ __('Mark declined') }}" data-confirm-variant="danger" data-confirm-icon="ph-x-circle"><i class="ph ph-x-circle"></i> {{ __('Payment declined') }}</button>
                </form>
                <button type="button" class="btn btn-outline btn-sm" data-modal-open="extendHoldModal"><i class="ph ph-clock-clockwise"></i> {{ __('Change hold time') }}</button>
            </div>
        </div>
    @elseif($canUpdate && ($holdExpiresAt || $order->status === 'awaiting_payment'))
        <div class="flex flex-col gap-3 rounded-md border border-warning/30 bg-warning/10 p-3 text-sm text-title sm:flex-row sm:items-center sm:justify-between">
            <p role="status"><i class="ph ph-hourglass-medium"></i> {{ $holdExpiresAt ? __('Stock held for the customer until :time. The order is cancelled automatically if not paid.', ['time' => $holdExpiresAt->local()->format('M j, Y · g:i A')]) : __('Stock is not held for this order.') }}</p>
            <button type="button" class="btn btn-outline btn-sm" data-modal-open="extendHoldModal"><i class="ph ph-clock-clockwise"></i> {{ __('Change hold time') }}</button>
        </div>
    @endif
    @if($order->status === 'payment_declined')
        <div role="status" class="flex flex-col gap-3 rounded-md border border-danger/30 bg-danger/10 p-3 text-sm text-title sm:flex-row sm:items-center sm:justify-between">
            <p><i class="ph ph-x-circle"></i> {{ __('The bank declined this payment. Ask the customer to pay again, confirm a new payment, or cancel the order to release the stock.') }}</p>
            @if($canUpdate)
                <div class="flex flex-wrap gap-2">
                    @foreach(['awaiting_payment' => ['ph-arrow-counter-clockwise', __('Request payment again')], 'paid' => ['ph-check-circle', __('Payment received')], 'cancelled' => ['ph-prohibit', __('Cancel order')]] as $next => [$icon, $label])
                        <form method="POST" action="{{ route('user.commerce.orders.transition', $order) }}">
                            @csrf @method('PUT')
                            <input type="hidden" name="status" value="{{ $next }}">
                            <button type="submit" class="btn btn-outline btn-sm"><i class="ph {{ $icon }}"></i> {{ $label }}</button>
                        </form>
                    @endforeach
                </div>
            @endif
        </div>
    @elseif($order->status === 'cancelled')
        <div role="status" class="flex flex-col gap-3 rounded-md border border-danger/30 bg-danger/10 p-3 text-sm text-title sm:flex-row sm:items-center sm:justify-between">
            @php($cancelEvent = $order->events->firstWhere('key', 'cancelled'))
            <div>
                <p>{{ $holdLapsed ? __('This order was cancelled automatically because payment was not completed in time.') : ($cancelEvent?->note ? __('Cancelled – payment not received.') : __('This order was cancelled.')) }}</p>
                @if($cancelEvent?->note)
                    <p class="mt-1 whitespace-pre-line text-body" data-cancel-reason>{{ $cancelEvent->note }}</p>
                    @if($cancelEvent->attachment)
                        <a href="{{ Storage::disk('public')->url($cancelEvent->attachment) }}" target="_blank" rel="noopener" class="mt-1 inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline"><i class="ph ph-paperclip"></i> {{ __('View proof') }}</a>
                    @endif
                @endif
            </div>
            @if($cancelEvent?->note && $canUpdate)
                <div class="flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('user.commerce.orders.transition', $order) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="status" value="paid">
                        <button type="submit" class="btn btn-primary btn-sm" data-reopen-paid data-confirm data-confirm-title="{{ __('Payment received after all?') }}" data-confirm-message="{{ __('The order is reopened as paid, the stock is taken out of inventory again and the customer is told on WhatsApp.') }}" data-confirm-button="{{ __('Mark paid') }}" data-confirm-variant="primary" data-confirm-icon="ph-check-circle"><i class="ph ph-check-circle"></i> {{ __('Payment received – mark paid') }}</button>
                    </form>
                    <form method="POST" action="{{ route('user.commerce.orders.transition', $order) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="status" value="awaiting_payment">
                        <button type="submit" class="btn btn-outline btn-sm"><i class="ph ph-arrow-counter-clockwise"></i> {{ __('Reopen – wait for payment') }}</button>
                    </form>
                </div>
            @elseif($holdLapsed && $canUpdate)
                <form method="POST" action="{{ route('user.commerce.orders.transition', $order) }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="status" value="awaiting_payment">
                    <button type="submit" class="btn btn-outline btn-sm"><i class="ph ph-arrow-counter-clockwise"></i> {{ __('Reopen and hold stock again') }}</button>
                </form>
            @endif
        </div>
    @elseif($currentStepIndex !== false)
        <ol class="order-stepper grid grid-cols-2 {{ $order->source === 'pos' && $order->fulfillment_type === 'pickup' ? '' : 'sm:grid-cols-4 lg:grid-cols-8' }}">
            @foreach($progressSteps as $stepIndex => $step)
                <li class="order-step {{ $stepIndex < $currentStepIndex ? 'order-step-done' : ($stepIndex === $currentStepIndex ? 'order-step-current' : '') }}">
                    <i class="ph {{ $stepIndex < $currentStepIndex ? 'ph-check-circle' : ($stepIndex === $currentStepIndex ? 'ph-dot-outline' : 'ph-circle') }} text-base"></i>
                    {{ str($step)->replace('_', ' ')->title() }}
                </li>
            @endforeach
        </ol>
    @endif
</header>
