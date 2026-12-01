@php
    $variant = match ($order->status) {
        'awaiting_advance' => 'warning',
        'in_production' => 'info',
        'ready_to_ship' => 'deep',
        'shipped', 'delivered' => 'success',
        'cancelled' => 'error',
        default => 'neutral',
    };
@endphp
<x-ui.badge :variant="$variant">{{ $order->statusLabel() }}</x-ui.badge>
