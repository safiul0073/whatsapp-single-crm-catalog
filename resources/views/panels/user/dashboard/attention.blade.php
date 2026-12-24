<section aria-labelledby="attention-heading">
    <div class="dash-heading">
        <h3 id="attention-heading" class="dash-heading__title">{{ __('Needs attention') }}</h3>
    </div>
    <div class="dash-alerts">
        @forelse ($attention as $item)
            <a href="{{ $item['url'] }}" class="dash-alert">
                <span class="dash-icon dash-icon--{{ $item['tone'] }}"><i class="ph {{ $item['icon'] }}"></i></span>
                <span class="min-w-0">
                    <strong class="dash-alert__count">{{ number_format($item['count']) }}</strong>
                    <span class="dash-alert__label">{{ $item['label'] }}</span>
                    @if ($item['detail'])
                        <span class="dash-alert__detail" title="{{ $item['detail'] }}">{{ $item['detail'] }}</span>
                    @endif
                </span>
            </a>
        @empty
            <div class="dash-alert items-center">
                <span class="dash-icon dash-icon--ok"><i class="ph ph-check-circle"></i></span>
                <span class="text-sm font-semibold text-title">{{ __('All caught up') }}</span>
            </div>
        @endforelse
    </div>
</section>
