@php
    $cityCharts = [
        [__('Top 5 cities by customers'), __('all registered'), __('Customers'), $cities['customers'], __('No customer cities yet.')],
        [__('Top 5 cities by visitors'), __('this period'), __('Visitors'), $cities['visitors'], __('No visitor locations in this period.')],
    ];
@endphp
<section class="grid gap-4 lg:grid-cols-2" aria-label="{{ __('Top cities') }}">
    @foreach ($cityCharts as [$heading, $note, $name, $totals, $empty])
        <div class="dash-card">
            <h4 class="dash-card__title">{{ $heading }} <span class="dash-card__note">{{ $note }}</span></h4>
            @if ($totals->isNotEmpty())
                <div class="store-chart" data-store-chart="{{ json_encode(['type' => 'bar', 'horizontal' => true, 'labels' => $totals->keys(), 'series' => [['name' => $name, 'data' => $totals->values()]]]) }}" role="img" aria-label="{{ $heading }}: {{ $totals->map(fn (int $total, string $city): string => $city.' '.$total)->implode('; ') }}"></div>
            @else
                <p class="dash-empty">{{ $empty }}</p>
            @endif
        </div>
    @endforeach
</section>
