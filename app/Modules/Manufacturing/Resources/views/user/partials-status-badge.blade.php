@php
    $variant = match ($status) {
        'submitted' => 'warning',
        'under_review', 'costing', 'revision_requested' => 'info',
        'quoted' => 'deep',
        'accepted' => 'success',
        'rejected', 'cancelled' => 'error',
        default => 'neutral',
    };
@endphp
<x-ui.badge :variant="$variant">{{ $label }}</x-ui.badge>
