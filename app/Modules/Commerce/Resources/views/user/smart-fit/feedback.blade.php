@php
    $answers = ['too_small' => __('Too small'), 'true_to_size' => __('True to size'), 'too_large' => __('Too large')];
@endphp
<p class="text-sm text-body">{{ __('Buyers answer "How did it fit?" when they review a product. Enough of the same answer brings up a suggestion here.') }}</p>
@forelse($rows as $row)
    <section class="card p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <h2 class="truncate text-base font-semibold text-title">{{ $row['product']->name }}</h2>
                <p class="mt-0.5 text-sm text-body">{{ trans_choice(':count answer|:count answers', $row['total']) }}. {{ __('Current adjustment: :shift', ['shift' => \App\Modules\Commerce\Storefront\Services\SmartFitService::shiftLabel($row['shift'])]) }}.</p>
            </div>
            @if($canManage)
                <a href="{{ route('user.commerce.products.edit', ['product' => $row['product'], 'step' => 3]) }}" class="btn btn-sm btn-soft-primary">{{ __('Open chart') }}</a>
            @endif
        </div>
        @if($row['suggestion'])
            <div class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-md bg-section p-3">
                <p class="text-sm text-title">{{ __(':percent% of the last :count answers say ":answer". Change the suggested size to :to?', ['percent' => $row['suggestion']['percent'], 'count' => $row['suggestion']['replies'], 'answer' => $answers[$row['suggestion']['answer']], 'to' => \App\Modules\Commerce\Storefront\Services\SmartFitService::shiftLabel($row['suggestion']['to'])]) }}</p>
                @if($canManage)
                    <form method="POST" action="{{ route('user.commerce.smart-fit.adjust', $row['product']->id) }}">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-primary">{{ __('Apply') }}</button>
                    </form>
                @endif
            </div>
        @endif
        <div class="mt-3 overflow-x-auto">
            <table class="fit-table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Size') }}</th>
                        @foreach($answers as $label)
                            <th scope="col">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach($row['sizes'] as $size)
                        <tr>
                            <th scope="row">{{ $size['size'] ?? __('Not said') }}</th>
                            @foreach($answers as $key => $label)
                                <td>{{ number_format($size['counts'][$key]) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row">{{ __('All') }}</th>
                        @foreach($answers as $key => $label)
                            <td>{{ number_format($row['counts'][$key]) }}</td>
                        @endforeach
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>
@empty
    <section class="card px-4 py-8 text-center text-sm text-body">{{ __('No buyer has answered yet.') }}</section>
@endforelse
{{ $rows->links() }}
