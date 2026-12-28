@php
    $lists = ['attention' => __('Needs a fix'), 'missing' => __('No size chart'), 'off' => __('Switched off'), 'ready' => __('Ready')];
    $empty = ['attention' => __('No chart needs a fix.'), 'missing' => __('Every product has a size chart.'), 'off' => __('No product is switched off.'), 'ready' => __('No product is ready yet. Open one that needs a fix to start.')];
@endphp
<div class="flex flex-wrap gap-2">
    @foreach($lists as $key => $label)
        <a href="{{ route('user.commerce.smart-fit.index', ['list' => $key]) }}" class="btn btn-sm {{ $list === $key ? 'btn-primary' : 'btn-soft-primary' }}" @if($list === $key) aria-current="true" @endif>{{ $label }} ({{ number_format($counts[$key]) }})</a>
    @endforeach
</div>

<section class="card overflow-hidden p-0" aria-label="{{ $lists[$list] }}">
    <ul class="divide-y divide-border-soft">
        @forelse($products as $product)
            <li class="trend-row">
                @if($photo = $product->primaryMedia?->variantUrl('thumb') ?? $product->primaryMedia?->url)
                    <img src="{{ $photo }}" alt="" class="trend-thumb" loading="lazy">
                @else
                    <span class="trend-thumb trend-thumb-empty"><i class="ph ph-t-shirt"></i></span>
                @endif
                <div class="min-w-0">
                    <p class="truncate text-sm font-semibold text-title">{{ $product->name }}</p>
                    <p class="mt-0.5 text-xs text-body">{{ $product->sku }}</p>
                    @if($list === 'attention')
                        <ul class="mt-1.5 list-disc space-y-0.5 pl-4 text-xs text-title">
                            @foreach(array_slice($issues[$product->id], 0, 3) as $issue)
                                <li>{{ $issue }}</li>
                            @endforeach
                            @if(count($issues[$product->id]) > 3)
                                <li>{{ __('and :count more', ['count' => count($issues[$product->id]) - 3]) }}</li>
                            @endif
                        </ul>
                    @endif
                </div>
                @if($canManage)
                    <a href="{{ route('user.commerce.products.edit', ['product' => $product, 'step' => 3]) }}" class="btn btn-sm btn-soft-primary col-start-2 w-fit sm:col-start-3">{{ $list === 'missing' ? __('Add chart') : __('Open chart') }}</a>
                @endif
            </li>
        @empty
            <li class="px-4 py-8 text-center text-sm text-body">{{ $empty[$list] }}</li>
        @endforelse
    </ul>
</section>
{{ $products->links() }}
