@if ($stats)
    <section aria-labelledby="overview-heading">
        <div class="dash-heading">
            <h3 id="overview-heading" class="dash-heading__title">{{ __('Store overview') }}</h3>
            <span class="dash-heading__note">{{ $comparedWith }}</span>
            <nav class="dash-range" aria-label="{{ __('Period') }}">
                @foreach ($ranges as $key => $label)
                    <a href="{{ route('user.dashboard', ['range' => $key]) }}" class="dash-range__option {{ $range === $key ? 'is-active' : '' }}" @if ($range === $key) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
        </div>
        <div class="dash-stats">
            @foreach ($stats as $stat)
                <{{ $stat['url'] ? 'a' : 'div' }} @if ($stat['url']) href="{{ $stat['url'] }}" @endif class="dash-stat">
                    <div class="dash-stat__top">
                        <span class="dash-icon dash-icon--ok"><i class="ph {{ $stat['icon'] }}"></i></span>
                        <span class="store-trend store-trend--{{ $stat['trend']['tone'] }}">{{ $stat['trend']['text'] }}</span>
                    </div>
                    <p class="dash-stat__value">{{ $stat['value'] }}</p>
                    <p class="dash-stat__label">{{ $stat['label'] }}</p>
                </{{ $stat['url'] ? 'a' : 'div' }}>
            @endforeach
        </div>
        @if ($orders && $can['money'])
            <p class="mt-2.5 text-xs text-body">
                {{ __('Sales include every placed order, paid or not. Draft and cancelled orders are left out.') }}
                @if ($refunded)
                    {{ __('Refunded in this period: :amount (not subtracted).', ['amount' => $refunded]) }}
                @endif
                @if ($unconverted)
                    <span class="font-semibold text-warning">{{ trans_choice(':count order has no exchange rate and is not in the money totals.|:count orders have no exchange rate and are not in the money totals.', $unconverted, ['count' => $unconverted]) }}</span>
                @endif
            </p>
        @endif
    </section>
@endif
