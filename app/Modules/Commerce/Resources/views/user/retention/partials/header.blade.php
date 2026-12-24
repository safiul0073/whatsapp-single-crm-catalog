@php
    $tabs = [
        'customers' => ['route' => 'user.commerce.customers.index', 'icon' => 'ph-users', 'label' => __('All customers')],
        'retention' => ['route' => 'user.commerce.customers.retention', 'icon' => 'ph-arrows-clockwise', 'label' => __('Who to contact')],
        'follow-ups' => ['route' => 'user.commerce.customers.follow-ups', 'icon' => 'ph-paper-plane-tilt', 'label' => __('Follow-ups')],
    ];
@endphp
<header class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
    <div>
        <p class="text-xs font-semibold uppercase tracking-wider text-primary">{{ __('Commerce Management') }}</p>
        <h1 class="heading-3 font-bold text-title">{{ $title }}</h1>
        <p class="mt-1 text-sm text-body">{{ $intro }}</p>
    </div>
    <nav class="visitor-tabs" aria-label="{{ __('Customer views') }}">
        @foreach($tabs as $key => $item)
            <a href="{{ route($item['route']) }}" class="visitor-tab {{ $tab === $key ? 'visitor-tab-active' : '' }}" @if($tab === $key) aria-current="page" @endif>
                <i class="ph {{ $item['icon'] }}"></i> {{ $item['label'] }}
            </a>
        @endforeach
    </nav>
</header>
